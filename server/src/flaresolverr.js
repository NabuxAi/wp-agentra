// ============================================================
// FlareSolverr proxy client & Cloudflare challenge solver.
//
// When managed WordPress sites sit behind Cloudflare anti-bot
// protection or DDoS mitigation, standard HTTP requests may be
// greeted with 403 / 503 challenge pages ("Just a moment...",
// Turnstile, cf-mitigated: challenge).
//
// This module provides:
// 1. Detection of Cloudflare challenge responses.
// 2. Client for FlareSolverr (v1 API: request.get, request.post,
//    sessions.create, sessions.destroy, sessions.list).
// 3. In-memory clearance cache: stores valid cf_clearance
//    cookies and User-Agent per host/origin, avoiding
//    repetitive solver calls when clearance is already active.
// 4. Safe address validation: the host is resolved and checked with
//    publicAddress() before it is handed to the solver, which sits inside our
//    network and could otherwise be pointed at loopback or private ranges.
//
// The solver takes no request headers (request.get has no such parameter), so
// it can never carry a signed connector request. It opens the way; the caller
// then sends its own request with the clearance cookie and matching User-Agent.
// The cookie is bound to the solver's IP, so the solver must leave from the
// same address as this server.
// ============================================================

import { lookup } from 'node:dns/promises'
import { config } from './config.js'
import { publicAddress } from './site-address.js'

let fetchOverride = null
let configOverride = null
let resolveOverride = null

/** Test seam to inject a fake fetch for FlareSolverr calls. */
export function _setFetchForTests(fn) {
  fetchOverride = fn
}

/** Test seam to override config for FlareSolverr tests. */
export function _setConfigForTests(cfg) {
  configOverride = cfg
}

/** Test seam to answer DNS lookups made before a solve. */
export function _setResolveForTests(fn) {
  resolveOverride = fn
}

function getActiveConfig() {
  return configOverride || config
}

const clearanceCache = new Map()
const activeSessions = new Map()
const MAX_CACHE_ENTRIES = 500

function pruneCache() {
  const now = Date.now()
  for (const [k, v] of clearanceCache.entries()) {
    if (now >= v.expiresAt) clearanceCache.delete(k)
  }
  if (clearanceCache.size > MAX_CACHE_ENTRIES) {
    const excess = clearanceCache.size - MAX_CACHE_ENTRIES
    let count = 0
    for (const k of clearanceCache.keys()) {
      clearanceCache.delete(k)
      count++
      if (count >= excess) break
    }
  }
}

/** Test seam to clear the clearance cache and recorded sessions. */
export function _clearCacheForTests() {
  clearanceCache.clear()
  activeSessions.clear()
}

/** Whether FlareSolverr URL is configured in the environment. */
export function isConfigured() {
  return Boolean(getActiveConfig()?.flaresolverr?.url)
}

/** Normalize FlareSolverr API endpoint (ensures /v1 suffix). */
export function getEndpoint() {
  const trimmed = String(getActiveConfig()?.flaresolverr?.url || '').trim().replace(/\/+$/, '')
  if (!trimmed) return ''
  return trimmed.endsWith('/v1') ? trimmed : `${trimmed}/v1`
}

/** Refuse anything that is not a public http(s) address, by DNS answer and not only by name. */
async function assertPublicDestination(url) {
  try {
    await publicAddress(new URL(url), resolveOverride || lookup, AbortSignal.timeout(5000))
  } catch (e) {
    if (e?.i18n) throw new FlareSolverrError('Refusing to proxy private destination through FlareSolverr', 400, 'private_destination_refused')
    throw new FlareSolverrError(`Destination could not be resolved: ${e.message}`, 502, 'unresolvable_destination')
  }
}

function getHeader(headers, name) {
  if (!headers) return null
  if (typeof headers.get === 'function') return headers.get(name)
  const lower = name.toLowerCase()
  for (const [k, v] of Object.entries(headers)) {
    if (k.toLowerCase() === lower) return Array.isArray(v) ? v.join(', ') : String(v)
  }
  return null
}

/**
 * Cloudflare's own statement that it answered with a challenge instead of
 * passing the request on. The only marker strong enough to repeat a write on.
 */
export const isMitigated = (headers) => (getHeader(headers, 'cf-mitigated') || '').toLowerCase() === 'challenge'

// Found only on the challenge and block pages themselves.
const PAGE_MARKERS = /Just a moment\.\.\.|cf-browser-verification|cf[-_]chl[-_]|Attention Required! \| Cloudflare/i
// Also found on ordinary pages: a login form with a Turnstile widget, or the
// script Cloudflare injects for bot scoring. They count only with an error status.
const WEAK_MARKERS = /challenge-platform|turnstile|challenges\.cloudflare\.com|Checking your browser|Enable JavaScript and cookies/i

/**
 * Is this response a Cloudflare anti-bot challenge rather than the site's answer?
 * A JSON body is always the site's answer: a tool result may quote page source
 * that contains every one of these markers.
 */
export function isCloudflareChallenge({ status, headers, body = '' } = {}) {
  if (isMitigated(headers)) return true
  if (/json/i.test(getHeader(headers, 'content-type') || '')) return false
  if (PAGE_MARKERS.test(body)) return true
  return [403, 429, 503].includes(status) && WEAK_MARKERS.test(body)
}

const SAMPLE_BYTES = 64 * 1024

/** isCloudflareChallenge for a fetch Response. Reads a bounded copy, so the caller can still read the body. */
export async function isChallengeResponse(res) {
  if (isMitigated(res.headers)) return true
  const fromCloudflare = /cloudflare/i.test(res.headers.get('server') || '') || res.headers.has('cf-ray')
  if (!fromCloudflare || !res.body || !/html/i.test(res.headers.get('content-type') || '')) return false
  const reader = res.clone().body.getReader()
  const chunks = []
  let size = 0
  try {
    while (size < SAMPLE_BYTES) {
      const { done, value } = await reader.read()
      if (done) break
      chunks.push(Buffer.from(value))
      size += value.length
    }
  } catch {
    return false
  } finally {
    // Not awaited: cancelling one copy settles only when the other one is done.
    reader.cancel().catch(() => {})
  }
  return isCloudflareChallenge({ status: res.status, headers: res.headers, body: Buffer.concat(chunks).toString('utf8') })
}

function normalizeKey(urlStr) {
  try {
    const u = new URL(urlStr)
    return u.origin.toLowerCase()
  } catch {
    return String(urlStr).toLowerCase()
  }
}

function calculateClearanceExpires(cookies, defaultTtlMs = 2 * 60 * 60 * 1000) {
  if (Array.isArray(cookies)) {
    // Specifically respect cf_clearance cookie expiry
    const cf = cookies.find((c) => c && c.name === 'cf_clearance')
    if (cf && typeof cf.expires === 'number' && cf.expires > 0) {
      return cf.expires > 1e11 ? cf.expires : cf.expires * 1000
    }
    const cfBm = cookies.find((c) => c && (c.name === '__cf_bm' || c.name?.startsWith('cf_')))
    if (cfBm && typeof cfBm.expires === 'number' && cfBm.expires > 0) {
      return cfBm.expires > 1e11 ? cfBm.expires : cfBm.expires * 1000
    }
  }
  return Date.now() + defaultTtlMs
}

/**
 * Cache clearance cookies and User-Agent returned by FlareSolverr.
 */
export function saveClearance(url, cookies = [], userAgent = '', session = null) {
  if (!url) return null
  if (clearanceCache.size >= MAX_CACHE_ENTRIES) pruneCache()

  const key = normalizeKey(url)
  const cookieString = Array.isArray(cookies)
    ? cookies.filter((c) => c && c.name && c.value != null).map((c) => `${c.name}=${c.value}`).join('; ')
    : ''
  const expiresAt = calculateClearanceExpires(cookies)
  const entry = {
    key,
    cookies,
    cookieString,
    userAgent: userAgent || '',
    session: session || null,
    expiresAt,
    savedAt: Date.now(),
  }
  clearanceCache.set(key, entry)
  try {
    const u = new URL(url)
    clearanceCache.set(u.hostname.toLowerCase(), entry)
  } catch { /* ignore */ }
  return entry
}

/**
 * Look up active, unexpired clearance for a URL or domain.
 */
export function getClearance(url) {
  if (!url) return null
  const key = normalizeKey(url)
  let entry = clearanceCache.get(key)
  if (!entry) {
    try {
      const u = new URL(url)
      entry = clearanceCache.get(u.hostname.toLowerCase())
    } catch { /* ignore */ }
  }
  if (!entry) return null
  if (Date.now() >= entry.expiresAt) {
    clearClearance(url)
    return null
  }
  return entry
}

/**
 * Returns Cookie and User-Agent headers if active clearance is cached.
 */
export function getClearanceHeaders(url) {
  const clearance = getClearance(url)
  if (!clearance) return {}
  const headers = {}
  if (clearance.cookieString) headers['Cookie'] = clearance.cookieString
  if (clearance.userAgent) headers['User-Agent'] = clearance.userAgent
  return headers
}

/**
 * Remove cached clearance for a URL/hostname.
 */
export function clearClearance(url) {
  if (!url) return
  const key = normalizeKey(url)
  clearanceCache.delete(key)
  try {
    const u = new URL(url)
    clearanceCache.delete(u.hostname.toLowerCase())
  } catch { /* ignore */ }
}

function unescapeHtml(str) {
  return str.replace(/&(?:amp|lt|gt|quot|#39|#039);/g, (entity) => {
    switch (entity) {
      case '&quot;': return '"'
      case '&lt;': return '<'
      case '&gt;': return '>'
      case '&#39;':
      case '&#039;': return "'"
      case '&amp;': return '&'
      default: return entity
    }
  })
}

/**
 * Extract JSON object from FlareSolverr's solution response string,
 * handling raw JSON, Chrome DOM wrapping (<pre>{...}</pre>), and HTML wrappers
 * without stripping HTML tags from JSON string values.
 */
export function extractJsonFromSolutionResponse(responseStr) {
  if (!responseStr || typeof responseStr !== 'string') return null
  const trimmed = responseStr.trim()
  try {
    return JSON.parse(trimmed)
  } catch { /* proceed */ }

  const preMatch = trimmed.match(/<pre[^>]*>([\s\S]*?)<\/pre>/i)
  if (preMatch && preMatch[1]) {
    try {
      return JSON.parse(unescapeHtml(preMatch[1].trim()))
    } catch { /* proceed */ }
    try {
      return JSON.parse(preMatch[1].trim())
    } catch { /* proceed */ }
  }

  const startIdx = trimmed.search(/[{\[]/)
  const endIdx = Math.max(trimmed.lastIndexOf('}'), trimmed.lastIndexOf(']'))
  if (startIdx !== -1 && endIdx > startIdx) {
    const candidate = trimmed.slice(startIdx, endIdx + 1)
    try {
      return JSON.parse(candidate)
    } catch { /* proceed */ }
    try {
      return JSON.parse(unescapeHtml(candidate))
    } catch { /* proceed */ }
  }

  return null
}

/**
 * Solve a Cloudflare challenge through FlareSolverr.
 */
export async function solve({
  url,
  method = 'GET',
  postData = null,
  session = null,
  maxTimeout = null,
} = {}) {
  if (!isConfigured()) {
    throw new FlareSolverrError('FlareSolverr is not configured', 503, 'not_configured')
  }
  if (!url || typeof url !== 'string') {
    throw new FlareSolverrError('A valid URL is required', 400, 'invalid_url')
  }
  await assertPublicDestination(url)

  const endpoint = getEndpoint()
  const cfg = getActiveConfig()
  const timeout = maxTimeout || cfg?.flaresolverr?.maxTimeout || 30000

  const cmd = method.toUpperCase() === 'POST' ? 'request.post' : 'request.get'
  const payload = {
    cmd,
    url,
    maxTimeout: timeout,
    ...(session ? { session } : {}),
    ...(postData ? { postData: typeof postData === 'string' ? postData : String(postData) } : {}),
  }

  const fetchFn = fetchOverride || globalThis.fetch
  let res
  try {
    res = await fetchFn(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(timeout + 5000),
    })
  } catch (e) {
    throw new FlareSolverrError(`FlareSolverr request failed: ${e.message}`, 502, 'gateway_error')
  }

  const raw = await res.text().catch(() => '')
  let data
  try {
    data = JSON.parse(raw)
  } catch {
    throw new FlareSolverrError(`FlareSolverr returned non-JSON response (${res.status})`, 502, 'invalid_response')
  }

  if (data.status !== 'ok') {
    throw new FlareSolverrError(data.message || 'FlareSolverr challenge solving failed', 502, 'solve_failed')
  }

  const sol = data.solution || {}
  const cookies = Array.isArray(sol.cookies) ? sol.cookies : []
  const userAgent = sol.userAgent || ''
  if (cookies.length && userAgent) {
    saveClearance(url, cookies, userAgent, session)
  }

  const extracted = extractJsonFromSolutionResponse(sol.response)
  return {
    ok: sol.status >= 200 && sol.status < 300,
    status: sol.status || 200,
    headers: sol.headers || {},
    cookies,
    userAgent,
    body: sol.response || '',
    data: extracted,
    solution: sol,
  }
}

/**
 * For a plain unsigned GET: when `res` is a challenge page, the answer the
 * solver's browser got instead. Null when nothing was challenged or solved,
 * and the caller goes on with `res`.
 */
export async function solveChallenge(url, res, maxTimeout) {
  if (!isConfigured() || !(await isChallengeResponse(res))) return null
  try {
    const { ok, status, body, solution } = await solve({ url, maxTimeout })
    return { ok, status, body, url: solution.url || url }
  } catch {
    return null
  }
}

/** Create a persistent FlareSolverr browser session. */
export async function createSession(sessionId = null) {
  if (!isConfigured()) throw new FlareSolverrError('FlareSolverr is not configured', 503, 'not_configured')
  const endpoint = getEndpoint()
  const payload = { cmd: 'sessions.create', ...(sessionId ? { session: sessionId } : {}) }
  const fetchFn = fetchOverride || globalThis.fetch
  const res = await fetchFn(endpoint, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
    signal: AbortSignal.timeout(15000),
  })
  const data = await res.json().catch(() => ({}))
  if (data.status !== 'ok') throw new FlareSolverrError(data.message || 'sessions.create failed', 502, 'session_create_failed')
  const sid = data.session || sessionId
  activeSessions.set(sid, { id: sid, createdAt: Date.now() })
  return sid
}

/** Destroy a persistent FlareSolverr browser session. */
export async function destroySession(sessionId) {
  if (!isConfigured()) throw new FlareSolverrError('FlareSolverr is not configured', 503, 'not_configured')
  const endpoint = getEndpoint()
  const payload = { cmd: 'sessions.destroy', session: sessionId }
  const fetchFn = fetchOverride || globalThis.fetch
  const res = await fetchFn(endpoint, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
    signal: AbortSignal.timeout(15000),
  })
  const data = await res.json().catch(() => ({}))
  activeSessions.delete(sessionId)
  return data.status === 'ok'
}

/** List all active sessions in FlareSolverr. */
export async function listSessions() {
  if (!isConfigured()) throw new FlareSolverrError('FlareSolverr is not configured', 503, 'not_configured')
  const endpoint = getEndpoint()
  const payload = { cmd: 'sessions.list' }
  const fetchFn = fetchOverride || globalThis.fetch
  const res = await fetchFn(endpoint, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
    signal: AbortSignal.timeout(15000),
  })
  const data = await res.json().catch(() => ({}))
  if (data.status !== 'ok') throw new FlareSolverrError(data.message || 'sessions.list failed', 502, 'session_list_failed')
  return data.sessions || []
}

/** Check connectivity and operational status of FlareSolverr. */
export async function getStatus() {
  if (!isConfigured()) {
    return { configured: false, url: null }
  }
  const endpoint = getEndpoint()
  const fetchFn = fetchOverride || globalThis.fetch
  try {
    const res = await fetchFn(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ cmd: 'sessions.list' }),
      signal: AbortSignal.timeout(5000),
    })
    const data = await res.json().catch(() => ({}))
    return {
      configured: true,
      url: getActiveConfig()?.flaresolverr?.url || '',
      live: res.ok && data?.status === 'ok',
      version: data?.version || null,
      sessions: data?.sessions || [],
    }
  } catch (e) {
    return {
      configured: true,
      url: getActiveConfig()?.flaresolverr?.url || '',
      live: false,
      error: e.message,
    }
  }
}

export class FlareSolverrError extends Error {
  constructor(message, status = 502, code = 'flaresolverr_error') {
    super(message)
    this.name = 'FlareSolverrError'
    this.status = status
    this.code = code
  }
}
