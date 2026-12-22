// ============================================================
// DigiWP Ai Support — the relay server.
// Sits between the hub UI and the WP Claude Bridge connectors.
// The hub only ever talks to THIS server; this server is the only
// thing that (HMAC-signed) talks to the managed sites' connectors.
// ============================================================
import { pathToFileURL } from 'node:url'

import { i18nMiddleware, errorMessage } from './i18n.js'
import express from 'express'
import cors from 'cors'
import { config } from './config.js'
import { requireAuth, requireAdmin, assertSecretIsReal } from './auth.js'
import { init as initDb } from './db.js'
import authRouter from './routes/auth.js'
import accountRouter from './routes/account.js'
import cookbookRouter from './routes/cookbook.js'
import sitesRouter from './routes/sites.js'
import { downloadThemePackage } from './theme-archives.js'
import connectorRouter from './routes/connector.js'
import offsiteBackupsRouter from './routes/offsite-backups.js'
import monitorsRouter from './routes/monitors.js'
import pushRouter from './routes/push.js'
import adminRouter from './routes/admin.js'
import paymentsCallbackRouter from './routes/payments-callback.js'
import { paymentsConfigured, activeGateway } from './payments.store.js'
import billingRouter from './routes/billing.js'
import { billing } from './billing.store.js'
import { sites } from './store.js'
import notificationsRouter from './routes/notifications.js'
import teamRouter from './routes/team.js'
import relayRouter from './routes/relay.js'
import { mcpRouter, mcpTokensRouter } from './routes/hub-mcp.js'
import { oauthDiscoveryRouter, oauthRouter } from './routes/mcp-oauth.js'
import { plans } from './seed.js'
import { runDailyDigest, scheduleDailyDigest } from './digest.js'
import { initIntel, scheduleIntel, refresh as refreshIntel } from './intel/index.js'
import { runSweep, scheduleSweep } from './sweep.js'
import { scheduleMonitors } from './monitors.runner.js'
import * as flaresolverr from './flaresolverr.js'

// Before anything binds a port: a server running on the development signing
// secret will happily accept a session token anyone reading this repository
// can mint.
assertSecretIsReal()

/**
 * Build the HTTP app without starting anything.
 *
 * Split out because the pairing flow — sign up, add a site, register the
 * plugin against it — had never been tested, and could not be: importing this
 * module connected to the database, bound a port and started three daily
 * schedulers as a side effect. A test that has to boot the whole service to
 * make one HTTP request is a test nobody writes, which is exactly what
 * happened to the most security-sensitive path in the product.
 *
 * Nothing about the mounted app changes: same routers, same order, same
 * middleware. The point is that `createApp()` has no side effects.
 */
export function createApp() {
  const app = express()
  app.disable('x-powered-by')
  app.set('trust proxy', config.trustProxy) // behind Coolify/Traefik/nginx — honor X-Forwarded-Proto/Host
  app.use(cors({ origin: config.corsOrigin }))

  /**
   * Response headers.
   *
   * This is an API, not a page, so the set is short and every entry earns its
   * place. nosniff stops a browser from deciding a JSON error is HTML and
   * running it; DENY stops the panel being framed by a lookalike that captures
   * clicks; no-referrer keeps site URLs and pairing paths out of the Referer
   * header when a response links anywhere. HSTS is set only when the request
   * actually arrived over TLS — sending it on plain HTTP is meaningless and
   * would break local development.
   */
  app.use((req, res, next) => {
    res.setHeader('X-Content-Type-Options', 'nosniff')
    res.setHeader('X-Frame-Options', 'DENY')
    res.setHeader('Referrer-Policy', 'no-referrer')
    res.setHeader('Cross-Origin-Resource-Policy', 'same-site')
    // An API returns data, never markup — so nothing here should ever be able to
    // load a script, and saying so costs nothing.
    res.setHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
    if (req.secure || req.get('x-forwarded-proto') === 'https') {
      res.setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
    }
    next()
  })

  // Capture the raw body so we can HMAC-verify inbound connector requests.
  // Bounded: without a limit, one request with a huge body is a memory exhaustion
  // attack, and no legitimate call here is anywhere near this size.
  app.use(express.json({
    limit: '1mb',
    verify: (req, _res, buf) => { req.rawBody = buf.toString('utf8') },
  }))

  // Every request learns its language before any router can answer.
  app.use(i18nMiddleware)

  app.get('/health', (_req, res) => res.json({ ok: true, service: 'digiwp-server', live: config.live }))
  // Public: WordPress fetches an uploaded theme once, by its single-use ticket.
  app.get('/v1/theme-packages/:ticket.zip', downloadThemePackage)

  // Public: hub auth + the plugin's signed register receiver.
  app.use('/v1', authRouter)
  // Public: the payment gateway returns the customer's browser here.
  app.use('/v1', paymentsCallbackRouter)
  app.use('/v1', connectorRouter)
  // Public: recipes are prompts, not secrets, and a site that has lost its
  // pairing still needs its playbooks — that is precisely when someone is
  // trying to fix it.
  app.use('/v1', cookbookRouter)
  // Public by mount, closed by their own credentials: the peer server signs
  // every relayed request with PEER_RELAY_SECRET, and an AI client presents a
  // personal hub MCP token (not a panel session).
  app.use('/v1', relayRouter)
  app.use(oauthDiscoveryRouter)
  app.use('/v1', oauthRouter)
  app.use('/v1', mcpRouter)
  // Public: the price list is shown to anonymous visitors on /pricing.
  app.get('/v1/billing/plans', (req, res) => res.json(billing.localizePlans(req.locale, plans)))
  // Public: whether this server can take an online payment, for the price page.
  app.get('/v1/billing/availability', (_req, res) => res.json({ payment: { configured: paymentsConfigured(), gateway: activeGateway() } }))
  // Protected: everything the hub reads after login.
  // The real billing router must be mounted before the account router:
  // account.js keeps an honest NOT_BUILT stub for GET /billing, and Express
  // matches in registration order — the real subscription row has to win.
  app.use('/v1', requireAuth, billingRouter)
  app.use('/v1', requireAuth, mcpTokensRouter)
  app.use('/v1', requireAuth, accountRouter)
  app.use('/v1', requireAuth, sitesRouter)
  app.use('/v1', requireAuth, offsiteBackupsRouter)
  // Uptime monitors — own router because sites.js was already large; same
  // membership layer inside (members read, only the owner writes).
  app.use('/v1', requireAuth, monitorsRouter)
  // Browser push enrollment — account-scoped, session-only (subscriptions are
  // the signed-in user's browsers, not a site's). requireAuth per route inside.
  app.use('/v1', requireAuth, pushRouter)
  // Team and notification routers. team.js has no per-route requireAuth of its
  // own, so it is only safe behind the mount-level gate; notifications.js also
  // applies requireAuth per route.
  app.use('/v1', requireAuth, notificationsRouter)
  app.use('/v1', requireAuth, teamRouter)
  app.use('/v1/admin', requireAuth, requireAdmin, adminRouter)

  // Is the Cloudflare challenge solver configured and answering? Operators only:
  // the answer names an internal address and the solver's browser sessions.
  app.get('/v1/flaresolverr/status', requireAuth, requireAdmin, async (_req, res, next) => {
    try { res.json(await flaresolverr.getStatus()) } catch (e) { next(e) }
  })

  // Run the daily security digest on demand (scan all paired sites + send to Telegram).
  app.post('/v1/digest/run', requireAuth, async (_req, res, next) => {
    try { res.json(await runDailyDigest()) } catch (e) { next(e) }
  })

  // Force an intel refresh. Long-running by design on a first run, so it is a
  // deliberate call rather than something that happens on boot — a server that
  // ingests at startup turns a crash loop into a rate-limit ban.
  //
  // Behind auth: it is minutes of outbound requests against NVD and GitHub, and
  // an unauthenticated trigger is a way for anyone to get our IP rate-limited
  // out of both.
  app.post('/v1/intel/refresh', requireAuth, async (req, res, next) => {
    try { res.json(await refreshIntel({ force: true })) } catch (e) { next(e) }
  })

  // Run the assistant over every paired site now, instead of waiting for the
  // hour. This is how the sweep gets verified against real sites rather than
  // trusted because its tests pass — the same reason /v1/digest/run exists.
  //
  // Behind auth and deliberately not a GET: it spends gateway tokens on every
  // paired site and, on a site set to `auto`, may perform a change. A link that
  // does that when something crawls it is not a feature.
  //
  // It runs regardless of ASSISTANT_SWEEP, which only governs the schedule —
  // asking for one directly is already the decision that flag protects.
  app.post('/v1/sweep/run', requireAuth, async (req, res, next) => {
    try {
      const maxSites = Number(req.body?.maxSites)
      // Recorded as manual. A run somebody triggered is not evidence that the
      // schedule is alive, and the digest's staleness line would otherwise be
      // reset by the very act of checking on it.
      res.json(await runSweep({
        trigger: 'manual',
        ...(Number.isFinite(maxSites) && maxSites > 0 ? { maxSites } : {}),
      }))
    } catch (e) { next(e) }
  })

  app.use((err, req, res, _next) => {
    if (!err.status || err.status >= 500) console.error(err)
    // `code`/`details` ride along only when an error carries them (e.g. the
    // billing entitlement gate's 'trial_expired' / 'site_limit_reached' plus
    // the subscription summary behind the refusal). Errors without them —
    // every existing httpError — render byte-for-byte as before.
    res.status(err.status || 500).json({
      message: errorMessage(req.locale, err) || req.t('common.serverError'),
      ...(err.code ? { code: err.code } : {}),
      ...(err.details != null ? { details: err.details } : {}),
    })
  })

  return app
}

const app = createApp()

/** Connect, migrate, seed, then accept traffic and start the daily jobs. */
export function start() {
  return initDb()
    .then(() => sites.loadRoutes())
    .then(initIntel)
    .then(() => {
      app.listen(config.port, () => {
        console.log(`DigiWP server on :${config.port}  (Postgres, live relay: ${config.live ? 'on' : 'off'})`)
        scheduleDailyDigest()
        scheduleIntel()
        scheduleSweep()
        scheduleMonitors()
      })
    })
    .catch((e) => {
      console.error('Failed to initialise the database:', e.message)
      process.exit(1)
    })
}

// Only when this file is what was run. Importing it used to bind the configured
// port and start three daily schedulers as a side effect, so any test that
// wanted one HTTP request had to boot the entire service — and the most
// security-sensitive path in the product went untested for exactly that reason.
if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  start()
}

export default app
