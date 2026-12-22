import assert from 'node:assert/strict'
import test from 'node:test'
import yauzl from 'yauzl'
import yazl from 'yazl'
import { MAX_THEME_UPLOAD, downloadThemePackage, prepareThemeArchive, withThemeDownload } from '../src/theme-archives.js'

async function makeZip(files, options = {}) {
  const zip = new yazl.ZipFile()
  for (const [name, value] of Object.entries(files)) zip.addBuffer(Buffer.from(value), name, options[name])
  zip.end()
  const chunks = []
  for await (const chunk of zip.outputStream) chunks.push(chunk)
  return Buffer.concat(chunks)
}

async function zipPaths(bytes) {
  const zip = await yauzl.fromBufferPromise(bytes)
  try {
    const paths = []
    for await (const entry of zip.eachEntry()) paths.push(entry.fileName)
    return paths
  } finally {
    zip.close()
  }
}

// Rewrites raw bytes, for archives an honest ZIP writer refuses to produce.
const swapName = (zip, from, to) => {
  assert.equal(from.length, to.length)
  return Buffer.from(zip.toString('latin1').replaceAll(from, to), 'latin1')
}
const patchCentral = (zip, change) => {
  const copy = Buffer.from(zip)
  change(copy, copy.indexOf(Buffer.from('PK\x01\x02', 'latin1')))
  return copy
}

const THEME = {
  'arcade-city/style.css': '/*\nTheme Name: Arcade City\n*/',
  'arcade-city/index.php': '<?php',
  'arcade-city/assets/city.svg': '<svg xmlns="http://www.w3.org/2000/svg"/>',
}

test('a theme ZIP can be installed directly or from ZIPs inside an outer package', async () => {
  const original = await makeZip(THEME)
  const bundle = await makeZip({
    'README.txt': 'Theme documentation',
    'documentation.zip': await makeZip({ 'notes.txt': 'Only documentation' }),
    'themes/retail-pack.zip': await makeZip({ 'install/arcade.zip': original }),
  })
  for (const input of [original, bundle]) {
    const result = await prepareThemeArchive(input)
    assert.equal(result.slug, 'arcade-city')
    assert.deepEqual(await zipPaths(result.bytes), Object.keys(THEME))
  }
})

test('a theme in multiple wrapper directories is re-rooted to its theme folder', async () => {
  const result = await prepareThemeArchive(await makeZip({
    'manual.txt': 'Instructions',
    'package/themes/arena/style.css': '/* Theme Name: Arena */',
    'package/themes/arena/templates/index.html': '<!-- wp:post-content /-->',
  }))
  assert.deepEqual(await zipPaths(result.bytes), ['arena/style.css', 'arena/templates/index.html'])
})

test('an archive without a theme and a bundle with ambiguous themes return useful errors', async () => {
  await assert.rejects(prepareThemeArchive(await makeZip({ 'notes.txt': 'No WordPress theme' })), { code: 'theme_missing' })
  await assert.rejects(prepareThemeArchive(await makeZip({
    'a/style.css': '/* Theme Name: A */',
    'a/index.php': '<?php',
    'b/style.css': '/* Theme Name: B */',
    'b/index.php': '<?php',
  })), { code: 'multiple_themes' })
  await assert.rejects(prepareThemeArchive(Buffer.from('not a zip file')), { code: 'invalid_zip' })
})

test('paths that leave the theme folder are refused, also inside a nested ZIP', async () => {
  const zip = await makeZip({ ...THEME, 'PLACEHOLDER/x.php': '<?php' })
  // The same rewrite with a harmless name is accepted, so the refusals below are about the path.
  assert.equal((await prepareThemeArchive(swapName(zip, 'PLACEHOLDER/x.php', 'arcade-city/x.php'))).slug, 'arcade-city')
  for (const name of ['../../../../x.php', '/etc/cron.d/x.php', 'C:/windows/x.php', 'arcade-city/../../', 'a\\..\\..\\..\\x.php']) {
    const bad = swapName(zip, 'PLACEHOLDER/x.php', name.padEnd(17, 'p').slice(0, 17))
    await assert.rejects(prepareThemeArchive(bad), { code: 'invalid_zip' }, name)
    await assert.rejects(prepareThemeArchive(await makeZip({ 'inner.zip': bad })), (error) => ['invalid_zip', 'theme_missing'].includes(error.code), name)
  }
})

test('symbolic links and encrypted entries are refused', async () => {
  const link = await makeZip({ ...THEME, 'arcade-city/link': '/etc/passwd' }, { 'arcade-city/link': { mode: 0o120777 } })
  await assert.rejects(prepareThemeArchive(link), { code: 'invalid_zip' })
  const encrypted = patchCentral(await makeZip(THEME), (zip, at) => zip.writeUInt16LE(zip.readUInt16LE(at + 8) | 1, at + 8))
  await assert.rejects(prepareThemeArchive(encrypted), { code: 'invalid_zip' })
})

test('oversized, over-expanding and too deeply nested archives are refused', async () => {
  await assert.rejects(prepareThemeArchive(Buffer.alloc(MAX_THEME_UPLOAD + 1)), { code: 'zip_limits' })

  const huge = patchCentral(await makeZip(THEME), (zip, at) => zip.writeUInt32LE(129 * 1024 * 1024, at + 24))
  await assert.rejects(prepareThemeArchive(huge), { code: 'zip_limits' })

  // The header promises 10 bytes and the data unpacks to more.
  const lying = patchCentral(await makeZip({ 'arcade-city/style.css': THEME['arcade-city/style.css'].padEnd(9000), 'arcade-city/index.php': '<?php' }),
    (zip, at) => zip.writeUInt32LE(10, at + 24))
  await assert.rejects(prepareThemeArchive(lying), { code: 'invalid_zip' })

  let nested = await makeZip(THEME)
  for (let level = 0; level < 4; level += 1) nested = await makeZip({ 'inner.zip': nested })
  await assert.rejects(prepareThemeArchive(nested), { code: 'zip_limits' })
})

test('a temporary package can be downloaded once', async () => {
  const bytes = Buffer.from('theme package')
  const res = {
    set: () => res,
    type: () => res,
    send: value => value,
    sendStatus: status => status,
  }
  await withThemeDownload('https://hub.example/api', { bytes }, url => {
    const ticket = url.split('/').at(-1).slice(0, -4)
    assert.equal(downloadThemePackage({ params: { ticket }, method: 'GET' }, res), bytes)
    assert.equal(downloadThemePackage({ params: { ticket }, method: 'GET' }, res), 404)
  })
})

test('a package nobody fetched is gone when the install call ends', async () => {
  const res = { sendStatus: status => status }
  let ticket
  await assert.rejects(withThemeDownload('https://hub.example/api', { bytes: Buffer.from('x') }, async url => {
    ticket = url.split('/').at(-1).slice(0, -4)
    throw new Error('site unreachable')
  }), /site unreachable/)
  assert.equal(downloadThemePackage({ params: { ticket }, method: 'GET' }, res), 404)
})
