// ============================================================
// DigiWP hub — API client
// ------------------------------------------------------------
// This is the ONLY way the hub reaches the outside world, and it
// only ever talks to YOUR server (the "واسط"). Your server is the
// thing that talks to the WP Claude Bridge connector on each managed
// site. The hub never contacts a managed WordPress site directly —
// no site URLs, no site tokens, no MCP endpoints live in the browser.
//
//   Browser (this hub)  ──►  YOUR server  ──►  connector  ──►  WP site
//
// Every method below maps to an endpoint on YOUR server. Swap the
// mock layer (src/data/mock.js) for real fetches once the server
// endpoints exist — the shapes are already defined there.
// ============================================================

import * as mock from '../data/mock.js'
import { getLang, t, num } from './i18n.js'
import { beginPending } from './page-progress.js'

const BASE = (import.meta.env.VITE_API_BASE_URL || 'https://api.digiwp.com/v1').replace(/\/$/, '')
const USE_MOCK = import.meta.env.VITE_USE_MOCK === '1'

/** Auth token for YOUR server (never a managed-site token). */
const TOKEN_KEY = 'digiwp.token'
export const getToken = () => localStorage.getItem(TOKEN_KEY) || ''
export const setToken = (t) => (t ? localStorage.setItem(TOKEN_KEY, t) : localStorage.removeItem(TOKEN_KEY))

// `isPublic`: a route that needs no session. Its 401 (an older server, a proxy)
// is an answer to show, never a reason to throw a visitor out to /login.
async function http(path, { method = 'GET', body, signal, isPublic = false, zip = false } = {}) {
  const finish = beginPending()
  try {
    const res = await fetch(`${BASE}${path}`, {
      method,
      signal,
      headers: {
        'Content-Type': zip ? 'application/zip' : 'application/json',
        // The server answers messages (errors, labels, scope notes) in this language.
        'Accept-Language': getLang(),
        ...(getToken() ? { Authorization: `Bearer ${getToken()}` } : {}),
      },
      body: zip ? body : body != null ? JSON.stringify(body) : undefined,
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      // A 401 from an /auth/* call is an application answer — "wrong password",
      // an unknown reset token — and must reach the form as a thrown error so
      // its message and captcha flag are shown. Everywhere else a 401 means the
      // session itself is gone, and the honest move is the hard reset to /login.
      if (res.status === 401 && !isPublic && !path.startsWith('/auth/')) {
        setToken('')
        sessionStorage.setItem('loginReturnTo', window.location.pathname + window.location.search)
        window.location.replace('/login')
        return data
      }
      throw new ApiError(data?.message || res.statusText, res.status, data)
    }
    return data
  } finally { finish() }
}

export class ApiError extends Error {
  constructor(message, status, data) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.data = data
  }
}

// Route to mock or real server without changing call-sites.
const call = (mockFn, realFn) => (...args) => (USE_MOCK ? mockFn(...args) : realFn(...args))

// Dev-mock size label, e.g. "35.0 MB" in the active locale's digits.
const mockSize = (n, unit) => `${num(n, { minimumFractionDigits: 1, maximumFractionDigits: 1 })} ${unit}`

// ---- Auth (against YOUR server) --------------------------------
export const mcpOAuth = {
  consent: (id) => http('/oauth/consent/'+encodeURIComponent(id)),
  decide: (id, approve) => http('/oauth/consent/'+encodeURIComponent(id), { method: 'POST', body: { approve } }),
}

export const auth = {
  login: call(mock.login, (creds) => http('/auth/login', { method: 'POST', body: creds })),
  register: call(mock.register, (b) => http('/auth/register', { method: 'POST', body: b })),
  me: call(mock.me, () => http('/auth/me')),
  captcha: call(mock.captcha, () => http('/auth/captcha')),
  // Asked before the form renders, so a first-time visitor is not made to do
  // arithmetic to sign in. The challenge only appears once this address has
  // failed a few times.
  challengeState: call(mock.challengeState, () => http('/auth/challenge-state')),
  forgotPassword: call(mock.forgotPassword, (b) => http('/auth/forgot-password', { method: 'POST', body: b })),
  resetPassword: call(mock.resetPassword, (b) => http('/auth/reset-password', { method: 'POST', body: b })),
  // What an invitation link is, asked before anyone signs in (token-gated).
  invitation: call(
    () => Promise.resolve({ state: 'gone' }),
    (token) => http('/auth/invitation', { method: 'POST', body: { token } })
  ),
  // خروج: نشست سمت سرور باطل می‌شود (POST /auth/logout سطرِ همین نشست را
  // revoked می‌کند) و توکن محلی همیشه پاک می‌شود — حتی اگر فراخوانی ناموفق
  // باشد (نشست از قبل باطل، شبکه در دسترس نیست). اگر سرور فقط توکن را از
  // مرورگر بردارد، توکن کپی‌شده از دستگاه مشترک تا ۷ روز زنده می‌ماند؛ پس
  // خروج محلی هرگز به نتیجهٔ فراخوانی گره نمی‌خورد.
  logout: call(
    () => { setToken(''); return Promise.resolve({ ok: true }) },
    async () => {
      try {
        return await http('/auth/logout', { method: 'POST', body: {} })
      } catch {
        return { ok: false }
      } finally {
        setToken('')
      }
    }
  ),
  // Active sessions of THIS account (the security page). The mock answers
  // with an empty list on purpose: inventing devices a development build
  // has never seen is exactly the fabricated-rows pattern the product
  // truth rules forbid.
  sessions: call(() => Promise.resolve({ sessions: [] }), () => http('/auth/sessions')),
  revokeSession: call(
    () => Promise.resolve({ ok: true }),
    (id) => http(`/auth/sessions/${encodeURIComponent(id)}`, { method: 'DELETE' })
  ),
  revokeOtherSessions: call(
    () => Promise.resolve({ ok: true, revoked: 0 }),
    () => http('/auth/sessions/revoke-others', { method: 'POST', body: {} })
  ),
  // Two-factor (TOTP) enrollment and state. The mocks answer the honest
  // dev-mock states: no factor exists (status) and enrollment cannot run
  // without the real server that mints and verifies secrets.
  twoFactorStatus: call(
    () => Promise.resolve({ enabled: false, pending: false, recoveryCodesLeft: 0 }),
    () => http('/auth/2fa/status')
  ),
  twoFactorSetup: call(
    () => Promise.reject(new ApiError(t('api.mock.twoFactor'), 501)),
    () => http('/auth/2fa/setup', { method: 'POST', body: {} })
  ),
  twoFactorActivate: call(
    () => Promise.reject(new ApiError(t('api.mock.twoFactor'), 501)),
    (b) => http('/auth/2fa/activate', { method: 'POST', body: b })
  ),
  twoFactorDisable: call(
    () => Promise.reject(new ApiError(t('api.mock.twoFactor'), 501)),
    (b) => http('/auth/2fa/disable', { method: 'POST', body: b })
  ),
}

// ---- Account (sites, billing, team, notifications, profile) ----
export const account = {
  // Personal tokens for the hub MCP endpoint. The mock lists none and cannot
  // mint one: a token only means something to the real server.
  mcpTokens: call(() => Promise.resolve({ tokens: [], mcpUrl: '' }), () => http('/account/mcp-tokens')),
  // Link this account with one on the partner server (Iran <-> international).
  peerLink: call(() => Promise.resolve({ enabled: false, link: null }), () => http('/account/peer-link')),
  peerLinkCode: () => http('/account/peer-link/code', { method: 'POST', body: {} }),
  peerLinkRedeem: (code) => http('/account/peer-link/redeem', { method: 'POST', body: { code } }),
  peerUnlink: () => http('/account/peer-link', { method: 'DELETE' }),
  createMcpToken: call(
    () => Promise.reject(new ApiError('', 503)),
    (name, fileEdit) => http('/account/mcp-tokens', { method: 'POST', body: { name, fileEdit } })
  ),
  revokeMcpToken: call(
    () => Promise.resolve({ ok: true }),
    (id) => http(`/account/mcp-tokens/${encodeURIComponent(id)}`, { method: 'DELETE' })
  ),
  startMcpEditWindow: (id, body) =>
    http(`/account/mcp-tokens/${encodeURIComponent(id)}/edit-window`, { method: 'POST', body }),
  endMcpEditWindow: (id, expiresAt) =>
    http(`/account/mcp-tokens/${encodeURIComponent(id)}/edit-window`, { method: 'DELETE', body: { expiresAt } }),
  // Discovery always uses the server, including during a mock UI preview.
  discoverSite: (url, signal) => http('/sites/discover', { method: 'POST', body: { url }, signal }),
  requestWordPressAccess: (url) => http('/sites/wordpress-access', { method: 'POST', body: { url } }),
  sites: call(mock.listSites, () => http('/sites')),
  addSite: call(mock.addSite, (b) => http('/sites', { method: 'POST', body: b })),
  pingSite: call(mock.pingSite, (id) => http(`/sites/${id}/ping`, { method: 'POST' })),
  billing: call(mock.billing, () => http('/billing')),
  trial: call(mock.trial, () => http('/billing/trial')),
  requestPilot: call(mock.requestPilot, (plan) => http('/billing/request-pilot', { method: 'POST', body: { plan } })),
  invoices: call(mock.invoices, () => http('/billing/invoices')),
  invoice: call(mock.invoice, (id) => http(`/billing/invoices/${id}`)),
  // Opens a gateway payment; the response carries the URL the browser goes to.
  checkout: call(mock.checkout, (plan, months) => http('/billing/checkout', { method: 'POST', body: { plan, months } })),
  recheckInvoice: call(mock.recheckInvoice, (id) => http(`/billing/invoices/${id}/recheck`, { method: 'POST', body: {} })),
  // Public: whether this server takes online payment (the price page asks signed out).
  billingAvailability: call(mock.billingAvailability, () => http('/billing/availability', { isPublic: true })),
  team: call(mock.team, () => http('/team')),
  notificationPreferences: call(mock.notificationPreferences, () => http('/notifications/preferences')),
  saveNotificationPreference: call(
    mock.saveNotificationPreference,
    (channel, body) => http(`/notifications/preferences/${channel}`, { method: 'PUT', body })
  ),
  notificationContacts: call(mock.notificationContacts, () => http('/notifications/contacts')),
  addNotificationContact: call(
    mock.addNotificationContact,
    (body) => http('/notifications/contacts', { method: 'POST', body })
  ),
  deleteNotificationContact: call(
    mock.deleteNotificationContact,
    (id) => http(`/notifications/contacts/${id}`, { method: 'DELETE' })
  ),
  verifyNotificationContact: call(
    mock.verifyNotificationContact,
    (id) => http(`/notifications/contacts/${id}/verify`, { method: 'POST' })
  ),
  // Browser push (VAPID) enrollment. The mocks answer the honest dev-mock
  // states, same pattern as 2FA/monitors: configured:false with the reason
  // (a fake cannot mint a deployment's VAPID keys), and the subscribe write
  // refusing — a mock must not look like a subscription that can receive.
  pushStatus: call(
    () => Promise.resolve({ configured: false, reason: t('api.mock.vapid'), subscriptions: [] }),
    () => http('/push/status')
  ),
  pushPublicKey: call(
    () => Promise.resolve({ configured: false, message: t('api.mock.pushOff') }),
    () => http('/push/public-key')
  ),
  pushSubscribe: call(
    () => Promise.reject(new ApiError(t('api.mock.pushSubscribe'), 501)),
    (body) => http('/push/subscribe', { method: 'POST', body })
  ),
  pushUnsubscribe: call(
    () => Promise.resolve({ ok: true }),
    (id) => http('/push/unsubscribe', { method: 'POST', body: { id } })
  ),
  profile: call(mock.profile, () => http('/profile')),
  saveProfile: call(
    (body) => mock.saveProfile(body),
    (body) => http('/profile', { method: 'PATCH', body })
  ),
  plans: call(mock.plans, () => http('/billing/plans')),
  hostingOptions: call(mock.hostingOptions, () => http('/hosting/options')),
  // /profile does not carry the enrolled contact yet, so this resolves {}
  // instead of rejecting: the emergency-alerts screen uses it only to prefill
  // a form, and one missing field must not blank the whole page.
  contact: call(
    mock.contact,
    () => http('/profile').then((p) => p.contact || {}).catch(() => ({}))
  ),
  setContact: call(
    (body) => mock.setContact(body),
    (body) => http('/contact', { method: 'PATCH', body })
  ),
  alertReadiness: call(mock.alertReadiness, () => http('/alerts/readiness')),
  // حذف حساب — یک‌طرفه و غیرقابل‌بازگشتی. سرور رمز فعلی را می‌خواهد و همهٔ
  // نشست‌ها/اعتبارنامه‌های جفت‌سازی را باطل می‌کند. موکِ حالت توسعه فقط ok
  // برمی‌گرداند و هیچ چیزی حذف نمی‌کند — همان قرارداد بی‌اثرِ revokeSession.
  deleteAccount: call(
    () => Promise.resolve({ ok: true }),
    (password) => http('/account/delete', { method: 'POST', body: { password } })
  ),
  activity: call(() => Promise.resolve({ events: [] }), () => http('/account/activity')),
}

// ---- Per-site management (all proxied through YOUR server) ------
// site() returns a namespaced client; every call carries the siteId
// so YOUR server knows which connector to relay the command to.
export function site(siteId) {
  const p = (path) => `/sites/${siteId}${path}`
  return {
    overview: call(() => mock.siteOverview(siteId), () => http(p('/overview'))),
    incidents: call(() => mock.siteIncidents(siteId), () => http(p('/incidents'))),
    // Closes the alert without touching the site. Named "dismiss" all the way
    // down so nothing in the chain can be read as "fixed".
    dismissIncident: call(
      (eventId) => mock.dismissIncident(siteId, eventId),
      (eventId) => http(p(`/incidents/${eventId}/dismiss`), { method: 'POST', body: {} })
    ),
    updates: call(() => mock.siteUpdates(siteId), () => http(p('/updates'))),
    security: call(() => mock.siteSecurity(siteId), () => http(p('/security'))),
    backups: call(() => mock.siteBackups(siteId), () => http(p('/backups'))),
    settings: call(() => mock.siteSettings(siteId), () => http(p('/settings'))),
    // Auto-update switches. The server refuses to turn any of them off while
    // safe mode is on, and names the ones it refused — so the UI can say why
    // instead of letting a switch silently spring back.
    setUpdatePolicy: call(
      (patch) => mock.setUpdatePolicy(siteId, patch),
      (patch) => http(p('/update-policy'), { method: 'PATCH', body: patch })
    ),
    // How much the assistant may do without asking. Stored server-side, so it
    // governs what the relay will actually run — not just what the panel shows.
    setAuthority: call(
      (level) => mock.setAuthority(siteId, level),
      (level) => http(p('/authority'), { method: 'PATCH', body: { authority: level } })
    ),
    setHosting: call(
      (body) => mock.setHosting(siteId, body),
      (body) => http(p('/hosting'), { method: 'PATCH', body })
    ),
    // Look at the site again from both DigiWP servers (international / Iran).
    // No mock: a fabricated "reachable" would be exactly the green zero we refuse.
    recheckReach: () => http(p('/reach'), { method: 'POST', body: {} }),
    // Owner-only. Disconnects the site until the new key is entered in the plugin.
    reissueConnectionKey: () => http(p('/connection-key'), { method: 'POST', body: { confirm: true } }),
    // A full malware scan. Queued: it walks every file under wp-content.
    startScan: call(
      () => mock.startScan(siteId),
      () => http(p('/scan'), { method: 'POST', body: {} })
    ),
    // Speed. Measuring costs the request it measures, so it queues like
    // everything else; the recipe matching runs on our server so improvements
    // to the rules reach every site without a plugin update.
    measureSpeed: call(
      (body) => mock.measureSpeed(siteId, body),
      (body) => http(p('/perf'), { method: 'POST', body: body || {} })
    ),
    analyseSpeed: call(
      (profile) => mock.analyseSpeed(siteId, profile),
      (profile) => http(p('/perf/analyse'), { method: 'POST', body: { profile } })
    ),
    // Apply updates. Queued and paced one item per pass on the site.
    runUpdates: call(
      (items) => mock.runUpdates(siteId, items),
      (items) => http(p('/updates/run'), { method: 'POST', body: items ? { items } : {} })
    ),
    // Backups. Both writes are queued on the site — a dump or a replay inside
    // a request would hold a PHP worker for minutes.
    backupPreflight: call(
      () => Promise.resolve({
        ok: true,
        free_disk_bytes: 4 * 1024 * 1024 * 1024,
        free_disk_formatted: mockSize(4, 'GB'),
        total_full_bytes: 250 * 1024 * 1024,
        total_full_formatted: mockSize(250, 'MB'),
        total_full_duration: 30,
        can_full_backup: true,
        can_db_backup: true,
        sections: {
          db: { key: 'db', title: t('api.mock.backup.db'), description: t('api.mock.backup.dbDesc'), bytes: 35 * 1024 * 1024, formatted: mockSize(35, 'MB'), duration_sec: 5, required: true },
          plugins: { key: 'plugins', title: t('api.mock.backup.plugins'), description: t('api.mock.backup.pluginsDesc'), bytes: 85 * 1024 * 1024, formatted: mockSize(85, 'MB'), duration_sec: 10, required: false },
          themes: { key: 'themes', title: t('api.mock.backup.themes'), description: t('api.mock.backup.themesDesc'), bytes: 20 * 1024 * 1024, formatted: mockSize(20, 'MB'), duration_sec: 4, required: false },
          uploads: { key: 'uploads', title: t('api.mock.backup.uploads'), description: t('api.mock.backup.uploadsDesc'), bytes: 110 * 1024 * 1024, formatted: mockSize(110, 'MB'), duration_sec: 14, required: false },
        },
      }),
      () => http(p('/backups/preflight'))
    ),
    runBackup: call(
      (body) => mock.runBackup(siteId, body),
      (body) => http(p('/backups'), { method: 'POST', body: body || {} })
    ),
    restoreBackup: call(
      (backupId, body) => mock.restoreBackup(siteId, backupId, body),
      (backupId, body) => http(p(`/backups/${backupId}/restore`), { method: 'POST', body: body || {} })
    ),
    backupPolicy: call(
      () => Promise.resolve({ policy: { destination: 'local', maxDaily: 5, retentionDays: 30, maxStorageMb: 2048, autoPruneOnFull: true } }),
      () => http(p('/backup-policy'))
    ),
    setBackupPolicy: call(
      (body) => Promise.resolve(body),
      (body) => http(p('/backup-policy'), { method: 'PUT', body: body || {} })
    ),
    pruneBackups: call(
      (_body) => Promise.resolve({ ok: true, pruned: 0, freed_bytes: 0 }),
      (body) => http(p('/backups/prune'), { method: 'POST', body: body || {} })
    ),
    // Direct stream download using short-lived signed tokens for native browser
    // downloads directly to disk, avoiding client-side RAM buffering for large archives.
    downloadBackup: async (backupId, what = 'db') => {
      if (USE_MOCK) return mock.downloadBackup(siteId, backupId, what)
      try {
        const tokenRes = await http(p(`/backups/${backupId}/token?what=${what}`))
        if (tokenRes?.downloadUrl) {
          const a = document.createElement('a')
          a.href = tokenRes.downloadUrl
          a.setAttribute('download', '')
          document.body.appendChild(a)
          a.click()
          a.remove()
          return { ok: true }
        }
      } catch {
        // fall back to stream fetch
      }
      const res = await fetch(`${BASE}/sites/${siteId}/backups/${backupId}/download?what=${what}`, {
        headers: getToken() ? { Authorization: `Bearer ${getToken()}` } : {},
      })
      if (!res.ok) {
        const data = await res.json().catch(() => ({}))
        throw new ApiError(data?.message || res.statusText, res.status, data)
      }
      const name = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '')?.[1]
        || `${backupId}.${what === 'files' ? 'zip' : 'sql'}`
      const url = URL.createObjectURL(await res.blob())
      const a = document.createElement('a')
      a.href = url
      a.download = name
      a.click()
      URL.revokeObjectURL(url)
      return { ok: true, name }
    },
    // Conflict hunt. Queued on the site, so this returns a job id in
    // milliseconds rather than holding a connection open while plugins are
    // flipped one group at a time.
    findConflict: call(
      (body) => mock.findConflict(siteId, body),
      (body) => http(p('/conflict'), { method: 'POST', body })
    ),
    job: call(
      (jobId) => mock.jobStatus(siteId, jobId),
      (jobId) => http(p(`/jobs/${jobId}`))
    ),
    // Rescue runs one step at a time. Deliberately not a single "rescue this
    // site" call: each step is separately runnable and separately stoppable,
    // because a rescue that dies halfway and leaves a site part-replaced is
    // worse than one never started.
    incident: call(
      () => ({ available: false, reason: 'host_agent_not_enrolled' }),
      () => http(p('/incident'))
    ),
    startIncident: call(
      () => Promise.reject(new Error('Host agent is not enrolled')),
      (body) => http(p('/incident/start'), { method: 'POST', body })
    ),
    rescue: call(
      (step, body) => mock.rescueStep(siteId, step, body),
      (step, body) => http(p(`/rescue/${step}`), { method: 'POST', body: body || {} })
    ),
    // Team members and invitations for this site.
    team: call(
      () => mock.siteTeam(siteId),
      () => http(p('/team'))
    ),
    inviteMember: call(
      (body) => mock.inviteMember(siteId, body),
      (body) => http(p('/team/invitations'), { method: 'POST', body })
    ),
    revokeInvitation: call(
      (invitationId) => mock.revokeInvitation(siteId, invitationId),
      (invitationId) => http(p(`/team/invitations/${invitationId}`), { method: 'DELETE' })
    ),
    updateMemberRole: call(
      (memberId, role) => mock.updateMemberRole(siteId, memberId, role),
      (memberId, role) => http(p(`/team/members/${memberId}`), { method: 'PATCH', body: { role } })
    ),
    removeMember: call(
      (memberId) => mock.removeMember(siteId, memberId),
      (memberId) => http(p(`/team/members/${memberId}`), { method: 'DELETE' })
    ),
    acceptInvitation: call(
      (token) => mock.acceptInvitation(siteId, token),
      (token) => http('/team/invitations/accept', { method: 'POST', body: { siteId, token } })
    ),
    toolCatalog: (signal) => http(p('/tool-catalog'), { signal }),
    uploadTheme: (file, signal) => http(p('/theme-upload?approved=true'), { method: 'POST', body: file, signal, zip: true }),
    // A guarded action = a command your server relays to the connector.
    // Sensitive actions ALWAYS require approval regardless of authority level.
    runAction: call(
      (action, payload) => mock.runAction(siteId, action, payload),
      (action, payload, signal) => http(p('/actions'), { method: 'POST', body: { action, ...payload }, signal })
    ),
    ask: call(
      (message) => mock.askGuardian(siteId, message),
      (message) => http(p('/assistant'), { method: 'POST', body: { message } })
    ),
    designBuilders: call(
      () => Promise.resolve({ configured:false, paired:false, recommended:null, builders:[] }),
      () => http(p('/design-studio/builders'))
    ),
    designPreview: call(
      () => Promise.reject(new ApiError('Connect a real WordPress site to use Design Studio.',503)),
      (body) => http(p('/design-studio/preview'), {method:'POST',body})
    ),
    designDraft: call(
      () => Promise.reject(new ApiError('Connect a real WordPress site to use Design Studio.',503)),
      (id) => http(p('/design-studio/draft'), {method:'POST',body:{id}})
    ),
    // Assistant persistent conversations
    listConversations: call(
      () => Promise.resolve({ conversations: [] }),
      () => http(p('/conversations'))
    ),
    createConversation: call(
      (title) => Promise.resolve({ id: 'conv-mock', title: title || t('api.mock.newConversation'), status: 'ready', messages: [] }),
      (title) => http(p('/conversations'), { method: 'POST', body: { title } })
    ),
    getConversation: call(
      (convId) => Promise.resolve({ id: convId, title: t('api.mock.conversation'), status: 'ready', messages: [] }),
      (convId) => http(p(`/conversations/${convId}`))
    ),
    updateConversation: call(
      (convId, patch) => Promise.resolve({ id: convId, ...patch }),
      (convId, patch) => http(p(`/conversations/${convId}`), { method: 'PATCH', body: patch })
    ),
    deleteConversation: call(
      (_convId) => Promise.resolve({ ok: true }),
      (convId) => http(p(`/conversations/${convId}`), { method: 'DELETE' })
    ),
    sendConversationMessage: call(
      (convId, message) => Promise.resolve({ id: convId, status: 'ready', messages: [{ sender: 'user', text: message }] }),
      (convId, message, maxToolSteps) => http(p(`/conversations/${convId}/messages`), { method: 'POST', body: { message, maxToolSteps } })
    ),
    // Proposals the assistant made and could not run, still waiting. Read on
    // mount so an approval can arrive later, and from someone who was not in
    // the conversation that produced it.
    pendingProposals: call(
      () => Promise.resolve({ proposals: [] }),
      () => http(p('/proposals'))
    ),
    approveProposal: call(
      () => Promise.resolve({ ok: false, relayed: false }),
      (proposalId) => http(p(`/proposals/${encodeURIComponent(proposalId)}/approve`), { method: 'POST' })
    ),
    rejectProposal: call(
      () => Promise.resolve({ ok: true }),
      (proposalId) => http(p(`/proposals/${encodeURIComponent(proposalId)}/reject`), { method: 'POST' })
    ),
    // Off-site (S3-compatible) backup targets and upload jobs.
    listOffsiteTargets: call(
      () => mock.offsiteTargets(siteId),
      () => http(p('/offsite-backups/targets'))
    ),
    offsiteTargets: call(
      () => mock.offsiteTargets(siteId),
      () => http(p('/offsite-backups/targets'))
    ),
    createOffsiteTarget: call(
      (body) => mock.createOffsiteTarget(siteId, body),
      (body) => http(p('/offsite-backups/targets'), { method: 'POST', body })
    ),
    updateOffsiteTarget: call(
      (targetId, body) => mock.updateOffsiteTarget(siteId, targetId, body),
      (targetId, body) => http(p(`/offsite-backups/targets/${targetId}`), { method: 'PATCH', body })
    ),
    deleteOffsiteTarget: call(
      (targetId) => mock.deleteOffsiteTarget(siteId, targetId),
      (targetId) => http(p(`/offsite-backups/targets/${targetId}`), { method: 'DELETE' })
    ),
    listOffsiteJobs: call(
      (params) => mock.offsiteJobs(siteId, typeof params === 'string' ? params : params?.targetId),
      (params) => http(p(`/offsite-backups/jobs${params ? (typeof params === 'string' ? `?targetId=${encodeURIComponent(params)}` : '?' + new URLSearchParams(params)) : ''}`))
    ),
    offsiteJobs: call(
      (targetId) => mock.offsiteJobs(siteId, targetId),
      (targetId) => http(p(`/offsite-backups/jobs${targetId ? `?targetId=${encodeURIComponent(targetId)}` : ''}`))
    ),
    syncOffsite: call(
      (body) => mock.runOffsiteBackup(siteId, body?.targetId),
      (body) => http(p('/offsite-backups/jobs'), { method: 'POST', body: body || {} })
    ),
    runOffsiteBackup: call(
      (targetId) => mock.runOffsiteBackup(siteId, targetId),
      (targetId) => http(p('/offsite-backups/jobs'), { method: 'POST', body: { targetId } })
    ),
    // Uptime monitors — "HTTP reachability check, not a user/payment journey". The mocks
    // answer the honest dev-mock states: an empty list carrying the scope
    // label (no invented readings), and create/update/check refusing with 501
    // because a fake cannot verify a real URL. Same pattern as the 2FA mocks.
    listMonitors: call(
      () => Promise.resolve({
        monitors: [],
        availability: { scope: t('api.mock.monitorScope'), days7: { measured: false, percent: null, incidents: null, checks: 0 }, days30: { measured: false, percent: null, incidents: null, checks: 0 } },
        scope: t('api.mock.monitorScope'),
        limit: 10,
      }),
      () => http(p('/monitors'))
    ),
    createMonitor: call(
      () => Promise.reject(new ApiError(t('api.mock.monitors'), 501)),
      (body) => http(p('/monitors'), { method: 'POST', body })
    ),
    updateMonitor: call(
      () => Promise.reject(new ApiError(t('api.mock.monitors'), 501)),
      (monitorId, body) => http(p(`/monitors/${encodeURIComponent(monitorId)}`), { method: 'PATCH', body })
    ),
    deleteMonitor: call(
      () => Promise.resolve({ ok: true }),
      (monitorId) => http(p(`/monitors/${encodeURIComponent(monitorId)}`), { method: 'DELETE' })
    ),
    checkMonitor: call(
      () => Promise.reject(new ApiError(t('api.mock.monitorCheck'), 501)),
      (monitorId) => http(p(`/monitors/${encodeURIComponent(monitorId)}/check`), { method: 'POST', body: {} })
    ),
    listMonitorResults: call(
      () => Promise.resolve({ results: [] }),
      (monitorId, limit) => http(p(`/monitors/${encodeURIComponent(monitorId)}/results${limit ? `?limit=${encodeURIComponent(limit)}` : ''}`))
    ),
  }
}

// ---- Admin panel (operator only) --------------------------------
// Accepting by token alone: the /invite page knows no site id.
export const team = {
  acceptInvitation: call(
    () => Promise.reject(new ApiError('', 503)),
    (token) => http('/team/invitations/accept', { method: 'POST', body: { token } })
  ),
}

export const admin = {
  stats: call(() => Promise.resolve({ users: 0, sites: 0, pairedSites: 0, openIncidents: 0, events24h: 0, events7d: 0 }), () => http('/admin/stats')),
  users: call(
    () => Promise.resolve({ users: [], total: 0, limit: 50, offset: 0 }),
    (params) => http(`/admin/users?${params ? new URLSearchParams(params) : ''}`)
  ),
  user: call(
    () => Promise.resolve({ user: null, sites: [] }),
    (id) => http(`/admin/users/${id}`)
  ),
  setUserRole: call(
    (id, role) => Promise.resolve({ id, role }),
    (id, role) => http(`/admin/users/${id}/role`, { method: 'PATCH', body: { role } })
  ),
  // Manual activation (bank transfer, pilot customer): a paid period on a plan.
  grantSubscription: call(
    () => Promise.reject(Object.assign(new Error('Not available in development data.'), { status: 501 })),
    (id, plan, days) => http(`/admin/users/${id}/subscription`, { method: 'POST', body: { plan, days } })
  ),
  events: call(
    () => Promise.resolve({ events: [], total: 0, limit: 50, offset: 0 }),
    (params) => http(`/admin/events?${params ? new URLSearchParams(params) : ''}`)
  ),
  event: call(
    () => Promise.resolve({}),
    (id) => http(`/admin/events/${id}`)
  ),
}

export const isMock = USE_MOCK
