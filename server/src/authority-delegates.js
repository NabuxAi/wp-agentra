import { readFileSync } from 'node:fs'
// Deployment-scoped administrator delegations. Active admin membership is
// still required, and the store checks it atomically when changing authority.
let grants = []
try {
  const data = JSON.parse(readFileSync(new URL('./authority-delegates.json', import.meta.url), 'utf8'))
  if (Array.isArray(data)) grants = data
} catch { /* fail closed */ }
export function isAuthorityDelegate(siteId, userId) {
  return grants.some(g => g.site_id === siteId && g.user_id === userId)
}
export function canManageAuthority(siteId, userId, role) {
  return role === 'owner' || (role === 'admin' && isAuthorityDelegate(siteId, userId))
}
