import test from 'node:test'
import assert from 'node:assert/strict'
import { enrolledSite, callIncidentAgent } from '../src/incident-agent.js'
const c = { url:'http://10.0.0.1:18787', token:'x'.repeat(64), sites:{s1:'example.test'} }
const s = { id:'s1', url:'https://example.test', paired:true }
test('incident enrollment requires both pinned id and site hostname',()=>{
  assert.deepEqual(enrolledSite(s,c),{siteId:'s1',host:'example.test'})
  assert.equal(enrolledSite({...s,id:'other'},c),null)
  assert.equal(enrolledSite({...s,url:'https://other.test'},c),null)
  assert.equal(enrolledSite({...s,paired:false},c),null)
})
test('explicit confirmation is mandatory; no network for unenrolled site',async()=>{
  const fetcher = ()=>{throw new Error('unexpected')}
  assert.equal((await callIncidentAgent(s,{config:c,start:true,fetcher})).status,400)
  assert.equal((await callIncidentAgent({...s,id:'other'},{config:c,fetcher})).available,false)
})
test('incident request uses pinned private agent and fixed action',async()=>{
  const res=await callIncidentAgent(s,{config:c,start:true,confirm:true,fetcher:async(url,opts)=>{
    assert.equal(String(url),'http://10.0.0.1:18787/v1/site/example.test/s1/start')
    assert.equal(opts.method,'POST')
    assert.deepEqual(JSON.parse(opts.body),{confirm:true})
    assert.equal(opts.redirect,'error')
    return {ok:true,json:async()=>({state:'queued'})}
  }})
  assert.equal(res.state,'queued')
})

