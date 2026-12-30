import { Router, raw } from 'express'
import { callIncidentAgent } from '../incident-agent.js'
import { config, publicApiBase } from '../config.js'
import { sites } from '../store.js'
import { siteData } from '../seed.js'
import * as connector from '../connector.js'
import { checkReach } from '../reachability.js'
import { describePolicy, policyForConnector } from '../policy.js'
import { provenanceFor, updatesFromStatus } from '../live.js'
import * as events from '../events.js'
import * as proposals from '../proposals.js'
import * as assistant from '../assistant.js'
import { generateDesign, createDesignDraft, designStudioReady, DesignStudioError } from '../design-studio.js'
import { inspectBuilders } from '../design-builders.js'
import { MAX_THEME_UPLOAD, ThemeArchiveError, prepareThemeArchive, withThemeDownload } from '../theme-archives.js'
import * as conversations from '../conversations.store.js'
import { checkedTool } from '../tool-input.js'
import { classify, isSensitive, isYoloTool, AUTHORITY_LEVELS, SENSITIVE_SET, SENSITIVE_TOOLS, localizeReason } from '../authority.js'
// The backup-download capability token is minted here (`/backups/:id/token`).
// Its import was missing, so the mint route 500'd for everyone — the
// owner-only gate answered 403/200 correctly, but a successful mint never
// existed until team-roles.test.js drove the owner path end to end.
import { signToken } from '../auth.js'
import { probeSite } from '../probe.js'
import { analyse as analysePerf } from '../perf/recipes.js'
import { checkInventory, slugOf } from '../intel/vulns.js'
import { hostingOptions, needsCacheBust, describe as describeHosting } from '../hosting.js'
import { measureUrl } from '../speedtest.js'
import { offsiteBackups } from '../offsite-backups.store.js'
import { runOffsiteBackup } from '../offsite-backups.runner.js'
import * as monitorsStore from '../monitors.store.js'
import { t, errorMessage, formatNumber, httpError, i18nMiddleware } from '../i18n.js'
import { eventTitle, i18nTitle } from '../event-text.js'

const router = Router()
// Idempotent with the app-level middleware; keeps req.t/req.locale present
// when a router is mounted on its own (tests build bare apps).
router.use(i18nMiddleware)

const humanBytes = (n, locale) => {
  if (!n) return formatNumber(locale, 0)
  const u = ['B', 'KB', 'MB', 'GB']
  let i = 0
  while (n >= 1024 && i < u.length - 1) { n /= 1024; i++ }
  return `${formatNumber(locale, Number(n.toFixed(n < 10 && i > 0 ? 1 : 0)))} ${u[i]}`
}

// Load the site for the signed-in user — owner OR active team member — or
// respond 404. The owner path goes through rawForUser first (the seam other
// callers stub); only when the row is not theirs does the membership lookup
// run. The 404 is deliberately the same for "no such site" and "not your site
// and not a member": existence is not disclosed to strangers. Returns the raw
// row (incl. secret, for the relay) and records the membership role on the
// request; mutating routes re-check it via loadOwnerSite.
async function loadSite(req, res) {
  const owned = await sites.rawForUser(req.params.id, req.user.sub)
  if (owned) {
    req.siteRole = 'owner'
    return owned
  }
  const row = await sites.rawWithRole(req.params.id, req.user.sub)
  if (!row || !row.member_role) {
    res.status(404).json({ message: req.t('common.siteNotFound') })
    return null
  }
  const { member_role: role, ...raw } = row
  req.siteRole = role
  return raw
}

// Membership layer for mutating routes (since platform 0.7.0):
//   - owner and admin manage the site: settings, jobs (scan, updates, backups,
//     restores), actions, the assistant, monitors, pairing checks, approvals;
//   - viewer reads only;
//   - a few things stay with the owner alone (loadOwnerSite): the authority
//     level (how much the AI may do unattended), minting/streaming a full
//     database dump, offsite storage credentials, and the team itself.
// The 403 fires BEFORE route-specific 400s (unpaired site, missing confirm, …)
// on purpose — a member probing for what would work must not get a different
// error map than the owner. Membership only: the sensitive-tool
// classification in authority.js and the site's authority level still apply
// on top, for admins exactly as for the owner.
const MANAGERS = new Set(['owner', 'admin'])

async function loadManagerSite(req, res) {
  const site = await loadSite(req, res)
  if (!site) return null
  if (!MANAGERS.has(req.siteRole)) {
    res.status(403).json({ message: req.t('common.managerOnly') })
    return null
  }
  return site
}

async function loadOwnerSite(req, res) {
  const site = await loadSite(req, res)
  if (!site) return null
  if (req.siteRole !== 'owner') {
    res.status(403).json({
      message: req.t('common.ownerOnly'),
    })
    return null
  }
  return site
}

function concern(name) {
  return async (req, res, next) => {
    try {
      const site = await loadSite(req, res)
      if (!site) return
      const data = siteData(req.params.id)[name]
      // Overview, measured rather than seeded. Three sources, each of which
      // can fail without blanking the others: the connector for versions, an
      // HTTP+TLS probe from here for reachability and certificate life, and
      // the event log for what has actually happened.
      if (name === 'overview' && site.url) {
        const [info, checked, recent] = await Promise.allSettled([
          config.live && site.paired && site.secret
            ? connector.callTool({ url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }, 'site_info', {})
            : Promise.resolve(null),
          probeSite(site.url, { cacheBust: needsCacheBust(site.hosting), locale: req.locale }),
          events.list(site.id, 12),
        ])

        if (info.status === 'fulfilled' && info.value) {
          data.live = info.value
          const text = info.value?.content?.[0]?.text
          try { data.info = typeof text === 'string' ? JSON.parse(text) : info.value } catch { /* ignore */ }
        } else if (info.status === 'rejected') {
          data.liveError = info.reason?.message || String(info.reason)
        }

        if (checked.status === 'fulfilled' && checked.value) {
          const p = checked.value
          data.probe = p
          data.services = p.services
          data.status = p.reachable ? 'healthy' : 'down'
          data.metrics = []
          if (data.info?.wp_version) {
            data.metrics.push({ label: req.t('sites.metric.wordpress'), value: data.info.wp_version, unit: '', icon: 'boxes', tone: 'neutral' })
          }
          if (data.info?.php_version) {
            data.metrics.push({ label: 'PHP', value: data.info.php_version, unit: '', icon: 'code', tone: 'neutral' })
          }
          if (p.responseMs != null) {
            data.metrics.push({
              label: req.t('sites.metric.responseNow'), value: String(p.responseMs), unit: 'ms', icon: 'gauge',
              tone: p.responseMs > 2000 ? 'warning' : 'primary',
            })
          }
          if (p.cert?.ok) {
            data.metrics.push({
              label: req.t('sites.metric.ssl'), value: String(p.cert.daysLeft), unit: req.t('sites.unit.days'), icon: 'lock',
              tone: p.cert.daysLeft < 14 ? 'danger' : p.cert.daysLeft < 30 ? 'warning' : 'success',
            })
          }
        } else {
          data.probeError = errorMessage(req.locale, checked.reason) || req.t('sites.probeFailed')
        }

        // The activity feed, from the event log. What used to be here was a
        // fixed five-line story — "18 images compressed to WebP" and the like —
        // identical on every site and describing work nothing performs.
        if (recent.status === 'fulfilled') {
          data.report = recent.value.map((e) => ({
            icon: e.severity === 'critical' ? 'alert-octagon' : e.severity === 'warning' ? 'alert-triangle' : 'info',
            tone: e.resolved_at ? 'done' : e.severity === 'critical' ? 'danger' : e.severity === 'warning' ? 'warning' : 'info',
            label: eventTitle(req.locale, e),
            time: clock(req.locale, e.created_at),
            at: Number(e.created_at),
          }))
          data.reportEmpty = recent.value.length === 0
        }

        // Deliberately cleared: these were seeded numbers with no source.
        // `hostSpace` is not measurable from here at all.
        data.hostSpace = null
      }

      // Uptime, from the monitors' real history — the first time this field is
      // claimable. What used to be here was a seeded 99.98%, then a deliberate
      // null while nothing measured uptime; both were honest for their moment.
      // Now the 7/30-day windows are computed from recorded check attempts,
      // and a site with no monitor history carries `measured:false` with a
      // null percent — «اندازه‌گیری نشده», never a green zero. The scope label
      // travels with it: this is HTTP reachability, not a checkout or login
      // journey. A monitor URL is standalone, so this reads even before the
      // site's own URL is recorded.
      if (name === 'overview') {
        try {
          data.uptime = await monitorsStore.monitors.siteAvailability(site.id, req.locale)
        } catch (e) {
          // A read failure must say "not measured", but never silently: a quiet
          // catch here would turn a real bug into a healthy-looking blank.
          console.error('overview: availability read failed:', e?.message || e)
          data.uptime = { scope: null, days7: { measured: false, percent: null, incidents: null, checks: 0 }, days30: { measured: false, percent: null, incidents: null, checks: 0 } }
        }
      }
      // Real scans for the security view (replace the seed when paired + live).
      //
      // Two independent layers, reported separately because they answer
      // different questions and fail differently:
      //
      //   integrity — is core byte-identical to what WordPress shipped?
      //               Cheap, decisive, and the only one that can prove a
      //               negative. An unexpected file in wp-includes is a finding
      //               on its own, no heuristics involved.
      //   scan      — does anything in wp-content look like a known shell?
      //               Heuristic, so it informs rather than proves.
      //
      // One failing must not hide the other, so each carries its own error.
      if (name === 'security' && config.live && site.paired && site.url && site.secret) {
        const target = { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }
        const unwrap = (raw) => {
          const text = raw?.content?.[0]?.text
          return typeof text === 'string' ? JSON.parse(text) : raw
        }
        // Integrity is a bounded read — one manifest, a few thousand md5s — so
        // it can be awaited. The malware scan cannot: on a real site it walked
        // 28,568 files and blew straight through the relay timeout, which the
        // panel then reported as "tool security_scan failed". The job system
        // exists for exactly this, so the scan is queued and the last finished
        // result is what the view shows.
        const [scanState, integrity] = await Promise.allSettled([
          connector.callTool(target, 'job_status', { type: 'security_scan' }),
          connector.callTool(target, 'core_integrity', {}),
        ])

        if (scanState.status === 'fulfilled') {
          try {
            const job = unwrap(scanState.value)
            if (job?.state === 'done' && job.result) {
              data.scan = job.result
              data.scanAt = job.finished_at || null
            } else if (job?.state === 'running' || job?.state === 'queued') {
              data.scanJob = { id: job.id, state: job.state, progress: job.progress, message: job.message }
            } else {
              // Never scanned, so say that rather than showing an empty result
              // that reads like a clean bill of health.
              data.scanPending = true
            }
          } catch (e) { data.scanError = e.message }
        } else {
          data.scanError = scanState.reason?.message || String(scanState.reason)
        }
        if (integrity.status === 'fulfilled') {
          try { data.integrity = unwrap(integrity.value) } catch (e) { data.integrityError = e.message }
        } else {
          data.integrityError = integrity.reason?.message || String(integrity.reason)
        }

        // Known vulnerabilities in what is actually installed. This is what
        // the 7,998-row CVE table was built for — until now nothing read it.
        try {
          const [plugins, themes] = await Promise.all([
            connector.callTool(target, 'list_plugins', {}),
            connector.callTool(target, 'list_themes', {}),
          ])
          const inventory = []
          for (const p of unwrap(plugins)?.plugins || []) {
            inventory.push({ slug: slugOf(p.plugin), version: p.version, kind: 'plugin', name: p.name, active: p.active })
          }
          for (const t of unwrap(themes)?.themes || []) {
            inventory.push({ slug: t.stylesheet || t.slug, version: t.version, kind: 'theme', name: t.name, active: t.active })
          }
          data.vulns = await checkInventory(inventory, { locale: req.locale })
        } catch (e) { data.vulnsError = e.message }

        // Security-relevant entries from the event log. This view used to say
        // event recording was not built; it is now, so it shows the real ones.
        try {
          const rows = await events.list(site.id, 12)
          data.events = rows
            .filter((e) => ['malware', 'action', 'rescue', 'scan_failed', 'policy'].includes(e.kind))
            .map((e) => ({
              icon: e.severity === 'critical' ? 'alert-octagon' : e.severity === 'warning' ? 'alert-triangle' : 'info',
              tone: e.resolved_at ? 'done' : e.severity === 'critical' ? 'danger' : e.severity === 'warning' ? 'warning' : 'info',
              label: eventTitle(req.locale, e),
              time: clock(req.locale, e.created_at),
              at: Number(e.created_at),
            }))
        } catch { /* the rest of the view still stands */ }

        // The certificate, from a real handshake rather than a claim.
        try {
          const probe = await probeSite(site.url, { cacheBust: needsCacheBust(site.hosting), locale: req.locale })
          if (probe?.cert?.ok) {
            data.ssl = { days: probe.cert.daysLeft, issuer: probe.cert.issuer, expiresAt: probe.cert.expiresAt }
          } else {
            data.sslError = probe?.cert?.error || req.t('sites.certUnreadable')
          }
        } catch (e) { data.sslError = e.message }

        // Cards built only from figures the site actually returned. There is
        // deliberately no composite "security score": one confident number
        // hides whether any of its inputs were measured, which is the failure
        // mode this whole pass exists to remove.
        data.metrics = []
        if (data.integrity?.ok) {
          data.metrics.push({
            label: req.t('sites.metric.unexpectedCore'), value: String(data.integrity.unexpected.length),
            unit: '', icon: 'file-check-2',
            tone: data.integrity.unexpected.length ? 'danger' : 'success',
          })
          data.metrics.push({
            label: req.t('sites.metric.modifiedCore'), value: String(data.integrity.modified.length),
            unit: '', icon: 'file-check-2',
            tone: data.integrity.modified.length ? 'warning' : 'success',
          })
        }
        if (data.vulns) {
          data.metrics.push({
            label: req.t('sites.metric.knownVulns'), value: String(data.vulns.vulnerable.length),
            unit: '', icon: 'shield-alert',
            tone: data.vulns.vulnerable.length ? 'danger' : 'success',
          })
        }
        if (data.scan) {
          data.metrics.push({
            label: req.t('sites.metric.malware'), value: String(data.scan.hits?.length ?? 0),
            unit: '', icon: 'shield-check',
            tone: (data.scan.hits?.length ?? 0) ? 'danger' : 'success',
          })
          data.metrics.push({
            label: req.t('sites.metric.scanned'), value: String(data.scan.scanned ?? 0),
            unit: '', icon: 'search', tone: 'neutral',
          })
        }
      }
      // Pending updates, straight from the site. This replaces the seed queue
      // entirely rather than decorating it — the seed listed plugins the site
      // may not even have installed.
      if (name === 'updates' && config.live && site.paired && site.url && site.secret) {
        try {
          const raw = await connector.callTool(
            { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
            'update_status',
            {}
          )
          const text = raw?.content?.[0]?.text
          const status = typeof text === 'string' ? JSON.parse(text) : raw
          const live = updatesFromStatus(status, req.locale)
          if (live) {
            data.queue = live.queue
            data.done = live.done
            data.doneNote = live.doneNote
            data.wpVersion = live.wpVersion
            data.wpLatest = live.wpLatest
            data.phpVersion = live.phpVersion
            data.policy = live.policy
            data.checkedAt = live.checkedAt
          }
        } catch (e) { data.updatesError = e.message }
      }

      // Backups the site really holds. Built rather than declared missing:
      // the connector already had database and filesystem access, which is
      // everything a backup needs.
      if (name === 'backups' && config.live && site.paired && site.url && site.secret) {
        try {
          const raw = await connector.callTool(
            { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }, 'backup_list', {}
          )
          const text = raw?.content?.[0]?.text
          const live = typeof text === 'string' ? JSON.parse(text) : raw
          if (live && Array.isArray(live.backups)) {
            data.list = live.backups.map((b) => ({
              id: b.id,
              when: new Date(b.created_at * 1000).toLocaleString(intlOf(req.locale)),
              // Machine fields beside the rendered ones, so the hub can
              // format per language: label ('scheduled' | 'pre-update' |
              // 'manual' …) and the epoch-ms timestamp.
              label: b.label || 'manual',
              createdAt: b.created_at * 1000,
              type: b.label === 'scheduled' ? req.t('sites.backup.scheduled') : req.t('sites.backup.manual'),
              size: humanBytes(b.db_bytes + (b.files_bytes || 0), req.locale),
              // Verified means the dump ends the way a complete dump ends —
              // not that a backup file merely exists.
              verified: Boolean(b.verified),
              db: true,
              files: Boolean(b.files_file),
            }))
            data.totalSize = humanBytes(live.bytes, req.locale)
            data.location = live.dir
            data.lastBackup = live.backups[0]
              ? new Date(live.backups[0].created_at * 1000).toLocaleString(intlOf(req.locale))
              : null
            data.lastBackupAt = live.backups[0] ? live.backups[0].created_at * 1000 : null
            data.empty = live.backups.length === 0
          }
        } catch (e) { data.backupsError = e.message }
      }

      // Alerts, straight from the event log — the only view that used to have
      // no source at all. Everything below is something this system observed
      // or did; nothing is generated to make the page look inhabited.
      if (name === 'incidents') {
        const rows = await events.list(site.id, 60)
        data.canManage = MANAGERS.has(req.siteRole)
        data.list = rows.map((ev) => toIncident(ev, req.locale, data.canManage))
        data.featured = await featuredIncident(site.id, rows, req.locale)
        data.proposals = await pendingProposals(site.id, req.locale, data.canManage)
        data.proposalDecisions = (await proposals.recentDecisions(site.id)).map((row) => ({
          id: row.id,
          tool: row.tool,
          status: row.status,
          decidedAt: row.resolved_at == null ? null : Number(row.resolved_at),
          execution: row.status !== 'approved' ? null
            : row.result?.ok === true ? 'ran'
            : row.result?.unconfirmed ? 'unconfirmed'
            : row.result?.ok === false ? 'failed' : 'unconfirmed',
          ...(data.canManage ? { path: row.path, error: row.result?.error } : {}),
        }))
        data.empty = rows.length === 0
        // An empty log is not a clean bill of health, and the view has to be
        // able to say which it is. Sites are only observed when scanned, so
        // "nothing recorded" is the honest phrase.
        data.emptyNote = rows.length === 0
          ? req.t('sites.incidentsEmpty')
          : null
      }

      // A view that could not read the site must say so, not render empty.
      // The seed used to paper over this with invented numbers, which made an
      // unreachable site look healthier than a reachable one.
      if (!site.paired || !site.url || !site.secret) {
        if (['updates', 'security', 'backups'].includes(name)) {
          data.provenance = {
            live: [],
            unavailable: !site.url
              ? req.t('sites.noUrl')
              : req.t('common.siteNotPairedYet'),
          }
          return res.json(data)
        }
      } else if (!config.live && ['updates', 'security', 'backups'].includes(name)) {
        data.provenance = {
          live: [],
          unavailable: req.t('common.liveOff'),
        }
        return res.json(data)
      }

      // Say where this view's numbers come from — and, more importantly, which
      // of them have no source yet. A panel that cannot distinguish measured
      // from invented teaches people to trust none of it.
      { const prov = provenanceFor(name, req.locale); if (prov) data.provenance = prov }

      if (name === 'settings') {
        const c = site.connector || null
        data.connector = site.paired
          ? { paired: true, server: 'this server', lastSeen: c?.lastSeen, version: c?.version || '3.5.1' }
          : { paired: false }
        data.authority = site.authority
        // The three auto-update switches, each with whether safe mode is
        // currently holding it down, plus what the last run actually did.
        data.updatePolicy = describePolicy(site.policy, req.locale)
        data.updateState = site.update_state || null
        // The always-human actions, derived from authority.js itself so the
        // panel's card cannot drift from what the relay actually refuses.
        data.sensitive = SENSITIVE_TOOLS.map((tool) => (SENSITIVE_LABELS.includes(tool) ? req.t(`sites.sensitive.${tool}`) : tool))
      }
      res.json(data)
    } catch (e) { next(e) }
  }
}

const INTL = { en: 'en-US', fa: 'fa-IR', ar: 'ar', de: 'de-DE', es: 'es-ES', fr: 'fr-FR', tr: 'tr-TR', ru: 'ru-RU', zh: 'zh-CN' }
const intlOf = (locale) => INTL[locale] || 'en-US'

/** Hour:minute of an epoch-ms timestamp in the reader's locale. */
const clock = (locale, ms) =>
  new Date(Number(ms)).toLocaleTimeString(intlOf(locale), { hour: '2-digit', minute: '2-digit' })

/** Relative time in the reader's language. The log stores epoch ms; people read "2 days ago". */
function relWhen(locale, ms) {
  const diff = Date.now() - Number(ms)
  const min = Math.round(diff / 60000)
  if (min < 1) return t(locale, 'sites.when.now')
  if (min < 60) return t(locale, 'sites.when.minutes', { count: min })
  const hr = Math.round(min / 60)
  if (hr < 24) return t(locale, 'sites.when.hours', { count: hr })
  const day = Math.round(hr / 24)
  if (day === 1) return t(locale, 'sites.when.yesterday')
  if (day < 31) return t(locale, 'sites.when.days', { count: day })
  return new Date(Number(ms)).toLocaleDateString(intlOf(locale))
}

/** One event as the alerts list renders it. */
function toIncident(ev, locale, canManage) {
  return {
    id: ev.id,
    severity: ev.severity,
    title: eventTitle(locale, ev),
    time: relWhen(locale, ev.created_at),
    at: Number(ev.created_at),
    resolved: Boolean(ev.resolved_at),
    kind: ev.kind,
    ...(canManage && ev.detail?.backupId && { backupId: ev.detail.backupId }),
  }
}

/**
 * The one alert worth putting at the top, with its real history.
 *
 * Chosen as the oldest still-open critical: a problem that has been ignored
 * longest outranks one that appeared five minutes ago. If nothing is open,
 * there is no featured alert — an empty hero beats a manufactured one.
 */
async function featuredIncident(siteId, rows, locale) {
  const open = rows.filter((r) => !r.resolved_at && r.severity === 'critical')
  if (!open.length) return null
  const ev = open[open.length - 1]

  const past = ev.fingerprint ? await events.history(siteId, ev.fingerprint) : [ev]
  const timeline = past.map((p) => ({
    t: clock(locale, p.created_at),
    at: Number(p.created_at),
    label: p.resolved_at ? t(locale, 'sites.incident.resolvedSuffix', { title: eventTitle(locale, p) }) : eventTitle(locale, p),
    tone: p.resolved_at ? 'done' : p.severity === 'critical' ? 'danger' : 'warning',
  }))

  const d = ev.detail || {}
  const fields = [
    { label: t(locale, 'sites.incident.kind'), value: KIND_LABEL.includes(ev.kind) ? t(locale, `sites.kind.${ev.kind}`) : ev.kind },
    { label: t(locale, 'sites.incident.firstSeen'), value: relWhen(locale, ev.created_at) },
  ]
  if (d.file) fields.push({ label: t(locale, 'sites.incident.file'), value: d.file, mono: true })
  if (d.rule) fields.push({ label: t(locale, 'sites.incident.rule'), value: d.rule, mono: true })
  fields.push({ label: t(locale, 'sites.incident.status'), value: t(locale, 'sites.incident.stillOpen'), tone: 'danger' })

  return {
    id: ev.id,
    severity: ev.severity,
    title: eventTitle(locale, ev),
    time: relWhen(locale, ev.created_at),
    at: Number(ev.created_at),
    // Deliberately not "we fixed it": nothing here acts on its own. This
    // states what was seen and leaves the decision where it belongs.
    desc: t(locale, 'sites.incident.desc'),
    fields,
    timeline,
  }
}

// Event kinds with a display label (sites.kind.<kind>); others show the id.
const KIND_LABEL = ['malware', 'scan_failed', 'policy', 'rescue', 'conflict', 'action']

/**
 * Display names for the always-sensitive tools live in sites.sensitive.<tool>.
 * The SET itself comes from authority.js — only the labels live here. A tool
 * that joins SENSITIVE_TOOLS without a label is shown as its tool id rather
 * than a guess.
 */
const SENSITIVE_LABELS = [
  'delete_plugin', 'delete_theme', 'activate_theme', 'edit_file',
  'delete_file', 'db_query', 'rescue_rotate_keys', 'create_plugin',
]

router.get('/sites/:id/overview', concern('overview'))
router.get('/sites/:id/incidents', concern('incidents'))
router.get('/sites/:id/updates', concern('updates'))
router.get('/sites/:id/security', concern('security'))
router.get('/sites/:id/backups', concern('backups'))
router.get('/sites/:id/settings', concern('settings'))

/**
 * Change the auto-update policy.
 *
 * The safe-mode lock is enforced in the store, not here, so it cannot be
 * bypassed by reaching the policy through some other route later. What this
 * endpoint adds is honesty: if the lock refused part of the request, the
 * response says which parts and why, rather than returning 200 and letting the
 * switch quietly spring back in the UI.
 *
 * The new policy is pushed to the site immediately when it is paired, so a
 * switch flipped in the panel takes effect now rather than at the next job.
 */
router.patch('/sites/:id/update-policy', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return

    const { policy, refused } = await sites.setPolicy(site.id, site.user_id, req.body || {})

    let pushed = null
    if (site.paired && site.url && site.secret) {
      try {
        await connector.callTool(
          { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
          'set_update_policy',
          policyForConnector(policy)
        )
        pushed = true
      } catch (e) {
        // The policy is stored either way; the scheduled job will retry the
        // push. Saying "saved but not yet applied" beats failing the write.
        pushed = false
        res.set('X-Policy-Push-Error', String(e.message).slice(0, 120))
      }
    }

    res.json({
      ...describePolicy(policy, req.locale),
      pushed,
      refused,
      message: refused.length
        ? req.t('sites.safeModeRefused')
        : null,
    })

    // Worth a permanent record: this is the setting that decides whether the
    // site keeps itself patched, and "who turned it off, and when" is the first
    // question after a break-in.
    await events.record({
      siteId: site.id, kind: 'policy', severity: 'info',
      ...i18nTitle('sites.events.policyChanged', null, { policy, refused, pushed }),
    })
  } catch (e) { next(e) }
})

// Emergency containment bypasses PHP and is only available to the pinned
// site owner on an enrolled, dedicated host. No browser-provided host/path.
router.get('/sites/:id/incident', async (req, res, next) => {
  try {
    const site = await loadOwnerSite(req, res)
    if (!site) return
    const out = await callIncidentAgent(site)
    res.json(out)
  } catch (e) { next(e) }
})
router.post('/sites/:id/incident/start', async (req, res, next) => {
  try {
    const site = await loadOwnerSite(req, res)
    if (!site) return
    if (req.body?.confirm !== true) return res.status(400).json({ message: 'Explicit emergency isolation confirmation required' })
    const out = await callIncidentAgent(site, { start: true, confirm: true })
    if (!out.available || out.error) return res.status(out.status || 409).json({ message: out.error || 'Host agent is not enrolled' })
    res.status(202).json(out)
    events.record({ siteId: site.id, kind: 'rescue', severity: 'warning', title: 'Emergency recovery requested', detail: { incident_id: out.incident_id, requested_by: req.user.sub } }).catch(() => {})
  } catch (e) { next(e) }
})

/**
 * Rescue — recovering a site too compromised to trust any of its files.
 *
 * Exposed as separate steps rather than one button. Each is individually
 * runnable and individually stoppable, because a rescue that dies halfway and
 * leaves a site part-replaced is worse than one never started. The order the
 * panel walks is: backup, inventory, leftovers, db-audit, rotate-keys, verify.
 *
 * Only rotate-keys writes anything, and it demands its own confirm.
 */
const RESCUE_STEPS = {
  // Queued: a database dump inside a request ties up a PHP worker for minutes,
  // which on a shared host means the customer's site is slow because we are
  // backing it up. job_status carries progress.
  backup: { tool: 'job_start', writes: true, job: 'backup' },
  inventory: { tool: 'rescue_inventory', writes: false },
  leftovers: { tool: 'rescue_leftovers', writes: false },
  'db-audit': { tool: 'rescue_db_audit', writes: false },
  'rotate-keys': { tool: 'rescue_rotate_keys', writes: true, confirm: true },
  verify: { tool: 'rescue_verify', writes: false },
}

router.post('/sites/:id/rescue/:step', async (req, res, next) => {
  try {
    const step = RESCUE_STEPS[req.params.step]
    if (!step) return res.status(404).json({ message: req.t('sites.unknownStep') })

    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    // Key rotation logs every user out, including the owner. That is not
    // something to trigger from a mis-click.
    if (step.confirm && !req.body?.confirm) {
      return res.status(400).json({
        message: req.t('sites.rotateConfirm'),
      })
    }

    const payload = step.job ? { ...(req.body || {}), type: step.job } : (req.body || {})
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      step.tool,
      payload
    )
    const text = raw?.content?.[0]?.text
    const result = typeof text === 'string' ? JSON.parse(text) : raw
    // A queued step returns a job id, not an outcome. Say which it is so the
    // panel knows whether to poll or to render.
    res.json({ step: req.params.step, queued: Boolean(step.job), result })

    // Recorded after responding: the operator should not wait on our bookkeeping,
    // and a failed write here must not turn a completed rescue step into an error.
    if (step.writes) {
      events.record({
        siteId: site.id, kind: 'rescue', severity: 'info',
        ...i18nTitle('sites.events.rescueStep', { step: req.params.step }, { step: req.params.step, queued: Boolean(step.job) }),
      }).catch(() => {})
    }
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * How much the assistant may do unattended.
 *
 * Enforced where it matters — the actions relay already refuses sensitive
 * commands regardless of level — but stored here so the panel's selector is
 * more than a decoration.
 */
router.patch('/sites/:id/authority', async (req, res, next) => {
  try {
    const site = await loadOwnerSite(req, res)
    if (!site) return
    const level = String(req.body?.authority || '')
    if (!AUTHORITY_LEVELS.includes(level)) {
      return res.status(400).json({ message: req.t('sites.invalidAuthority') })
    }
    const saved = await sites.setAuthority(site.id, req.user.sub, level)
    await events.record({ siteId: site.id, kind: 'action', severity: 'info', title: 'Site authority changed', detail: { from: site.authority, to: saved.authority, by: req.user.sub } })
    res.json({ authority: saved.authority })
  } catch (e) { next(e) }
})

/**
 * Conflict hunt — find what breaks a page.
 *
 * This flips plugins and the theme on a LIVE site, so it is a POST with an
 * explicit URL rather than something that can happen by navigation. The
 * connector restores everything unconditionally, including on error.
 */
router.post('/sites/:id/conflict', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    if (!req.body?.url) {
      return res.status(400).json({ message: req.t('sites.brokenUrlRequired') })
    }
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      'job_start',
      { type: 'conflict_hunt', url: req.body.url, expect: req.body.expect || '', forbid: req.body.forbid || '' }
    )
    const text = raw?.content?.[0]?.text
    res.json({ queued: true, job: typeof text === 'string' ? JSON.parse(text) : raw })

    events.record({
      siteId: site.id, kind: 'conflict', severity: 'info',
      ...i18nTitle('sites.events.conflictStarted', null, { url: req.body.url }),
    }).catch(() => {})
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * Start a full malware scan.
 *
 * Queued, because on a real site it walks tens of thousands of files — the run
 * that exposed this took 28,568 — and no HTTP request should be held open for
 * that. The security view reads whatever the last finished run produced.
 */
router.post('/sites/:id/scan', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      'job_start',
      { type: 'security_scan' }
    )
    const text = raw?.content?.[0]?.text
    res.json({ queued: true, job: typeof text === 'string' ? JSON.parse(text) : raw })
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * Measure what makes a page slow.
 *
 * Queued, because profiling deliberately slows the request it profiles —
 * SAVEQUERIES makes wpdb store a backtrace for every query — and because the
 * site-wide read walks the options table.
 */
router.post('/sites/:id/perf', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      'job_start',
      { type: 'perf', url: req.body?.url || '' }
    )
    const text = raw?.content?.[0]?.text
    res.json({ queued: true, job: typeof text === 'string' ? JSON.parse(text) : raw })
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * Turn a finished profile into recipes.
 *
 * The matching runs here rather than on the site: the recipe book changes as
 * we learn more, and a rule improved today should apply to every site tonight
 * without anyone updating a plugin.
 */
router.post('/sites/:id/perf/analyse', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const profile = req.body?.profile
    if (!profile || typeof profile !== 'object') {
      return res.status(400).json({ message: req.t('sites.perfProfileRequired') })
    }
    res.json(analysePerf(profile, { t: req.t }))
  } catch (e) { next(e) }
})

/**
 * Run pending updates now.
 *
 * Queued: WordPress updates download, unpack and copy files, which is minutes
 * of work, not milliseconds. The site takes its own snapshot before the first
 * item and applies one item per pass so a single failure cannot strand the rest.
 */
router.post('/sites/:id/updates/run', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    // The updates panel filters its batch to low-risk items on the client; a
    // client is not trusted to do that. A single named item passes unchanged —
    // that request IS the explicit per-item approval the featured
    // «تأیید و به‌روزرسانی» card exists for. A batch, or an unqualified "run
    // everything", is re-classified here against the site's own pending list
    // with the same riskOf that labels the queue, and carries low-risk
    // (auto-authority) items only. Nothing classifiable, nothing queued.
    const requested = Array.isArray(req.body?.items) && req.body.items.length > 0
      ? req.body.items
      : null
    let items
    if (requested && requested.length === 1) {
      items = requested
    } else {
      const statusRaw = await connector.callTool(
        { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
        'update_status',
        {}
      )
      const statusText = statusRaw?.content?.[0]?.text
      const pending = updatesFromStatus(typeof statusText === 'string' ? JSON.parse(statusText) : statusRaw, req.locale)?.queue || []
      const find = (it) => {
        const type = String(it?.type || '')
        const name = String(it?.name || '')
        if (type === 'core') return pending.find((p) => p.id === 'core')
        return pending.find((p) => p.kind === type && (p.file || p.name) === name)
      }
      // Nothing matching the site's own pending list is a different failure
      // from "matched, but every match needs approval": a stale client list
      // must not be told its low-risk picks are high-risk. Say which happened.
      const matched = requested ? requested.map(find).filter(Boolean) : pending
      const safe = matched.filter((p) => p.authority === 'auto')
      if (safe.length === 0) {
        return res.status(400).json({
          message: requested
            ? (matched.length === 0
              ? req.t('sites.updates.noneMatched')
              : req.t('sites.updates.needApproval'))
            : req.t('sites.updates.noLowRisk'),
        })
      }
      items = safe.map((p) => (p.id === 'core'
        ? { type: 'core', name: p.name }
        : { type: p.kind, name: p.file || p.name }))
    }
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      'job_start',
      { type: 'update_apply', items }
    )
    const text = raw?.content?.[0]?.text
    res.json({ queued: true, job: typeof text === 'string' ? JSON.parse(text) : raw })

    events.record({
      siteId: site.id, kind: 'update', severity: 'info',
      ...i18nTitle('sites.events.manualUpdate', { count: items.length }, { items, by: req.user?.sub || null }),
    }).catch(() => {})
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * Take a snapshot now.
 *
 * Queued, not awaited: dumping a database inside a request holds a PHP worker
 * for minutes, which on shared hosting means the customer's own site is slow
 * because we are backing it up.
 */
router.get('/sites/:id/backups/preflight', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      // No measurement exists for a site we cannot reach. This used to answer
      // with fixed numbers (5GB free, 280MB backup) behind ok:true — a
      // fabricated preflight on exactly the screen where the customer decides
      // what a backup will overwrite. Fail like every other route does.
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      'backup_preflight',
      {}
    )
    const text = raw?.content?.[0]?.text
    const result = typeof text === 'string' ? JSON.parse(text) : raw
    res.json(result)
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * Take a snapshot now with granular section selection.
 */
router.post('/sites/:id/backups', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    const sections = Array.isArray(req.body?.sections) && req.body.sections.length > 0
      ? req.body.sections
      : (req.body?.files ? ['db', 'plugins', 'themes', 'uploads'] : ['db'])
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      'job_start',
      { type: 'backup', files: sections.length > 1, sections, label: 'manual' }
    )
    const text = raw?.content?.[0]?.text
    res.json({ queued: true, job: typeof text === 'string' ? JSON.parse(text) : raw })

    events.record({
      siteId: site.id, kind: 'backup', severity: 'info',
      ...i18nTitle('sites.events.manualBackup', null, { sections, files: sections.length > 1 }),
    }).catch(() => {})
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * Restore a snapshot's database.
 *
 * The most destructive button in the product: it overwrites every table with
 * an older copy, so orders, comments and posts created since that snapshot are
 * gone. It demands its own confirm for the same reason key rotation does, and
 * the site takes its own pre-restore snapshot before replaying anything.
 */
router.post('/sites/:id/backups/:backupId/restore', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    if (!req.body?.confirm) {
      return res.status(400).json({
        message: req.t('sites.restoreConfirm'),
      })
    }
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      'job_start',
      { type: 'backup_restore', id: req.params.backupId }
    )
    const text = raw?.content?.[0]?.text
    res.json({ queued: true, job: typeof text === 'string' ? JSON.parse(text) : raw })

    events.record({
      siteId: site.id, kind: 'backup', severity: 'warning',
      ...i18nTitle('sites.events.restoreStarted', { id: req.params.backupId }, { backupId: req.params.backupId, by: req.user?.sub || null }),
    }).catch(() => {})
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * Stream a snapshot down to the browser.
 *
 * Pulled slice by slice from the site over the signed relay and written
 * straight to the response, so neither this server nor the site ever holds a
 * whole dump in memory — the file can be larger than either process's limit.
 * Nothing is cached on disk here either: a database dump at rest on the hub is
 * a liability that outlives the download.
/**
 * Short-lived single-use download token for direct browser downloading.
 * Lets the browser download large archives directly via native stream to disk
 * without holding entire files in JavaScript/browser memory.
 */
router.get('/sites/:id/backups/:backupId/token', async (req, res, next) => {
  try {
    const site = await loadOwnerSite(req, res)
    if (!site) return
    const what = req.query.what === 'files' ? 'files' : 'db'
    const token = signToken({
      sub: req.user.sub,
      siteId: site.id,
      backupId: req.params.backupId,
      what,
      kind: 'backup_download',
    }, 300) // 5 minutes
    const base = config.publicBaseUrl || `${req.protocol}://${req.get('host')}/v1`
    const downloadUrl = `${base}/sites/${site.id}/backups/${req.params.backupId}/download?token=${encodeURIComponent(token)}&what=${what}`
    res.json({ token, downloadUrl })
  } catch (e) { next(e) }
})

router.get('/sites/:id/backups/:backupId/download', async (req, res, next) => {
  try {
    // Owner-only, exactly like the token mint above. This route streams the
    // whole database dump — user_pass hashes, options, content — and the
    // membership layer only ever promised members the site *views*: the Team
    // page's viewer label is "view only — reports and status". A dump is not a
    // view. The capability-token path keeps working through the same gate:
    // the token's `sub` is the owner who minted it, so loadOwnerSite resolves
    // role 'owner' for it; a member's own session resolves to their member
    // role and gets the same 403 as every other owner-only action, BEFORE the
    // route's own 400s.
    const site = await loadOwnerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    const target = { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }
    const what = req.query.what === 'files' ? 'files' : 'db'

    let offset = 0
    let headersSent = false
    const chunkSize = 2097152 // 2MB chunk per roundtrip
    for (let guard = 0; guard < 20000; guard++) {
      const raw = await connector.callTool(target, 'backup_read', {
        id: req.params.backupId, what, offset, length: chunkSize,
      })
      const text = raw?.content?.[0]?.text
      const part = typeof text === 'string' ? JSON.parse(text) : raw
      if (part?.error) throw new Error(part.error)

      if (!headersSent) {
        // Set once we know the file exists, so a missing backup is still a
        // clean JSON error rather than a truncated download.
        res.setHeader('Content-Type', what === 'files' ? 'application/zip' : 'application/sql')
        res.setHeader('Content-Disposition', `attachment; filename="${part.filename || 'backup'}"`)
        if (part.size) res.setHeader('Content-Length', String(part.size))
        headersSent = true
      }
      if (part.chunk) res.write(Buffer.from(part.chunk, 'base64'))
      if (part.eof) break
      // A slice that read nothing but is not eof would loop forever.
      if (!part.read) throw httpError(502, 'sites.readStalled')
      offset = part.offset + part.read
    }
    res.end()
  } catch (e) {
    if (res.headersSent) return res.destroy()
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/** Backup policy: destination (local host vs hub server), daily limits, retention, auto-prune */
router.get('/sites/:id/backup-policy', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    let livePolicy = null
    if (site.paired && site.url && site.secret) {
      try {
        const raw = await connector.callTool({ url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }, 'backup_policy_get', {})
        const text = raw?.content?.[0]?.text
        livePolicy = typeof text === 'string' ? JSON.parse(text) : raw
      } catch {
        // live read failed, fall back to db
      }
    }
    res.json({
      policy: site.backup_policy || { destination: 'local', maxDaily: 5, retentionDays: 30, maxStorageMb: 2048, autoPruneOnFull: true },
      live: livePolicy,
    })
  } catch (e) { next(e) }
})

router.put('/sites/:id/backup-policy', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const patch = req.body || {}
    const updated = await sites.setBackupPolicy(site.id, site.user_id, patch)
    if (site.paired && site.url && site.secret) {
      try {
        await connector.callTool({ url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }, 'backup_policy_set', {
          destination: patch.destination,
          max_daily_backups: patch.maxDaily,
          retention_days: patch.retentionDays,
          max_storage_mb: patch.maxStorageMb,
          auto_prune_on_full: patch.autoPruneOnFull,
        })
      } catch {
        // logged
      }
    }
    res.json(updated.backupPolicy)
  } catch (e) { next(e) }
})

router.post('/sites/:id/backups/prune', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    const raw = await connector.callTool({ url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }, 'backup_prune', req.body || {})
    const text = raw?.content?.[0]?.text
    const result = typeof text === 'string' ? JSON.parse(text) : raw
    events.record({
      siteId: site.id, kind: 'backup', severity: 'info',
      ...i18nTitle('sites.events.pruneRan', null, result),
    }).catch(() => {})
    res.json(result)
  } catch (e) { next(e) }
})

/**
 * Off-site cloud backup targets and sync jobs.
 */
router.get('/sites/:id/offsite/targets', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    const targets = await offsiteBackups.listTargets(site.id)
    res.json({ targets })
  } catch (e) { next(e) }
})

router.post('/sites/:id/offsite/targets', async (req, res, next) => {
  try {
    const site = await loadOwnerSite(req, res)
    if (!site) return
    const target = await offsiteBackups.create(site.id, req.body)
    events.record({
      siteId: site.id, kind: 'policy', severity: 'info',
      ...i18nTitle('sites.events.offsiteTargetAdded', null, { endpoint: target.endpoint, bucket: target.bucket }),
    }).catch(() => {})
    res.status(201).json(target)
  } catch (e) {
    res.status(e.status || 400).json({ message: errorMessage(req.locale, e) })
  }
})

router.delete('/sites/:id/offsite/targets/:targetId', async (req, res, next) => {
  try {
    const site = await loadOwnerSite(req, res)
    if (!site) return
    await offsiteBackups.remove(site.id, req.params.targetId)
    res.json({ ok: true })
  } catch (e) {
    res.status(e.status || 404).json({ message: errorMessage(req.locale, e) })
  }
})

router.get('/sites/:id/offsite/jobs', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    const jobs = await offsiteBackups.listJobs(site.id, {
      targetId: req.query.targetId,
      limit: req.query.limit,
    })
    res.json({ jobs })
  } catch (e) { next(e) }
})

router.post('/sites/:id/offsite/sync', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }

    const targets = await offsiteBackups.listTargets(site.id)
    if (!targets.length) {
      return res.status(400).json({ message: req.t('sites.noOffsiteTarget') })
    }

    const targetId = req.body?.targetId || targets[0].id
    const target = targets.find((t) => t.id === targetId) || targets[0]

    const job = await offsiteBackups.createJob(site.id, target.id)

    // Launch background upload runner
    runOffsiteBackup(site, target, job.id).catch((err) => {
      console.error('Offsite backup background runner error:', err)
    })

    events.record({
      siteId: site.id, kind: 'backup', severity: 'info',
      ...i18nTitle('sites.events.offsiteSyncStarted', null, { targetId: target.id, jobId: job.id }),
    }).catch(() => {})

    res.json({ queued: true, job })
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/** Progress of a queued job on the site. Cheap: reads an option, no scanning. */
router.get('/sites/:id/jobs/:jobId?', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    if (!site.paired || !site.url || !site.secret) {
      return res.status(400).json({ message: req.t('common.siteNotPaired') })
    }
    const raw = await connector.callTool(
      { url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting },
      'job_status',
      req.params.jobId ? { id: req.params.jobId } : {}
    )
    const text = raw?.content?.[0]?.text
    res.json(typeof text === 'string' ? JSON.parse(text) : raw)
  } catch (e) {
    res.status(e.status || 502).json({ message: errorMessage(req.locale, e) })
  }
})

/**
 * Dismiss an alert.
 *
 * Closes the event without touching the site. Named honestly in the panel as
 * "ignore" rather than "resolve": the condition may well still be there, and a
 * button that silently claims otherwise is how a compromised site ends up
 * looking clean. A later scan that still sees the problem reopens it, because
 * the fingerprint's open row is gone and record() will insert a fresh one.
 */
router.post('/sites/:id/incidents/:eventId/dismiss', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const ok = await events.resolveOne(site.id, req.params.eventId)
    if (!ok) return res.status(404).json({ message: req.t('sites.openEventNotFound') })
    await events.record({
      siteId: site.id, kind: 'action', severity: 'info',
      ...i18nTitle('sites.events.alertDismissed', null, { eventId: req.params.eventId, by: req.user?.sub || null }),
    })
    res.json({ ok: true })
  } catch (e) { next(e) }
})

/**
 * Where this site is hosted.
 *
 * Merged, not replaced — a panel that sends only `callbackUrl` must not blank
 * the region someone chose last week. Changing the callback address does not
 * require re-pairing: the connector is handed the new one the next time it
 * reads /pairing.
 */
router.patch('/sites/:id/hosting', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const updated = await sites.setHosting(site.id, site.user_id, req.body || {})

    events.record({
      siteId: site.id, kind: 'policy', severity: 'info',
      ...i18nTitle('sites.events.hostingChanged', null, { hosting: updated.hosting, by: req.user?.sub || null }),
    }).catch(() => {})

    const serverUrl = publicApiBase(req, updated)
    const callbackSynced = site.paired
      ? await connector.syncRegionalCallback({ url: site.url, secret: site.secret, siteKey: site.site_key, hosting: updated.hosting }, serverUrl).catch(() => false)
      : false
    res.json({ hosting: describeHosting(updated.hosting, req.locale), serverUrl, callbackSynced })
  } catch (e) { next(e) }
})

/** The choices the panel offers, with what each one actually changes. */
router.get('/hosting/options', (req, res) => {
  res.json(hostingOptions(req.locale))
})

router.get('/sites/:id/pairing', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    res.json({
      siteKey: site.site_key,
      paired: !!site.paired,
      url: site.url,
      // Resolved per site: its own callback URL, then its region's, then the
      // server default. Re-reading this endpoint is how an already-paired site
      // is moved to a different address.
      serverUrl: publicApiBase(req, { hosting: site.hosting }),
    })
  } catch (e) { next(e) }
})

// Issue a new connection key when the plugin's copy no longer matches (a
// re-saved settings page, a reinstall, a restored database). Owner-only like
// the other credentials, and it needs an explicit confirm: it disconnects a
// site that may still be working. The key is returned in this one response.
router.post('/sites/:id/connection-key', async (req, res, next) => {
  try {
    const site = await loadOwnerSite(req, res)
    if (!site) return
    if (req.body?.confirm !== true) return res.status(400).json({ message: req.t('sites.keyReissueConfirm') })
    // loadOwnerSite admitted the primary owner or a co-owner; the row is the site's.
    const { site: row, secret } = await sites.reissueSecret(site.id, site.user_id)
    events.record({
      siteId: site.id, kind: 'policy', severity: 'warning',
      ...i18nTitle('sites.events.keyReissued', null, { by: req.user?.sub || null }),
    }).catch(() => {})
    res.json({
      message: req.t('sites.keyReissued'),
      pairing: { serverUrl: publicApiBase(req, { hosting: row.hosting }), secret },
    })
  } catch (e) { next(e) }
})

// Speed test: the server fetches the site and measures TTFB/total/size.
// POST, and owner-only like every other non-GET site route: each run makes
// this server fire repeated requests at the customer's site, which is not
// "reading" from the site's point of view.
router.post('/sites/:id/speedtest', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.url) return res.status(400).json({ message: req.t('sites.noUrlShort') })
    const samples = Math.min(5, Math.max(1, Number(req.body?.samples) || 3))
    res.json(await measureUrl(site.url, samples))
  } catch (e) { next(e) }
})

// Live connection check via the signed /connector/ping.
router.post('/sites/:id/ping', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.url || !site.secret) return res.status(400).json({ message: req.t('sites.notReadyToPair') })
    try {
      const { route, ...out } = await connector.ping({ url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting })
      await sites.markPaired(site.id, { version: out.version })
      const reach = await sites.noteRoute(site.id, route)
      res.json({ ok: true, connector: out, reach })
    } catch (e) {
      res.status(e.status || 502).json({ ok: false, message: errorMessage(req.locale, e) })
    }
  } catch (e) { next(e) }
})

// Look at the site again from both servers (Iran and international) and keep
// the answer: which of them can see it, and the road this server takes.
router.post('/sites/:id/reach', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    if (!site.url) return res.status(400).json({ message: req.t('sites.noUrlShort') })
    let reach
    try {
      reach = (await checkReach(site.url)).reach
    } catch (e) {
      if (!e?.details?.reach) throw e
      reach = e.details.reach
    }
    res.json({ reach: await sites.setReach(site.id, reach) })
  } catch (e) { next(e) }
})

// A guarded action = a signed command relayed to the connector.
//
// The set lives in authority.js so this route and the assistant enforce one
// policy rather than two that must be kept in step by hand.
const SENSITIVE = SENSITIVE_SET

async function pendingProposals(siteId, locale, canManage) {
  return (await proposals.pending(siteId)).map((p) => ({
    ...(canManage ? p : { id: p.id, tool: p.tool, created_at: p.created_at }),
    reason: localizeReason(locale, p.reason),
  }))
}

/**
 * What is still waiting for a human on this site.
 *
 * Without this the approve button only existed for as long as the answer was on
 * screen: proposals lived in the panel's React state, so a refresh lost them and
 * nobody who was not in the conversation could ever act on one.
 */
router.get('/sites/:id/proposals', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    res.json({ proposals: await pendingProposals(site.id, req.locale, MANAGERS.has(req.siteRole)) })
  } catch (e) { next(e) }
})

/** Decline a proposal. It keeps the row: who said no is worth knowing too. */
router.post('/sites/:id/proposals/:proposalId/reject', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const rejected = await proposals.resolve(site.id, req.params.proposalId, 'rejected', {
      by: req.user?.sub,
    })
    if (!rejected) {
      return res.status(409).json({ ok: false, message: req.t('sites.proposalSettled') })
    }
    res.json({ ok: true, proposal: rejected })
  } catch (e) { next(e) }
})

router.post('/sites/:id/proposals/:proposalId/approve', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    return await approveProposal(req, res, site, req.params.proposalId)
  } catch (e) { next(e) }
})

async function approveProposal(req, res, site, proposalId) {
  if (!config.live || !site.paired || !site.url || !site.secret) {
    return res.status(503).json({ ok: false, message: req.t(config.live ? 'common.siteNotPairedYet' : 'common.liveOff') })
  }
  const claimed = await proposals.resolve(site.id, proposalId, 'approved', { by: req.user.sub })
  if (!claimed) return res.status(409).json({ ok: false, code: 'proposal_already_settled', message: req.t('sites.proposalSettled') })
  return relayPanelAction(req, res, site, claimed.tool, claimed.args, true, { claimed })
}

async function relayPanelAction(req, res, site, op, args, approved, { claimed = null, auditArgs = args } = {}) {
  let result
  let attempted = false
  try {
    // Pending proposals may predate input validation. Preserve the exact
    // stored arguments and never send an incomplete edit to WordPress.
    const tool = claimed ? checkedTool(op, args) : op
    attempted = true
    result = await connector.callTool({ url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting }, tool, args)
    if (result?.isError) throw new Error(result.content?.find((item) => item.type === 'text')?.text || req.t('sites.actionFailed'))
  } catch (e) {
    if (claimed) {
      const error = errorMessage(req.locale, e)
      await proposals.recordOutcome(site.id, claimed.id, { ok: false, at: Date.now(), error, unconfirmed: attempted && !result?.isError })
      await events.record({
        siteId: site.id, kind: 'action', severity: 'warning',
        ...i18nTitle('sites.events.approvedFailed', { op }, { op, proposalId: claimed.id, error }),
        fingerprint: `proposal-failed:${claimed.id}`,
      })
    }
    return res.status(e.status >= 400 && e.status < 600 ? e.status : 502)
      .json({ ok: false, message: errorMessage(req.locale, e), ...(claimed ? { approved: true, proposalId: claimed.id } : {}) })
  }

  if (claimed) await proposals.recordOutcome(site.id, claimed.id, { ok: true, at: Date.now() })
  if (claimed || SENSITIVE.has(op) || (site.authority === 'yolo' && isYoloTool(op, args))) {
    const logged = events.record({
      siteId: site.id, kind: 'action', severity: 'info',
      ...i18nTitle('sites.events.sensitiveRan', { op }, {
        op, approved, ...(claimed ? { proposalId: claimed.id, by: req.user.sub } : { args: auditArgs }),
      }),
    })
    if (claimed) await logged
    else logged.catch(() => {})
  }
  return res.json({ ok: true, relayed: true, result })
}

/** The tools this site's connector offers right now, each with its authority class. */
router.get('/sites/:id/tool-catalog', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    if (!config.live || !site.paired || !site.url || !site.secret) {
      return res.status(409).json({ message: req.t(config.live ? 'common.siteNotPairedYet' : 'common.liveOff') })
    }
    const tools = await connector.listTools({ url: site.url, secret: site.secret, siteKey: site.site_key, hosting: site.hosting })
    res.json({
      role: req.siteRole,
      authority: site.authority,
      tools: tools.map(({ name, description, inputSchema }) => ({ name, description, inputSchema, kind: classify(name) })),
    })
  } catch (e) { next(e) }
})

router.post('/sites/:id/actions', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const { action, tool, args = {}, approved, proposalId } = req.body || {}
    if (proposalId && approved === true) return await approveProposal(req, res, site, proposalId)
    if (!tool && !action) return res.status(400).json({ message: req.t('sites.actionRequired') })
    const op = checkedTool(tool || action, args)
    // isSensitive rather than the name-only Set: job_start is one tool covering
    // seven jobs, and update_apply / backup_restore are sensitive while a scan
    // is not. A name-only check let the dangerous two through as merely
    // mutating the moment they became reachable from the tool schema.
    const yolo = site.authority === 'yolo' && isYoloTool(op, args)
    if ((proposalId || (isSensitive(op, args) && !yolo)) && approved !== true) {
      return res.status(202).json({ ok: false, requiresApproval: true, message: req.t('sites.needsApproval') })
    }

    if (config.live && site.paired && site.url && site.secret) {
      return await relayPanelAction(req, res, site, op, args, approved === true)
    }
    res.json({ ok: true, relayed: false, action: op, note: req.t('sites.simulated') })
  } catch (e) { next(e) }
})

// A theme ZIP from the manager's computer. The archive is checked and rebuilt
// here (theme-archives.js), then WordPress fetches the result once from this
// server and installs it. It is never activated by this route.
const themeUploads = new Set()
const readThemeUpload = raw({ type: 'application/zip', limit: MAX_THEME_UPLOAD, inflate: false })

router.post('/sites/:id/theme-upload', async (req, res, next) => {
  let site
  try {
    site = await loadManagerSite(req, res)
    if (!site) return
    if (!config.live || !site.paired || !site.url || !site.secret) {
      return res.status(409).json({ message: req.t(config.live ? 'common.siteNotPairedYet' : 'common.liveOff') })
    }
    if (req.query.approved !== 'true') {
      return res.status(202).json({ ok: false, requiresApproval: true, message: req.t('sites.needsApproval') })
    }
    if (!req.is('application/zip')) {
      return res.status(415).json({ code: 'invalid_zip', message: 'Choose a WordPress theme ZIP.' })
    }
    if (themeUploads.has(site.id) || themeUploads.size >= 4) {
      return res.status(409).json({ code: 'upload_busy', message: 'A theme upload is in progress. Try again in a moment.' })
    }
  } catch (error) {
    return next(error)
  }

  themeUploads.add(site.id)
  try {
    await new Promise((resolve, reject) => readThemeUpload(req, res, (error) => (error ? reject(error) : resolve())))
    const theme = await prepareThemeArchive(req.body)
    req.body = undefined
    // This server's own address, without the site's region: the package waits
    // in this process, and the partner server only passes plugin callbacks on.
    return await withThemeDownload(publicApiBase(req), theme, (zipUrl) => relayPanelAction(
      req, res, site, 'install_theme', { zip_url: zipUrl, activate: false }, true,
      { auditArgs: { source: 'upload', theme: theme.slug, activate: false } }
    ))
  } catch (error) {
    if (error.type === 'entity.too.large') {
      return res.status(413).json({ code: 'zip_limits', message: 'The ZIP must be 16 MB or smaller.' })
    }
    if (error instanceof ThemeArchiveError) {
      return res.status(error.status).json({ code: error.code, message: error.message })
    }
    return next(error)
  } finally {
    themeUploads.delete(site.id)
  }
})

// Design Studio: authenticated live-site adapters, no theme mutations.
// Builder discovery may inspect installed plugins/themes; only managers can use it.
// Image payloads are bounded by app JSON limit and validated in design-studio.js.
router.get('/sites/:id/design-studio/builders', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const readiness = designStudioReady(site)
    if (!readiness.paired) return res.json({ ...readiness, builders: [], recommended: null })
    const discovered = await inspectBuilders(site)
    res.json({ ...readiness, ...discovered })
  } catch (e) { next(e) }
})

router.post('/sites/:id/design-studio/preview', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const result = await generateDesign(site, req.user.sub, req.body || {})
    res.json(result)
  } catch (e) {
    if (e instanceof DesignStudioError) return res.status(e.status).json({ message: e.message })
    next(e)
  }
})

router.post('/sites/:id/design-studio/draft', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const id = req.body?.id
    if (typeof id !== 'string' || !/^[0-9a-f-]{36}$/i.test(id)) {
      return res.status(400).json({ message: 'A valid design preview id is required.' })
    }
    const result = await createDesignDraft(site, req.user.sub, id)
    res.status(201).json(result)
  } catch (e) {
    if (e instanceof DesignStudioError) return res.status(e.status).json({ message: e.message })
    next(e)
  }
})

router.post('/sites/:id/assistant', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const { message, maxToolSteps } = req.body || {}
    res.json(await assistant.answer(site, message, { maxToolSteps, locale: req.locale }))
  } catch (e) { next(e) }
})

// ---- Assistant Persistent Conversations -----------------------

router.get('/sites/:id/conversations', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    const list = await conversations.list(site.id)
    res.json({ conversations: list.map((c) => conversations.localize(req.locale, c)) })
  } catch (e) { next(e) }
})

router.post('/sites/:id/conversations', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const { title } = req.body || {}
    const created = await conversations.create(site.id, req.user?.sub, title)
    res.status(201).json(conversations.localize(req.locale, created))
  } catch (e) { next(e) }
})

router.get('/sites/:id/conversations/:convId', async (req, res, next) => {
  try {
    const site = await loadSite(req, res)
    if (!site) return
    const conv = await conversations.get(site.id, req.params.convId)
    if (!conv) return res.status(404).json({ message: req.t('conversations.notFound') })
    res.json(conversations.localize(req.locale, conv))
  } catch (e) { next(e) }
})

router.patch('/sites/:id/conversations/:convId', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const { title, status } = req.body || {}
    const updated = await conversations.update(site.id, req.params.convId, { title, status })
    if (!updated) return res.status(404).json({ message: req.t('conversations.notFound') })
    res.json(conversations.localize(req.locale, updated))
  } catch (e) { next(e) }
})

router.delete('/sites/:id/conversations/:convId', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const ok = await conversations.deleteConv(site.id, req.params.convId)
    if (!ok) return res.status(404).json({ message: req.t('conversations.notFound') })
    res.json({ ok: true })
  } catch (e) { next(e) }
})

router.post('/sites/:id/conversations/:convId/messages', async (req, res, next) => {
  try {
    const site = await loadManagerSite(req, res)
    if (!site) return
    const { message, maxToolSteps, waitForReply = true } = req.body || {}
    const result = await conversations.postAndProcess(site, req.params.convId, message, {
      userId: req.user?.sub,
      maxToolSteps,
      locale: req.locale,
    })

    if (waitForReply && result.backgroundPromise) {
      // Wait up to 30s so the client receives the reply directly if it stays on the page
      await Promise.race([
        result.backgroundPromise,
        new Promise((r) => setTimeout(r, 29000)),
      ])
      const fullConv = await conversations.get(site.id, req.params.convId)
      return res.json(conversations.localize(req.locale, fullConv))
    }

    res.status(202).json({
      status: 'processing',
      userMessage: result.userMessage,
      conversationId: req.params.convId,
    })
  } catch (e) { next(e) }
})

export default router
