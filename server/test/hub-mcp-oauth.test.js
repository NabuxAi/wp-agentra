import test from 'node:test'
import assert from 'node:assert/strict'
import crypto from 'node:crypto'
import { request } from 'node:http'

const dsn=process.env.CB_TEST_DATABASE_URL
if(!dsn){
  test('OAuth database integration (set CB_TEST_DATABASE_URL)',{skip:true},()=>{})
}else{
  const schema='test_hub_mcp_oauth'
  process.env.DATABASE_URL=dsn+(dsn.includes('?')?'&':'?')+'options='+encodeURIComponent('-c search_path='+schema)
  process.env.AUTH_SECRET='test-only-secret-more-than-32-characters'
  process.env.PUBLIC_BASE_URL='https://api.digiwp.com/v1'
  process.env.PUBLIC_PANEL_URL='https://ai.digiwp.com'
  const {pool,query,init}=await import('../src/db.js')
  const {signToken}=await import('../src/auth.js')
  const {sessions}=await import('../src/sessions.store.js')
  const {mcpTokens}=await import('../src/mcp-tokens.store.js')
  const {config}=await import('../src/config.js')
  const {createApp}=await import('../src/index.js')
  await query('CREATE SCHEMA '+schema)
  await init()
  const uid='oauth_user'
  await query('INSERT INTO users(id,email,name,pass_hash,created_at) VALUES($1,$2,$3,$4,$5)',[uid,'oauth@example.com','OAuth user','unused',Date.now()])
  const jti=crypto.randomUUID()
  await sessions.create({userId:uid,jti})
  const session=signToken({sub:uid,jti})
  const srv=createApp().listen(0,'127.0.0.1')
  await new Promise(r=>srv.once('listening',r))
  const root='http://127.0.0.1:'+srv.address().port
  const canonical='https://api.digiwp.com/v1/mcp', alias='https://ai.digiwp.com/api/mcp'
  const redirect='https://client.example/callback?source=mcp'
  const verifier=crypto.randomBytes(32).toString('base64url')
  const challenge=crypto.createHash('sha256').update(verifier).digest('base64url')
  async function call(path,{host='api.digiwp.com',method='GET',body,form=false,token}={}){
    const h={Host:host,...(token?{Authorization:'Bearer '+token}:{})}
    if(body!==undefined)h['Content-Type']=form?'application/x-www-form-urlencoded':'application/json'
    const payload=body===undefined?undefined:form?new URLSearchParams(body).toString():JSON.stringify(body)
    return new Promise((resolve,reject)=>{
      const req=request(root+path,{method,headers:h},r=>{
        let raw='';r.on('data',c=>raw+=c);r.on('end',()=>{
          let value=null;try{value=JSON.parse(raw)}catch{}
          resolve({status:r.statusCode,headers:new Headers(r.headers),body:value})
        })
      });req.on('error',reject);req.end(payload)
    })
  }
  const rpc=(token,host='api.digiwp.com',suffix='')=>call('/v1/mcp'+suffix,{host,method:'POST',token,body:{jsonrpc:'2.0',id:1,method:'tools/list'}})
  const register=async(extra={})=>{
    const r=await call('/v1/oauth/register',{method:'POST',body:{client_name:'MCP Test Client',redirect_uris:[redirect],token_endpoint_auth_method:'none',...extra}})
    assert.equal(r.status,201,JSON.stringify(r.body));return r.body
  }
  const begin=async(client,resource=canonical,over={})=>{
    const q=new URLSearchParams({client_id:client.client_id,redirect_uri:redirect,response_type:'code',code_challenge:challenge,code_challenge_method:'S256',scope:'mcp',resource,state:'test-state',...over})
    return call('/v1/oauth/authorize?'+q)
  }
  const consent=async(client,resource=canonical,approve=true)=>{
    const a=await begin(client,resource)
    assert.equal(a.status,303)
    const loc=new URL(a.headers.get('location'))
    assert.equal(loc.origin,'https://ai.digiwp.com')
    const id=loc.searchParams.get('request')
    assert.equal((await call('/v1/oauth/consent/'+id)).status,401)
    const preview=await call('/v1/oauth/consent/'+id,{token:session})
    assert.equal(preview.body.redirectUri,redirect)
    assert.equal(preview.body.resource,resource)
    const r=await call('/v1/oauth/consent/'+id,{method:'POST',token:session,body:{approve}})
    assert.equal(r.status,200,JSON.stringify(r.body))
    assert.equal((await call('/v1/oauth/consent/'+id,{method:'POST',token:session,body:{approve:true}})).status,404)
    const back=new URL(r.body.redirectTo)
    assert.equal(back.searchParams.get('state'),'test-state')
    assert.equal(back.searchParams.get('iss'),'https://api.digiwp.com')
    return back.searchParams
  }
  const exchange=(client,code,over={})=>call('/v1/oauth/token',{method:'POST',form:true,body:{grant_type:'authorization_code',client_id:client.client_id,code,redirect_uri:redirect,code_verifier:verifier,resource:canonical,...over}})
  const refresh=(client,token,resource=canonical)=>call('/v1/oauth/token',{method:'POST',form:true,body:{grant_type:'refresh_token',client_id:client.client_id,refresh_token:token,resource}})
  test('401 advertises exact public resource metadata; both configured domains discover OAuth',async()=>{
    const r=await rpc()
    assert.equal(r.status,401)
    assert.match(r.headers.get('www-authenticate'),/resource_metadata="https:\/\/api\.digiwp\.com\/\.well-known\/oauth-protected-resource\/v1\/mcp"/)
    const m=await call('/.well-known/oauth-protected-resource/v1/mcp')
    assert.equal(m.body.resource,canonical)
    const p=await call('/.well-known/oauth-protected-resource/api/mcp',{host:'ai.digiwp.com'})
    assert.equal(p.body.resource,alias)
    const a=await call('/.well-known/oauth-authorization-server')
    assert.equal(a.body.issuer,'https://api.digiwp.com')
    assert.deepEqual(a.body.code_challenge_methods_supported,['S256'])
    assert.equal((await call('/.well-known/oauth-protected-resource',{host:'untrusted.example'})).status,404)
    assert.equal((await call('/v1/mcp')).status,401)
  })
  test('registered callback, PKCE and resource are required; no unsafe redirects',async()=>{
    const c=await register()
    assert.equal((await call('/v1/oauth/register',{method:'POST',body:{redirect_uris:['http://evil.example/cb']}})).status,400)
    const bad=await begin(c,canonical,{redirect_uri:'https://evil.example/cb'})
    assert.equal(bad.status,400);assert.equal(bad.headers.get('location'),null)
    const pkce=await begin(c,canonical,{code_challenge_method:'plain'})
    assert.equal(new URL(pkce.headers.get('location')).searchParams.get('error'),'invalid_request')
    const invalid=await begin(c,'https://evil.example/mcp')
    assert.equal(new URL(invalid.headers.get('location')).searchParams.get('error'),'invalid_request')
    const denied=await consent(c,canonical,false)
    assert.equal(denied.get('error'),'access_denied');assert.equal(denied.get('code'),null)
  })
  test('authorization code is one-time and audience-bound; tokens rotate, expire and revoke',async()=>{
    const c=await register(), wrong=await register()
    const code=(await consent(c)).get('code')
    assert.equal((await exchange(c,code,{code_verifier:'a'.repeat(43)})).status,400)
    assert.equal((await exchange(c,code,{resource:alias})).status,400)
    assert.equal((await exchange(wrong,code)).status,400)
    const r=await exchange(c,code)
    assert.equal(r.status,200,JSON.stringify(r.body));assert.equal(r.body.expires_in,3600)
    assert.equal((await exchange(c,code)).status,400)
    const token=r.body.access_token
    assert.equal((await rpc(token)).status,200)
    assert.equal((await rpc(token,'ai.digiwp.com')).status,401)
    assert.equal((await rpc(undefined,'api.digiwp.com','?token='+encodeURIComponent(token))).status,401)
    const record=(await mcpTokens.list(uid)).find(t=>t.authMethod==='oauth')
    assert.ok(record)
    assert.equal(record.fileEdit,null)
    assert.equal(record.editWindow,null)
    await query('UPDATE mcp_tokens SET oauth_expires_at=$2 WHERE id=$1',[record.id,Date.now()-1])
    assert.equal((await rpc(token)).status,401)
    const rotated=await refresh(c,r.body.refresh_token)
    assert.equal(rotated.status,200,JSON.stringify(rotated.body))
    assert.equal((await refresh(c,r.body.refresh_token)).status,400)
    assert.equal((await rpc(rotated.body.access_token)).status,200)
    assert.equal((await call('/v1/account/mcp-tokens/'+record.id,{method:'DELETE',token:session})).status,200)
    assert.equal((await rpc(rotated.body.access_token)).status,401)
    assert.equal((await refresh(c,rotated.body.refresh_token)).status,400)
  })
  test('Iran deployment exposes OAuth at its configured api/mcp URL; manual tokens still work',async()=>{
    config.publicBaseUrl='https://wp.nabuxai.ir/api';config.publicPanelUrl='https://wp.nabuxai.ir'
    try {
      const m=await call('/.well-known/oauth-protected-resource/api/mcp',{host:'wp.nabuxai.ir'})
      assert.equal(m.body.resource,'https://wp.nabuxai.ir/api/mcp')
      const a=await call('/.well-known/oauth-authorization-server',{host:'wp.nabuxai.ir'})
      assert.equal(a.body.issuer,'https://wp.nabuxai.ir')
      const old=await mcpTokens.create(uid,'Existing token')
      assert.equal((await rpc(old.token,'wp.nabuxai.ir')).status,200)
      assert.equal((await rpc(undefined,'wp.nabuxai.ir','?token='+old.token)).status,200)
    }finally{config.publicBaseUrl='https://api.digiwp.com/v1';config.publicPanelUrl='https://ai.digiwp.com'}
  })
  test('logging out after consent invalidates an unredeemed code',async()=>{
    const c=await register()
    const code=(await consent(c)).get('code')
    await query('UPDATE sessions SET revoked_at=$2 WHERE user_id=$1',[uid,Date.now()])
    assert.equal((await exchange(c,code)).status,400)
  })
  test.after(async()=>{
    srv.closeAllConnections();await new Promise(r=>srv.close(r))
    await query('DROP SCHEMA '+schema+' CASCADE');await pool.end()
  })
}
