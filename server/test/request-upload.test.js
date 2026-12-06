// request_upload lets a zip that only exists on someone's computer reach
// install_plugin / install_theme without being published at a URL first.
//
// Read statically, like plugin-tool-dispatch.test.js: the properties that
// matter here are visible in the source, and each one is a way the feature
// would fail quietly — a hub that parks the tool behind approval, an install
// op that ignores upload_id, or an upload route that trusts the caller.
import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { dirname, join } from 'node:path'
import { classify } from '../src/authority.js'

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const src = readFileSync(join(root, 'wp-claude-bridge.php'), 'utf8')

function body(fn) {
  const start = src.indexOf(`function ${fn}(`)
  assert.notEqual(start, -1, `${fn} is defined`)
  const next = src.indexOf('\nfunction ', start + 1)
  return src.slice(start, next === -1 ? undefined : next)
}

test('request_upload is a recoverable change, same as the installs it feeds', () => {
  assert.equal(classify('request_upload'), 'mutating')
  assert.equal(classify('install_theme'), 'mutating')
})

test('the plugin advertises request_upload with its required inputs', () => {
  const line = src.split('\n').find((l) => l.includes("'name' => 'request_upload'"))
  assert.ok(line, 'tool is registered')
  assert.match(line, /'op' => 'cb_op_request_upload'/)
  assert.match(line, /'required' => array\( 'filename', 'bytes', 'sha256' \)/)
})

test('both install ops accept upload_id and discard the zip after use', () => {
  for (const fn of ['cb_op_install_plugin', 'cb_op_install_theme']) {
    const code = body(fn)
    assert.match(code, /cb_upload_ready_path\( \$args\['upload_id'\] \)/, fn)
    assert.match(code, /cb_upload_discard\( \$args\['upload_id'\] \)/, fn)
  }
})

test('the upload route checks the token in constant time and verifies the body', () => {
  const code = body('cb_upload_receive')
  assert.match(code, /hash_equals\( \$rec\['token'\], hash\( 'sha256', \$token \) \)/)
  assert.match(code, /hash_file\( 'sha256', \$path \)/)
  assert.match(code, /'pending' !== \$rec\['status'\]/, 'single use')
  assert.match(body('cb_op_request_upload'), /'token'\s+=> hash\( 'sha256', \$token \)/, 'only the token hash is stored')
})
