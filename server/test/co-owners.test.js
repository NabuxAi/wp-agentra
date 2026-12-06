// Site co-owners ("مالک / شریک"): a team member with the role 'owner'.
//
// Pinned here:
//   - the primary owner (sites.user_id) can invite a co-owner; once accepted,
//     the co-owner sees the site as an owner, passes the owner-only routes
//     (authority level, team management) and can mint a site-scoped MCP
//     file-edit token, which before needed the primary owner;
//   - only the primary owner grants, changes or removes the owner role; a
//     co-owner still manages admins and viewers;
//   - an admin stays an admin: the owner-only gates still answer 403.
//
// Everything runs over real HTTP against createApp() with real PostgreSQL.
import test from 'node:test'
import assert from 'node:assert/strict'
import crypto from 'node:crypto'

const dsn = process.env.CB_TEST_DATABASE_URL

if (!dsn) {
  test('site co-owners (skipped: set CB_TEST_DATABASE_URL)', { skip: true }, () => {})
} else {
  // Own schema: the runner executes test files in parallel and every
  // database-touching file here creates the same table names.
  const TEST_SCHEMA = 'test_co_owners'
  process.env.DATABASE_URL =
    dsn + (dsn.includes('?') ? '&' : '?') +
    'options=' + encodeURIComponent(`-c search_path=${TEST_SCHEMA}`)
  process.env.AUTH_SECRET = 'a-test-secret-of-more-than-32-characters'

  const { pool, query, init } = await import('../src/db.js')
  await query(`CREATE SCHEMA IF NOT EXISTS ${TEST_SCHEMA}`)
  await init()

  const { createApp } = await import('../src/index.js')
  const { _reset: resetRateLimit } = await import('../src/security/ratelimit.js')

  const app = createApp()
  const server = app.listen(0)
  await new Promise((r) => server.once('listening', r))
  const API = `http://127.0.0.1:${server.address().port}/v1`

  const FA = '۰۱۲۳۴۵۶۷۸۹'
  async function solveCaptcha() {
    const res = await fetch(`${API}/auth/captcha`)
    const body = await res.json()
    const ascii = body.question.replace(/[۰-۹]/g, (d) => String(FA.indexOf(d)))
    const [, x, op, y] = /(\d+)\s*([+−×])\s*(\d+)/.exec(ascii)
    const answer = op === '+' ? +x + +y : op === '−' ? +x - +y : +x * +y
    return { captchaId: body.id, captchaAnswer: String(answer) }
  }

  const authHeaders = (auth) => (auth ? { authorization: auth.authorization || auth } : {})

  async function request(method, path, body, auth) {
    const res = await fetch(API + path, {
      method,
      // Persian on purpose: these tests pin the reviewed Persian wording.
      headers: { 'Content-Type': 'application/json', 'Accept-Language': 'fa', ...authHeaders(auth) },
      body: body != null ? JSON.stringify(body) : undefined,
    })
    const data = await res.json().catch(() => ({}))
    return { status: res.status, body: data }
  }
  const post = (path, body, auth) => request('POST', path, body, auth)
  const patch = (path, body, auth) => request('PATCH', path, body, auth)
  const get = (path, auth) => request('GET', path, null, auth)

  // Registration is capped at 5/hour/IP and this file signs up a dozen-plus
  // accounts from 127.0.0.1; the limiter has its own tests. Reset per test so
  // a 429 never masquerades as a permission answer.
  test.beforeEach(() => { resetRateLimit() })

  /** Register; optionally carrying a team-invite token in the same request. */
  async function registerUser(email, inviteToken) {
    const { status, body } = await post('/auth/register', {
      name: 'Team Roles Test',
      email,
      password: 'a-strong-password-123',
      ...(await solveCaptcha()),
      ...(inviteToken ? { inviteToken } : {}),
    })
    assert.equal(status, 201, `register failed for ${email}: ${JSON.stringify(body)}`)
    return {
      authorization: `Bearer ${body.token}`,
      userId: body.user.id,
      email,
      invite: body.invite ?? null,
    }
  }

  async function createSite(auth, name) {
    const { status, body } = await post('/sites', { name, title: 'Team Roles Site' }, auth)
    assert.equal(status, 201, `createSite failed: ${JSON.stringify(body)}`)
    return body
  }

  async function invite(ownerAuth, siteId, email, role) {
    const { status, body } = await post(`/sites/${siteId}/team/invitations`, { email, role }, ownerAuth)
    assert.equal(status, 201, `invite failed: ${JSON.stringify(body)}`)
    return body.raw
  }

  /** Add an existing user as a member through the signed-in accept endpoint. */
  async function addMember(ownerAuth, siteId, memberAuth, role = 'viewer') {
    const raw = await invite(ownerAuth, siteId, memberAuth.email, role)
    const { status, body } = await post('/team/invitations/accept', { siteId, token: raw }, memberAuth)
    assert.equal(status, 201, `accept failed: ${JSON.stringify(body)}`)
    return body
  }


  const del = (path, auth) => request('DELETE', path, null, auth)
  const uid = () => crypto.randomUUID().slice(0, 8)

  async function setup() {
    const owner = await registerUser(`co-owner-primary-${uid()}@test.local`)
    const partner = await registerUser(`co-owner-partner-${uid()}@test.local`)
    const site = await createSite(owner, `co-${uid()}.ir`)
    const member = await addMember(owner, site.id, partner, 'owner')
    return { owner, partner, site, member }
  }

  test('the primary owner invites a co-owner who then owns the site', async () => {
    const { owner, partner, site, member } = await setup()
    assert.equal(member.role, 'owner')

    const mine = await get('/sites', partner)
    assert.equal(mine.status, 200)
    const row = (Array.isArray(mine.body) ? mine.body : mine.body.sites).find((s) => s.id === site.id)
    assert.equal(row?.role, 'owner')

    const authority = await patch(`/sites/${site.id}/authority`, { authority: 'report' }, partner)
    assert.equal(authority.status, 200, JSON.stringify(authority.body))

    const team = await get(`/sites/${site.id}/team`, partner)
    assert.equal(team.status, 200, JSON.stringify(team.body))
    assert.equal(team.body.owner.userId, owner.userId)
    assert.equal(team.body.viewer.isPrimaryOwner, false)
    assert.ok(team.body.members.some((m) => m.userId === partner.userId && m.role === 'owner'))

    const ownerView = await get(`/sites/${site.id}/team`, owner)
    assert.equal(ownerView.body.viewer.isPrimaryOwner, true)
    assert.ok(!ownerView.body.members.some((m) => m.userId === owner.userId), 'primary owner is not listed as a member')

    const token = await post('/account/mcp-tokens', {
      name: 'co-owner', fileEdit: { siteId: site.id, paths: ['plugins/example/main.php'] },
    }, partner)
    assert.equal(token.status, 201, JSON.stringify(token.body))
    assert.equal(token.body.record.siteScope, site.id)
  })

  test('only the primary owner grants or removes the owner role', async () => {
    const { owner, partner, site, member } = await setup()
    const third = await registerUser(`co-owner-third-${uid()}@test.local`)

    const asOwner = await post(`/sites/${site.id}/team/invitations`, { email: third.email, role: 'owner' }, partner)
    assert.equal(asOwner.status, 403)
    assert.equal(asOwner.body.message, 'فقط مالک اصلی سایت می‌تواند نقش مالک را بدهد یا بگیرد.')

    const asAdmin = await post(`/sites/${site.id}/team/invitations`, { email: third.email, role: 'admin' }, partner)
    assert.equal(asAdmin.status, 201, JSON.stringify(asAdmin.body))
    const accepted = await post('/team/invitations/accept', { siteId: site.id, token: asAdmin.body.raw }, third)
    assert.equal(accepted.status, 201, JSON.stringify(accepted.body))

    // A co-owner manages admins and viewers…
    const demoteAdmin = await patch(`/sites/${site.id}/team/members/${accepted.body.id}`, { role: 'viewer' }, partner)
    assert.equal(demoteAdmin.status, 200, JSON.stringify(demoteAdmin.body))
    // …but cannot promote to owner, nor change or remove an owner.
    const promote = await patch(`/sites/${site.id}/team/members/${accepted.body.id}`, { role: 'owner' }, partner)
    assert.equal(promote.status, 403)
    const demoteSelf = await patch(`/sites/${site.id}/team/members/${member.id}`, { role: 'viewer' }, partner)
    assert.equal(demoteSelf.status, 403)
    const removeOwner = await del(`/sites/${site.id}/team/members/${member.id}`, partner)
    assert.equal(removeOwner.status, 403)

    // The primary owner can.
    const demoted = await patch(`/sites/${site.id}/team/members/${member.id}`, { role: 'admin' }, owner)
    assert.equal(demoted.status, 200, JSON.stringify(demoted.body))
    assert.equal(demoted.body.role, 'admin')
    const blocked = await patch(`/sites/${site.id}/authority`, { authority: 'report' }, partner)
    assert.equal(blocked.status, 403)
    const team = await get(`/sites/${site.id}/team`, partner)
    assert.equal(team.status, 403)

    const promoted = await patch(`/sites/${site.id}/team/members/${member.id}`, { role: 'owner' }, owner)
    assert.equal(promoted.status, 200)
    const removed = await del(`/sites/${site.id}/team/members/${member.id}`, owner)
    assert.equal(removed.status, 200)
    const gone = await get(`/sites/${site.id}/team`, partner)
    assert.equal(gone.status, 403)
  })

  test('an admin is not an owner: owner-only routes and MCP grants still refuse', async () => {
    const owner = await registerUser(`co-owner-a-${uid()}@test.local`)
    const admin = await registerUser(`co-owner-admin-${uid()}@test.local`)
    const site = await createSite(owner, `co-admin-${uid()}.ir`)
    await addMember(owner, site.id, admin, 'admin')
    assert.equal((await patch(`/sites/${site.id}/authority`, { authority: 'report' }, admin)).status, 403)
    assert.equal((await get(`/sites/${site.id}/team`, admin)).status, 403)
    const token = await post('/account/mcp-tokens', {
      name: 'admin', fileEdit: { siteId: site.id, paths: ['plugins/example/main.php'] },
    }, admin)
    assert.equal(token.status, 404)
    // The primary owner cannot be invited onto their own site.
    const self = await post(`/sites/${site.id}/team/invitations`, { email: owner.email, role: 'owner' }, owner)
    assert.equal(self.status, 409)
  })

  test.after(async () => {
    server.close()
    await pool.end()
  })
}
