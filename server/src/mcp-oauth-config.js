import { config } from './config.js'
export const SCOPE = 'mcp'
export function oauthConfig() {
  try {
    const api = new URL(config.publicBaseUrl)
    const panel = new URL(config.publicPanelUrl)
    if (api.protocol !== 'https:' || panel.protocol !== 'https:' ||
        api.username || api.password || api.search || api.hash ||
        panel.username || panel.password || panel.search || panel.hash || panel.pathname !== '/') return null
    const base = api.href.replace(/\/$/, '')
    const resources = [...new Set([base + '/mcp', panel.origin + '/api/mcp'])]
    return { issuer: api.origin, base, panel: panel.origin, resources }
  } catch { return null }
}
export function resourceFor(req) {
  const c = oauthConfig()
  if (!c) return null
  const host = String(req.get('host') || '').toLowerCase()
  return c.resources.find(r => new URL(r).host.toLowerCase() === host) || null
}
export function resourceMetadataUrl(resource) {
  const u = new URL(resource)
  return u.origin + '/.well-known/oauth-protected-resource' + u.pathname
}
export function oauthChallenge(req) {
  const resource = resourceFor(req)
  return resource
    ? 'Bearer realm="digiwp-hub", resource_metadata="' + resourceMetadataUrl(resource) + '", scope="' + SCOPE + '"'
    : 'Bearer realm="digiwp-hub"'
}
