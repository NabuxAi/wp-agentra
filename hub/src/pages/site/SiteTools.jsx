import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, useOutletContext } from 'react-router-dom'
import PageHead from '../../layouts/PageHead.jsx'
import { site as siteApi } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import './SiteTools.css'

const MAX_UPLOAD_BYTES = 16 * 1024 * 1024

function unwrap(response) {
  if (!response?.ok || !response?.relayed || !response.result) {
    throw new Error(response?.message || t('siteTools.labels.noResult'))
  }
  const result = response.result
  const value = result.content?.find(x => x.type === 'text')?.text
  let data = result.structuredContent ?? result
  if (value) {
    try { data = JSON.parse(value) } catch { data = value }
  }
  if (result.isError || data?.error) {
    throw new Error(typeof data === 'string' ? data : data?.error?.message || data?.error || JSON.stringify(data))
  }
  return data
}

function safeLink(value) {
  try {
    const url = new URL(value)
    return ['http:', 'https:'].includes(url.protocol) ? url.href : null
  } catch {
    return null
  }
}

export default function SiteTools() {
  const { siteId, site } = useOutletContext()
  return <SiteToolsPage key={siteId} siteId={siteId} role={site?.role} />
}

function SiteToolsPage({ siteId, role }) {
  const l = t('siteTools.labels')
  const zip = t('siteTools.upload')
  const api = useMemo(() => siteApi(siteId), [siteId])
  const manager = ['owner', 'admin'].includes(role)
  const [catalog, setCatalog] = useState([])
  const [themes, setThemes] = useState([])
  const [active, setActive] = useState('')
  const [source, setSource] = useState('')
  const [archive, setArchive] = useState(null)
  const [dragging, setDragging] = useState(false)
  const [search, setSearch] = useState('')
  const [chosen, setChosen] = useState('')
  const [args, setArgs] = useState('{}')
  const [pending, setPending] = useState(null)
  const [error, setError] = useState('')
  const [result, setResult] = useState(null)
  const [preview, setPreview] = useState(null)
  const [loading, setLoading] = useState(true)
  const busy = pending !== null
  const selected = catalog.find(tool => tool.name === chosen)

  const explain = useCallback((error) => {
    if (error.name === 'TimeoutError') return zip.timedOut
    if (error.status === 413) return zip.zip_limits
    return zip[error.data?.code] || error.message
  }, [zip])

  const call = useCallback(async (name, params, approved, signal) => {
    const response = await api.runAction(name, { args: params, ...(approved ? { approved: true } : {}) }, signal)
    if (response?.requiresApproval) throw new Error(l.approval)
    return unwrap(response)
  }, [api, l])

  const fetchThemes = useCallback(async (signal) => {
    const data = await call('list_themes', {}, false, signal)
    if (!Array.isArray(data?.themes)) throw new Error(l.empty)
    return data
  }, [call, l])

  const showThemes = useCallback((data) => {
    setThemes(data.themes)
    setActive(data.active || '')
  }, [])

  const refresh = useCallback((signal) => {
    return Promise.allSettled([api.toolCatalog(signal), manager ? fetchThemes(signal) : null])
      .then(([tools, installed]) => {
        if (signal.reason?.name === 'AbortError') return
        if (tools.status === 'fulfilled') setCatalog(tools.value.tools || [])
        if (installed.status === 'fulfilled' && installed.value) showThemes(installed.value)
        const failed = [tools, installed].find(item => item.status === 'rejected')
        setError(failed ? explain(failed.reason) : '')
        setLoading(false)
      })
  }, [api, explain, fetchThemes, manager, showThemes])

  useEffect(() => {
    if (!role) return
    const controller = new AbortController()
    refresh(AbortSignal.any([controller.signal, AbortSignal.timeout(45000)]))
    return () => controller.abort()
  }, [refresh, role])

  function refreshFromButton() {
    setLoading(true)
    setError('')
    refresh(AbortSignal.timeout(45000))
  }

  async function perform(name, params = {}, { kind = 'mutating', refreshThemes = false, file = null } = {}) {
    if (busy || !manager) return
    const approved = kind !== 'read'
    if (approved && !window.confirm(name === 'activate_theme' ? l.live : l.confirm)) return

    // Open within the click event so the browser permits it after the relay replies.
    const tab = name === 'preview_url' ? window.open('about:blank', '_blank') : null
    if (tab) {
      tab.opener = null
      tab.document.title = l.preview
      tab.document.body.textContent = zip.opening
    }
    setPending({ name, theme: params.theme })
    setError('')
    setResult(null)
    setPreview(null)
    try {
      const signal = AbortSignal.timeout(name === 'install_theme' ? 75000 : 45000)
      const data = file
        ? unwrap(await api.uploadTheme(file, signal))
        : await call(name, params, approved, signal)
      if (name === 'preview_url') {
        const url = safeLink(data?.preview_url)
        if (!url) throw new Error(zip.noPreview)
        setPreview({ theme: params.theme, url })
        if (tab && !tab.closed) tab.location.replace(url)
      } else if (name === 'install_theme' && !data?.installed) {
        throw new Error(zip.installFailed)
      }
      setResult(data)
      if (file) setArchive(null)
      if (refreshThemes) showThemes(await fetchThemes(AbortSignal.timeout(45000)))
    } catch (error) {
      if (tab && !tab.closed) tab.close()
      setError(explain(error))
    } finally {
      setPending(null)
    }
  }

  function selectArchive(files) {
    if (busy || !files.length) return
    const file = files[0]
    if (files.length !== 1 || !file.name.toLowerCase().endsWith('.zip') || !file.size) {
      setError(zip.invalid_zip)
      return
    }
    if (file.size > MAX_UPLOAD_BYTES) {
      setError(zip.limit)
      return
    }
    setSource('')
    setArchive(file)
    setError('')
  }

  function install(event) {
    event.preventDefault()
    if (archive) {
      perform('install_theme', {}, { file: archive, refreshThemes: true })
      return
    }
    const input = source.trim()
    const link = safeLink(input)
    const params = link?.startsWith('https://')
      ? { zip_url: link, activate: false }
      : /^[a-z0-9][a-z0-9-]*$/.test(input)
        ? { slug: input, activate: false }
        : null
    if (!params) {
      setError(l.invalid)
      return
    }
    perform('install_theme', params, { refreshThemes: true })
  }

  function execute() {
    if (!selected) return
    try {
      const params = JSON.parse(args)
      if (!params || Array.isArray(params) || typeof params !== 'object') throw new Error('JSON object required')
      if (['edit_file', 'edit_file_with_backup'].includes(selected.name) &&
          (typeof params.path !== 'string' || !params.path.trim() || typeof params.search !== 'string' ||
           !params.search.length || typeof params.replace !== 'string' ||
           (params.replace_all !== undefined && typeof params.replace_all !== 'boolean'))) {
        throw new Error(l.editInput)
      }
      perform(selected.name, params, {
        kind: selected.kind,
        refreshThemes: ['install_theme', 'activate_theme', 'delete_theme'].includes(selected.name),
      })
    } catch (error) {
      setError(error.message)
    }
  }

  const filtered = catalog.filter(tool => (tool.name + ' ' + (tool.description || '')).toLowerCase().includes(search.toLowerCase()))
  const previewLink = preview && <a className="st-btn primary" href={preview.url} target="_blank" rel="noopener noreferrer">{l.previewOpen}</a>

  return <div className="dwp-site-tools">
    <PageHead title={l.title} subtitle={l.sub} action={<Link className="st-btn" to={'/site/' + siteId + '/assistant'}>{l.ai}</Link>} />
    <p className="st-note">{l.manual}</p>
    {error && <div role="alert" className="st-error">{error}</div>}
    {role && loading && <p role="status">{l.pending}</p>}
    {!manager && role && <p className="st-note">{l.view}</p>}
    {manager && <>
      <section className="st-card">
        <div className="st-head">
          <h2>{l.install}</h2>
          <button className="st-btn" disabled={busy || loading} onClick={refreshFromButton}>{l.refresh}</button>
        </div>
        <form onSubmit={install}>
          <div
            className={'st-dropzone' + (dragging ? ' is-dragging' : '')}
            onDragOver={event => {
              if (!event.dataTransfer.types.includes('Files')) return
              event.preventDefault()
              event.dataTransfer.dropEffect = busy ? 'none' : 'copy'
              setDragging(!busy)
            }}
            onDragLeave={event => {
              if (!event.currentTarget.contains(event.relatedTarget)) setDragging(false)
            }}
            onDrop={event => {
              event.preventDefault()
              setDragging(false)
              selectArchive(event.dataTransfer.files)
            }}
          >
            <div>
              <p id="st-upload-instructions">{zip.drop}</p>
              <small>{zip.limit}</small>
            </div>
            <input
              id="st-archive"
              className="st-file-input"
              aria-describedby="st-upload-instructions"
              type="file"
              accept=".zip,application/zip"
              disabled={busy}
              onChange={event => {
                selectArchive(event.target.files)
                event.target.value = ''
              }}
            />
            <label className="st-btn" htmlFor="st-archive">{zip.pick}</label>
          </div>
          {archive && <div className="st-file st-row">
            <bdi>{archive.name}</bdi>
            <button className="st-btn" type="button" disabled={busy} onClick={() => setArchive(null)}>{zip.remove}</button>
          </div>}
          <label htmlFor="st-source">{l.url}</label>
          <div className="st-row">
            <input
              id="st-source"
              dir="ltr"
              disabled={busy}
              value={source}
              onChange={event => {
                setSource(event.target.value)
                setArchive(null)
              }}
              placeholder="https://example.com/theme.zip"
            />
            <button className="st-btn primary" type="submit" disabled={busy || (!archive && !source.trim())}>{l.installBtn}</button>
          </div>
          {pending?.name === 'install_theme' && <p role="status">{zip.uploading}</p>}
        </form>
      </section>
      <section className="st-card">
        <h2>{l.themes}</h2>
        <div className="st-themegrid">{themes.map(theme => <article className="st-theme" key={theme.stylesheet}>
          <strong>{theme.name}</strong>
          <small dir="ltr">{theme.stylesheet} · {theme.version}</small>
          <div className="st-row">
            {theme.active || active === theme.stylesheet ? <span className="st-active">{l.active}</span> : <>
              <button
                className="st-btn"
                disabled={busy}
                onClick={() => perform('preview_url', { theme: theme.stylesheet }, { kind: 'read' })}
              >{pending?.name === 'preview_url' && pending.theme === theme.stylesheet ? zip.opening : l.preview}</button>
              <button
                className="st-btn"
                disabled={busy}
                onClick={() => perform('activate_theme', { theme: theme.stylesheet }, { kind: 'sensitive', refreshThemes: true })}
              >{l.activate}</button>
            </>}
            {preview?.theme === theme.stylesheet && previewLink}
          </div>
        </article>)}</div>
        {!themes.length && !loading && <p>{l.empty}</p>}
        {preview && !themes.some(theme => theme.stylesheet === preview.theme) && previewLink}
      </section>
    </>}
    <section className="st-card">
      <div className="st-head">
        <h2>{l.tools} ({catalog.length})</h2>
        <button className="st-btn" onClick={refreshFromButton} disabled={busy || loading}>{l.refresh}</button>
      </div>
      <input aria-label={l.search} value={search} onChange={event => setSearch(event.target.value)} placeholder={l.search} />
      <div className="st-catalog">
        <div className="st-list">
          {filtered.map(tool => <button
            key={tool.name}
            className={'st-tool ' + (chosen === tool.name ? 'chosen' : '')}
            onClick={() => {
              setChosen(tool.name)
              setArgs('{}')
            }}
          >
            <strong dir="ltr">{tool.name}</strong>
            <small>{l[tool.kind] || l.sensitive}</small>
          </button>)}
          {!filtered.length && !loading && <p>{l.noTools}</p>}
        </div>
        <div className="st-detail">{selected ? <>
          <h3 dir="ltr">{selected.name}</h3>
          <p>{selected.description}</p>
          <details><summary>{l.schema}</summary><pre dir="ltr">{JSON.stringify(selected.inputSchema || {}, null, 2)}</pre></details>
          <label htmlFor="st-args">{l.args}</label>
          <textarea id="st-args" dir="ltr" rows={7} value={args} onChange={event => setArgs(event.target.value)} />
          <button className="st-btn primary" disabled={busy || !manager} onClick={execute}>{l.run}</button>
        </> : <p>{l.choose}</p>}</div>
      </div>
    </section>
    {result !== null && <section className="st-card">
      <h2>{l.result}</h2>
      <pre dir="ltr">{typeof result === 'string' ? result : JSON.stringify(result, null, 2)}</pre>
    </section>}
  </div>
}
