import { useCallback, useEffect, useState } from 'react'
import Icon from '../../lib/icons.jsx'
import { Button, Badge } from '../../components/index.js'
import { t, dateTime } from '../../lib/i18n.js'
import { site as siteApi } from '../../lib/api.js'

export default function IncidentPanel({ siteId }) {
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const refresh = useCallback(async () => {
    try { setData(await siteApi(siteId).incident()); setError('') }
    catch (e) { setError(e?.message || t('rescue.incident.unreachable')) }
  }, [siteId])
  useEffect(() => {
    const initial = setTimeout(refresh, 0)
    const id = setInterval(refresh, 5000)
    return () => {
      clearTimeout(initial)
      clearInterval(id)
    }
  }, [refresh])
  async function start() {
    if (!window.confirm(t('rescue.incident.confirm'))) return
    setBusy(true); setError('')
    try { await siteApi(siteId).startIncident({ confirm: true }); await refresh() }
    catch (e) { setError(e?.message || t('rescue.incident.unreachable')) }
    finally { setBusy(false) }
  }
  const status = data?.status
  const evidence = data?.evidence
  const stage = status?.stage || status?.state || 'idle'
  const canStart = data?.available && data?.recovery_enabled === true && status?.state === 'idle'
  const times = evidence?.earliest && evidence?.latest
    ? dateTime(evidence.earliest * 1000) + ' – ' + dateTime(evidence.latest * 1000)
    : t('rescue.incident.noEvidence')
  const stageLabel = t('rescue.incident.stages.' + stage)
  return (
    <section style={{ border: '1px solid var(--gd-danger)', borderRadius: 'var(--gd-radius-lg)', padding: '16px 20px', marginBottom: 20, background: 'var(--gd-bg-surface)' }}>
      <div style={{ display: 'flex', alignItems: 'flex-start', gap: 12, flexWrap: 'wrap' }}>
        <Icon name="shield-alert" size={24} style={{ color: 'var(--gd-danger-text)' }} />
        <div style={{ flex: 1, minWidth: 200 }}>
          <h2 style={{ fontSize: 17, margin: 0 }}>{t('rescue.incident.title')}</h2>
          <p style={{ color: 'var(--gd-text-muted)', fontSize: 13, lineHeight: 1.8 }}>{t('rescue.incident.description')}</p>
        </div>
        <Button variant="primary" size="sm" disabled={!canStart || busy} onClick={start}>{t('rescue.incident.start')}</Button>
      </div>
      {!data && !error && <p>{t('rescue.incident.loading')}</p>}
      {data && !data.available && <p style={{ color: 'var(--gd-text-muted)' }}>{t('rescue.incident.notEnrolled')}</p>}
      {data?.available && data.recovery_enabled !== true && <p style={{ color: 'var(--gd-text-muted)' }}>{t('rescue.incident.readOnly')}</p>}
      {(error || data?.error) && <p role="alert" style={{ color: 'var(--gd-danger-text)' }}>{error || t('rescue.incident.unreachable')}</p>}
      {status && <>
        <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
          <Badge variant={status.isolated ? 'warning' : 'neutral'}>{status.isolated ? t('rescue.incident.isolated') : t('rescue.incident.notIsolated')}</Badge>
          <strong>{stageLabel}</strong>
        </div>
        {status.error && <p role="alert">{status.error}</p>}
        {status.backup && <p>{t('rescue.incident.backup')}: {status.backup.file_count} {t('rescue.incident.files')}</p>}
        {status.packages && <p>{t('rescue.incident.reinstalled')}: {status.packages.reinstalled?.length || 0} · {t('rescue.incident.unresolved')}: {status.packages.unresolved?.length || 0}</p>}
        {status.scan && <p>{t('rescue.incident.findings')}: {status.scan.finding_count} · {t('rescue.incident.quarantined')}: {status.scan.quarantined_count}</p>}
        {status.database && <p>{t('rescue.incident.dbAudit')}: {status.database.database_tables} {t('rescue.incident.tables')} · {status.database.marker_count} {t('rescue.incident.findings')}</p>}
        {status.origin && <p>{t('rescue.incident.origin')}: {t('rescue.incident.unconfirmed')}{status.origin.earliest_candidate_mtime ? ' · ' + dateTime(status.origin.earliest_candidate_mtime * 1000) : ''}</p>}
        {status.blockers?.length > 0 && <ul>{status.blockers.map(b => <li key={b}>{b}</li>)}</ul>}
        {status.packages?.unresolved?.length > 0 && <details><summary>{t('rescue.incident.unresolved')}</summary><ul>{status.packages.unresolved.map((p,i) => <li key={i}>{p.kind} / {p.slug}: {p.reason}</li>)}</ul></details>}
        {status.database?.administrators?.length > 0 && <details><summary>{t('rescue.incident.adminReview')}</summary><ul>{status.database.administrators.map((a,i) => <li key={i}>{a.login} · {a.registered}</li>)}</ul></details>}
        {status.database?.findings?.length > 0 && <details><summary>{t('rescue.incident.dbAudit')}</summary><ul>{status.database.findings.map((a,i) => <li key={i}>{a.table || 'SQL'} · {a.line} · {a.reason}</li>)}</ul></details>}
        {status.scan?.findings?.length > 0 && <details><summary>{t('rescue.incident.findings')}</summary><ul>{status.scan.findings.map((a,i) => <li key={i}>{a.path}: {a.reason}</li>)}</ul></details>}
      </>}
      {evidence && <div style={{ borderTop: '1px solid var(--gd-border)', marginTop: 16, paddingTop: 12 }}>
        <strong>{t('rescue.incident.timeline')}</strong>
        <p style={{ fontSize: 12, color: 'var(--gd-text-muted)' }}>{times} · {evidence.total || 0} {t('rescue.incident.events')} · {t('rescue.incident.retention')}</p>
        {evidence.storage && <p style={{ fontSize: 12, color: 'var(--gd-text-muted)' }}>
          {t('rescue.incident.compressedEvents')}: {evidence.storage.archived_events || 0} · gzip: {((evidence.storage.gzip_bytes || 0) / 1048576).toFixed(2)} MB
        </p>}
        <details open><summary>{t('rescue.incident.latestEvents')}</summary>
          <div style={{ maxHeight: 280, overflow: 'auto', fontSize: 12, lineHeight: 1.8 }}>
            {evidence.events?.slice(0, 30).map((e,i) => <div key={i} style={{ borderBottom: '1px solid var(--gd-border-subtle)', padding: '6px 0', overflowWrap: 'anywhere' }}>
              {dateTime(e.ts * 1000)} · {e.kind === 'file' ? e.details?.change : e.method + ' ' + (e.status || '')} · <code>{e.path}</code>{e.peer ? ' · ' + e.peer : ''}
            </div>)}
          </div>
        </details>
        <p style={{ fontSize: 12, color: 'var(--gd-text-muted)' }}>{t('rescue.incident.limitations')}</p>
      </div>}
    </section>
  )
}

