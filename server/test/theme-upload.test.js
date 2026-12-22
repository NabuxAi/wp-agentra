// The theme upload over real HTTP: the manager's ZIP goes in, the connector is
// told to install from a one-time address on this server, and the same address
// answers once. Only the site lookup and the site's own replies are stubbed.
import test from 'node:test'
import assert from 'node:assert/strict'
import express from 'express'
import yazl from 'yazl'

import { config } from '../src/config.js'
import { downloadThemePackage } from '../src/theme-archives.js'

const store = await import('../src/store.js')
const { default: sitesRouter } = await import('../src/routes/sites.js')

const SITE = {
  id: 'site-1', user_id: 'u_1', name: 'example.test', url: 'https://example.test',
  secret: 's3cr3t', site_key: 'k', paired: true, authority: 'confirm',
}
const real = {
  rawForUser: store.sites.rawForUser, rawWithRole: store.sites.rawWithRole,
  fetch: globalThis.fetch, live: config.live,
}

let role
let relayed
let onInstall
let server
let base

const json = (body, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } })

async function themeZip() {
  const zip = new yazl.ZipFile()
  zip.addBuffer(Buffer.from('/* Theme Name: Arena */'), 'wrapper/arena/style.css')
  zip.addBuffer(Buffer.from('<?php'), 'wrapper/arena/index.php')
  zip.end()
  const chunks = []
  for await (const chunk of zip.outputStream) chunks.push(chunk)
  return Buffer.concat(chunks)
}

test.before(async () => {
  store.sites.rawForUser = async () => (role === 'owner' ? { ...SITE } : null)
  store.sites.rawWithRole = async () => (role ? { ...SITE, member_role: role } : null)
  config.live = true
  globalThis.fetch = async (url, opts) => {
    if (!String(url).startsWith('https://example.test')) return real.fetch(url, opts)
    const { params } = JSON.parse(opts.body)
    relayed.push(params)
    await onInstall?.(params.arguments)
    return json({ result: { content: [{ type: 'text', text: '{"installed":true,"theme":"arena"}' }] } })
  }
  const app = express()
  app.get('/v1/theme-packages/:ticket.zip', downloadThemePackage)
  app.use(express.json())
  app.use((req, _res, next) => { req.user = { sub: 'u_1' }; req.t = (key) => key; next() })
  app.use('/v1', sitesRouter)
  server = app.listen(0)
  await new Promise((resolve) => server.once('listening', resolve))
  base = `http://127.0.0.1:${server.address().port}/v1`
})

test.after(() => {
  store.sites.rawForUser = real.rawForUser
  store.sites.rawWithRole = real.rawWithRole
  globalThis.fetch = real.fetch
  config.live = real.live
  server?.close()
})

test.beforeEach(() => { role = 'owner'; relayed = []; onInstall = null })

const upload = (body, { query = '?approved=true', type = 'application/zip' } = {}) =>
  real.fetch(`${base}/sites/site-1/theme-upload${query}`, { method: 'POST', headers: { 'Content-Type': type }, body })

test('the site installs from a one-time address and the theme stays inactive', async () => {
  let first
  let second
  let address
  onInstall = async ({ zip_url }) => {
    address = new URL(zip_url)
    // The configured public address is not this test server; the path is.
    const local = new URL(base).origin + address.pathname
    first = await real.fetch(local)
    second = await real.fetch(local)
  }
  const res = await upload(await themeZip())
  assert.equal(res.status, 200)
  assert.equal((await res.json()).relayed, true)
  assert.equal(relayed.length, 1)
  assert.equal(relayed[0].name, 'install_theme')
  assert.equal(relayed[0].arguments.activate, false)
  assert.match(address.pathname, /\/v1\/theme-packages\/[0-9a-f]{64}\.zip$/)
  assert.equal(first.status, 200)
  assert.equal(first.headers.get('content-type'), 'application/zip')
  assert.equal(second.status, 404)
})

test('a viewer, a stranger and an unconfirmed upload never reach the site', async () => {
  const zip = await themeZip()
  role = 'viewer'
  assert.equal((await upload(zip)).status, 403)
  role = null
  assert.equal((await upload(zip)).status, 404)
  role = 'admin'
  assert.equal((await upload(zip, { query: '' })).status, 202)
  assert.equal(relayed.length, 0)
})

test('a file without a theme or of another type is named and not sent', async () => {
  const broken = await upload(Buffer.from('not a zip'))
  assert.equal(broken.status, 422)
  assert.equal((await broken.json()).code, 'invalid_zip')
  assert.equal((await upload('{}', { type: 'application/json' })).status, 415)
  assert.equal(relayed.length, 0)
})

test('one upload per site at a time, and the slot is free again afterwards', async () => {
  const zip = await themeZip()
  let during
  onInstall = async () => { onInstall = null; during = await upload(zip) }
  assert.equal((await upload(zip)).status, 200)
  assert.equal(during.status, 409)
  assert.equal((await during.json()).code, 'upload_busy')
  assert.equal((await upload(zip)).status, 200)
})
