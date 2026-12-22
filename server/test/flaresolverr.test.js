import test from 'node:test'
import assert from 'node:assert/strict'
import * as flaresolverr from '../src/flaresolverr.js'
import { discoverWordPress } from '../src/site-address.js'
import { ping, callTool } from '../src/connector.js'
import { checkMonitor } from '../src/monitors.runner.js'
import { monitors } from '../src/monitors.store.js'

const PUBLIC_DNS = async () => [{ address: '93.184.216.34', family: 4 }]
const hourAhead = () => Math.floor(Date.now() / 1000) + 3600

test.beforeEach(() => {
  flaresolverr._clearCacheForTests()
  flaresolverr._setFetchForTests(null)
  flaresolverr._setConfigForTests(null)
  flaresolverr._setResolveForTests(PUBLIC_DNS)
})

test.afterEach(() => {
  flaresolverr._clearCacheForTests()
  flaresolverr._setFetchForTests(null)
  flaresolverr._setConfigForTests(null)
  flaresolverr._setResolveForTests(null)
})

test('isConfigured reports false when unset and true when configured', () => {
  flaresolverr._setConfigForTests({ flaresolverr: { url: '' } })
  assert.equal(flaresolverr.isConfigured(), false)

  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })
  assert.equal(flaresolverr.isConfigured(), true)
})

test('getEndpoint normalizes trailing slashes and ensures /v1', () => {
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://flaresolverr:8191' } })
  assert.equal(flaresolverr.getEndpoint(), 'http://flaresolverr:8191/v1')

  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://flaresolverr:8191/' } })
  assert.equal(flaresolverr.getEndpoint(), 'http://flaresolverr:8191/v1')

  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://flaresolverr:8191/v1' } })
  assert.equal(flaresolverr.getEndpoint(), 'http://flaresolverr:8191/v1')

  flaresolverr._setConfigForTests({ flaresolverr: { url: '' } })
  assert.equal(flaresolverr.getEndpoint(), '')
})

test('solve refuses loopback and private networks before it contacts the solver', async () => {
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })
  let contacted = 0
  flaresolverr._setFetchForTests(async () => { contacted++; throw new Error('must not be called') })
  const refused = { status: 400, code: 'private_destination_refused' }

  for (const url of [
    'http://127.0.0.1/admin', 'http://127.127.127.127/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]/',
    'http://10.0.0.1/', 'http://100.64.0.1/', 'http://192.168.1.1/', 'http://172.16.0.1/', 'http://198.18.0.1/',
    'http://169.254.169.254/latest/meta-data/', 'http://user:pass@example.com/', 'ftp://example.com/',
  ]) await assert.rejects(() => flaresolverr.solve({ url }), refused, url)

  // A public-looking name is judged by where it points.
  flaresolverr._setResolveForTests(async () => [{ address: '172.18.0.4', family: 4 }])
  for (const url of ['http://flaresolverr:8191/', 'https://rebind.example.com/']) {
    await assert.rejects(() => flaresolverr.solve({ url }), { status: 400 }, url)
  }

  flaresolverr._setResolveForTests(async () => { throw new Error('ENOTFOUND') })
  await assert.rejects(() => flaresolverr.solve({ url: 'https://gone.example.com/' }), { code: 'unresolvable_destination' })
  assert.equal(contacted, 0)
})

test('isCloudflareChallenge accurately identifies Cloudflare challenge pages and avoids false positives', () => {
  // 1. 403 with Cloudflare server header and HTML body
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 403,
    headers: { server: 'cloudflare', 'content-type': 'text/html' },
    body: '<html><head><title>Just a moment...</title></head><body>cf-browser-verification</body></html>',
  }), true)

  // 2. 503 with cf-ray header and challenge markers
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 503,
    headers: { 'cf-ray': '85321ab-IAD' },
    body: 'Attention Required! | Cloudflare Checking your browser before accessing',
  }), true)

  // 3. cf-mitigated: challenge header
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 403,
    headers: { 'cf-mitigated': 'challenge' },
  }), true)

  // 4. Turnstile / challenge-platform markers in body
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 403,
    headers: { server: 'cloudflare' },
    body: '<div id="challenge-platform"><script src="/cdn-cgi/challenge-platform/..."></script></div>',
  }), true)

  // 5. Non-challenge 403 (WordPress REST API application/json error) -> NOT a challenge
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 403,
    headers: { server: 'cloudflare', 'content-type': 'application/json' },
    body: JSON.stringify({ code: 'rest_forbidden', message: 'Sorry, you cannot view this.' }),
  }), false)

  // 6. Origin 503 Service Unavailable behind Cloudflare without challenge markers -> NOT a challenge
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 503,
    headers: { server: 'cloudflare', 'content-type': 'text/html' },
    body: '<html><body>503 Service Temporarily Unavailable</body></html>',
  }), false)

  // 7. Origin 403 Forbidden behind Cloudflare without challenge markers -> NOT a challenge
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 403,
    headers: { server: 'cloudflare', 'content-type': 'text/html' },
    body: '<html><body>403 Forbidden - Access Denied by Apache</body></html>',
  }), false)

  // 8. 200 OK with interactive Turnstile / challenge page -> IS a challenge
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 200,
    headers: { server: 'cloudflare', 'content-type': 'text/html' },
    body: '<html><head><title>Just a moment...</title></head><body><div id="turnstile-wrapper"></div></body></html>',
  }), true)

  // An ordinary page with a Turnstile form or Cloudflare's scoring script -> NOT a challenge
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 200,
    headers: { server: 'cloudflare', 'content-type': 'text/html' },
    body: '<form><div class="cf-turnstile"></div></form><script src="/cdn-cgi/challenge-platform/scripts/jsd/main.js"></script>',
  }), false)

  // A tool answer that quotes a challenge page -> NOT a challenge
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 200,
    headers: { server: 'cloudflare', 'content-type': 'application/json' },
    body: JSON.stringify({ result: { content: [{ text: '<title>Just a moment...</title> turnstile' }] } }),
  }), false)

  // 9. Generic 500 error from upstream host -> NOT a challenge
  assert.equal(flaresolverr.isCloudflareChallenge({
    status: 500,
    headers: { server: 'nginx', 'content-type': 'text/html' },
    body: '<html><body>Internal Server Error</body></html>',
  }), false)
})

test('clearance cache stores, formats, and expires cookies properly', () => {
  const url = 'https://example.com/shop'
  const cookies = [
    { name: 'cf_clearance', value: 'secret-token-123', domain: '.example.com', expires: Math.floor(Date.now() / 1000) + 3600 },
    { name: '__cf_bm', value: 'bot-management-xyz', domain: '.example.com', expires: Math.floor(Date.now() / 1000) + 1800 },
    // Short-lived tracking cookie must NOT prematurely expire cf_clearance
    { name: 'short_flash', value: 'temp', domain: '.example.com', expires: Math.floor(Date.now() / 1000) + 5 },
  ]
  const userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0'

  flaresolverr.saveClearance(url, cookies, userAgent)

  const headers = flaresolverr.getClearanceHeaders(url)
  assert.equal(headers['User-Agent'], userAgent)
  assert.match(headers['Cookie'], /cf_clearance=secret-token-123/)
  assert.match(headers['Cookie'], /__cf_bm=bot-management-xyz/)

  // Subpaths on the same domain also receive the clearance
  const subpathHeaders = flaresolverr.getClearanceHeaders('https://example.com/wp-json/claude-bridge/v1/ping')
  assert.equal(subpathHeaders['User-Agent'], userAgent)
  assert.match(subpathHeaders['Cookie'], /cf_clearance=secret-token-123/)

  // clearing clearance removes it
  flaresolverr.clearClearance(url)
  assert.deepEqual(flaresolverr.getClearanceHeaders(url), {})
})

test('clearance cache discards expired entries', () => {
  const url = 'https://expired.example.com'
  const expiredCookies = [
    { name: 'cf_clearance', value: 'old', expires: Math.floor(Date.now() / 1000) - 10 },
  ]
  flaresolverr.saveClearance(url, expiredCookies, 'UserAgent/1.0')
  assert.deepEqual(flaresolverr.getClearanceHeaders(url), {})
})

test('extractJsonFromSolutionResponse parses raw JSON and Chrome DOM wrapper', () => {
  // Raw JSON
  const raw = '{"namespaces":["wp/v2"]}'
  assert.deepEqual(flaresolverr.extractJsonFromSolutionResponse(raw), { namespaces: ['wp/v2'] })

  // Headless Chrome DOM rendering (<pre style="...">{"namespaces":["wp/v2"]}</pre>)
  const chromeHtml = '<html><head></head><body><pre style="word-wrap: break-word; white-space: pre-wrap;">{&quot;namespaces&quot;:[&quot;wp/v2&quot;,&quot;claude-bridge/v1&quot;]}</pre></body></html>'
  assert.deepEqual(flaresolverr.extractJsonFromSolutionResponse(chromeHtml), {
    namespaces: ['wp/v2', 'claude-bridge/v1'],
  })

  // Body wrapped with HTML tags preserved inside JSON
  const bodyHtml = '<html><body>{"ok":true,"rendered":"<p>Welcome</p>","img":"<img src=\\"cat.jpg\\" alt=\\"a > b\\">"}</body></html>'
  assert.deepEqual(flaresolverr.extractJsonFromSolutionResponse(bodyHtml), {
    ok: true,
    rendered: '<p>Welcome</p>',
    img: '<img src="cat.jpg" alt="a > b">',
  })

  // Single-pass HTML unescaping avoids double-unescaping &amp;lt; into <
  const entityHtml = '<pre>{"text":"Use &amp;lt;div&amp;gt; in HTML"}</pre>'
  assert.deepEqual(flaresolverr.extractJsonFromSolutionResponse(entityHtml), {
    text: 'Use &lt;div&gt; in HTML',
  })

  // Non-JSON returns null
  assert.equal(flaresolverr.extractJsonFromSolutionResponse('<html><body><h1>Error</h1></body></html>'), null)
  assert.equal(flaresolverr.extractJsonFromSolutionResponse(''), null)
})

test('solve calls FlareSolverr API, parses solution, caches clearance, and returns structured outcome', async () => {
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })

  const calls = []
  flaresolverr._setFetchForTests(async (endpoint, opts) => {
    calls.push({ endpoint, opts, body: JSON.parse(opts.body) })
    return {
      ok: true,
      status: 200,
      text: async () => JSON.stringify({
        status: 'ok',
        message: 'Challenge solved!',
        solution: {
          url: 'https://protected.example.com/wp-json/?_fields=namespaces',
          status: 200,
          headers: { 'content-type': 'application/json' },
          cookies: [{ name: 'cf_clearance', value: 'cleared-token-999', domain: '.example.com', expires: Math.floor(Date.now() / 1000) + 3600 }],
          userAgent: 'Mozilla/5.0 FlareTest',
          response: '<pre style="white-space: pre-wrap;">{"namespaces":["wp/v2","claude-bridge/v1"]}</pre>',
        },
      }),
    }
  })

  const res = await flaresolverr.solve({
    url: 'https://protected.example.com/wp-json/?_fields=namespaces',
  })

  assert.equal(calls.length, 1)
  assert.equal(calls[0].endpoint, 'http://localhost:8191/v1')
  assert.equal(calls[0].body.cmd, 'request.get')
  assert.equal(calls[0].body.url, 'https://protected.example.com/wp-json/?_fields=namespaces')
  assert.equal('headers' in calls[0].body, false)

  assert.equal(res.ok, true)
  assert.equal(res.status, 200)
  assert.deepEqual(res.data, { namespaces: ['wp/v2', 'claude-bridge/v1'] })

  // Clearance headers should now be cached for that domain
  const clearance = flaresolverr.getClearanceHeaders('https://protected.example.com')
  assert.equal(clearance['User-Agent'], 'Mozilla/5.0 FlareTest')
  assert.match(clearance['Cookie'], /cf_clearance=cleared-token-999/)
})

test('solve handles request.post and errors properly', async () => {
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })

  // 1. request.post
  let seenPost = null
  flaresolverr._setFetchForTests(async (endpoint, opts) => {
    seenPost = JSON.parse(opts.body)
    return {
      ok: true,
      status: 200,
      text: async () => JSON.stringify({
        status: 'ok',
        solution: { status: 200, response: '{"ok":true}' },
      }),
    }
  })

  await flaresolverr.solve({
    url: 'https://example.com/submit',
    method: 'POST',
    postData: 'a=1&b=2',
  })
  assert.equal(seenPost.cmd, 'request.post')
  assert.equal(seenPost.postData, 'a=1&b=2')

  // 2. Unconfigured throws 503
  flaresolverr._setConfigForTests({ flaresolverr: { url: '' } })
  await assert.rejects(
    () => flaresolverr.solve({ url: 'https://example.com' }),
    { status: 503, code: 'not_configured' }
  )

  // 3. Private destination throws 400
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })
  await assert.rejects(
    () => flaresolverr.solve({ url: 'http://127.0.0.1:8080/secrets' }),
    { status: 400, code: 'private_destination_refused' }
  )

  // 4. FlareSolverr error payload throws
  flaresolverr._setFetchForTests(async () => ({
    ok: true,
    status: 200,
    text: async () => JSON.stringify({ status: 'error', message: 'Unable to solve challenge: timeout' }),
  }))
  await assert.rejects(
    () => flaresolverr.solve({ url: 'https://example.com' }),
    { status: 502, code: 'solve_failed', message: /Unable to solve challenge/ }
  )
})

test('session management creates, lists, and destroys sessions', async () => {
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })

  const cmds = []
  flaresolverr._setFetchForTests(async (_ep, opts) => {
    const payload = JSON.parse(opts.body)
    cmds.push(payload)
    if (payload.cmd === 'sessions.create') {
      return { ok: true, status: 200, json: async () => ({ status: 'ok', session: payload.session || 's1' }) }
    }
    if (payload.cmd === 'sessions.list') {
      return { ok: true, status: 200, json: async () => ({ status: 'ok', sessions: ['s1', 's2'] }) }
    }
    if (payload.cmd === 'sessions.destroy') {
      return { ok: true, status: 200, json: async () => ({ status: 'ok', message: 'Destroyed' }) }
    }
  })

  const sid = await flaresolverr.createSession('my-test-session')
  assert.equal(sid, 'my-test-session')
  assert.equal(cmds[0].cmd, 'sessions.create')
  assert.equal(cmds[0].session, 'my-test-session')

  const list = await flaresolverr.listSessions()
  assert.deepEqual(list, ['s1', 's2'])

  const destroyed = await flaresolverr.destroySession('my-test-session')
  assert.equal(destroyed, true)
  assert.equal(cmds[2].cmd, 'sessions.destroy')
})

test('getStatus checks FlareSolverr operational health', async () => {
  // 1. Unconfigured
  flaresolverr._setConfigForTests({ flaresolverr: { url: '' } })
  assert.deepEqual(await flaresolverr.getStatus(), { configured: false, url: null })

  // 2. Configured and reachable
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })
  flaresolverr._setFetchForTests(async () => ({
    ok: true,
    status: 200,
    json: async () => ({ status: 'ok', version: 'v3.3.21', sessions: ['session-a'] }),
  }))
  const liveStatus = await flaresolverr.getStatus()
  assert.equal(liveStatus.configured, true)
  assert.equal(liveStatus.live, true)
  assert.equal(liveStatus.version, 'v3.3.21')
  assert.deepEqual(liveStatus.sessions, ['session-a'])

  // 3. Configured but unreachable
  flaresolverr._setFetchForTests(async () => { throw new Error('ECONNREFUSED 127.0.0.1:8191') })
  const deadStatus = await flaresolverr.getStatus()
  assert.equal(deadStatus.configured, true)
  assert.equal(deadStatus.live, false)
  assert.match(deadStatus.error, /ECONNREFUSED/)
})

// ---- Callers. Every one talks to a fake site and a fake solver. ----

const CHALLENGE = '<html><head><title>Just a moment...</title></head></html>'
const challengePage = (status = 403, headers = {}) => new Response(CHALLENGE, {
  status, headers: { server: 'cloudflare', 'content-type': 'text/html', ...headers },
})
const json = (body, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } })

/** Configure a solver whose browser gets past the challenge; returns the URLs it was asked for. */
function solverAnswers(solution = {}) {
  const asked = []
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })
  flaresolverr._setFetchForTests(async (_endpoint, opts) => {
    asked.push(JSON.parse(opts.body).url)
    return json({
      status: 'ok',
      solution: {
        status: 200, response: '<html>Home</html>', userAgent: 'Mozilla/5.0 SolverTest',
        cookies: [{ name: 'cf_clearance', value: 'cleared-token-abc', expires: hourAhead() }],
        ...solution,
      },
    })
  })
  return asked
}

/** A site behind Cloudflare: challenged without the clearance cookie, answered by `reply` with it. */
async function withSite(reply, run, challenge = () => challengePage()) {
  const original = globalThis.fetch
  const seen = []
  globalThis.fetch = async (url, opts = {}) => {
    const request = { url: String(url), headers: opts.headers || {}, method: opts.method || 'GET', body: opts.body }
    seen.push(request)
    return /cf_clearance=cleared-token-abc/.test(request.headers.Cookie || '') ? reply(request) : challenge(request)
  }
  try { return { result: await run(), seen } } finally { globalThis.fetch = original }
}
// Its own key per test: the connector remembers a verified transport per site.
const siteFor = (siteKey) => ({ url: 'https://behind-cf.test', secret: 'sec', siteKey })
const pong = () => json({ ok: true, version: '3.9.12' })

test('discoverWordPress reads the REST index through the solver when challenged', async () => {
  const asked = solverAnswers({ response: '<pre>{"namespaces":["wp/v2","claude-bridge/v1"]}</pre>' })
  const result = await discoverWordPress('https://protected-wp.example.com', { resolve: PUBLIC_DNS, fetchImpl: async () => challengePage() })
  assert.equal(result.siteUrl, 'https://protected-wp.example.com')
  assert.equal(result.connectorDetected, true)
  assert.equal(asked.length, 1)
})

test('discoverWordPress solves once and tries the other address forms with the clearance', async () => {
  const asked = solverAnswers({ status: 404, response: '<html>Not found</html>' })
  const fetchImpl = async (url, { headers }) => {
    if (!headers.Cookie) return challengePage()
    return url.includes('rest_route=') ? json({ namespaces: ['wp/v2'] }) : new Response('no', { status: 404 })
  }
  const result = await discoverWordPress('https://plain-links.example.com', { resolve: PUBLIC_DNS, fetchImpl })
  assert.equal(result.connectorDetected, false)
  assert.equal(asked.length, 1)
})

test('discoverWordPress rejects a solver redirect to a private destination', async () => {
  solverAnswers({ url: 'http://169.254.169.254/wp-json/', response: '{"namespaces":["wp/v2"]}' })
  await assert.rejects(
    () => discoverWordPress('https://protected-wp.example.com', { resolve: PUBLIC_DNS, fetchImpl: async () => challengePage() }),
    (err) => err.i18n?.key === 'sites.publicAddressRequired'
  )
})

for (const status of [403, 200]) {
  test(`ping solves a ${status} challenge and repeats the check with a new signature`, async () => {
    const asked = solverAnswers()
    const { result, seen } = await withSite(pong, () => ping(siteFor(`ping-${status}`)), () => challengePage(status))
    assert.equal(result.version, '3.9.12')
    assert.equal(asked.length, 1)
    assert.equal(seen.length, 2)
    assert.equal(seen[1].headers['User-Agent'], 'Mozilla/5.0 SolverTest')
    assert.notEqual(seen[0].headers['X-DigiWP-Nonce'], seen[1].headers['X-DigiWP-Nonce'])
  })
}

test('ping asks the solver once, not once per address form, when it cannot help', async () => {
  const asked = solverAnswers({ cookies: [] })
  await assert.rejects(() => withSite(pong, () => ping(siteFor('unsolved'))), { name: 'ConnectorError', status: 403 })
  assert.equal(asked.length, 1)
})

test('callTool goes on with the clearance the ping obtained', async () => {
  const asked = solverAnswers()
  const { result, seen } = await withSite(
    ({ method }) => (method === 'POST' ? json({ result: { content: [{ type: 'text', text: 'good' }] } }) : pong()),
    () => callTool(siteFor('tool'), 'health_check', {})
  )
  assert.deepEqual(result, { content: [{ type: 'text', text: 'good' }] })
  assert.equal(asked.length, 1)
  assert.equal(seen.filter((r) => r.method === 'POST').length, 1)
})

test('a write is repeated only on the Cloudflare challenge header, never on page text', async () => {
  const write = (site) => callTool(site, 'delete_file', { path: 'wp-content/x.txt' })
  const reply = ({ method }) => (method === 'POST' ? json({ result: { content: [] } }) : pong())
  const site = siteFor('write')
  solverAnswers()
  await withSite(reply, () => ping(site)) // the transport is known from here on

  flaresolverr._clearCacheForTests()
  const posts = []
  const challenge = (headers) => (request) => { posts.push(request); return challengePage(403, headers) }
  await assert.rejects(() => withSite(reply, () => write(site), challenge({})), { name: 'ConnectorError', status: 403 })
  assert.equal(posts.length, 1)

  const { seen } = await withSite(reply, () => write(site), challenge({ 'cf-mitigated': 'challenge' }))
  assert.equal(seen.length, 2)
})

test('callTool reports a 200 challenge page as a failure when the solver fails', async () => {
  flaresolverr._setConfigForTests({ flaresolverr: { url: 'http://localhost:8191' } })
  flaresolverr._setFetchForTests(async () => { throw new Error('FlareSolverr timeout') })
  await assert.rejects(
    () => withSite(pong, () => callTool(siteFor('dead-solver'), 'get_site_info', {}), () => challengePage(200)),
    { name: 'ConnectorError' }
  )
})

test('without a solver configured, a challenge is reported and nothing is repeated', async () => {
  flaresolverr._setConfigForTests({ flaresolverr: { url: '' } })
  let calls = 0
  await assert.rejects(
    () => withSite(pong, () => ping(siteFor('off')), () => { calls++; return challengePage(503) }),
    { name: 'ConnectorError', status: 503 }
  )
  assert.equal(calls, 1)
})

test('checkMonitor judges the page behind the challenge', async (ctx) => {
  ctx.mock.method(monitors, 'recordResult', async (_monitor, outcome) => outcome)
  solverAnswers({ response: '<html><body>Welcome to My Store</body></html>' })
  const monitor = { id: 'm1', site_id: 's1', url: 'https://cf-store.test', expect_status: 200, expect_contains: 'Welcome to My Store' }
  const { result } = await withSite(pong, () => checkMonitor(monitor), () => challengePage(503))
  assert.equal(result.ok, true)
  assert.equal(result.status, 200)
  assert.equal(result.error, undefined)
})
