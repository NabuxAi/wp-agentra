// ============================================================
// The gateway's return trip. Public: the customer's browser arrives here from
// the bank page with no panel session.
//
// Nothing the browser sends is trusted to decide the outcome. The transid only
// finds OUR invoice; the amount verified is the invoice's own; and only the
// gateway's server-side verify can settle it. The browser is always sent on to
// the panel's billing page, which reads the invoice from the API.
// ============================================================
import express, { Router } from 'express'
import { config } from '../config.js'
import { limiter, clientIp } from '../security/ratelimit.js'
import { invoices, verifyAndSettle, maskCard } from '../payments.store.js'
import { callbackPath, nabuCallbackPath } from './billing.js'

const router = Router()

const panelBilling = (query) => `${config.publicPanelUrl || ''}/app/billing?${new URLSearchParams(query)}`

const callbackLimit = limiter('billing-callback', {
  limit: 60, windowMs: 60 * 1000, keyFn: (req) => clientIp(req, { trustProxy: config.trustProxy }),
  message: 'billing.limit.checkout',
})

router.all(callbackPath, express.urlencoded({ extended: false, limit: '16kb' }), callbackLimit, async (req, res) => {
  const field = (k) => {
    const v = req.body?.[k] ?? req.query?.[k]
    return typeof v === 'string' ? v.trim().slice(0, 80) : ''
  }
  const transid = field('transid')
  const inv = transid ? await invoices.byRef(transid).catch(() => null) : null
  if (!inv) return res.redirect(303, panelBilling({ payment: 'unknown' }))
  try {
    await verifyAndSettle(inv, { final: true, bankRef: field('tracking_number') || null, cardMask: maskCard(field('cardnumber')) })
  } catch (e) {
    // Unreachable gateway: the money may have moved, so the invoice stays
    // pending and the billing page offers a re-check.
    console.error(`[payments] verify on return failed for ${inv.id}: ${e.message}`)
  }
  return res.redirect(303, panelBilling({ invoice: inv.id }))
})

// Browser and webhook are merely a hint; only our saved invoice and a fresh
// verification from NabuPay can activate any subscription.
async function nabuReturn(req, res, webhook = false) {
  let inv = null
  if (webhook) {
    const ref = req.body?.invoice_number || req.body?.data?.invoice_number || req.body?.invoice?.number
    if (typeof ref !== 'string' || !/^INV-IR-[A-Z0-9]{16}$/.test(ref)) return res.sendStatus(400)
    inv = await invoices.byRef(ref, 'nabupay').catch(() => null)
    if (!inv) return res.sendStatus(404)
  } else {
    // The bank returns the payer here with its own fields; our invoice id rides
    // in the URL we gave NabuPay. Only NabuPay's answer, after it has asked the
    // bank, can settle it.
    const id = typeof req.query?.invoice === 'string' ? req.query.invoice : ''
    inv = /^inv_[\w-]{1,64}$/.test(id) ? await invoices.byId(id).catch(() => null) : null
    if (!inv || inv.gateway !== 'nabupay') return res.redirect(303, panelBilling({ payment: 'unknown' }))
  }
  try {
    await verifyAndSettle(inv, webhook ? {} : { returnFields: { ...(req.body || {}), ...req.query } })
    if (webhook) return res.json({ ok: true })
  } catch {
    if (webhook) return res.sendStatus(503)
  }
  return res.redirect(303, panelBilling({ invoice: inv.id }))
}
router.all(nabuCallbackPath, express.urlencoded({ extended: false, limit: '16kb' }), callbackLimit, (req, res) => nabuReturn(req,res))
router.post('/billing/nabupay/webhook', callbackLimit, (req,res) => nabuReturn(req,res,true))

export default router
