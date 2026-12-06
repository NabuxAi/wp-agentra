import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, useOutletContext } from 'react-router-dom'
import PageHead from '../../layouts/PageHead.jsx'
import { site as siteApi } from '../../lib/api.js'
import { getLang } from '../../lib/i18n.js'
import './SiteTools.css'

const labels = {
 fa: {title:'مدیریت قالب و ابزارهای AI',sub:'مدیریت مستقیم وردپرس با اتصال امن سایت؛ پیش‌نمایش قالب بدون تغییر سایت اصلی',themes:'قالب‌های نصب‌شده',install:'نصب قالب جدید',url:'آدرس HTTPS فایل ZIP یا شناسه قالب WordPress.org',installBtn:'نصب بدون فعال‌سازی',preview:'پیش‌نمایش',activate:'فعال‌سازی',active:'فعال',refresh:'به‌روزرسانی',tools:'همه ابزارهای متصل',search:'جستجوی ابزار، افزونه، محتوا، ووکامرس…',args:'پارامترهای ابزار (JSON)',run:'اجرای ابزار',result:'نتیجه واقعی',ai:'گفتگو با دستیار AI',confirm:'این عملیات ممکن است سایت را تغییر دهد. اجرای آن را تأیید می‌کنید؟',live:'فعال‌سازی قالب ظاهر سایت زنده را تغییر می‌دهد. آیا تأیید می‌کنید؟',view:'نقش شما فقط امکان مشاهده فهرست ابزارها را دارد.',pending:'در حال دریافت اطلاعات…',approval:'این عملیات به تأیید نیاز دارد.',previewOpen:'باز کردن پیش‌نمایش',empty:'قالبی دریافت نشد.',sample:'قالب پیکسلی گیم‌سیتی',choose:'یک ابزار انتخاب کنید',read:'فقط خواندنی',mutating:'تغییر سایت',sensitive:'حساس / نیازمند بررسی',schema:'راهنمای پارامترها',noResult:'سرور نتیجه اجرای واقعی برنگرداند.',invalid:'آدرس HTTPS معتبر یا شناسه قالب وارد کنید.',noTools:'ابزارها دریافت نشدند.',manual:'این صفحه اقدامات دستی را با سطح دسترسی فعلی اجرا می‌کند. نصب، فعال‌سازی و حذف جداگانه‌اند.'},
 en: {title:'Themes & AI tools',sub:'Manage WordPress through the site connection; preview inactive themes without changing production',themes:'Installed themes',install:'Install a theme',url:'HTTPS ZIP URL or WordPress.org theme slug',installBtn:'Install without activating',preview:'Preview',activate:'Activate',active:'Active',refresh:'Refresh',tools:'All connected tools',search:'Search tools, plugins, content, WooCommerce…',args:'Tool arguments (JSON)',run:'Run tool',result:'Actual result',ai:'Open AI assistant',confirm:'This operation may change the site. Confirm execution?',live:'Activating this theme changes the live website. Continue?',view:'Your role only allows viewing the tool catalogue.',pending:'Loading…',approval:'This operation requires approval.',previewOpen:'Open preview',empty:'No themes returned.',sample:'Game City Pixel theme',choose:'Select a tool',read:'Read only',mutating:'Site change',sensitive:'Sensitive / review',schema:'Argument schema',noResult:'No actual execution result was returned.',invalid:'Enter a valid HTTPS URL or theme slug.',noTools:'No tools returned.',manual:'Manual actions use your existing permissions. Installation, activation and removal are separate.'}
}
const zipLabels = {
  fa: {
    pick: 'انتخاب فایل ZIP',
    drop: 'فایل ZIP قالب را اینجا رها کنید یا آن را از دستگاه انتخاب کنید.',
    limit: 'حداکثر حجم فایل ۱۶ مگابایت است.',
    remove: 'حذف فایل انتخاب‌شده',
    uploading: 'در حال ارسال و نصب قالب…',
    opening: 'در حال باز کردن پیش‌نمایش…',
    noPreview: 'وردپرس لینک معتبر پیش‌نمایش برنگرداند.',
    timedOut: 'پاسخ سایت بیش از حد طول کشید. دوباره امتحان کنید.',
    installFailed: 'وردپرس نصب قالب را تأیید نکرد. وضعیت قالب‌های نصب‌شده را بررسی کنید.',
    invalid_zip: 'یک فایل ZIP سالم انتخاب کنید.',
    zip_limits: 'حجم فایل یا تعداد لایه‌های ZIP از حد مجاز بیشتر است.',
    theme_missing: 'داخل بسته و ZIPهای آن قالب قابل نصب وردپرس پیدا نشد.',
    multiple_themes: 'این بسته چند قالب دارد. فایل ZIP قالب موردنظرتان را انتخاب کنید.',
    upload_busy: 'آپلود دیگری در جریان است. کمی بعد دوباره تلاش کنید.',
  },
  en: {
    pick: 'Choose ZIP',
    drop: 'Drop the theme ZIP here or choose it from your device.',
    limit: 'Maximum file size is 16 MB.',
    remove: 'Remove selected file',
    uploading: 'Uploading and installing theme…',
    opening: 'Opening preview…',
    noPreview: 'WordPress returned no valid preview link.',
    timedOut: 'The site took too long to respond. Please try again.',
    installFailed: 'WordPress did not confirm installation. Check the installed themes list.',
    invalid_zip: 'Choose a valid ZIP archive.',
    zip_limits: 'The ZIP exceeds the archive size or nesting limits.',
    theme_missing: 'No installable WordPress theme was found in the ZIP or the ZIP files inside it.',
    multiple_themes: 'This archive contains multiple themes. Choose the ZIP for the theme you want.',
    upload_busy: 'A theme upload is in progress. Try again in a moment.',
  },
}

const MAX_UPLOAD_BYTES = 16 * 1024 * 1024

function unwrap(response) {
  if (!response?.ok || !response?.relayed || !response.result) {
    throw new Error(response?.message || 'No live connector result')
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
  const language = getLang()
  const l = labels[language] || labels.en
  const zip = zipLabels[language] || zipLabels.en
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
          {siteId === 'game30t-com' && <button
            className="st-btn st-sample"
            type="button"
            disabled={busy}
            onClick={() => {
              setArchive(null)
              setSource('https://wp.nabuxai.ir/assets/gamecity-pixel-1.1.0.zip')
            }}
          >{l.sample}</button>}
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
