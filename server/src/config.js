// Server configuration from the environment.
export const config = {
  // Optional threat-intel keys. Everything works without them; they add depth
  // when present. Absent is a supported state, not a broken one.
  abuseChKey: process.env.ABUSECH_API_KEY || '',
  virusTotalKey: process.env.VIRUSTOTAL_API_KEY || '',
  port: Number(process.env.PORT || 8787),
  // Secret used to sign hub session tokens (change in production).
  authSecret: process.env.AUTH_SECRET || 'dev-only-change-me',
  // Where the hub is served from, for CORS.
  corsOrigin: process.env.CORS_ORIGIN || '*',
  // PostgreSQL connection string. Individual PG* env vars also work via `pg`.
  databaseUrl: process.env.DATABASE_URL || 'postgres://digiwp:digiwp@localhost:5432/digiwp',
  // When '1', per-site reads try the live connector before falling back to seed data.
  live: process.env.LIVE === '1',
  // Demo seed is intentionally opt-in and development-only. Never seed a known
  // demo account into an empty production database.
  seedDemo: process.env.SEED_DEMO === '1',
  // Public base URL of THIS server's API, as reachable from the internet
  // (e.g. https://hub.example.com/api). Used for the pairing serverUrl so
  // the connector on a managed site knows where to reach us. Falls back to
  // the request's own host when unset (fine for local dev).
  publicBaseUrl: (process.env.PUBLIC_BASE_URL || '').replace(/\/$/, ''),
  // Per-region callback addresses. A site inside Iran may not be able to reach
  // the international domain at all, so it has to be told a different one —
  // and that has to be configuration, not a hardcoded guess about which
  // domains are reachable from where.
  regionBaseUrl: {
    ir: (process.env.PUBLIC_BASE_URL_IR || '').replace(/\/$/, ''),
    intl: (process.env.PUBLIC_BASE_URL_INTL || '').replace(/\/$/, ''),
  },
  // The other DigiWP server (Iran ↔ international), used as a relay when a
  // managed site cannot be reached from here — an Iranian host that refuses
  // foreign addresses, or a foreign host filtered inside Iran. `url` is the
  // peer's API base in the same form as PUBLIC_BASE_URL (…/v1 or …/api);
  // `secret` is shared by both servers and signs every hop between them.
  // Absent is a supported state: sites are then reached directly only.
  // `allowPrivate` lets the forwarder reach private addresses and other
  // ports — for a hermetic test stack only, never on a public server.
  // Which side of the border THIS server stands on: 'intl' or 'ir'. Only a
  // label for reachability reports ("reachable from the international
  // server / the Iran server"); unset is honest and reads "this server".
  serverRegion: ['ir', 'intl'].includes(process.env.SERVER_REGION) ? process.env.SERVER_REGION : '',
  peerRelay: {
    url: (process.env.PEER_RELAY_URL || '').replace(/\/+$/, ''),
    secret: process.env.PEER_RELAY_SECRET || '',
    allowPrivate: process.env.PEER_RELAY_ALLOW_PRIVATE === '1',
  },
  // Telegram daily security digest (optional). No-ops when unset.
  telegram: {
    token: process.env.TELEGRAM_BOT_TOKEN || '',
    chatId: process.env.TELEGRAM_CHAT_ID || '',
  },
  // Optional OpenAI-compatible gateway for the assistant. Absent is a fully
  // supported state: without it the assistant still answers, from the site's
  // own readings rather than from a model.
  assistant: {
    url: process.env.ASSISTANT_URL || '',
    key: process.env.ASSISTANT_API_KEY || '',
    model: process.env.ASSISTANT_MODEL || 'claude-sonnet-5',
  },
  // The assistant looking at each site on its own schedule, rather than only
  // when somebody opens the panel and types a question.
  //
  // OFF unless a deployment asks for it, and deliberately so. It spends gateway
  // tokens on every paired site every day, and under `auto` authority it
  // performs recoverable changes with nobody watching. Both are reasonable
  // things to want and neither should start happening because someone deployed
  // a new version.
  sweep: {
    enabled: /^(1|true|yes|on)$/i.test(String(process.env.ASSISTANT_SWEEP || '')),
    // UTC. Defaults two hours before the digest, so what the sweep finds is in
    // the message rather than in tomorrow's.
    hour: Number.isFinite(Number(process.env.ASSISTANT_SWEEP_HOUR))
      ? Number(process.env.ASSISTANT_SWEEP_HOUR)
      : 6,
    // A ceiling on sites per run. A sweep that quietly grows with the fleet is
    // one that eventually times out or bills a surprise; what it skips is
    // logged rather than silently dropped.
    maxSites: Number(process.env.ASSISTANT_SWEEP_MAX_SITES || 25),
    // Tool calls per site. Lower than a person's question on purpose: nobody is
    // waiting on this, but nobody is watching it either.
    maxToolSteps: Number(process.env.ASSISTANT_SWEEP_TOOL_STEPS || 6),
  },
  // AES-256-GCM key for off-site backup target secrets. Must become 32 bytes
  // (or be hashed to 32 bytes). Without it, target CRUD still works but stored
  // credentials cannot be encrypted/decrypted.
  offsiteBackupKey: process.env.OFFSITE_BACKUP_KEY || '',
  // Scheduled uptime monitors: one plain HTTP GET per enabled monitor URL.
  // Interval in minutes; 0 disables the schedule (manual checks still work).
  // Default is deliberately modest — every tick is an outbound request against
  // a customer's site or host, and a monitor fleet grows one URL at a time.
  monitors: {
    intervalMinutes: Number(process.env.MONITOR_INTERVAL_MINUTES ?? 5),
  },
  // FlareSolverr proxy endpoint (optional). Solves Cloudflare bot challenges
  // (403, 503, "Just a moment...") when managed sites are behind Cloudflare.
  // Absent is a fully supported state; when unset, direct fetches are used.
  flaresolverr: {
    url: (process.env.FLARESOLVERR_URL || '').replace(/\/+$/, ''),
    maxTimeout: Number(process.env.FLARESOLVERR_TIMEOUT_MS || 60000),
  },
  // Web Push (VAPID) for browser notifications straight from this server.
  // Exactly the mailConfigured lesson: absent is a supported state reported as
  // { configured:false } — the server never mints its own keys at boot, because
  // a key generated into local storage dies with the next deploy and every
  // subscription minted against it dies with it. Both halves must come from the
  // environment as a matching pair (from `web-push generateVAPIDKeys`); one
  // without the other is not configured.
  push: {
    publicKey: process.env.VAPID_PUBLIC_KEY || '',
    privateKey: process.env.VAPID_PRIVATE_KEY || '',
    // Identifies this server to push services; a plain mailto is the standard
    // form and carries no secret, so it defaults rather than requiring setup.
    subject: process.env.VAPID_SUBJECT || 'mailto:alerts@digiwp.com',
  },
  // Whether an X-Forwarded-For header may be believed. On by default because
  // this runs behind Traefik; it must be OFF anywhere the server is reachable
  // directly, since the header is trivially forged and a forged one bypasses
  // every per-IP rate limit.
  trustProxy: process.env.TRUST_PROXY !== '0',
  security: {
    // Failed logins from one address before a captcha is demanded. Low enough
    // to price out a script, high enough that a person mistyping a password
    // twice never sees one.
    captchaAfterFailures: Number(process.env.CAPTCHA_AFTER_FAILURES || 3),
  },
  // Where the panel lives, for links inside alerts. An alert without a link is
  // an alert someone has to go hunting after.
  // Falls back to CORS_ORIGIN, which every deployment sets to the panel's own
  // address. Without that, password-reset and invitation emails were sent
  // with http://localhost:8080 links (found 2026-11-22: neither compose file
  // passed PUBLIC_PANEL_URL into the container).
  publicPanelUrl: (process.env.PUBLIC_PANEL_URL
    || (/^https?:\/\/[^,\s*]+$/.test(process.env.CORS_ORIGIN || '') ? process.env.CORS_ORIGIN : '')).replace(/\/$/, ''),
  // The partner server's panel, shown when linking accounts (peer-link.js).
  peerPanelUrl: (process.env.PEER_PANEL_URL || '').replace(/\/$/, ''),
  // Emergency channels. Every one of them is optional and the dispatcher walks
  // whatever exists — but a deployment with none configured can reach nobody,
  // which /alerts/readiness reports rather than leaving to be discovered on
  // the night it matters.
  alerts: {
    fcmServerKey: process.env.FCM_SERVER_KEY || '',
    najvaApiKey: process.env.NAJVA_API_KEY || '',
    // Iranian SMS gateways all differ, so the field names are configuration.
    // Hardcoding one vendor is how you end up unable to switch in a hurry.
    smsUrl: process.env.SMS_URL || '',
    smsApiKey: process.env.SMS_API_KEY || '',
    smsAuthHeader: process.env.SMS_AUTH_HEADER || '',
    smsToField: process.env.SMS_TO_FIELD || 'to',
    smsTextField: process.env.SMS_TEXT_FIELD || 'text',
    smsFromField: process.env.SMS_FROM_FIELD || 'from',
    smsFrom: process.env.SMS_FROM || '',
    // Direct SMTP delivery, as a connection URL:
    //   smtps://user%40domain.com:pass@smtp.example.com:465   (implicit TLS)
    //   smtp://user:pass@smtp.example.com:587                  (STARTTLS)
    // Wins over EMAIL_URL when both are set. The username is
    // percent-encoded because it contains "@" (%40); mailer.js decodes it.
    emailServer: process.env.EMAIL_SERVER || '',
    emailUrl: process.env.EMAIL_URL || '',
    emailApiKey: process.env.EMAIL_API_KEY || '',
    emailFrom: process.env.EMAIL_FROM || 'alerts@digiwp.com',
  },
  // Online payment. The Aqayepardakht gateway PIN (merchant code); empty means
  // checkout honestly answers "payment is not configured on this server".
  payments: {
    aqayepardakhtPin: (process.env.AQAYEPARDAKHT_PIN || '').trim(),
    nabupay: {
      url: (process.env.NABUPAY_URL || 'https://pay.nabuxai.ir').replace(/\/+$/, ''),
      appId: (process.env.NABUPAY_APP_ID || 'generic-client').trim(),
      secret: (process.env.NABUPAY_SECRET || '').trim(),
      // A NabuPay business with its own installment keys (Snapp Pay is
      // business-only there). Empty: the platform's own gateways only.
      businessId: /^\d+$/.test(process.env.NABUPAY_BUSINESS_ID || '') ? Number(process.env.NABUPAY_BUSINESS_ID) : null,
    },
  },
  // Language of operator-only text (Telegram digest). English unless set.
  operatorLocale: process.env.OPERATOR_LOCALE || 'en',
  // Hour (UTC, 0–23) to send the daily digest.
  digestHour: Number.isFinite(Number(process.env.DIGEST_HOUR)) ? Number(process.env.DIGEST_HOUR) : 8,
}

/**
 * The API base to hand to a connector for pairing.
 *
 * A site's own `hosting.callbackUrl` wins when it is set. That is the whole
 * point of the field: a site behind a filter that cannot reach our default
 * domain can be pointed at one it can, and changing it later must not require
 * re-pairing — the connector simply gets a different address next time it is
 * told one.
 */
export function publicApiBase(req, site = null) {
  const h = site?.hosting || {}
  if (!['ir', 'intl'].includes(h.egress) && h.callbackUrl) return h.callbackUrl
  const region = ['ir', 'intl'].includes(h.egress) ? h.egress : h.region
  if (['ir', 'intl'].includes(region) && config.serverRegion && region !== config.serverRegion) {
    const regional = config.regionBaseUrl[region] || (config.peerPanelUrl ? config.peerPanelUrl + '/api' : config.peerRelay.url)
    // The peer is an ingress proxy; the original server still owns the pairing.
    if (regional) return regional.replace(/\/+$/, '') + '/peer'
  }
  if (region === config.serverRegion && config.regionBaseUrl[region]) return config.regionBaseUrl[region]
  return config.publicBaseUrl || `${req.protocol}://${req.get('host')}/v1`
}
