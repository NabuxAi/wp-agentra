// Checkout through NabuPay (pay.nabuxai.ir), end to end over real HTTP with
// real PostgreSQL. NabuPay is a fake behind the client's fetch seam.
//
// What is pinned: NabuPay hands our callback to the bank, and the bank returns
// the payer with its own fields only. The callback therefore carries our
// invoice id, and the return forwards the bank's fields to NabuPay's verify,
// which asks the bank. Only NabuPay's "paid" for the same invoice and amount
// activates the plan, once, however many returns and webhooks arrive.
import test from 'node:test'
import assert from 'node:assert/strict'
import crypto from 'node:crypto'

const dsn = process.env.CB_TEST_DATABASE_URL

if (!dsn) {
  test('nabupay flow (skipped: set CB_TEST_DATABASE_URL)', { skip: true }, () => {})
} else {
  const TEST_SCHEMA = 'test_nabupay_flow'
  process.env.DATABASE_URL =
    dsn + (dsn.includes('?') ? '&' : '?') +
    'options=' + encodeURIComponent(`-c search_path=${TEST_SCHEMA}`)
  process.env.AUTH_SECRET = 'a-test-secret-of-more-than-32-characters'
  process.env.NABUPAY_SECRET = 'nabupay-test-secret'
  process.env.PUBLIC_PANEL_URL = 'https://panel.example'
  process.env.PUBLIC_BASE_URL = 'https://api.example/v1'

  const { pool, query, init } = await import('../src/db.js')
  await query(`CREATE SCHEMA IF NOT EXISTS ${TEST_SCHEMA}`)
  await init()

  const { createApp } = await import('../src/index.js')
  const { signToken, verifyToken } = await import('../src/auth.js')
  const { users } = await import('../src/store.js')
  const { sessions } = await import('../src/sessions.store.js')
  const { _setFetchForTests } = await import('../src/payments/nabupay.js')
  const { _reset: resetRateLimit } = await import('../src/security/ratelimit.js')

  const app = createApp()
  const server = app.listen(0)
  await new Promise((r) => server.once('listening', r))
  const API = `http://127.0.0.1:${server.address().port}/v1`
  test.beforeEach(() => resetRateLimit())

  // ---- fake NabuPay --------------------------------------------------------
  // `bankPaid` holds the bank reference that the bank confirms; NabuPay's
  // verify marks an invoice paid only when the forwarded fields carry it.
  const pay = { invoices: new Map(), bankPaid: new Set(), verifies: [] }
  const json = (o) => new Response(JSON.stringify(o), { status: 200, headers: { 'Content-Type': 'application/json' } })
  _setFetchForTests(async (url, init) => {
    const u = new URL(url)
    if (u.pathname === '/api/v1/pay/checkout') {
      const b = JSON.parse(init.body)
      const number = 'INV-IR-' + crypto.randomBytes(8).toString('hex').toUpperCase()
      pay.invoices.set(number, { ...b, number, status: 'pending' })
      return json({ success: true, invoice_number: number, status: 'pending', gateway: 'auto', amount_minor: b.amount_minor, currency: 'IRT', checkout_url: `https://pay.nabuxai.ir/pay/${number}` })
    }
    const m = u.pathname.match(/^\/api\/v1\/pay\/verify\/(INV-IR-[A-Z0-9]{16})$/)
    if (m) {
      const inv = pay.invoices.get(m[1])
      const fields = init.body ? JSON.parse(init.body) : {}
      pay.verifies.push({ number: m[1], method: init.method, status: u.searchParams.get('status'), fields })
      if (u.searchParams.get('status') === 'success' && pay.bankPaid.has(fields.RefNum)) inv.status = 'paid'
      return json({ success: true, invoice_number: inv.number, service_name: inv.service_name, status: inv.status, currency: 'IRT', amount_minor: inv.amount_minor, refunded_minor: 0, transaction_id: inv.status === 'paid' ? 'BANK-777' : null, metadata: inv.metadata })
    }
    return new Response('not found', { status: 404 })
  })

  async function account() {
    const user = await users.create({ email: `np-${crypto.randomUUID()}@test.local`, name: 'NabuPay Test', password: 'a-strong-password-123' })
    const token = signToken({ sub: user.id, name: user.name })
    await sessions.create({ userId: user.id, jti: verifyToken(token).jti, device: 'test', ip: '127.0.0.1' })
    return { user, authorization: `Bearer ${token}` }
  }
  async function call(method, path, body, auth) {
    const res = await fetch(API + path, {
      method, redirect: 'manual',
      headers: { 'Content-Type': 'application/json', ...(auth ? { authorization: auth.authorization } : {}) },
      body: body != null ? JSON.stringify(body) : undefined,
    })
    return { status: res.status, location: res.headers.get('location'), body: await res.json().catch(() => ({})) }
  }
  /** The bank posting the payer back to the callback URL NabuPay gave it. */
  async function bankReturn(callbackUrl, fields) {
    const u = new URL(callbackUrl)
    u.searchParams.set('service', 'digiwp'); u.searchParams.set('gateway', 'bank_payment'); u.searchParams.set('status', 'success')
    const res = await fetch(API + u.pathname.replace(/^\/v1/, '') + u.search, {
      method: 'POST', redirect: 'manual',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams(fields).toString(),
    })
    return { status: res.status, location: res.headers.get('location') }
  }
  const subOf = async (userId) => (await query('SELECT * FROM subscriptions WHERE user_id = $1', [userId])).rows[0]

  test('checkout sends the exact toman price and a callback that names our invoice', async () => {
    const a = await account()
    const res = await call('POST', '/billing/checkout', { plan: 'pro', months: 3 }, a)
    assert.equal(res.status, 201, JSON.stringify(res.body))
    const sent = [...pay.invoices.values()].at(-1)
    assert.equal(sent.amount_minor, 490000 * 3)
    assert.equal(sent.currency, 'IRT')
    assert.equal(sent.service_name, 'digiwp')
    assert.equal(sent.callback_url, `https://api.example/v1/billing/nabupay/callback?invoice=${res.body.invoice.id}`)
    assert.equal(sent.webhook_url, 'https://api.example/v1/billing/nabupay/webhook')
    assert.equal(res.body.payUrl, `https://pay.nabuxai.ir/pay/${sent.number}`)
  })

  test('the bank return is forwarded to NabuPay, which confirms it; the plan activates once', async () => {
    const a = await account()
    const start = await call('POST', '/billing/checkout', { plan: 'base', months: 1 }, a)
    const sent = [...pay.invoices.values()].at(-1)
    pay.bankPaid.add('REF-123')

    const back = await bankReturn(sent.callback_url, { RefNum: 'REF-123', State: 'OK' })
    assert.equal(back.status, 303)
    assert.equal(back.location, `https://panel.example/app/billing?invoice=${start.body.invoice.id}`)
    const v = pay.verifies.at(-1)
    assert.equal(v.method, 'POST')
    assert.equal(v.status, 'success')
    assert.equal(v.fields.RefNum, 'REF-123', 'the bank fields reach NabuPay')
    assert.equal(v.fields.invoice, undefined, 'our own id is not sent on as a bank field')

    const inv = (await call('GET', `/billing/invoices/${start.body.invoice.id}`, null, a)).body
    assert.equal(inv.status, 'paid')
    const sub = await subOf(a.user.id)
    assert.equal(sub.status, 'active')
    const end = Number(sub.current_period_end)

    // NabuPay's webhook after the return, and a second return: nothing more.
    const hook = await fetch(`${API}/billing/nabupay/webhook`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ invoice_number: sent.number, status: 'paid' }) })
    assert.equal(hook.status, 200)
    await bankReturn(sent.callback_url, { RefNum: 'REF-123' })
    assert.equal(Number((await subOf(a.user.id)).current_period_end), end, 'one period, however often it is confirmed')
  })

  test('a return the bank does not confirm activates nothing', async () => {
    const a = await account()
    const start = await call('POST', '/billing/checkout', { plan: 'base', months: 1 }, a)
    const sent = [...pay.invoices.values()].at(-1)
    const back = await bankReturn(sent.callback_url, { RefNum: 'FORGED' })
    assert.equal(back.status, 303)
    const inv = (await call('GET', `/billing/invoices/${start.body.invoice.id}`, null, a)).body
    assert.equal(inv.status, 'pending')
    assert.notEqual((await subOf(a.user.id))?.status, 'active')
  })

  test('a return without a known NabuPay invoice goes to the billing page as unknown', async () => {
    const res = await fetch(`${API}/billing/nabupay/callback?invoice=inv_nope&status=success`, { redirect: 'manual' })
    assert.equal(res.status, 303)
    assert.equal(res.headers.get('location'), 'https://panel.example/app/billing?payment=unknown')
  })

  test.after(async () => {
    _setFetchForTests()
    server.close()
    await query(`DROP SCHEMA IF EXISTS ${TEST_SCHEMA} CASCADE`)
    await pool.end()
  })
}
