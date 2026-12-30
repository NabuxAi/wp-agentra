// ============================================================
// Hub MCP — one URL for every site, the way WPVibe works.
// ------------------------------------------------------------
// The per-site plugin already is an MCP server, but a client has to be given
// one URL and one token per site, and a site the client's own network cannot
// reach is simply out of reach. This endpoint is the other shape: an AI
// client connects once, to this server, with a personal token, and acts on
// any site its owner can reach — through the signed connector relay, and
// through the peer server when the site cannot be reached from here.
//
//   POST /v1/mcp            JSON-RPC 2.0 (MCP streamable HTTP, JSON answers)
//   Authorization: Bearer dwmcp_…   (or ?token=dwmcp_… for clients that only take a URL)
//
// Three tools: list_sites, site_tools, call_site_tool. The policy is the
// panel's own (/sites/:id/actions), not a new one:
//   - post/page reads and changes require a manager. Other reads allow viewers;
//   - sensitive calls become proposals. A site owner may grant one token
//     backed-up file edits or a temporary window to create new post drafts;
//   - a change that ran is written to the site's event log.
//
// Token management (/v1/account/mcp-tokens) is a normal signed-in route.
// ============================================================
import { Router } from 'express'
import { config, publicApiBase } from '../config.js'
import { sites, users } from '../store.js'
import { mcpTokens } from '../mcp-tokens.store.js'
import { oauthConfig, oauthChallenge, resourceFor } from '../mcp-oauth-config.js'
import * as connector from '../connector.js'
import * as proposals from '../proposals.js'
import * as events from '../events.js'
import { checkedTool, CONTENT_READS, TOOL_INPUT_GUIDE } from '../tool-input.js'
import { classify, isYoloTool } from '../authority.js'
import { limiter, clientIp } from '../security/ratelimit.js'
import { errorMessage, httpError } from '../i18n.js'
import { peerLinks } from '../peer-link.js'
import { peerPost } from '../peer-relay.js'
import { fileEditGrant, validateFileEditGrant, validateEditWindowGrant, isGrantedEdit, relayFileEdit } from '../mcp-file-edits.js'

const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05']
const SERVER_INFO = { name: 'digiwp-hub', version: '1.0.0' }
const PLUGIN_CREATION_APPROVAL = 'Creating a new plugin requires approval in the site Alerts page. File-edit grants cover existing files only.'
const POST_DRAFT_TOOL = 'create_posts'
const POST_DRAFT_FIELDS = new Set(['status', 'title', 'content', 'excerpt', 'slug', 'categories', 'tags', 'featured_media'])
const POST_DRAFT_SCOPE = 'Use status "draft" and a non-empty title. Optional fields: content, excerpt, slug, categories, tags, featured_media.'

const INSTRUCTIONS =
  'DigiWP hub: manage every WordPress site you can reach from one connection. ' +
  'Call list_sites first, then site_tools to see what a site offers, then call_site_tool. ' +
  'Sites are reached through a signed relay (and through the partner server inside or outside Iran when a site cannot be reached directly). ' +
  'Known site operations on owner-enabled YOLO sites can run without per-action approval; scoped edit grants still apply. ' +
  'Check site_tools for backed-up file-edit grants and temporary permission to create post drafts. ' + PLUGIN_CREATION_APPROVAL

const TOOLS = [
  {
    name: 'list_sites',
    description: 'List every WordPress site you can manage here: id, address, your role (owner or team member), whether it is paired, and its assistant authority level.',
    inputSchema: { type: 'object', properties: {}, additionalProperties: false },
    annotations: { readOnlyHint: true },
  },
  {
    name: 'site_tools',
    description: 'List the tools one site offers, each marked read / mutating / sensitive. Check directEditTools for file edits and postDraftAccess for creating post drafts. `site` is a site id, address, or host name.',
    inputSchema: {
      type: 'object',
      properties: { site: { type: 'string', description: 'Site id, URL or host, from list_sites.' } },
      required: ['site'],
      additionalProperties: false,
    },
    annotations: { readOnlyHint: true },
  },
  {
    name: 'call_site_tool',
    description: 'Run one tool on one site. Post and page reads and all changes require the owner or an admin. Sensitive tools require approval in Alerts. A file-edit grant authorizes backed-up edits to existing files within its scope using the edit tools listed by site_tools. Pass a wp-content-relative path, for example plugins/example/main.php. ' + TOOL_INPUT_GUIDE + ' ' + PLUGIN_CREATION_APPROVAL,
    inputSchema: {
      type: 'object',
      properties: {
        site: { type: 'string', description: 'Site id, URL or host, from list_sites.' },
        tool: { type: 'string', description: 'Tool name, from site_tools.' },
        arguments: { type: 'object', description: 'Put all tool inputs here as a JSON object matching the site_tools inputSchema.', additionalProperties: true },
      },
      required: ['site', 'tool'],
      additionalProperties: false,
    },
  },
]

export const mcpRouter = Router()
export const mcpTokensRouter = Router()

// Before the token is checked: a token is 256 bits, so this is not about
// guessing — it keeps a flood of bad requests from becoming database load.
const ipLimit = limiter('hub-mcp-ip', {
  limit: 600,
  windowMs: 60 * 1000,
  keyFn: (req) => clientIp(req, { trustProxy: config.trustProxy }),
})

const mcpLimit = limiter('hub-mcp', {
  limit: 240,
  windowMs: 60 * 1000,
  keyFn: (req) => req.mcpUser?.tokenId || 'anonymous',
})

// String operations, not a regex: header and query are attacker-controlled.
function presentedToken(req) {
  const header = String(req.get('authorization') || '')
  if (header.slice(0, 7).toLowerCase() === 'bearer ') return header.slice(7).trim()
  return typeof req.query?.token === 'string' ? req.query.token.trim() : ''
}

function trimTrailingSlashes(value) {
  let end = value.length
  while (end > 0 && value[end - 1] === '/') end--
  return value.slice(0, end)
}

async function authenticate(req, res, next) {
  try {
    const user = await mcpTokens.resolve(presentedToken(req), { resource: resourceFor(req), bearer: /^Bearer /i.test(req.get('authorization') || '') })
    if (!user) {
      res.setHeader('WWW-Authenticate', oauthChallenge(req))
      res.setHeader('Access-Control-Expose-Headers', 'WWW-Authenticate')
      res.setHeader('Cache-Control', 'no-store')
      return res.status(401).json({ jsonrpc: '2.0', id: null, error: { code: -32001, message: 'Unauthorized: connect with a valid MCP token or OAuth.' } })
    }
    req.mcpUser = user
    next()
  } catch (e) { next(e) }
}

const rpcResult = (id, result) => ({ jsonrpc: '2.0', id, result })
const rpcError = (id, code, message) => ({ jsonrpc: '2.0', id, error: { code, message } })
const textResult = (value, isError = false) => ({
  content: [{ type: 'text', text: typeof value === 'string' ? value : JSON.stringify(value, null, 2) }],
  ...(isError ? { isError: true } : {}),
})

function hostOf(url) {
  try { return new URL(url).host.toLowerCase() } catch { return '' }
}

/** Find one of the user's sites by id, full address or host name. */
export function pickSite(rows, ref) {
  const wanted = String(ref || '').trim()
  if (!wanted) return null
  const byId = rows.find((r) => r.id === wanted)
  if (byId) return byId
  const lower = trimTrailingSlashes(wanted.toLowerCase())
  const wantedHost = hostOf(/^https?:\/\//i.test(lower) ? lower : `https://${lower}`).replace(/^www\./, '')
  return rows.find((r) => {
    const url = trimTrailingSlashes(String(r.url || '').toLowerCase())
    if (url && url === lower) return true
    const h = hostOf(url || `https://${r.name}`).replace(/^www\./, '')
    return h && h === wantedHost
  }) || null
}

function describeSite(r) {
  return {
    id: r.id,
    url: r.url || null,
    name: r.title || r.name,
    role: r.member_role,
    paired: Boolean(r.paired),
    authority: r.authority,
    reach: describeReach(r.reach),
  }
}

/** Which DigiWP server sees the site, and the road calls from here take. */
function describeReach(reach) {
  if (!reach || !Array.isArray(reach.servers)) return null
  const label = (s) => s.region || (s.self ? 'this-server' : 'partner-server')
  return {
    route: reach.route === 'peer' ? 'via-partner-server' : reach.route === 'direct' ? 'direct' : 'unreachable',
    reachableFrom: reach.servers.filter((s) => s.ok).map(label),
    checkedAt: reach.checkedAt ? new Date(reach.checkedAt).toISOString() : null,
  }
}

function panelLink(siteId) {
  const origin = config.publicPanelUrl.replace(/\/+$/, '')
  return /^https?:\/\//.test(origin) ? `${origin}/site/${encodeURIComponent(siteId)}/incidents` : null
}

const PEER_PREFIX = 'peer:'
const thisServer = () => config.serverRegion || 'this-server'
const partnerServer = () => (config.serverRegion === 'ir' ? 'intl' : config.serverRegion === 'intl' ? 'ir' : 'partner-server')

/** Run one hub tool on the partner server as the linked account there. */
async function onPartner(link, user, name, args) {
  const answer = await peerPost('/relay/mcp', { userId: link.peer_user_id, peerUserId: user.userId, name, args }, 60000)
  return answer.result
}

const parseText = (result) => {
  try { return JSON.parse(result?.content?.[0]?.text || 'null') } catch { return null }
}

/**
 * `federated` is set when the partner server asks on behalf of a linked
 * account: the answer then covers this server's sites only, so a request
 * can never bounce between the two servers.
 */
export async function runTool(user, name, args = {}, { federated = false } = {}) {
  const accessible = await sites.listAccessibleRaw(user.userId)
  const siteScope = user.siteScope || user.fileEdit?.siteId
  const rows = siteScope
    ? accessible.filter((site) => site.id === siteScope && site.member_role === 'owner')
    : accessible
  const link = federated || siteScope || !peerLinks.enabled() ? null : await peerLinks.get(user.userId)

  if (name === 'list_sites') {
    const local = rows.map((r) => ({ ...describeSite(r), server: thisServer() }))
    if (!link) return textResult({ sites: local })
    try {
      const remote = parseText(await onPartner(link, user, 'list_sites', {}))?.sites || []
      return textResult({
        sites: [...local, ...remote.map((r) => ({ ...r, id: `${PEER_PREFIX}${r.id}`, server: partnerServer() }))],
      })
    } catch (e) {
      return textResult({ sites: local, partner: { server: partnerServer(), error: `The linked account on the partner server could not be listed: ${e.message}` } })
    }
  }

  if (name !== 'site_tools' && name !== 'call_site_tool') {
    return textResult(`Unknown tool: ${name}`, true)
  }

  const ref = String(args.site ?? '')
  if (link && ref.startsWith(PEER_PREFIX)) {
    return onPartner(link, user, name, { ...args, site: ref.slice(PEER_PREFIX.length) })
  }
  const site = pickSite(rows, args.site)
  // An address or host that is not here may belong to the linked account there.
  if (!site && link) return onPartner(link, user, name, args)
  if (!site) return textResult(`No site "${args.site ?? ''}" among the sites you can manage. Call list_sites.`, true)
  if (!site.paired || !site.url || !site.secret) {
    return textResult(`${site.url || site.name} is not paired with this server yet — install WP Claude Bridge there and complete Hub Connector pairing in the panel.`, true)
  }
  if (!config.live) {
    return textResult('Live relay is off on this server (LIVE=1 is not set), so nothing can be sent to sites.', true)
  }
  const target = { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }
  const draftWindow = postDraftWindow(user, site)

  if (name === 'site_tools') {
    const tools = await connector.listTools(target)
    const grant = fileEditGrant(user, site)
    const canBackUpEdits = tools.some(({ name }) => name === 'edit_file_with_backup')
    const editAccess = grant ? {
      ...(grant.paths === null ? { directEditScope: 'all_editable_files' } : { directEditPaths: grant.paths }),
      ...(grant.expiresAt ? { directEditExpiresAt: grant.expiresAt } : {}),
      directEditTools: canBackUpEdits ? tools.map(({ name }) => name).filter((name) => isFileEditTool(name, grant.expiresAt)) : [],
    } : {}
    const draftAccess = draftWindow && tools.some(({ name }) => name === POST_DRAFT_TOOL)
      ? { postDraftAccess: { tool: POST_DRAFT_TOOL, expiresAt: draftWindow.expiresAt, instructions: POST_DRAFT_SCOPE } }
      : {}
    return textResult({
      site: { ...describeSite(site), ...editAccess, ...draftAccess },
      tools: tools.map((t) => ({
        name: t.name, kind: classify(t.name), inputSchema: t.inputSchema,
        description: t.name === 'create_plugin' ? `${t.description} ${PLUGIN_CREATION_APPROVAL}`
          : t.name === POST_DRAFT_TOOL ? `${t.description} A temporary post-draft permission covers new drafts on this site. ${POST_DRAFT_SCOPE}`
            : t.description,
      })),
    })
  }

  // call_site_tool
  const requested = String(args.tool || '').trim()
  const toolArgs = args.arguments === undefined ? {} : args.arguments
  if (!requested) return textResult('`tool` is required.', true)
  if (Object.keys(args).some(key => !['site', 'tool', 'arguments'].includes(key))) {
    return textResult('Put tool inputs inside arguments, alongside site and tool. ' + TOOL_INPUT_GUIDE, true)
  }
  const tool = checkedTool(requested, toolArgs)
  const kind = classify(tool, toolArgs)

  if (CONTENT_READS.includes(tool) && !['owner', 'admin'].includes(site.member_role)) {
    return textResult('Only the site owner or an admin can read WordPress posts and pages through this connector.', true)
  }
  if (kind !== 'read' && site.member_role !== 'owner' && site.member_role !== 'admin') {
    return textResult(`Only the site owner or an admin can run "${tool}" (${kind}); with view-only access you can run read-only tools.`, true)
  }

  if (isFileEditTool(tool, user.editWindow) && isGrantedEdit(user, site, toolArgs)) {
    const pending = await proposals.findPending(site.id, tool, toolArgs)
    if (pending) return approvalResult(pending, site.id, tool)
    if (user.editWindow) {
      const equivalentTool = tool === 'edit_file' ? 'edit_file_with_backup' : 'edit_file'
      const equivalent = await proposals.findPending(site.id, equivalentTool, toolArgs)
      if (equivalent) return approvalResult(equivalent, site.id, equivalentTool)
    }
    const stillActive = user.fileEdit || await mcpTokens.editWindowStillActive(user.tokenId, site.id, user.editWindow.expiresAt)
    if (stillActive && isGrantedEdit(user, site, toolArgs)) return relayFileEdit(user, site, target, toolArgs)
  }

  if (tool === POST_DRAFT_TOOL && draftWindow && validPostDraft(toolArgs)) {
    const pending = await proposals.findPending(site.id, tool, toolArgs)
    if (pending) return approvalResult(pending, site.id, tool)
    return relayPostDraft(user, site, target, toolArgs, draftWindow.expiresAt)
  }

  // Site-scoped and temporary grants cannot be expanded by YOLO.
  const yolo = site.authority === 'yolo' && !siteScope && !user.editWindow && isYoloTool(tool, toolArgs)
  if (kind === 'sensitive' && !yolo) {
    const proposal = await proposals.record({
      siteId: site.id, userId: user.userId, tool, args: toolArgs, kind,
      reason: user.viaPeer
        ? 'Requested from an AI client over the DigiWP hub MCP of the partner server (linked account).'
        : 'Requested from an AI client over the DigiWP hub MCP.', authority: site.authority,
    })
    return approvalResult(proposal, site.id, tool)
  }

  const result = await connector.callTool(target, tool, toolArgs)
  if (kind !== 'read') {
    events.record({
      siteId: site.id, kind: 'action', severity: 'info',
      ...events.i18nTitle('sites.events.mcpRan', { op: tool }, { op: tool, args: toolArgs, via: user.viaPeer ? 'hub-mcp-partner' : 'hub-mcp', tokenId: user.tokenId }),
    }).catch(() => {})
  }
  return result && Array.isArray(result.content) ? result : textResult(result)
}

function isFileEditTool(name, temporary) {
  return name === 'edit_file' || (name === 'edit_file_with_backup' && Boolean(temporary))
}

function postDraftWindow(user, site) {
  const grant = user.editWindow
  if (user.viaPeer || site.member_role !== 'owner' || grant?.postDrafts !== true ||
    grant.siteId !== site.id || grant.expiresAt <= Date.now()) return null
  return grant
}

function validPostDraft(args) {
  return args.status === 'draft' && typeof args.title === 'string' && args.title.trim().length > 0 &&
    Object.keys(args).every((key) => POST_DRAFT_FIELDS.has(key)) &&
    ['content', 'excerpt', 'slug'].every((key) => !Object.hasOwn(args, key) || typeof args[key] === 'string') &&
    ['tags', 'categories'].every((key) => !Object.hasOwn(args, key) ||
      (Array.isArray(args[key]) && args[key].every((id) => Number.isSafeInteger(id) && id > 0))) &&
    (!Object.hasOwn(args, 'featured_media') || (Number.isSafeInteger(args.featured_media) && args.featured_media > 0))
}

async function relayPostDraft(user, site, target, args, expiresAt) {
  const detail = { op: POST_DRAFT_TOOL, tokenId: user.tokenId, by: user.userId, via: 'hub-mcp-post-draft' }
  const event = await events.record({
    siteId: site.id, kind: 'action',
    ...events.i18nTitle('mcp.postDraftStarted', {}, { ...detail, outcome: 'unconfirmed' }),
  })
  if (!await mcpTokens.editWindowStillActive(user.tokenId, site.id, expiresAt, true)) {
    await events.finishAction(event.id, 'warning', events.i18nTitle('mcp.postDraftWindowInactive', {}, { ...detail, outcome: 'failed' }))
    return textResult('The temporary post-draft permission ended. Check site_tools before retrying.', true)
  }
  const result = await connector.callTool(target, POST_DRAFT_TOOL, args)
  const reply = parseText(result)
  const postId = reply?.data?.id
  const ok = !result?.isError && reply?.status === 201 && reply.data?.status === 'draft' && Number.isSafeInteger(postId) && postId > 0
  if (ok) {
    await events.finishAction(event.id, 'info', events.i18nTitle('mcp.postDraftCreated', { postId }, { ...detail, outcome: 'performed', postId }))
    return result
  }
  if (result?.isError || reply?.status >= 400) {
    await events.finishAction(event.id, 'warning', events.i18nTitle('mcp.postDraftFailed', {}, { ...detail, outcome: 'failed' }))
    return { ...result, isError: true }
  }
  return textResult('WordPress did not confirm a new draft. Check the Posts list before retrying.', true)
}

function approvalResult(proposal, siteId, tool) {
  const link = panelLink(siteId)
  const queued = `"${tool}" is waiting for approval in the site's Alerts page${link ? ` (${link})` : ''}.`
  return textResult({
    ran: false,
    requiresApproval: true,
    proposalId: proposal?.id || null,
    ...(link ? { approvalUrl: link } : {}),
    ...(tool === 'create_plugin' ? { approvalReason: 'plugin_creation' } : {}),
    ...(tool === POST_DRAFT_TOOL ? { approvalReason: 'post_creation' } : {}),
    message: tool === 'create_plugin' ? `${queued} ${PLUGIN_CREATION_APPROVAL}`
      : tool === POST_DRAFT_TOOL ? `${queued} For future requests, the site owner can enable a temporary post-draft permission for this token. ${POST_DRAFT_SCOPE}`
        : queued,
  })
}

mcpRouter.get('/mcp', ipLimit, authenticate, (_req, res) => {
  res.setHeader('Allow', 'POST')
  res.status(405).json({ message: 'Use POST with JSON-RPC 2.0 (MCP streamable HTTP).' })
})

mcpRouter.post('/mcp', ipLimit, authenticate, mcpLimit, async (req, res) => {
  const body = req.body
  if (Array.isArray(body)) {
    return res.json(rpcError(null, -32600, 'Batch requests are not supported.'))
  }
  if (!body || body.jsonrpc !== '2.0' || typeof body.method !== 'string') {
    return res.status(400).json(rpcError(null, -32600, 'Invalid JSON-RPC request.'))
  }
  const { id = null, method, params = {} } = body

  if (method.startsWith('notifications/')) return res.status(202).end()

  try {
    switch (method) {
      case 'initialize': {
        const asked = String(params?.protocolVersion || '')
        return res.json(rpcResult(id, {
          protocolVersion: PROTOCOL_VERSIONS.includes(asked) ? asked : PROTOCOL_VERSIONS[0],
          capabilities: { tools: { listChanged: false } },
          serverInfo: SERVER_INFO,
          instructions: INSTRUCTIONS,
        }))
      }
      case 'ping':
        return res.json(rpcResult(id, {}))
      case 'tools/list':
        return res.json(rpcResult(id, { tools: TOOLS }))
      case 'tools/call': {
        const name = String(params?.name || '')
        try {
          return res.json(rpcResult(id, await runTool(req.mcpUser, name, params?.arguments || {})))
        } catch (e) {
          // A site that failed is a tool result the model can read and react
          // to, not a protocol failure that ends the conversation.
          return res.json(rpcResult(id, textResult(errorMessage('en', e) || 'The call failed.', true)))
        }
      }
      default:
        return res.json(rpcError(id, -32601, `Method not found: ${method}`))
    }
  } catch (e) {
    return res.status(500).json(rpcError(id, -32603, e.message || 'Internal error'))
  }
})

// ---- token management (signed-in hub user) ----

function recordEditWindowStarted(token, userId, hours) {
  const { siteId, paths, expiresAt, postDrafts } = token.editWindow
  const key = postDrafts ? 'mcp.postDraftWindowStarted' : 'mcp.editWindowStarted'
  events.record({ siteId, kind: 'action', ...events.i18nTitle(key, { hours }, {
    tokenId: token.id, by: userId, hours, paths, expiresAt, ...(postDrafts ? { postDrafts } : {}),
  }) }).catch(() => {})
}

mcpTokensRouter.get('/account/mcp-tokens', async (req, res, next) => {
  try {
    res.json({ tokens: await mcpTokens.list(req.user.sub), mcpUrl: `${publicApiBase(req)}/mcp`, oauthEnabled: !!oauthConfig() })
  } catch (e) { next(e) }
})

mcpTokensRouter.post('/account/mcp-tokens', async (req, res, next) => {
  try {
    const name = String(req.body?.name || '').trim() || req.t('mcp.defaultName')
    const requested = req.body?.fileEdit
    // Keep the request inside fileEdit so older servers reject it rather
    // than silently creating a regular token with access to other sites.
    const editWindow = requested?.allFiles === true || requested?.postDrafts !== undefined
      ? await validateEditWindowGrant(req.user.sub, requested) : null
    const fileEdit = editWindow ? null : await validateFileEditGrant(req.user.sub, requested)
    const { token, record } = await mcpTokens.create(req.user.sub, name, { fileEdit, editWindow })
    if (editWindow) recordEditWindowStarted(record, req.user.sub, editWindow.hours)
    // The token is shown here once and never again.
    res.set('Cache-Control', 'no-store')
    res.status(201).json({ token, record, mcpUrl: `${publicApiBase(req)}/mcp` })
  } catch (e) { next(e) }
})

mcpTokensRouter.delete('/account/mcp-tokens/:id', async (req, res, next) => {
  try {
    if (!(await mcpTokens.revoke(req.user.sub, req.params.id))) throw httpError(404, 'mcp.tokenNotFound')
    res.json({ ok: true })
  } catch (e) { next(e) }
})

mcpTokensRouter.post('/account/mcp-tokens/:id/edit-window', async (req, res, next) => {
  try {
    const grant = await validateEditWindowGrant(req.user.sub, req.body || {})
    const token = await mcpTokens.startEditWindow(req.user.sub, req.params.id, grant)
    if (!token) throw httpError(409, 'mcp.editWindowUnavailable')
    recordEditWindowStarted(token, req.user.sub, grant.hours)
    res.json({ editWindow: token.editWindow })
  } catch (e) { next(e) }
})

mcpTokensRouter.delete('/account/mcp-tokens/:id/edit-window', async (req, res, next) => {
  try {
    const { expiresAt } = req.body || {}
    if (!Number.isSafeInteger(expiresAt) || expiresAt <= 0) throw httpError(400, 'mcp.editWindowUnavailable')
    const ended = await mcpTokens.endEditWindow(req.user.sub, req.params.id, expiresAt)
    if (!ended) throw httpError(409, 'mcp.editWindowUnavailable')
    if (ended.site_id) events.record({ siteId: ended.site_id, kind: 'action', ...events.i18nTitle('mcp.temporaryWindowEnded', {}, {
      tokenId: req.params.id, by: req.user.sub,
    }) }).catch(() => {})
    res.json({ ok: true })
  } catch (e) { next(e) }
})

// ---- account link with the partner server (peer-link.js) ----

const linkCodeLimit = limiter('peer-link-code', { limit: 10, windowMs: 10 * 60 * 1000, keyFn: (req) => req.user.sub })
// Codes are 10 characters from 31: 2^49. Five tries per ten minutes per
// account, and one per second per address, price guessing out completely.
const linkRedeemLimit = limiter('peer-link-redeem', { limit: 5, windowMs: 10 * 60 * 1000, keyFn: (req) => req.user.sub })

mcpTokensRouter.get('/account/peer-link', async (req, res, next) => {
  try { res.json(await peerLinks.status(req.user.sub)) } catch (e) { next(e) }
})

mcpTokensRouter.post('/account/peer-link/code', linkCodeLimit, async (req, res, next) => {
  try {
    if (await peerLinks.get(req.user.sub)) throw httpError(409, 'peerLink.alreadyLinked')
    res.set('Cache-Control', 'no-store')
    res.status(201).json(await peerLinks.createCode(req.user.sub))
  } catch (e) { next(e) }
})

mcpTokensRouter.post('/account/peer-link/redeem', linkRedeemLimit, async (req, res, next) => {
  try {
    const me = await users.byId(req.user.sub)
    if (!me) throw httpError(401, 'team.signInFirst')
    res.status(201).json({ link: await peerLinks.redeem(me, req.body?.code) })
  } catch (e) { next(e) }
})

mcpTokensRouter.delete('/account/peer-link', async (req, res, next) => {
  try { res.json(await peerLinks.unlink(req.user.sub)) } catch (e) { next(e) }
})
