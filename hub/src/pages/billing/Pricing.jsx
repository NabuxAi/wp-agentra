import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import Icon from '../../lib/icons.jsx'
import { Button } from '../../components/index.js'
import { t, num } from '../../lib/i18n.js'
import { account, getToken } from '../../lib/api.js'
import { canRequestPilot, planAction } from '../../lib/pricing.js'

// Marketing copy per plan id. Feature lists are kept honest: only capabilities
// that exist in the product are listed. Prices come from the API so the page
// stays data-driven.
// Strings are i18n keys (pricing.*), translated at render.
const PLAN_DETAILS = {
  base: {
    subtitle: 'pricing.plans.base.subtitle',
    cta: 'pricing.pilotCta',
    variant: 'secondary',
    features: [
      { t: 'pricing.plans.base.f1' },
      { t: 'pricing.plans.base.f2' },
      { t: 'pricing.plans.base.f3' },
      { t: 'pricing.plans.base.f4' },
      { t: 'pricing.plans.base.f5' },
    ],
  },
  pro: {
    subtitle: 'pricing.plans.pro.subtitle',
    cta: 'pricing.pilotCta',
    variant: 'primary',
    features: [
      { t: 'pricing.plans.pro.head', head: true },
      { t: 'pricing.plans.pro.f1' },
      { t: 'pricing.plans.pro.f2' },
      { t: 'pricing.plans.pro.f3' },
      { t: 'pricing.plans.pro.f4' },
      { t: 'pricing.plans.pro.f5' },
    ],
  },
  agency: {
    subtitle: 'pricing.plans.agency.subtitle',
    // Same pilot request the other plans make — no real sales contact exists
    // yet, and a "contact sales" button that only requests a pilot would be
    // a label lying about its destination. Revisit when a support address is.
    cta: 'pricing.pilotCta',
    variant: 'secondary',
    features: [
      { t: 'pricing.plans.agency.head', head: true },
      { t: 'pricing.plans.agency.f1' },
      // No Telegram report here: the daily digest goes to the operator's fixed
      // TELEGRAM_CHAT_ID, not to site owners — same reason Landing omits it.
      { t: 'pricing.plans.agency.f2' },
    ],
  },
}

// Feature-comparison rows. A cell is an i18n key string, { n, mono }, or { icon }.
const ROWS = [
  { label: 'pricing.rows.sites', base: { n: 1, mono: true }, pro: { n: 5, mono: true }, agency: 'pricing.cells.unlimited' },
  { label: 'pricing.rows.autoUpdates', base: { icon: 'check' }, pro: { icon: 'check' }, agency: { icon: 'check' } },
  { label: 'pricing.rows.malwareScan', base: 'pricing.cells.daily', pro: 'pricing.cells.daily', agency: 'pricing.cells.daily' },
  { label: 'pricing.rows.dbBackup', base: 'pricing.cells.onSite', pro: 'pricing.cells.onSite', agency: 'pricing.cells.onSite' },
  { label: 'pricing.rows.integrity', base: { icon: 'minus' }, pro: { icon: 'check' }, agency: { icon: 'check' } },
  { label: 'pricing.rows.conflict', base: { icon: 'minus' }, pro: { icon: 'check' }, agency: { icon: 'check' } },
  { label: 'pricing.rows.rescue', base: { icon: 'minus' }, pro: { icon: 'check' }, agency: { icon: 'check' } },
  { label: 'pricing.rows.support', base: 'pricing.cells.ticket', pro: 'pricing.cells.ticket', agency: 'pricing.cells.priority' },
]

const TRUST = []

function ValueCell({ v, pro, last }) {
  const style = {
    padding: '13px 16px',
    textAlign: 'center',
    fontSize: 13,
    borderBottom: last ? 'none' : '1px solid var(--gd-border-subtle)',
    ...(pro ? { background: 'var(--gd-primary-subtle)' } : {}),
  }
  if (v && v.icon) {
    const isCheck = v.icon === 'check'
    return (
      <div style={style}>
        <Icon name={v.icon} size={isCheck ? 17 : 16} style={{ color: isCheck ? 'var(--gd-success)' : 'var(--gd-text-disabled)' }} />
      </div>
    )
  }
  const text = typeof v === 'string' ? t(v) : num(v.n)
  const textStyle = {
    ...style,
    ...(pro ? { fontWeight: 700 } : {}),
    ...(v && v.mono ? { fontFamily: 'var(--gd-font-mono)' } : {}),
  }
  return <div style={textStyle}>{text}</div>
}

function formatTrial(days) {
  if (days == null) return null
  return days === 0 ? t('pricing.trial.lastDay') : t('pricing.trial.daysLeft', { count: days })
}

export default function Pricing() {
  const [plans, setPlans] = useState(null)
  const [subscription, setSubscription] = useState(null)
  const [error, setError] = useState(null)
  const [requesting, setRequesting] = useState(null)
  const [requestOk, setRequestOk] = useState(null)
  const [cycle, setCycle] = useState('yearly')
  const [canPay, setCanPay] = useState(false)
  const navigate = useNavigate()
  const signedIn = !!getToken()

  useEffect(() => {
    let alive = true
    // Read the actual subscription, not just the trial flag. A paid period
    // that has ended is still a paid account and cannot request another trial.
    // Anonymous visitors must never call an authenticated billing endpoint.
    Promise.all([account.plans(), signedIn ? account.billing() : null,
      signedIn ? null : account.billingAvailability().catch(() => null)])
      .then(([p, billing, avail]) => {
        if (!alive) return
        setPlans(p)
        setSubscription(billing?.subscription || null)
        setCanPay(!!(signedIn ? billing?.payment?.configured : avail?.payment?.configured))
      })
      .catch((e) => alive && setError(e?.message || t('pricing.loadFailed')))
    return () => { alive = false }
  }, [signedIn])

  async function requestPilot(planId) {
    if (!canRequestPilot(subscription)) return navigate('/app/billing')
    setRequesting(planId)
    setRequestOk(null)
    try {
      const res = await account.requestPilot(planId)
      setRequestOk({ planId, message: t('pricing.requestOk') })
      if (res?.subscription) {
        setSubscription(res.subscription)
      }
    } catch (e) {
      // A payment or another tab may have changed eligibility since loading.
      // Show the updated subscription instead of a confusing trial conflict.
      if (['already_paid', 'pilot_already_used'].includes(e?.data?.code)) {
        navigate('/app/billing')
      } else {
        setRequestOk({ planId, error: e?.message || t('pricing.requestFailed') })
      }
    } finally {
      setRequesting(null)
    }
  }

  const toggleOption = (active) => ({
    padding: '9px 20px',
    borderRadius: 999,
    fontSize: 13.5,
    fontWeight: 700,
    cursor: 'pointer',
    border: 'none',
    display: 'inline-flex',
    alignItems: 'center',
    gap: 8,
    ...(active
      ? { background: 'var(--gd-bg-surface)', color: 'var(--gd-text)', boxShadow: 'var(--gd-shadow-xs)' }
      : { background: 'transparent', color: 'var(--gd-text-secondary)' }),
  })

  if (error) {
    return (
      <div style={{ background: 'var(--gd-bg-app)', color: 'var(--gd-text)', minHeight: '60vh', padding: 40, textAlign: 'center' }}>
        <Icon name="alert-triangle" size={32} style={{ color: 'var(--gd-warning)', marginBottom: 12 }} />
        <div style={{ fontSize: 16, fontWeight: 700 }}>{t('pricing.loadError')}</div>
        <div style={{ fontSize: 14, color: 'var(--gd-text-secondary)', marginTop: 8 }}>{error}</div>
        <Button variant="secondary" size="sm" onClick={() => window.location.reload()} style={{ marginTop: 16 }}>{t('common.retry')}</Button>
      </div>
    )
  }

  if (!plans) return null

  const isYearly = cycle === 'yearly'
  const checkoutUrl = (planId) => `/checkout?plan=${encodeURIComponent(planId)}&months=${isYearly ? 12 : 1}`
  const onPlanAction = (action, planId) => {
    if (action === 'buy' || action === 'renew') {
      const target = checkoutUrl(planId)
      return signedIn ? navigate(target) : navigate('/login', { state: { returnTo: target } })
    }
    if (action === 'signIn') return navigate('/login', { state: { returnTo: '/pricing' } })
    if (action === 'manage') return navigate('/app/billing')
    if (action === 'pilot') return requestPilot(planId)
  }
  const actionLabel = { buy: 'pricing.buy', renew: 'billing.renew', pilot: 'pricing.pilotCta',
    manage: 'pricing.manage', signIn: 'pricing.signIn', unavailable: 'pricing.unavailable' }

  return (
    <div style={{ background: 'var(--gd-bg-app)', color: 'var(--gd-text)' }}>
      {/* Hero */}
      <div style={{ textAlign: 'center', maxWidth: 640, margin: '0 auto', padding: '46px 24px 10px' }}>
        <span style={{ display: 'inline-flex', alignItems: 'center', gap: 7, fontSize: 12.5, fontWeight: 700, color: 'var(--gd-success-text)', background: 'var(--gd-success-bg)', border: '1px solid var(--gd-success-border)', borderRadius: 999, padding: '6px 13px' }}>
          <Icon name={canPay ? 'lock' : 'info'} size={14} /> {canPay ? t('pricing.badgePay') : t('pricing.badge')}
        </span>
        <h1 style={{ fontSize: 34, fontWeight: 800, letterSpacing: '-.02em', margin: '18px 0 0', lineHeight: 1.2 }}>{t('pricing.title')}</h1>
        <p style={{ fontSize: 15, lineHeight: 1.85, color: 'var(--gd-text-secondary)', margin: '12px 0 0' }}>{t('pricing.lead')}</p>
        {subscription?.isTrialing && (
          <div style={{ marginTop: 16, fontSize: 13.5, color: 'var(--gd-success-text)', background: 'var(--gd-success-bg)', border: '1px solid var(--gd-success-border)', borderRadius: 'var(--gd-radius-lg)', padding: '10px 16px', display: 'inline-block' }}>
            <Icon name="sparkles" size={15} style={{ marginInlineEnd: 8 }} />
            {formatTrial(subscription.daysLeftInTrial)}
          </div>
        )}
        {subscription?.status === 'active' && (
          <div role="status" style={{ marginTop: 16, fontSize: 13.5, lineHeight: 1.8, color: 'var(--gd-text-secondary)' }}>
            {subscription.paidExpired ? t('pricing.paidExpired') : t('pricing.paidActive')}
            {!canPay && <div>{t('pricing.paymentUnavailable')}</div>}
          </div>
        )}
      </div>

      {/* Billing cycle toggle */}
      <div style={{ display: 'flex', justifyContent: 'center', margin: '24px 0 6px' }}>
        <div style={{ display: 'inline-flex', background: 'var(--gd-bg-subtle)', border: '1px solid var(--gd-border)', borderRadius: 999, padding: 4, gap: 3 }}>
          <button type="button" style={toggleOption(!isYearly)} onClick={() => setCycle('monthly')}>{t('pricing.monthly')}</button>
          <button type="button" style={toggleOption(isYearly)} onClick={() => setCycle('yearly')}>
            {t('pricing.yearly')}
            <span style={{ fontSize: 11, fontWeight: 700, color: 'var(--gd-success-text)', background: 'var(--gd-success-bg)', borderRadius: 999, padding: '2px 8px' }}>{t('pricing.yearlyBonus', { n: 2 })}</span>
          </button>
        </div>
      </div>

      {/* Plan cards */}
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(min(100%,280px),1fr))', gap: 20, alignItems: 'start', maxWidth: 1120, margin: '0 auto', padding: '28px clamp(16px,4vw,40px) 8px' }}>
        {plans.map((plan) => {
          const detail = PLAN_DETAILS[plan.id] || { subtitle: null, cta: 'pricing.choosePlan', variant: 'secondary', features: [] }
          const monthly = plan.price
          const yearly = plan.price * 10
          const monthlyEquiv = Math.round(yearly / 12 / 1000) * 1000
          const big = isYearly ? num(yearly) : num(monthly)
          const unit = isYearly ? t('pricing.perYear') : t('pricing.perMonth')
          const sub = isYearly ? t('pricing.monthlyEquiv', { amount: num(monthlyEquiv) }) : null
          const requested = requestOk?.planId === plan.id
          const busy = requesting === plan.id
          const action = planAction({ subscription, signedIn, paymentConfigured: canPay, planId: plan.id })
          return (
            <div key={plan.id} style={{ background: 'var(--gd-bg-surface)', border: plan.popular ? '2px solid var(--gd-primary)' : '1px solid var(--gd-border)', borderRadius: 'var(--gd-radius-xl)', padding: 26, boxShadow: plan.popular ? 'var(--gd-shadow-lg)' : 'var(--gd-shadow-xs)', position: 'relative', display: 'flex', flexDirection: 'column', gap: 16 }}>
              {plan.popular && (
                <span style={{ position: 'absolute', top: -12, insetInlineStart: 26, background: 'var(--gd-primary)', color: '#fff', fontSize: 11, fontWeight: 700, borderRadius: 999, padding: '4px 12px' }}>{t('pricing.popular')}</span>
              )}
              <div>
                <div style={{ fontSize: 17, fontWeight: 800 }}>{plan.name}</div>
                <div style={{ fontSize: 12.5, color: 'var(--gd-text-muted)', marginTop: 3 }}>{detail.subtitle ? t(detail.subtitle) : ''}</div>
              </div>
              <div>
                <div style={{ display: 'flex', alignItems: 'baseline', flexWrap: 'wrap', gap: 6 }}>
                  <span style={{ fontSize: 30, fontWeight: 800, fontFamily: 'var(--gd-font-mono)', color: plan.popular ? 'var(--gd-primary)' : 'inherit' }}>{big}</span>
                  <span style={{ fontSize: 13, color: 'var(--gd-text-muted)' }}>{unit}</span>
                </div>
                {sub && <div style={{ fontSize: 12, color: 'var(--gd-text-muted)', marginTop: 4 }}>{sub}</div>}
              </div>
              <Button
                variant={detail.variant}
                size="lg"
                fullWidth
                disabled={requesting !== null || action === 'unavailable'}
                leftIcon={busy ? 'loader' : undefined}
                onClick={() => onPlanAction(action, plan.id)}
              >
                {busy ? t('pricing.submitting') : t(actionLabel[action])}
              </Button>
              {requested && (
                <div style={{ fontSize: 12.5, color: requestOk.error ? 'var(--gd-danger)' : 'var(--gd-success-text)', textAlign: 'center' }}>
                  {requestOk.error ? (
                    <><Icon name="alert-circle" size={14} /> {requestOk.error}</>
                  ) : (
                    <><Icon name="check" size={14} /> {requestOk.message}</>
                  )}
                </div>
              )}
              <div style={{ display: 'flex', flexDirection: 'column', gap: 11, fontSize: 13.5, color: 'var(--gd-text-secondary)' }}>
                {detail.features.map((f) => (
                  <span key={f.t} style={{ display: 'flex', gap: 9, ...(f.head ? { fontWeight: 600, color: 'var(--gd-text)' } : {}) }}>
                    <Icon name="check" size={17} style={{ color: f.head ? 'var(--gd-primary)' : 'var(--gd-success)', flex: '0 0 auto' }} /> {t(f.t)}
                  </span>
                ))}
              </div>
            </div>
          )
        })}
      </div>

      {/* Feature comparison table */}
      <div style={{ maxWidth: 1120, margin: '0 auto', padding: '34px clamp(16px,4vw,40px) 10px' }}>
        <div style={{ fontSize: 16, fontWeight: 800, marginBottom: 14 }}>{t('pricing.compare')}</div>
        <div style={{ background: 'var(--gd-bg-surface)', border: '1px solid var(--gd-border)', borderRadius: 'var(--gd-radius-lg)', boxShadow: 'var(--gd-shadow-xs)', overflowX: 'auto' }}>
          <div style={{ display: 'grid', minWidth: 580, gridTemplateColumns: '1.6fr 1fr 1fr 1fr' }}>
            <div style={{ padding: '14px 20px', background: 'var(--gd-bg-subtle)', borderBottom: '1px solid var(--gd-border)', fontSize: 12.5, fontWeight: 700, color: 'var(--gd-text-muted)' }}>{t('pricing.feature')}</div>
            <div style={{ padding: '14px 16px', background: 'var(--gd-bg-subtle)', borderBottom: '1px solid var(--gd-border)', textAlign: 'center', fontSize: 13.5, fontWeight: 800 }}>{t('pricing.cols.base')}</div>
            <div style={{ padding: '14px 16px', background: 'var(--gd-primary-subtle)', borderBottom: '1px solid var(--gd-primary-border)', textAlign: 'center', fontSize: 13.5, fontWeight: 800, color: 'var(--gd-primary)' }}>{t('pricing.cols.pro')}</div>
            <div style={{ padding: '14px 16px', background: 'var(--gd-bg-subtle)', borderBottom: '1px solid var(--gd-border)', textAlign: 'center', fontSize: 13.5, fontWeight: 800 }}>{t('pricing.cols.agency')}</div>
            {ROWS.map((row, i) => {
              const last = i === ROWS.length - 1
              return (
                <div key={row.label} style={{ display: 'contents' }}>
                  <div style={{ padding: '13px 20px', borderBottom: last ? 'none' : '1px solid var(--gd-border-subtle)', fontSize: 13, color: 'var(--gd-text-secondary)' }}>{t(row.label)}</div>
                  <ValueCell v={row.base} last={last} />
                  <ValueCell v={row.pro} pro last={last} />
                  <ValueCell v={row.agency} last={last} />
                </div>
              )
            })}
          </div>
        </div>
      </div>

      {/* Trust badges */}
      <div style={{ maxWidth: 1120, margin: '0 auto', padding: '14px 40px 44px' }}>
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 12, justifyContent: 'center' }}>
          {TRUST.map((b) => (
            <span key={b.t} style={{ display: 'inline-flex', alignItems: 'center', gap: 8, fontSize: 13, color: 'var(--gd-text-secondary)', background: 'var(--gd-bg-surface)', border: '1px solid var(--gd-border)', borderRadius: 999, padding: '9px 15px' }}>
              <Icon name={b.icon} size={16} style={{ color: b.color }} /> {b.t}
            </span>
          ))}
        </div>
      </div>
    </div>
  )
}
