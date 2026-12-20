import crypto from 'node:crypto'
import { config } from '../config.js'
import { GatewayError } from './aqayepardakht.js'

const HOSTS = new Set(['https://pay.nabuxai.ir', 'https://pay.nabuxai.com'])
const refPattern = /^INV-IR-[A-Z0-9]{16}$/
let fetchImpl = (...args) => fetch(...args)
export const _setFetchForTests = fn => { fetchImpl = fn || ((...args) => fetch(...args)) }
export const configured = () => HOSTS.has(config.payments.nabupay.url) && !!config.payments.nabupay.secret && !!config.payments.nabupay.appId
function unavailable(message) { return new GatewayError(message, { transient: true }) }
async function request(path, payload) {
  if (!configured()) throw unavailable('NabuPay not configured')
  const { url, secret, appId } = config.payments.nabupay
  const body = payload === undefined ? '' : JSON.stringify(payload)
  const ts = String(Math.floor(Date.now()/1000))
  const signature = crypto.createHmac('sha256', secret).update(appId+':'+ts+':'+body).digest('hex')
  let res, data
  try {
    res = await fetchImpl(url+path, {
      method: payload === undefined ? 'GET' : 'POST',
      redirect: 'error', signal: AbortSignal.timeout(20000),
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-NabuGate-App-Id': appId, 'X-NabuGate-Timestamp': ts, 'X-NabuGate-Signature': signature },
      ...(payload === undefined ? {} : { body }),
    })
    data = await res.json()
  } catch { throw unavailable('NabuPay unreachable') }
  if (!res.ok || data?.success !== true) throw unavailable('NabuPay refused request (HTTP '+res.status+')')
  return data
}
export async function createPayment({ amount, invoiceId, description, callback, locale = 'fa' }) {
  if (!Number.isSafeInteger(amount) || amount <= 0) throw unavailable('Invalid toman amount')
  const webhook = new URL(callback)
  webhook.pathname = webhook.pathname.replace(/\/callback$/, '/webhook')
  webhook.search = ''
  const data = await request('/api/v1/pay/checkout', {
    service_name: 'digiwp', gateway: 'auto', amount_minor: amount, currency: 'IRT',
    description, callback_url: callback, webhook_url: webhook.toString(),
    customer: { country: 'IR', locale },
    metadata: { digiwp_invoice_id: invoiceId },
    ...(config.payments.nabupay.businessId ? { business_id: config.payments.nabupay.businessId } : {}),
  })
  let checkout
  try { checkout = new URL(data.checkout_url) } catch { throw unavailable('Invalid NabuPay checkout URL') }
  if (!refPattern.test(data.invoice_number || '') || checkout.origin !== 'https://pay.nabuxai.ir' ||
      checkout.pathname !== '/pay/'+data.invoice_number || checkout.username || checkout.password ||
      data.currency !== 'IRT' || Number(data.amount_minor) !== amount) throw unavailable('NabuPay checkout identity or amount mismatch')
  return { ref: data.invoice_number, payUrl: checkout.toString() }
}
/**
 * The bank's return fields, kept to what a gateway sends: a few dozen short
 * strings. NabuPay asks the bank with them; they prove nothing on their own.
 */
export function cleanReturnFields(fields) {
  const out = {}
  for (const [k, v] of Object.entries(fields || {})) {
    if (Object.keys(out).length >= 40) break
    if (k === 'invoice' || !/^[\w.-]{1,64}$/.test(k) || typeof v !== 'string' || v.length > 1024) continue
    out[k] = v
  }
  return out
}

/**
 * Ask NabuPay about the invoice. With the bank's return fields (the payer's
 * return trip) NabuPay first confirms with the bank — the only way a NabuPay
 * invoice becomes paid when the bank returns the payer to us, not to it.
 */
export async function verifyPayment({ ref, amount, invoiceId, returnFields = null }) {
  if (!refPattern.test(ref || '')) throw unavailable('Invalid NabuPay invoice')
  const path = '/api/v1/pay/verify/'+encodeURIComponent(ref)
  let data
  if (returnFields) {
    const fields = cleanReturnFields(returnFields)
    const status = ['success', 'cancel'].includes(fields.status) ? fields.status : 'success'
    data = await request(path+'?status='+status, fields)
  } else data = await request(path)
  if (data.invoice_number !== ref || data.service_name !== 'digiwp' ||
      data.currency !== 'IRT' || Number(data.amount_minor) !== amount ||
      data.metadata?.digiwp_invoice_id !== invoiceId) throw unavailable('NabuPay verification identity or amount mismatch')
  return { paid: data.status === 'paid' && Number(data.refunded_minor || 0) === 0,
    code: String(data.status || 'pending'), bankRef: data.transaction_id || ref,
    final: ['failed', 'expired', 'cancelled', 'canceled', 'refunded'].includes(data.status) }
}
