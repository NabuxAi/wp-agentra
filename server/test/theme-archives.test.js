import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import yauzl from 'yauzl'
import yazl from 'yazl'
import { downloadThemePackage, prepareThemeArchive, withThemeDownload } from '../src/theme-archives.js'

async function makeZip(files) {
  const zip = new yazl.ZipFile()
  for (const [name, value] of Object.entries(files)) zip.addBuffer(Buffer.from(value), name)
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

const gameCity = new URL('../../hub/public/assets/gamecity-pixel-1.1.0.zip', import.meta.url)

test('the actual Game City ZIP can be installed directly or inside an outer package', async () => {
  const original = await readFile(gameCity)
  const bundle = await makeZip({
    'README.txt': 'Theme documentation',
    'documentation.zip': await makeZip({ 'notes.txt': 'Only documentation' }),
    'themes/retail-pack.zip': await makeZip({ 'install/gamecity.zip': original }),
  })
  for (const input of [original, bundle]) {
    const result = await prepareThemeArchive(input)
    assert.equal(result.slug, 'gamecity-pixel')
    const entries = await zipPaths(result.bytes)
    assert(entries.includes('gamecity-pixel/style.css'))
    assert(entries.includes('gamecity-pixel/assets/city.svg'))
    assert(entries.every(name => name.startsWith('gamecity-pixel/')))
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
