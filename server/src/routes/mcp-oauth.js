// First-party OAuth authorization server for the hub MCP resource.
// Public clients use authorization code + mandatory S256 PKCE; confidential
// clients may additionally authenticate. The panel's existing session and
// explicit user consent are the only path to an authorization code.
import crypto from 'node:crypto'
import { Router, urlencoded } from 'express'
import { one, pool, newId } from '../db.js'
import { config } from '../config.js'
import { requireAuth } from '../auth.js'
import { limiter, clientIp } from '../security/ratelimit.js'
import { tokenHash } from '../mcp-tokens.store.js'
import { oauthConfig, resourceFor, SCOPE } from '../mcp-oauth-config.js'

export const oauthRouter = Router()
export const oauthDiscoveryRouter = Router()
const ACCESS_SECONDS = 3600
const REFRESH_MS = 30 * 86400_000
const random = (prefix = '') => prefix + crypto.randomBytes(32).toString('base64url')
const challengeFor = s => crypto.createHash('sha256').update(s).digest('base64url')
const secretMatches = (raw, hash) => {
  if (typeof raw !== 'string' || !hash) return false
  const a = Buffer.from(tokenHash(raw)), b = Buffer.from(hash)
  return a.length === b.length && crypto.timingSafeEqual(a,b)
}
const err = (res, error, description, status = 400) => res.status(status).json({ error, error_description: description })
const rate = (name, limit) => limiter('mcp-oauth-'+name, { limit, windowMs: 60_000, keyFn: req => clientIp(req,{trustProxy:config.trustProxy}) })
const bounded = (s, max = 2048) => typeof s === 'string' && s.length > 0 && s.length <= max
const allowedRedirect = s => {
  if (!bounded(s) || !/^https?:\/\//i.test(s) || /[\x00-\x20\x7f\\]/.test(s)) return false
  try {
    const u = new URL(s)
    if (u.username || u.password || u.hash || /[\r\n]/.test(s) ||
        ['code','error','error_description','state','iss'].some(k=>u.searchParams.has(k))) return false
    return u.protocol === 'https:' || (u.protocol === 'http:' && ['127.0.0.1','[::1]','localhost'].includes(u.hostname))
  } catch { return false }
}
const scopeOK = s => s === undefined || s === '' || s === SCOPE
const handle = fn => async (req,res,next) => { try { await fn(req,res) } catch(e) { next(e) } }
const noStore = (_req,res,next) => { res.set('Cache-Control','no-store'); res.set('Pragma','no-cache'); next() }
function withConfig(req,res,next) {
  req.oauthConfig = oauthConfig()
  if (!req.oauthConfig) return err(res,'temporarily_unavailable','OAuth is not configured',503)
  next()
}
function requirePanelSession(req,res,next) {
  if (!req.sessionId || req.user?.kind || !/^Bearer /i.test(req.get('authorization') || '')) return err(res,'access_denied','A signed-in panel session is required',401)
  next()
}
function responseUrl(row,c,values) {
  const u = new URL(row.redirect_uri)
  for (const [k,v] of Object.entries(values)) u.searchParams.set(k,v)
  if (row.state != null) u.searchParams.set('state',row.state)
  u.searchParams.set('iss',c.issuer)
  return u.href
}
function resourceDocument(req,res) {
  const c = oauthConfig(), resource = resourceFor(req)
  if (!c || !resource) return res.sendStatus(404)
  const expected = '/.well-known/oauth-protected-resource' + new URL(resource).pathname
  if (req.path !== '/.well-known/oauth-protected-resource' && req.path !== expected) return res.sendStatus(404)
  res.json({ resource, authorization_servers:[c.issuer], scopes_supported:[SCOPE], bearer_methods_supported:['header'], resource_name:'DigiWP MCP' })
}
oauthDiscoveryRouter.get(['/.well-known/oauth-protected-resource','/.well-known/oauth-protected-resource/v1/mcp','/.well-known/oauth-protected-resource/api/mcp'], resourceDocument)
oauthDiscoveryRouter.get('/.well-known/oauth-authorization-server', (req,res) => {
  const c = oauthConfig()
  if (!c || new URL(c.issuer).host.toLowerCase() !== String(req.get('host')||'').toLowerCase()) return res.sendStatus(404)
  res.json({ issuer:c.issuer, authorization_endpoint:c.base+'/oauth/authorize',
    token_endpoint:c.base+'/oauth/token', registration_endpoint:c.base+'/oauth/register',
    revocation_endpoint:c.base+'/oauth/revoke', scopes_supported:[SCOPE],
    response_types_supported:['code'], response_modes_supported:['query'],
    grant_types_supported:['authorization_code','refresh_token'],
    token_endpoint_auth_methods_supported:['none','client_secret_post','client_secret_basic'],
    revocation_endpoint_auth_methods_supported:['none','client_secret_post','client_secret_basic'],
    code_challenge_methods_supported:['S256'], authorization_response_iss_parameter_supported:true })
})

oauthRouter.use('/oauth', noStore, withConfig)
oauthRouter.post('/oauth/register', rate('register',30), handle(async(req,res)=>{
  const b = req.body || {}, uris = b.redirect_uris
  const method = b.token_endpoint_auth_method || 'none'
  if (!Array.isArray(uris) || !uris.length || uris.length>10 || !uris.every(allowedRedirect) ||
      !['none','client_secret_post','client_secret_basic'].includes(method) ||
      (b.response_types && (!Array.isArray(b.response_types)||b.response_types.some(x=>x!=='code')||!b.response_types.includes('code'))) ||
      (b.grant_types && (!Array.isArray(b.grant_types)||b.grant_types.some(x=>!['authorization_code','refresh_token'].includes(x))||!b.grant_types.includes('authorization_code'))) ||
      !scopeOK(b.scope)) return err(res,'invalid_client_metadata','Register a valid redirect URI and authorization-code client')
  const id = random('dwo_'), secret = method==='none'?null:random(), now=Date.now()
  const name = typeof b.client_name==='string' ? b.client_name.trim().slice(0,80)||'MCP client' : 'MCP client'
  await one('INSERT INTO mcp_oauth_clients(id,name,redirect_uris,auth_method,secret_hash,created_at) VALUES($1,$2,$3,$4,$5,$6) RETURNING id',
    [id,name,JSON.stringify([...new Set(uris)]),method,secret?tokenHash(secret):null,now])
  res.status(201).json({client_id:id,client_id_issued_at:Math.floor(now/1000),client_name:name,redirect_uris:uris,
    token_endpoint_auth_method:method,grant_types:['authorization_code','refresh_token'],response_types:['code'],scope:SCOPE,
    ...(secret?{client_secret:secret,client_secret_expires_at:0}:{})})
}))

oauthRouter.get('/oauth/authorize',rate('authorize',60),handle(async(req,res)=>{
  const q = req.query,c=req.oauthConfig
  const client = bounded(q.client_id,128) ? await one('SELECT * FROM mcp_oauth_clients WHERE id=$1',[q.client_id]) : null
  // Never redirect before both client and exact registered redirect are known.
  if (!client || !allowedRedirect(q.redirect_uri) || !client.redirect_uris.includes(q.redirect_uri)) return err(res,'invalid_request','Unknown client or redirect URI')
  const resource = q.resource === undefined ? c.resources[0] : q.resource
  const validState = q.state === undefined || bounded(q.state,1024)
  const row = {redirect_uri:q.redirect_uri,state:validState?q.state:null}
  const fail = (error,description) => res.redirect(303,responseUrl(row,c,{error,error_description:description}))
  if (!validState || !c.resources.includes(resource) || q.response_type!=='code' ||
      q.code_challenge_method!=='S256' || typeof q.code_challenge!=='string' ||
      !/^[A-Za-z0-9_-]{43}$/.test(q.code_challenge)) return fail('invalid_request','Authorization code with S256 PKCE and valid resource required')
  if (!scopeOK(q.scope)) return fail('invalid_scope','Unsupported scope')
  const id=random('req_')
  await one('DELETE FROM mcp_oauth_requests WHERE expires_at <= $1 RETURNING id',[Date.now()])
  await one('INSERT INTO mcp_oauth_requests(id,client_id,redirect_uri,resource,challenge,state,expires_at) VALUES($1,$2,$3,$4,$5,$6,$7) RETURNING id',
    [id,client.id,q.redirect_uri,resource,q.code_challenge,q.state??null,Date.now()+10*60_000])
  res.redirect(303,c.panel+'/oauth/authorize?request='+encodeURIComponent(id))
}))

oauthRouter.get('/oauth/consent/:id',requireAuth,requirePanelSession,rate('consent-read',60),handle(async(req,res)=>{
  const row=await one('SELECT r.*, c.name FROM mcp_oauth_requests r JOIN mcp_oauth_clients c ON c.id=r.client_id WHERE r.id=$1 AND r.decided_at IS NULL AND r.expires_at>$2',[req.params.id,Date.now()])
  if(!row) return err(res,'invalid_request','Authorization request expired or already used',404)
  res.json({clientName:row.name,redirectUri:row.redirect_uri,resource:row.resource,scope:SCOPE})
}))
oauthRouter.post('/oauth/consent/:id',requireAuth,requirePanelSession,rate('consent',30),handle(async(req,res)=>{
  const approve=req.body?.approve
  if(typeof approve!=='boolean') return err(res,'invalid_request','Consent decision is required')
  const code=approve?random('code_'):null,now=Date.now()
  const row=await one('UPDATE mcp_oauth_requests SET user_id=$2,decided_at=$3,code_hash=$4,expires_at=$5,session_id=$6 WHERE id=$1 AND decided_at IS NULL AND expires_at>$3 RETURNING *',
    [req.params.id,req.user.sub,now,code?tokenHash(code):null,now+5*60_000,req.sessionId])
  if(!row) return err(res,'invalid_request','Authorization request expired or already used',404)
  res.json({redirectTo:responseUrl(row,req.oauthConfig,approve?{code}:{error:'access_denied'})})
}))

async function clientFrom(req) {
  const b=req.body||{},authorization=req.get('authorization')||''
  let id=b.client_id,secret=b.client_secret,method=secret!==undefined?'client_secret_post':'none'
  if (authorization) {
    if (!/^Basic [A-Za-z0-9+/=]+$/i.test(authorization)||secret!==undefined) return null
    try {
      const raw=Buffer.from(authorization.slice(6),'base64').toString('utf8'),idx=raw.indexOf(':')
      if(idx<1) return null
      const basicId=decodeURIComponent(raw.slice(0,idx)),basicSecret=decodeURIComponent(raw.slice(idx+1))
      if(id!==undefined&&id!==basicId) return null
      id=basicId;secret=basicSecret;method='client_secret_basic'
    } catch { return null }
  }
  if(!bounded(id,128)) return null
  const c=await one('SELECT * FROM mcp_oauth_clients WHERE id=$1',[id])
  return c && c.auth_method===method && (method==='none'||secretMatches(secret,c.secret_hash))?c:null
}
const form=urlencoded({extended:false,limit:'16kb',parameterLimit:30})
function credentials() {
  const access=random('dwmcp_oauth_'), refresh=random('dwr_'), now=Date.now()
  return {access,refresh,now,body:{access_token:access,refresh_token:refresh,token_type:'Bearer',expires_in:ACCESS_SECONDS,scope:SCOPE}}
}
oauthRouter.post('/oauth/token',rate('token',60),form,handle(async(req,res)=>{
  const b=req.body||{},c=await clientFrom(req)
  if(!c) return err(res,'invalid_client','Client authentication failed',401)
  if(!scopeOK(b.scope)) return err(res,'invalid_scope','Unsupported scope')
  const resource=b.resource===undefined?req.oauthConfig.resources[0]:b.resource
  if(!req.oauthConfig.resources.includes(resource)) return err(res,'invalid_target','Unsupported resource')
  const cred=credentials()
  if(b.grant_type==='authorization_code'){
    if(!bounded(b.code,128)||!allowedRedirect(b.redirect_uri)||typeof b.code_verifier!=='string'||!/^[A-Za-z0-9._~-]{43,128}$/.test(b.code_verifier)) return err(res,'invalid_grant','Invalid authorization code or verifier')
    const db=await pool.connect()
    try{
      await db.query('BEGIN')
      // Consume the code atomically; a wrong verifier/resource does not consume it.
      const r=(await db.query('DELETE FROM mcp_oauth_requests WHERE code_hash=$1 AND client_id=$2 AND redirect_uri=$3 AND resource=$4 AND challenge=$5 AND expires_at>$6 AND user_id IS NOT NULL RETURNING user_id,session_id',
        [tokenHash(b.code),c.id,b.redirect_uri,resource,challengeFor(b.code_verifier),cred.now])).rows[0]
      if(!r){await db.query('ROLLBACK');return err(res,'invalid_grant','Invalid or expired authorization code')}
      // A code approved just before logout/account deletion cannot create a
      // new grant after the session has been revoked. Lock the live session
      // so account deletion's revoke-sessions step cannot race token issuance.
      const session=(await db.query('SELECT id FROM sessions WHERE id=$1 AND user_id=$2 AND revoked_at IS NULL AND expires_at>$3 FOR UPDATE',[r.session_id,r.user_id,cred.now])).rows[0]
      if(!session){await db.query('ROLLBACK');return err(res,'invalid_grant','The authorizing session has ended')}
      // Serialize OAuth grants for the account and preserve the existing token limit.
      await db.query('SELECT id FROM users WHERE id=$1 FOR UPDATE',[r.user_id])
      const live=(await db.query('SELECT COUNT(*)::int AS n FROM mcp_tokens WHERE user_id=$1 AND revoked_at IS NULL AND (oauth_client_id IS NULL OR oauth_refresh_expires_at>$2)',[r.user_id,cred.now])).rows[0]
      if(live.n>=20){await db.query('ROLLBACK');return err(res,'access_denied','Revoke an existing connection in the MCP panel first')}
      await db.query('INSERT INTO mcp_tokens(id,user_id,name,token_hash,created_at,oauth_client_id,oauth_resource,oauth_expires_at,oauth_refresh_hash,oauth_refresh_expires_at) VALUES($1,$2,$3,$4,$5,$6,$7,$8,$9,$10)',
        [newId('mcpt_'),r.user_id,c.name,tokenHash(cred.access),cred.now,c.id,resource,cred.now+ACCESS_SECONDS*1000,tokenHash(cred.refresh),cred.now+REFRESH_MS])
      await db.query('COMMIT')
      return res.json(cred.body)
    }catch(e){await db.query('ROLLBACK').catch(()=>{});throw e}finally{db.release()}
  }
  if(b.grant_type==='refresh_token'){
    if(!bounded(b.refresh_token,128))return err(res,'invalid_grant','Invalid refresh token')
    // Rotate both credentials atomically. The previous refresh token and
    // access token stop working immediately, and revoked grants stay revoked.
    const r=await one('UPDATE mcp_tokens SET token_hash=$1,oauth_refresh_hash=$2,oauth_expires_at=$3 WHERE oauth_refresh_hash=$4 AND oauth_client_id=$5 AND oauth_resource=$6 AND revoked_at IS NULL AND oauth_refresh_expires_at>$7 RETURNING id',
      [tokenHash(cred.access),tokenHash(cred.refresh),cred.now+ACCESS_SECONDS*1000,tokenHash(b.refresh_token),c.id,resource,cred.now])
    if(!r)return err(res,'invalid_grant','Invalid, expired or revoked refresh token')
    return res.json(cred.body)
  }
  return err(res,'unsupported_grant_type','Use authorization_code or refresh_token')
}))
oauthRouter.post('/oauth/revoke',rate('revoke',60),form,handle(async(req,res)=>{
  const c=await clientFrom(req)
  if(!c)return err(res,'invalid_client','Client authentication failed',401)
  if(bounded(req.body?.token,128)){
    const h=tokenHash(req.body.token)
    await one('UPDATE mcp_tokens SET revoked_at=$1 WHERE oauth_client_id=$2 AND revoked_at IS NULL AND (token_hash=$3 OR oauth_refresh_hash=$3) RETURNING id',[Date.now(),c.id,h])
  }
  res.status(200).end()
}))
