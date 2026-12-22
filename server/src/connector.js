// ============================================================
// Connector relay — the bridge to each managed site.
// ------------------------------------------------------------
// This module speaks to the WP Claude Bridge plugin running in
// "Hub Connector Mode". It signs every request exactly the way the
// plugin verifies it, so the plugin accepts ONLY traffic from this
// server. Signature scheme (must match wp-agentra.php):
//
//   sig  = HMAC_SHA256( `${ts}\n${nonce}\n${rawBody}` , secret )   // hex
//   headers: X-DigiWP-Timestamp: ts (unix seconds)
//            X-DigiWP-Nonce:     random 16-byte hex nonce
//            X-DigiWP-Signature: sig
//            X-DigiWP-Site:      siteKey
//   replay window: 300s
// ============================================================
import crypto from 'node:crypto'
import { normalizeSiteAddress, restAddresses } from './site-address.js'
import { connectorFetch } from './peer-relay.js'
import { config } from './config.js'
import * as flaresolverr from './flaresolverr.js'

export function regionalRoute(site, region = config.serverRegion) {
  const h = site?.hosting || {}
  const selected = ['ir', 'intl'].includes(h.egress) ? h.egress : h.region
  if (!['ir', 'intl'].includes(selected)) return null
  if (!['ir', 'intl'].includes(region)) throw new Error('Local server region is not configured')
  return selected === region ? 'direct' : 'peer'
}
import { classify } from './authority.js'


const REPLAY_WINDOW = 300 // seconds

/** Sign a raw body string for the paired site. Returns headers to send. */
export function signHeaders(secret, siteKey, rawBody = '') {
  const ts = Math.floor(Date.now() / 1000).toString()
  const nonce = crypto.randomBytes(16).toString('hex')
  const sig = crypto.createHmac('sha256', secret).update(`${ts}\n${nonce}\n${rawBody}`).digest('hex')
  return { 'X-DigiWP-Timestamp': ts, 'X-DigiWP-Nonce': nonce, 'X-DigiWP-Signature': sig, 'X-DigiWP-Site': siteKey }
}

/**
 * Signature for plugin builds released before nonce support (they verify
 * `${ts}\n${rawBody}` only). Used solely after such a site has answered a
 * signed ping this way; a current plugin rejects it, so it cannot downgrade one.
 * These sites keep the 300s timestamp window but get no nonce replay guard
 * until their plugin updates.
 */
export function legacySignHeaders(secret, siteKey, rawBody = '') {
  const ts = Math.floor(Date.now() / 1000).toString()
  const sig = crypto.createHmac('sha256', secret).update(`${ts}\n${rawBody}`).digest('hex')
  return { 'X-DigiWP-Timestamp': ts, 'X-DigiWP-Signature': sig, 'X-DigiWP-Site': siteKey }
}

/** Headers for the signing scheme this site was last verified to accept. */
function siteHeaders(site, rawBody) {
  return transports.get(transportKey(site))?.legacy
    ? legacySignHeaders(site.secret, site.siteKey, rawBody)
    : signHeaders(site.secret, site.siteKey, rawBody)
}

/** Verify an INBOUND signed request (e.g. the plugin's /connector/register). */
export function verifySignature(secret, { timestamp, nonce, signature, rawBody = '' }) {
  if (!secret || !/^\d{10,12}$/.test(String(timestamp)) || !/^[a-f0-9]{32}$/.test(String(nonce)) || !/^[a-f0-9]{64}$/.test(String(signature))) return false
  if (Math.abs(Math.floor(Date.now() / 1000) - Number(timestamp)) > REPLAY_WINDOW) return false
  const expected = crypto.createHmac('sha256', secret).update(`${timestamp}\n${nonce}\n${rawBody}`).digest('hex')
  const a = Buffer.from(expected)
  const b = Buffer.from(String(signature))
  return a.length === b.length && crypto.timingSafeEqual(a, b)
}


/**
 * One-time nonce cache for this process. Multi-replica deployments must replace
 * this with a shared atomic store (Redis SET NX EX or a UNIQUE DB key).
 */
const seenNonces = new Map()
export function consumeSignedNonce(siteId, nonce) {
  if (!siteId || !/^[a-f0-9]{32}$/.test(String(nonce))) return false
  const now = Date.now()
  if (seenNonces.size > 5000) {
    for (const [key, until] of seenNonces) {
      if (until <= now) seenNonces.delete(key)
    }
  }
  const key = crypto.createHash('sha256').update(String(siteId) + ':' + nonce).digest('hex')
  if ((seenNonces.get(key) || 0) > now) return false
  seenNonces.set(key, now + REPLAY_WINDOW * 1000)
  return true
}

const base = normalizeSiteAddress

// Cache only a verified transport choice, never a tool response or secret.
const transports = new Map()
const transportKey = (site) => crypto.createHash('sha256').update(`${base(site.url)}\n${site.siteKey}\n${site.secret}`).digest('hex')
function remember(site, index, legacy = false) {
  if (transports.size >= 256) transports.delete(transports.keys().next().value)
  transports.set(transportKey(site), { index, legacy, expires: Date.now() + 300000 })
}
function selected(site) {
  const entry = transports.get(transportKey(site))
  return entry?.expires > Date.now() ? entry.index : null
}

const timeLimit = (ms) => ({ ms, signal: AbortSignal.timeout(ms), solved: false })

/**
 * connectorFetch, plus one retry when Cloudflare answered instead of the site.
 *
 * Only with FLARESOLVERR_URL set, and only on the direct road: the clearance
 * cookie is bound to this server's address, and the peer does not carry it.
 * The retry is signed again, because the plugin accepts a nonce once. A
 * mutation is repeated only on Cloudflare's own challenge header; page text is
 * no proof that the first request never reached WordPress.
 */
async function signedFetch(url, { sign, limit, headers = {}, ...init }, options) {
  const send = () => connectorFetch(url, {
    ...init, redirect: 'manual', signal: limit.signal,
    headers: { ...headers, ...flaresolverr.getClearanceHeaders(url), ...sign() },
  }, options)
  const res = await send()
  if (!flaresolverr.isConfigured() || limit.solved || res.headers.get('x-digiwp-route') === 'peer') return res
  const challenged = options.singleAttempt ? flaresolverr.isMitigated(res.headers) : await flaresolverr.isChallengeResponse(res)
  if (!challenged) return res
  limit.solved = true
  await flaresolverr.solve({ url, maxTimeout: 25000 }).catch(() => {})
  // Without clearance a retry meets the same page: report what came back.
  if (!flaresolverr.getClearance(url)) return res
  await res.body?.cancel().catch(() => {})
  limit.signal = AbortSignal.timeout(limit.ms)
  return send()
}

/** Negotiate with read-only signed GETs, independently of the admin/login URL. */
export async function ping(site) {
  const limit = timeLimit(15000)
  const addresses = restAddresses(site.url, '/claude-bridge/v1/connector/ping')
  let lastStatus = 502
  let forbidden = false
  const get = (url, sign) => signedFetch(url, { sign: () => sign(site.secret, site.siteKey, ''), limit, headers: { 'Cache-Control': 'no-cache' } }, { idempotent: true, route: regionalRoute(site) })
  const valid = (res, data) => res.ok && data?.ok === true && typeof data.version === 'string'
  for (const [index, url] of addresses.entries()) {
    const res = await get(url, signHeaders)
    lastStatus = res.status
    if (res.status === 403) forbidden = true
    const data = await res.json().catch(() => null)
    const route = res.headers.get('x-digiwp-route') === 'peer' ? 'peer' : 'direct'
    if (valid(res, data)) {
      // The key matched, but Hub Connector Mode is switched off in the plugin:
      // the ping route checks only the key, while every MCP call is refused.
      // Say that, instead of a green check followed by vague 401s.
      if (data.connector === false) {
        const off = connectionFailure(res.status, 'sites.connectorDisabled')
        off.reason = 'connector_disabled'
        throw off
      }
      remember(site, index)
      return { ...data, route }
    }
    const named = namedRefusal(res.status, data)
    if (named) throw named
    if (res.status === 401) {
      // A plugin build from before nonce support rejects the current scheme.
      const old = await get(url, legacySignHeaders)
      const oldData = await old.json().catch(() => null)
      if (valid(old, oldData)) {
        remember(site, index, true)
        return { ...oldData, legacySignature: true, route: old.headers.get('x-digiwp-route') === 'peer' ? 'peer' : 'direct' }
      }
      throw connectionFailure(401, 'sites.connectorAuth')
    }
    if (res.status >= 300 && res.status < 400) throw connectionFailure(res.status, 'sites.connectorRedirect')
    if (![403, 404].includes(res.status) && !res.ok) break
  }
  throw connectionFailure(lastStatus, forbidden ? 'sites.connectorForbidden' : lastStatus === 404 ? 'sites.connectorMissing' : 'sites.connectorInvalid')
}

function connectionFailure(status, key, vars = {}) {
  const error = new ConnectorError(`WordPress connector check failed (HTTP ${status}); ${key}`, status >= 400 ? status : 502)
  error.i18n = { key, vars: { status, ...vars } }
  return error
}

// Plugin 3.9.4+ names why it refused a signed request. Older builds answer a
// bare `rest_forbidden`, which keeps the generic message.
const REFUSALS = {
  cb_connector_unpaired: 'sites.connectorUnpaired',
  cb_signature_missing: 'sites.connectorHeaders',
  cb_signature_expired: 'sites.connectorClock',
  cb_signature_invalid: 'sites.connectorKeyMismatch',
  cb_nonce_replayed: 'sites.connectorReplay',
  cb_nonce_store_failed: 'sites.connectorStorage',
}

/** The plugin's named refusal (REST error or MCP error shape), as a ConnectorError; else null. */
export function namedRefusal(status, body) {
  const reason = body?.code || body?.error?.data?.reason
  const key = REFUSALS[reason]
  if (!key) return null
  const siteTime = body?.data?.site_time ?? body?.error?.data?.site_time
  const error = connectionFailure(status, key, Number.isFinite(siteTime) ? { siteTime: new Date(siteTime * 1000).toISOString() } : {})
  error.reason = reason
  return error
}

async function mcpAddress(site) {
  let index = selected(site)
  if (index == null) {
    // Negotiate before sending a command; route failures never replay a write.
    try { await ping(site); index = selected(site) } catch (error) {
      if (error.reason || error.upstreamStatus === 401) throw error
      // Preserve the MCP endpoint's own diagnostic if the ping route is absent.
    }
  }
  return restAddresses(site.url, '/claude-bridge/v1/mcp')[index ?? 0]
}

/**
 * Call a WP Claude Bridge MCP tool on a managed site, signed.
 * Uses the plugin's MCP JSON-RPC surface: method "tools/call".
 */
export async function callTool(site, name, args = {}) {
  const rawBody = JSON.stringify({
    jsonrpc: '2.0', id: cryptoRandomId(), method: 'tools/call',
    params: { name, arguments: args },
  })
  const url = await mcpAddress(site)
  const res = await signedFetch(url, {
    method: 'POST', body: rawBody,
    headers: { 'Content-Type': 'application/json' },
    sign: () => siteHeaders(site, rawBody),
    // The site downloads and unpacks the package inside this call.
    limit: timeLimit(name === 'install_theme' ? 45000 : 30000),
  }, { idempotent: classify(name, args) === 'read', singleAttempt: classify(name, args) !== 'read', route: regionalRoute(site) })
  // Read as text first. A site that answers with a PHP fatal, an HTML error
  // page or an empty body is exactly the case worth diagnosing, and parsing
  // straight to JSON with a swallowed catch turned all of those into nothing:
  // a nightly scan failed against a live site and the only record of it read
  // "tool security_scan failed", which names neither cause nor status.
  const raw = await res.text().catch(() => '')
  let data = {}
  try {
    data = raw ? JSON.parse(raw) : {}
  } catch {
    data = {}
  }

  const named = namedRefusal(res.status, data)
  if (named) throw named
  if (res.status === 401) throw connectionFailure(401, 'sites.connectorAuth')

  if (res.status === 403) throw connectionFailure(403, 'sites.connectorForbidden')
  if (res.status === 404) throw connectionFailure(404, 'sites.connectorMissing')
  if (res.status >= 300 && res.status < 400) throw connectionFailure(res.status, 'sites.connectorRedirect')

  if (!res.ok || data.error) {
    throw new ConnectorError(describeToolFailure(name, res.status, data, raw), res.status)
  }
  if (!raw || (!data.result && !data.content)) throw connectionFailure(res.status, 'sites.connectorInvalid')
  // MCP wraps tool output in result.content[]; return the useful part.
  return data.result ?? data
}

export async function syncRegionalCallback(site, callbackUrl) {
  const allowed = new Set([
    'https://api.digiwp.com/v1', 'https://ai.digiwp.com/api',
    'https://wp.nabuxai.ir/api', 'https://wp.nabuxai.ir/api/peer',
    'https://ai.digiwp.com/api/peer', 'https://api.digiwp.com/v1/peer',
  ])
  if (!allowed.has(callbackUrl)) return false
  const rawBody = JSON.stringify({ server_url: callbackUrl })
  for (const url of restAddresses(site.url, '/claude-bridge/v1/connector/route')) {
    const res = await connectorFetch(url, {
      method: 'POST', redirect: 'manual', body: rawBody,
      headers: { 'Content-Type': 'application/json', ...signHeaders(site.secret, site.siteKey, rawBody) },
      signal: AbortSignal.timeout(10000),
    }, { idempotent: true, singleAttempt: true, route: regionalRoute(site) })
    if (res.status === 404) continue
    const data = await res.json().catch(() => null)
    return res.ok && data?.ok === true && data.server_url === callbackUrl
  }
  return false
}

/**
 * The site's own tool catalogue (MCP "tools/list"), signed like a call.
 * Read-only, so it may take the peer road after a timeout too.
 */
export async function listTools(site) {
  const rawBody = JSON.stringify({ jsonrpc: '2.0', id: cryptoRandomId(), method: 'tools/list', params: {} })
  const url = await mcpAddress(site)
  const res = await signedFetch(url, {
    method: 'POST', body: rawBody,
    headers: { 'Content-Type': 'application/json' },
    sign: () => siteHeaders(site, rawBody),
    limit: timeLimit(30000),
  }, { idempotent: true, route: regionalRoute(site) })
  const raw = await res.text().catch(() => '')
  let data = null
  try { data = raw ? JSON.parse(raw) : null } catch { data = null }
  const named = namedRefusal(res.status, data)
  if (named) throw named
  if (res.status === 401) throw connectionFailure(401, 'sites.connectorAuth')
  if (!res.ok || !data || data.error || !Array.isArray(data.result?.tools)) {
    throw new ConnectorError(describeToolFailure('tools/list', res.status, data || {}, raw), res.status)
  }
  return data.result.tools
}

function cryptoRandomId() {
  return crypto.randomBytes(6).toString('hex')
}

/**
 * A failure message someone can act on.
 *
 * The site's own error text when it sent one, because that is the only thing
 * that says WHY. Otherwise the HTTP status, which at least separates "the
 * plugin refused" from "the host returned 500" from "nothing came back" — three
 * situations with three different fixes that all used to read the same.
 *
 * A body is included only when there is no structured error to quote, and it is
 * truncated: this string is stored on an event and shown in a digest, and an
 * HTML error page pasted whole into either is worse than useless.
 */
function describeToolFailure(name, status, data, raw) {
  const structured = data?.error?.message
  if (structured) return `${name}: ${structured}`

  const body = String(raw || '').replace(/\s+/g, ' ').trim()
  if (!body) {
    return `${name}: no response body (HTTP ${status})`
  }
  const snippet = body.length > 200 ? `${body.slice(0, 200)}…` : body
  return `${name} failed (HTTP ${status}): ${snippet}`
}

export class ConnectorError extends Error {
  /**
   * `status` is what OUR API answers; `upstreamStatus` is what the site said.
   * A site's 401 becomes a 502 here: on this API a 401 means "your session
   * ended", and the hub signs the user out on it. A WordPress site refusing
   * our signature must never log the site's owner out of the panel.
   */
  constructor(message, status) {
    super(message)
    this.name = 'ConnectorError'
    this.upstreamStatus = status || 502
    this.status = status === 401 || !status ? 502 : status
  }
}
