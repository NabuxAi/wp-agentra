import { useCallback, useEffect, useState } from 'react'
import Icon from '../../lib/icons.jsx'
import { Button, Badge } from '../../components/index.js'
import { t, num, agoFrom } from '../../lib/i18n.js'
import { site as siteApi } from '../../lib/api.js'

const BADGE = { on: 'success', off: 'neutral', broken: 'warning' }
const MINUTES = [15, 60, 180, 600]

/** The tool's own answer, or the site's own error text. */
function unwrap(response) {
  const text = response?.result?.content?.find((c) => c.type === 'text')?.text
  let data = null
  try { data = text ? JSON.parse(text) : null } catch { /* plain text */ }
  if (!response?.ok || response.result?.isError || data?.error || !data) {
    throw new Error(data?.error?.message || data?.error || text || response?.message || t('speed.error.run'))
  }
  return data
}

/**
 * The HTML page cache of this site: state, switch and refresh.
 *
 * A site on an older plugin answers "Unknown tool", which is shown as the
 * update it needs rather than as a failure.
 */
export default function PageCache({ siteId }) {
  const [status, setStatus] = useState(null)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [busy, setBusy] = useState('')
  const [asking, setAsking] = useState(false)

  const call = useCallback(async (tool, args = {}, approved = false) =>
    unwrap(await siteApi(siteId).runAction(tool, { args, ...(approved ? { approved: true } : {}) })), [siteId])

  const load = useCallback(() => call('page_cache_status')
    .then((data) => { setStatus(data); setError('') })
    .catch((e) => setError(e?.message || t('speed.error.status'))), [call])

  useEffect(() => { load() }, [load])

  async function act(name, tool, args, approved) {
    setBusy(name); setError(''); setNotice(''); setAsking(false)
    try {
      const data = await call(tool, args, approved)
      setNotice(data.message || '')
      await load()
    } catch (e) { setError(e?.message || t('speed.error.run')) } finally { setBusy('') }
  }

  const oldPlugin = /unknown tool/i.test(error)
  const blocked = status?.blocked_by
  const on = status?.state === 'on'
  const age = (m) => (m % 60 ? t('speed.cache.minutes', { n: num(m) }) : t('speed.cache.hours', { n: num(m / 60) }))

  return (
    <section style={card} aria-busy={!status && !error}>
      <div style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap', marginBottom: 6 }}>
        <h2 style={{ fontSize: 15, fontWeight: 700, margin: 0 }}>{t('speed.cache.title')}</h2>
        {status && <Badge variant={BADGE[status.state] || 'neutral'} appearance="soft">{t(`speed.cache.state.${status.state}`)}</Badge>}
      </div>
      <p style={text}>{t('speed.cache.intro')}</p>

      {!status && !error && <p style={text}>{t('speed.cache.loading')}</p>}
      {oldPlugin && <p style={text}>{t('speed.cache.oldPlugin')}</p>}
      {error && !oldPlugin && (
        <div role="alert" style={{ marginTop: 10 }}>
          <p style={{ ...text, color: 'var(--gd-danger-text)' }}>{error}</p>
          {!status && <Button variant="secondary" size="sm" onClick={load}>{t('speed.cache.retry')}</Button>}
        </div>
      )}

      {status && blocked && <p style={{ ...text, color: 'var(--gd-warning-text)' }}>{t(`speed.cache.blocked.${blocked}`, { name: status.blocked_name })}</p>}
      {status?.state === 'broken' && !blocked && <p style={{ ...text, color: 'var(--gd-warning-text)' }}>{t('speed.cache.broken')}</p>}

      {on && (
        <>
          <p style={text}>{t('speed.cache.fresh')}</p>
          <dl style={facts}>
            <Fact label={t('speed.cache.pages')} value={num(status.pages)} />
            <Fact label={t('speed.cache.size')} value={`${num(status.bytes / 1048576, { maximumFractionDigits: 1 })}MB`} />
            <Fact label={t('speed.cache.refreshed')} value={status.refreshed_at ? agoFrom(status.refreshed_at * 1000) : t('speed.cache.never')} />
            <div>
              <dt style={small}><label htmlFor="page-cache-age">{t('speed.cache.age')}</label></dt>
              <dd style={{ margin: 0 }}>
                <select id="page-cache-age" value={status.ttl_minutes} disabled={!!busy} style={select}
                  onChange={(e) => act('age', 'page_cache_set', { enabled: true, ttl_minutes: Number(e.target.value) }, true)}>
                  {[...new Set([...MINUTES, status.ttl_minutes])].sort((a, b) => a - b).map((m) => <option key={m} value={m}>{age(m)}</option>)}
                </select>
              </dd>
            </div>
          </dl>
          {status.last_skip && <Skip skip={status.last_skip} />}
        </>
      )}

      {notice && !error && (
        <p role="status" style={{ ...text, color: 'var(--gd-success)', display: 'flex', alignItems: 'center', gap: 6 }}>
          <Icon name="check" size={14} /> {notice}
        </p>
      )}

      {asking && <p style={text}>{t('speed.cache.confirm')}</p>}
      {status && (
        <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', marginTop: 12 }}>
          {asking && (
            <>
              <Button variant="primary" size="sm" onClick={() => act('on', 'page_cache_set', { enabled: true }, true)}>{t('speed.cache.confirmYes')}</Button>
              <Button variant="secondary" size="sm" onClick={() => setAsking(false)}>{t('speed.cache.cancel')}</Button>
            </>
          )}
          {!asking && !on && !blocked && (
            <Button variant="primary" size="sm" disabled={!!busy} onClick={() => setAsking(true)}>{busy ? t('speed.cache.working') : t('speed.cache.turnOn')}</Button>
          )}
          {on && (
            <Button variant="secondary" size="sm" leftIcon="repeat" disabled={!!busy} onClick={() => act('purge', 'page_cache_purge', {})}>{busy === 'purge' ? t('speed.cache.working') : t('speed.cache.purge')}</Button>
          )}
          {status.state !== 'off' && !asking && (
            <Button variant="secondary" size="sm" disabled={!!busy} onClick={() => act('off', 'page_cache_set', { enabled: false }, true)}>{busy === 'off' ? t('speed.cache.working') : t('speed.cache.turnOff')}</Button>
          )}
        </div>
      )}
    </section>
  )
}

function Fact({ label, value }) {
  return <div><dt style={small}>{label}</dt><dd style={{ margin: 0, fontSize: 15, fontWeight: 700 }}>{value}</dd></div>
}

/** Why a page visitors asked for could not be saved, in the owner's words. */
function Skip({ skip }) {
  const [kind, name] = String(skip.reason || '').split(':')
  let url = String(skip.url || '')
  try { url = decodeURI(new URL(url).pathname) } catch { /* show it as it came */ }
  return <p style={text}><b>{t('speed.cache.skip.title')}: </b>{t(`speed.cache.skip.${kind}`, { name, url })}</p>
}

const card = {
  background: 'var(--gd-bg-surface)', border: '1px solid var(--gd-border)',
  borderRadius: 'var(--gd-radius-lg)', boxShadow: 'var(--gd-shadow-sm)', padding: '18px 20px', marginBottom: 16,
}
const text = { fontSize: 12.5, color: 'var(--gd-text-secondary)', margin: '6px 0 0', lineHeight: 1.9 }
const small = { fontSize: 11.5, color: 'var(--gd-text-muted)', marginBottom: 4 }
const facts = { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(130px, 1fr))', gap: 14, margin: '14px 0 4px' }
const select = {
  font: 'inherit', fontSize: 13, color: 'var(--gd-text)', background: 'var(--gd-bg-surface)',
  border: '1px solid var(--gd-border)', borderRadius: 'var(--gd-radius-sm)', padding: '5px 8px',
}
