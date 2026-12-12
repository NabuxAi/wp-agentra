// Host-managed rescue control. The agent address and site enrollment come only
// from an operator-provisioned file, never from a browser or a site connector.
import { readFileSync } from 'node:fs'

function clientConfig(path = process.env.DIGIWP_INCIDENT_CONFIG || '/app/incident-agent.json') {
  try {
    const c = JSON.parse(readFileSync(path, 'utf8'))
    const u = new URL(c.url)
    const [a,b] = u.hostname.split('.').map(Number)
    const privateIp = /^(\d{1,3}\.){3}\d{1,3}$/.test(u.hostname) &&
      (a === 10 || a === 172 && b >= 16 && b <= 31 || a === 192 && b === 168)
    if (u.protocol !== 'http:' || !privateIp || u.username || u.password || u.port !== '18787' ||
      u.pathname !== '/' || u.search || u.hash || typeof c.token !== 'string' || c.token.length < 48) return null
    if (!c.sites || typeof c.sites !== 'object') return null
    return c
  } catch { return null }
}

export function enrolledSite(site, config) {
  if (!site?.paired || !site.id || !site.url || !config?.sites) return null
  if (!Object.hasOwn(config.sites, String(site.id))) return null
  try {
    const u = new URL(site.url)
    if (!['http:', 'https:'].includes(u.protocol) || u.username || u.password) return null
    const host = u.hostname.toLowerCase().replace(/\.$/, '')
    if (config.sites[String(site.id)] !== host || !/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/.test(host) ||
        !/^[A-Za-z0-9_-]{1,100}$/.test(String(site.id))) return null
    return { host, siteId: String(site.id) }
  } catch { return null }
}

export async function callIncidentAgent(site, { start = false, confirm = false, config = clientConfig(), fetcher = fetch } = {}) {
  const enrollment = enrolledSite(site, config)
  if (!enrollment) return { available: false, reason: 'host_agent_not_enrolled' }
  if (start && confirm !== true) return { available: true, error: 'explicit_confirmation_required', status: 400 }
  const path = '/v1/site/' + encodeURIComponent(enrollment.host) + '/' + encodeURIComponent(enrollment.siteId) + (start ? '/start' : '')
  try {
    const response = await fetcher(new URL(path, config.url), {
      method: start ? 'POST' : 'GET',
      headers: { Authorization: 'Bearer ' + config.token, ...(start ? { 'Content-Type': 'application/json' } : {}) },
      ...(start ? { body: JSON.stringify({ confirm: true }) } : {}),
      redirect: 'error', signal: AbortSignal.timeout(10000),
    })
    const body = await response.json()
    if (!response.ok) return { available: true, error: typeof body?.error === 'string' ? body.error : 'agent_error', status: response.status }
    return { available: true, ...body }
  } catch { return { available: true, error: 'host_agent_unreachable', status: 503 } }
}

