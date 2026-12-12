import test from 'node:test'
import assert from 'node:assert/strict'
import { createServer } from 'node:http'
process.env.AUTH_SECRET = 'test-only-secret-with-more-than-32-characters'
process.env.PEER_RELAY_SECRET = 'test-only-peer-secret'
const { config, publicApiBase } = await import('../src/config.js')
const { regionalRoute, signHeaders, verifySignature } = await import('../src/connector.js')
const { connectorFetch } = await import('../src/peer-relay.js')
const { createApp } = await import('../src/index.js')

test('Iran and international choices stay on the selected region; unknown auto preserves discovery', () => {
  assert.equal(regionalRoute({hosting:{egress:'ir'}},'intl'),'peer')
  assert.equal(regionalRoute({hosting:{egress:'ir'}},'ir'),'direct')
  assert.equal(regionalRoute({hosting:{egress:'intl',region:'ir'}},'ir'),'peer')
  assert.equal(regionalRoute({hosting:{egress:'auto',region:'unknown'}},'intl'),null)
  config.serverRegion='intl';config.peerPanelUrl='https://wp.nabuxai.ir'
  assert.equal(publicApiBase({}, {hosting:{egress:'ir',callbackUrl:'https://old.example'}}),'https://wp.nabuxai.ir/api/peer')
  config.serverRegion='ir';config.peerPanelUrl='https://ai.digiwp.com'
  assert.equal(publicApiBase({}, {hosting:{egress:'intl'}}),'https://ai.digiwp.com/api/peer')
})
test('strict peer route never falls back to direct when peer is unavailable', async () => {
  config.peerRelay.url=''
  await assert.rejects(connectorFetch('https://not-used.invalid',{}, {route:'peer'}), /not configured/)
})
test('callback relay preserves raw signed bytes and rejects unsigned or unknown routes', async () => {
  const seen=[]
  const owner=createServer((req,res)=>{
    let raw='';req.on('data',c=>raw+=c);req.on('end',()=>{
      seen.push({path:req.url,raw,headers:req.headers})
      const ok=verifySignature('test-site-key',{timestamp:req.headers['x-digiwp-timestamp'],nonce:req.headers['x-digiwp-nonce'],signature:req.headers['x-digiwp-signature'],rawBody:raw})
      res.statusCode=ok?200:401;res.setHeader('Content-Type','application/json');res.end(JSON.stringify({ok}))
    })
  })
  await new Promise(r=>owner.listen(0,'127.0.0.1',r))
  config.peerRelay.url='http://127.0.0.1:'+owner.address().port
  const app=createApp(); const srv=app.listen(0,'127.0.0.1');await new Promise(r=>srv.once('listening',r))
  try {
    const base='http://127.0.0.1:'+srv.address().port+'/v1/peer/connector/'
    const raw='{ "kind": "update_run", "summary": {} }'
    const headers={'Content-Type':'application/json',...signHeaders('test-site-key','site1',raw)}
    const r=await fetch(base+'report',{method:'POST',body:raw,headers})
    assert.equal(r.status,200);assert.equal(seen[0].path,'/connector/report');assert.equal(seen[0].raw,raw)
    assert.equal((await fetch(base+'report',{method:'POST',body:raw,headers:{'Content-Type':'application/json'}})).status,401)
    assert.equal((await fetch(base+'anything',{method:'POST',body:raw,headers})).status,404)
    assert.equal(seen.length,1)
  } finally { srv.closeAllConnections();owner.closeAllConnections();await new Promise(r=>srv.close(r));await new Promise(r=>owner.close(r)) }
})
