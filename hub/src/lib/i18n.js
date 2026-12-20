// ============================================================
// Hub i18n — Persian only, one small module, no dependency.
//
// Strings live in src/locales/fa/<namespace>.json. A key is
// "<namespace>.<path>" — `t('login.title')` reads `title` from
// src/locales/fa/login.json. The panel is Persian-only: the strings are
// bundled with the app and applied before the first render, so the page
// never paints in one language and then switches to another. A missing key
// shows the key itself, so a gap is visible rather than blank.
//
// Never call `t()` at module top level by habit: keep it inside render.
// ============================================================

export const LANGS = [{ code: 'fa', name: 'فارسی', dir: 'rtl', intl: 'fa-IR' }]
export const DEFAULT_LANG = 'fa'

const FA = import.meta.glob('../locales/fa/*.json', { eager: true, import: 'default' })

const nsOf = (path) => path.split('/').pop().replace(/\.json$/, '')
const bundle = (entries) => Object.fromEntries(entries.map(([p, v]) => [nsOf(p), v]))

const dicts = { fa: bundle(Object.entries(FA)) }
const current = DEFAULT_LANG

const langInfo = () => LANGS[0]
export const getLang = () => current
export const getDir = () => 'rtl'
export const getIntlLocale = () => 'fa-IR'

function apply() {
  const el = document.documentElement
  el.lang = 'fa'
  el.dir = 'rtl'
}

/** Apply Persian before the first render. Kept async for the existing caller. */
export async function initI18n() {
  // An old browser choice (English) no longer applies: forget it.
  try { localStorage.removeItem('digiwp.lang') } catch { /* private mode */ }
  apply()
}

function lookup(code, key) {
  const dot = key.indexOf('.')
  if (dot < 0) return undefined
  let node = dicts[code]?.[key.slice(0, dot)]
  for (const part of key.slice(dot + 1).split('.')) {
    if (node == null || typeof node !== 'object') return undefined
    node = node[part]
  }
  return node
}

function pluralKey(code, key, count) {
  const cat = new Intl.PluralRules(langInfo(code).intl).select(Number(count))
  return [`${key}_${cat}`, `${key}_other`]
}

/**
 * Translate `key`, interpolating `{name}` placeholders from `vars`.
 * Numbers in vars are formatted for the active locale (Persian digits in fa).
 * With `vars.count`, `<key>_one` / `<key>_other` (CLDR categories) are tried
 * first. Arrays and objects in the dictionary are returned as-is.
 */
export function t(key, vars) {
  const candidates = vars && vars.count != null ? [...pluralKey(current, key, vars.count), key] : [key]
  let value
  for (const k of candidates) {
    value = lookup(current, k)
    if (value !== undefined) break
  }
  if (value === undefined) return key
  if (typeof value !== 'string' || !vars) return value
  return value.replace(/\{(\w+)\}/g, (m, name) => {
    if (!(name in vars)) return m
    const v = vars[name]
    return typeof v === 'number' ? num(v) : String(v ?? '')
  })
}

/** True when `key` exists in the Persian strings. */
export const hasKey = (key) => lookup(current, key) !== undefined

// ---- Locale-aware formatting ------------------------------------
// Persian renders Persian digits and the Solar Hijri calendar through
// fa-IR; every other language uses its own Intl conventions.

const toDate = (v) => (v instanceof Date ? v : new Date(typeof v === 'string' && /^\d+$/.test(v) ? Number(v) : v))
const valid = (d) => !Number.isNaN(d.getTime())

export const num = (v, opts) => (Number.isFinite(Number(v)) ? Number(v).toLocaleString(getIntlLocale(), opts) : String(v ?? ''))
/** Digits only (ids, codes, versions): localises digits without grouping. */
export const digits = (v) => {
  const s = String(v ?? '')
  return s.replace(/[0-9]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d])
}
export const pct = (v) => num(Number(v) / 100, { style: 'percent', maximumFractionDigits: 0 })
export const date = (v, opts) => { const d = toDate(v); return valid(d) ? d.toLocaleDateString(getIntlLocale(), opts) : '—' }
export const dateTime = (v, opts) => { const d = toDate(v); return valid(d) ? d.toLocaleString(getIntlLocale(), opts) : '—' }
export const time = (v, opts = { hour: '2-digit', minute: '2-digit' }) => { const d = toDate(v); return valid(d) ? d.toLocaleTimeString(getIntlLocale(), opts) : '—' }

/** Relative time from a minute count: 0 → "just now", 90 → "1 hour ago". */
export function ago(mins) {
  const m = Math.max(0, Math.floor(Number(mins) || 0))
  if (m < 1) return t('common.time.justNow')
  const rtf = new Intl.RelativeTimeFormat(getIntlLocale(), { numeric: 'auto' })
  if (m < 60) return rtf.format(-m, 'minute')
  const h = Math.floor(m / 60)
  if (h < 24) return rtf.format(-h, 'hour')
  return rtf.format(-Math.floor(h / 24), 'day')
}

/** Relative time from a timestamp (ms epoch, Date, or ISO string). */
export const agoFrom = (v) => { const d = toDate(v); return valid(d) ? ago((Date.now() - d.getTime()) / 60000) : '—' }
