import { createHash, randomBytes } from 'node:crypto'
import yauzl from 'yauzl'
import yazl from 'yazl'

export const MAX_THEME_UPLOAD = 16 * 1024 * 1024
const MAX_EXPANDED = 128 * 1024 * 1024
const MAX_ENTRIES = 8000
const MAX_NESTED = 16
const MAX_DEPTH = 3
const HEADER_SIZE = 8192

export class ThemeArchiveError extends Error {
  constructor(code, message, status = 422) {
    super(message)
    this.code = code
    this.status = status
  }
}

const invalidZip = () => new ThemeArchiveError('invalid_zip', 'Choose a valid, unencrypted ZIP archive.')
const tooComplex = () => new ThemeArchiveError('zip_limits', 'The ZIP exceeds the archive size or nesting limits.')
const themeMissing = () => new ThemeArchiveError('theme_missing', 'No installable WordPress theme was found in the ZIP or the ZIP files inside it.')

async function readStream(stream, maxBytes) {
  const chunks = []
  let length = 0
  for await (const chunk of stream) {
    length += chunk.length
    if (length > maxBytes) throw tooComplex()
    chunks.push(chunk)
  }
  return Buffer.concat(chunks, length)
}

async function themeHeader(zip, entry) {
  const stream = await zip.openReadStreamPromise(entry)
  const chunks = []
  let remaining = HEADER_SIZE
  for await (const chunk of stream) {
    chunks.push(chunk.subarray(0, remaining))
    remaining -= chunk.length
    if (remaining <= 0) break
  }
  return Buffer.concat(chunks).toString('utf8').replace(/\r/g, '\n')
}

function makeSlug(label, bytes) {
  const slug = label.normalize('NFKD').toLowerCase().replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9_-]+/g, '-').replace(/^[-_]+|[-_]+$/g, '').slice(0, 80)
  return slug || 'theme-' + createHash('sha256').update(bytes).digest('hex').slice(0, 12)
}

async function packageTheme(zip, files, prefix, slug) {
  const output = new yazl.ZipFile()
  output.on('error', error => output.outputStream.destroy(error))
  for (const [name, entry] of files) {
    if (!name.startsWith(prefix)) continue
    output.addReadStreamLazy(slug + '/' + name.slice(prefix.length), {
      size: entry.uncompressedSize,
    }, callback => zip.openReadStream(entry, callback))
  }
  output.end()
  return { slug, bytes: await readStream(output.outputStream, MAX_THEME_UPLOAD) }
}

async function findTheme(bytes, depth, budget) {
  const zip = await yauzl.fromBufferPromise(bytes, { strictFileNames: true })
  try {
    const files = new Map()
    let size = 0
    for await (const entry of zip.eachEntry()) {
      size += entry.uncompressedSize
      if (++budget.entries > MAX_ENTRIES || size > MAX_EXPANDED) throw tooComplex()
      const path = entry.fileName
      if (path.startsWith('__MACOSX/') || path.endsWith('/')) continue
      const mode = (entry.externalFileAttributes >>> 16) & 0o170000
      if (entry.generalPurposeBitFlag & 1 || mode === 0o120000 ||
          path.split('/').some(part => !part || part === '.' || /[\x00-\x1f\x7f]/.test(part)) ||
          files.has(path)) throw invalidZip()
      files.set(path, entry)
    }

    const candidates = []
    for (const [name, entry] of files) {
      if (name.split('/').at(-1) !== 'style.css') continue
      const prefix = name.slice(0, -'style.css'.length)
      const header = await themeHeader(zip, entry)
      const title = header.match(/^[ \t/*#@]*Theme Name:[ \t]*(\S[^\n]*)/im)?.[1].trim()
      const child = /^[ \t/*#@]*Template:[ \t]*[a-z0-9_-]+[ \t]*(?:\*\/)?[ \t]*$/im.test(header)
      if (title && (child || ['index.php', 'templates/index.html', 'block-templates/index.html']
        .some(path => files.has(prefix + path)))) {
        candidates.push({ prefix, title, level: prefix.split('/').length })
      }
    }
    if (candidates.length) {
      candidates.sort((a, b) => a.level - b.level)
      const [first, second] = candidates
      if (first.level === second?.level) {
        throw new ThemeArchiveError('multiple_themes', 'The ZIP has more than one theme. Upload the ZIP for the theme you want.')
      }
      const folder = first.prefix.split('/').at(-2)
      return await packageTheme(zip, files, first.prefix, makeSlug(folder || first.title, bytes))
    }

    for (const [name, entry] of files) {
      if (!name.toLowerCase().endsWith('.zip')) continue
      if (depth >= MAX_DEPTH || ++budget.nested > MAX_NESTED ||
          entry.uncompressedSize > MAX_THEME_UPLOAD ||
          (budget.nestedBytes += entry.uncompressedSize) > MAX_EXPANDED) throw tooComplex()
      const inner = await readStream(await zip.openReadStreamPromise(entry), MAX_THEME_UPLOAD)
      let theme
      try {
        theme = await findTheme(inner, depth + 1, budget)
      } catch (error) {
        if (error instanceof ThemeArchiveError) throw error
        continue
      }
      if (theme) return theme
    }
    return null
  } finally {
    zip.close()
  }
}

export async function prepareThemeArchive(bytes) {
  if (!Buffer.isBuffer(bytes) || !bytes.length) throw invalidZip()
  if (bytes.length > MAX_THEME_UPLOAD) throw tooComplex()
  let theme
  try {
    theme = await findTheme(bytes, 0, { entries: 0, nested: 0, nestedBytes: 0 })
  } catch (error) {
    if (error instanceof ThemeArchiveError) throw error
    throw invalidZip()
  }
  if (!theme) throw themeMissing()
  return theme
}

// The existing WordPress installer downloads the prepared file during this
// request. Keep it in memory behind a short, single-use download URL.
const downloads = new Map()

export async function withThemeDownload(apiBase, theme, install) {
  const ticket = randomBytes(32).toString('hex')
  const expires = setTimeout(() => downloads.delete(ticket), 90_000)
  expires.unref()
  downloads.set(ticket, theme.bytes)
  try {
    return await install(apiBase.replace(/\/+$/, '') + '/theme-packages/' + ticket + '.zip')
  } finally {
    clearTimeout(expires)
    downloads.delete(ticket)
  }
}

export function downloadThemePackage(req, res) {
  const ticket = req.params.ticket
  const bytes = downloads.get(ticket)
  if (!bytes || req.method !== 'GET') return res.sendStatus(404)
  downloads.delete(ticket)
  res.set('Cache-Control', 'no-store')
  return res.type('application/zip').send(bytes)
}
