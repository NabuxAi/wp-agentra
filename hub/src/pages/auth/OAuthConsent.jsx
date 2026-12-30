import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useAuth } from '../../lib/auth.jsx'
import { mcpOAuth } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { Button } from '../../components/index.js'
export default function OAuthConsent() {
  const [params]=useSearchParams(), id=params.get('request')||''
  return <ConsentRequest key={id} id={id} />
}

function ConsentRequest({ id }) {
  const {user}=useAuth()
  const [request,setRequest]=useState(null),[error,setError]=useState(id ? '' : t('accountSecurity.mcp.oauthInvalid')),[busy,setBusy]=useState(false)
  useEffect(()=>{
    let alive=true
    if(!id)return
    mcpOAuth.consent(id).then(r=>alive&&setRequest(r)).catch(()=>alive&&setError(t('accountSecurity.mcp.oauthInvalid')))
    return ()=>{alive=false}
  },[id])
  const decide=async approve=>{
    if(busy||!request)return
    setBusy(true);setError('')
    try{
      const r=await mcpOAuth.decide(id,approve)
      if(!r.redirectTo)throw new Error()
      window.location.assign(r.redirectTo)
    }catch{setError(t('accountSecurity.mcp.oauthInvalid'));setBusy(false)}
  }
  return <main style={{minHeight:'100vh',display:'grid',placeItems:'center',padding:20,background:'var(--gd-bg-app)',color:'var(--gd-text)'}}>
    <section className="gd-card gd-card--p-lg" style={{maxWidth:520,width:'100%',padding:24,overflowWrap:'anywhere'}}>
      <h1 style={{fontSize:23}}>{t('accountSecurity.mcp.oauthTitle')}</h1>
      {error&&<p role="alert">{error}</p>}
      {!request&&!error&&<p>{t('common.loading')}</p>}
      {request&&<>
        <p><b>{request.clientName}</b> — {t('accountSecurity.mcp.oauthConsent')}</p>
        <p style={{fontSize:12}}>{t('accountSecurity.mcp.oauthUnverifiedClient')}</p>
        <p>{user?.email}</p>
        <p>{t('accountSecurity.mcp.oauthPermissions')}</p>
        <div style={{fontSize:12}}><b>{t('accountSecurity.mcp.oauthCallback')}</b><div dir="ltr">{request.redirectUri}</div></div>
        <div style={{fontSize:12,marginTop:8}}><b>MCP</b><div dir="ltr">{request.resource}</div></div>
        <div style={{display:'flex',gap:12,flexWrap:'wrap',marginTop:22}}>
          <Button disabled={busy} onClick={()=>decide(true)}>{t('accountSecurity.mcp.oauthAllow')}</Button>
          <Button disabled={busy} variant="secondary" onClick={()=>decide(false)}>{t('common.cancel')}</Button>
        </div>
      </>}
    </section>
  </main>
}
