import test from 'node:test'
import assert from 'node:assert/strict'
import crypto from 'node:crypto'
import { config } from '../src/config.js'
import { createPayment, verifyPayment, _setFetchForTests } from '../src/payments/nabupay.js'
const ref='INV-IR-1234567890ABCDEF'
config.payments.nabupay={url:'https://pay.nabuxai.ir',appId:'generic-client',secret:'mock-secret'}
let amount=9900000, status='paid', metadata={digiwp_invoice_id:'inv_test'}, calls=[]
_setFetchForTests(async(url,init)=>{
  calls.push({url,init})
  const ts=init.headers['X-NabuGate-Timestamp']
  assert.equal(init.headers['X-NabuGate-Signature'],crypto.createHmac('sha256','mock-secret').update('generic-client:'+ts+':'+(init.body||'')).digest('hex'))
  if(init.method==='POST') {
    const b=JSON.parse(init.body)
    assert.equal(b.amount_minor,9900000);assert.equal(b.currency,'IRT');assert.equal(b.gateway,'auto');assert.equal(b.customer.country,'IR')
    assert.equal(b.metadata.digiwp_invoice_id,'inv_test')
    return Response.json({success:true,invoice_number:ref,amount_minor:amount,currency:'IRT',checkout_url:'https://pay.nabuxai.ir/pay/'+ref})
  }
  return Response.json({success:true,invoice_number:ref,service_name:'digiwp',currency:'IRT',amount_minor:amount,status,metadata,refunded_minor:0})
})
test('hosted Iranian checkout uses exact toman amount and validates signed response', async()=>{
  const result=await createPayment({amount:9900000,invoiceId:'inv_test',description:'Agency',callback:'https://wp.nabuxai.ir/api/billing/nabupay/callback'})
  assert.equal(result.ref,ref);assert.equal(result.payUrl,'https://pay.nabuxai.ir/pay/'+ref)
})
test('only verified matching invoice is paid; pending, changed amount or metadata cannot activate',async()=>{
  const opts={ref,amount:9900000,invoiceId:'inv_test'}
  assert.equal((await verifyPayment(opts)).paid,true)
  status='pending';assert.equal((await verifyPayment(opts)).paid,false)
  status='paid';amount=9900001;await assert.rejects(verifyPayment(opts),/mismatch/);amount=9900000
  metadata={digiwp_invoice_id:'another'};await assert.rejects(verifyPayment(opts),/mismatch/)
})
test('a configured NabuPay business id rides along so its installment gateways are offered', async()=>{
  calls=[]
  await createPayment({amount:9900000,invoiceId:'inv_test',description:'Agency',callback:'https://wp.nabuxai.ir/api/billing/nabupay/callback'})
  assert.equal(JSON.parse(calls[0].init.body).business_id,undefined)
  config.payments.nabupay.businessId=22
  try {
    calls=[]
    await createPayment({amount:9900000,invoiceId:'inv_test',description:'Agency',callback:'https://wp.nabuxai.ir/api/billing/nabupay/callback'})
    assert.equal(JSON.parse(calls[0].init.body).business_id,22)
  } finally { config.payments.nabupay.businessId=null }
})
