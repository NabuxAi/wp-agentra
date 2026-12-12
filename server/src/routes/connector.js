import { Router } from 'express'
import { i18nMiddleware } from '../i18n.js'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { dirname, join } from 'node:path'
import * as events from '../events.js'
import { i18nTitle } from '../event-text.js'
import { sites, team } from '../store.js'
import { verifySignature, consumeSignedNonce } from '../connector.js'
import { config } from '../config.js'
import { limiter, clientIp } from '../security/ratelimit.js'

const router = Router()

const peerCallbackLimit = limiter('peer-connector-callback', {
  limit: 120, windowMs: 60_000, keyFn: req => clientIp(req, { trustProxy: config.trustProxy }),
})
const PEER_CALLBACK_ACTIONS = new Set(['register', 'report', 'wordpress-access'])

// The peer never trusts or re-signs a plugin callback. Its original nonce,
// timestamp, signature and raw body reach the owner server, which authenticates it.
router.post('/peer/connector/:action', peerCallbackLimit, async (req, res) => {
  const action = req.params.action
  if (!PEER_CALLBACK_ACTIONS.has(action)) return res.sendStatus(404)
  if (!config.peerRelay.url || !config.peerRelay.secret) return res.sendStatus(503)
  const headers = { 'Content-Type': 'application/json' }
  for (const name of ['X-DigiWP-Timestamp', 'X-DigiWP-Nonce', 'X-DigiWP-Signature', 'X-DigiWP-Site']) {
    const value = req.get(name)
    if (!value || value.length > 256) return res.sendStatus(401)
    headers[name] = value
  }
  if (!/^\d{10,12}$/.test(headers['X-DigiWP-Timestamp']) ||
      Math.abs(Date.now()/1000 - Number(headers['X-DigiWP-Timestamp'])) > 300 ||
      !/^[a-f0-9]{32}$/.test(headers['X-DigiWP-Nonce']) ||
      !/^[a-f0-9]{64}$/.test(headers['X-DigiWP-Signature']) || !req.rawBody) return res.sendStatus(401)
  try {
    const upstream = await fetch(config.peerRelay.url + '/connector/' + action, {
      method: 'POST', headers, body: req.rawBody,
      redirect: 'error', signal: AbortSignal.timeout(12000),
    })
    const text = await upstream.text()
    res.status(upstream.status).type('application/json').send(text)
  } catch {
    res.status(502).json({ ok: false, message: 'Regional callback relay unavailable' })
  }
})
// Idempotent with the app-level middleware; keeps req.t/req.locale present
// when a router is mounted on its own (tests build bare apps).
router.use(i18nMiddleware)

// Plugin self-update manifest (public). The DigiWp Ai Bridge connector polls this
// to discover + auto-install newer versions straight from the server.
const manifestDir = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const manifests = {
  'digiwp-ai-bridge': ['plugin-manifest.json', 'PLUGIN_DOWNLOAD_URL'],
  'wpagentra-connector': ['wpagentra-plugin-manifest.json', 'WPAGENTRA_DOWNLOAD_URL'],
}
export function defaultManifestSlug(env = process.env) {
  if (env.PLUGIN_DISTRIBUTION === 'wpagentra-connector') return 'wpagentra-connector'
  if (env.PLUGIN_DISTRIBUTION === 'digiwp-ai-bridge') return 'digiwp-ai-bridge'
  try {
    if (new URL(env.PUBLIC_BASE_URL).hostname === 'wpagentra.nabuxai.com') return 'wpagentra-connector'
  } catch { /* legacy deployment */ }
  return 'digiwp-ai-bridge'
}
function serveManifest(slug, res) {
  try {
    const [filename, override] = manifests[slug]
    const m = JSON.parse(readFileSync(join(manifestDir, filename), 'utf8'))
    if (m.slug !== slug) throw new Error('incorrect manifest slug')
    if (process.env[override]) m.download_url = process.env[override]
    const url = new URL(m.download_url)
    if (url.protocol !== 'https:' || !url.pathname.endsWith('/' + slug + '.zip')) throw new Error('incorrect archive')
    res.json(m)
  } catch {
    res.status(404).json({ message: 'plugin manifest not available' })
  }
}
router.get('/plugin/manifest', (_req, res) => serveManifest(defaultManifestSlug(), res))
router.get('/plugin/manifest/wpagentra-connector', (_req, res) => serveManifest('wpagentra-connector', res))
router.get('/plugin/manifest/digiwp-ai-bridge', (_req, res) => serveManifest('digiwp-ai-bridge', res))

// Central shell bank (public). The connector's security_scan pulls this and
// applies it locally, so adding a signature here instantly upgrades detection
// on every managed site — no plugin update needed.
const SIGNATURES_PATH = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'security-signatures.json')
router.get('/security/signatures', (_req, res) => {
  try {
    res.json(JSON.parse(readFileSync(SIGNATURES_PATH, 'utf8')))
  } catch {
    res.status(404).json({ message: 'signatures not available' })
  }
})

router.post('/connector/wordpress-access', limiter('wordpress-access-confirm', {
  limit: 30, windowMs: 60_000, keyFn: (req) => clientIp(req, { trustProxy: config.trustProxy }),
}), async (req, res, next) => {
  try {
    const { code, email } = req.body || {}
    const site = await team.wordPressAccessTarget(code)
    const nonce = req.get('X-DigiWP-Nonce')
    if (!site || !verifySignature(site.secret, {
      timestamp: req.get('X-DigiWP-Timestamp'),
      nonce,
      signature: req.get('X-DigiWP-Signature'),
      rawBody: req.rawBody || '',
    })) return res.sendStatus(403)
    if (!consumeSignedNonce(site.id, nonce)) return res.sendStatus(403)
    await team.confirmWordPressAccess(site, code, typeof email === 'string' ? email.trim().toLowerCase() : '')
    res.json({ ok: true })
  } catch (error) { next(error) }
})

// Receiver for the plugin's opt-in "announce this site to the hub" (signed).
// The plugin POSTs here with X-DigiWP-{Timestamp,Signature,Site}. We don't know
// which site until we find whose shared secret validates the signature.
router.post('/connector/register', async (req, res, next) => {
  try {
    const timestamp = req.get('X-DigiWP-Timestamp')
    const signature = req.get('X-DigiWP-Signature')
    const nonce = req.get('X-DigiWP-Nonce')
    const pluginSiteId = req.get('X-DigiWP-Site')
    const rawBody = req.rawBody || ''

    const candidates = await sites.candidates()
    const match = candidates.find((c) => verifySignature(c.secret, { timestamp, nonce, signature, rawBody }))
    if (!match) return res.status(401).json({ ok: false, message: 'signature did not match any known site' })
    if (!consumeSignedNonce(match.id, nonce)) return res.status(409).json({ ok: false, message: 'replayed signed request' })

    let body = {}
    try { body = JSON.parse(rawBody || '{}') } catch { /* ignore */ }
    const site = await sites.recordRegister(match.id, {
      url: body.site_url, pluginSiteId, name: body.name, version: body.version,
    })
    res.json({ ok: true, site })
  } catch (e) { next(e) }
})

/**
 * What an automatic update run actually did, reported by the site itself.
 *
 * Same signature scheme as /connector/register: we do not know which site is
 * calling until one of the shared secrets validates the body, which means an
 * unsigned or replayed report cannot inject events into someone's log.
 *
 * This is what turns "auto-updates are enabled" into "these five things
 * updated last night and this one failed" — intent versus outcome.
 */
router.post('/connector/report', async (req, res, next) => {
  try {
    const timestamp = req.get('X-DigiWP-Timestamp')
    const signature = req.get('X-DigiWP-Signature')
    const nonce = req.get('X-DigiWP-Nonce')
    const rawBody = req.rawBody || ''

    const candidates = await sites.candidates()
    const match = candidates.find((c) => verifySignature(c.secret, { timestamp, nonce, signature, rawBody }))
    if (!match) return res.status(401).json({ ok: false, message: 'signature did not match any known site' })
    if (!consumeSignedNonce(match.id, nonce)) return res.status(409).json({ ok: false, message: 'replayed signed request' })

    let body = {}
    try { body = JSON.parse(rawBody || '{}') } catch { /* ignore */ }
    if (body.kind !== 'update_run') return res.status(400).json({ ok: false, message: 'unknown report kind' })

    const summary = body.summary || {}
    const items = [...(summary.core || []), ...(summary.plugin || []), ...(summary.theme || [])]
    const failed = items.filter((i) => !i.ok && !i.unknown)
    const unknown = items.filter((i) => i.unknown)

    await sites.recordUpdateRun(match.id, { summary, at: body.at ? body.at * 1000 : Date.now() })

    // One event for the run, plus one open alert per failure. A failure is
    // fingerprinted by name so a plugin that fails to update every night stays
    // a single unresolved problem, and closes itself the night it succeeds.
    await events.record({
      siteId: match.id, kind: 'update', severity: failed.length ? 'warning' : 'info',
      ...(failed.length
        ? i18nTitle('connector.events.autoUpdateMixed', { done: items.length - failed.length, failed: failed.length }, { summary, unknown: unknown.length })
        : i18nTitle('connector.events.autoUpdateDone', { count: items.length }, { summary, unknown: unknown.length })),
    })

    const failedNames = new Set(failed.map((f) => f.name))
    for (const f of failed) {
      await events.record({
        siteId: match.id, kind: 'update_failed', severity: 'warning',
        ...i18nTitle('connector.events.updateFailed', { name: f.name }, f),
        fingerprint: `update:failed:${f.name}`,
      })
    }
    // Anything that updated cleanly this run closes its old failure alert.
    for (const i of items) {
      if (i.ok && !failedNames.has(i.name)) {
        await events.resolveByPrefix(match.id, `update:failed:${i.name}`)
      }
    }

    res.json({ ok: true })
  } catch (e) { next(e) }
})

export default router
