// Reference-to-WordPress studio: visual inspiration becomes editable draft blocks.
import { randomUUID } from 'node:crypto'
import { isIP } from 'node:net'
import { lookup } from 'node:dns/promises'
import { config } from './config.js'
import { completionsEndpoint } from './assistant.js'
import * as connector from './connector.js'
import * as events from './events.js'
import { inspectBuilders, createBuilderPayload, BUILDER_IDS } from './design-builders.js'

export class DesignStudioError extends Error {
  constructor(message, status = 400) { super(message); this.status = status }
}
const plans = new Map()
const attempts = new Map()
const MAX_IMAGE = 700 * 1024
const EXPIRES_MS = 20 * 60 * 1000
const clean = (v, cap=200) => String(v ?? '').replace(/[<>\u0000-\u001f]/g,'').trim().slice(0,cap)
const html = v => clean(v,600).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#39;')
const color = (v,fallback) => /^#[0-9a-fA-F]{6}$/.test(v || '') ? v : fallback

export function validateReference({url,imageData}={}) {
  if (Boolean(url) === Boolean(imageData)) throw new DesignStudioError('Provide either a public HTTPS URL or an image.')
  if (imageData) {
    if (typeof imageData !== 'string' || imageData.length > MAX_IMAGE*1.4+128) throw new DesignStudioError('Compress the image to under 700 KB.',413)
    const m = /^data:image\/(png|jpeg|webp);base64,([A-Za-z0-9+/]+={0,2})$/i.exec(imageData)
    if (!m) throw new DesignStudioError('Only PNG, JPEG or WebP images are accepted.')
    const b = Buffer.from(m[2],'base64')
    if (!b.length || b.length > MAX_IMAGE) throw new DesignStudioError('Image must be under 700 KB.',413)
    const png = b.subarray(0,8).equals(Buffer.from([137,80,78,71,13,10,26,10]))
    const jpeg = b[0]===255 && b[1]===216 && b[2]===255
    const webp = b.toString('ascii',0,4)==='RIFF' && b.toString('ascii',8,12)==='WEBP'
    if (!(m[1]==='png'&&png || m[1]==='jpeg'&&jpeg || m[1]==='webp'&&webp)) throw new DesignStudioError('Image header/type mismatch.')
    return {kind:'image',imageData}
  }
  let parsed
  try { parsed = new URL(String(url)) } catch { throw new DesignStudioError('Use a valid HTTPS URL.') }
  if (parsed.protocol!=='https:' || parsed.username || parsed.password || parsed.port || parsed.hostname.includes(':') ||
      !parsed.hostname.includes('.') || isIP(parsed.hostname) || String(url).length>900 ||
      /(^|\.)(localhost|local|internal|test|invalid|onion)$/i.test(parsed.hostname)) {
    throw new DesignStudioError('Use a public HTTPS domain without credentials.')
  }
  parsed.hash=''
  return {kind:'url',url:parsed.toString()}
}

// DNS lookup is a secondary guard. The screenshot provider must ALSO prevent
// internal redirect targets: DNS can change after we inspect an address.
export async function assertPublicReferenceHost(hostname, resolver = lookup) {
  if (/\b(?:nip\.io|sslip\.io|lvh\.me|localtest\.me)$/i.test(hostname)) {
    throw new DesignStudioError('Dynamic local-IP hostnames are not valid references.')
  }
  let answers
  try { answers = await resolver(hostname, {all:true}) }
  catch { throw new DesignStudioError('Reference domain does not resolve publicly.',400) }
  if (!Array.isArray(answers) || answers.length===0) {
    throw new DesignStudioError('Reference domain has no public address.')
  }
  for (const { address } of answers) {
    if (isIP(address)===4) {
      const x=address.split('.').map(Number)
      const blocked=x[0]===0 || x[0]===10 || x[0]===127 || x[0]>=224 ||
        x[0]===169&&x[1]===254 || x[0]===172&&x[1]>=16&&x[1]<=31 ||
        x[0]===192&&[0,168].includes(x[1]) ||
        x[0]===100&&x[1]>=64&&x[1]<=127 ||
        x[0]===198&&x[1]>=18&&x[1]<=19 ||
        x[0]===203&&x[1]===0&&x[2]===113
      if(blocked)throw new DesignStudioError('Reference domain resolves to a private or reserved IP.')
    } else if(isIP(address)===6) {
      if(!/^[23][0-9a-f]{3}:/i.test(address) || /^2001:db8:/i.test(address)) {
        throw new DesignStudioError('Reference domain resolves to a private or reserved IPv6 address.')
      }
    } else throw new DesignStudioError('Reference domain returned an invalid address.')
  }
  return true
}


export function normalizePlan(value) {
  if (!value || typeof value!=='object') throw new DesignStudioError('No design plan returned.',502)
  const p=value.palette||{}, h=value.hero||{}
  const result={
    title:clean(value.title||h.headline||'New landing page',100),
    palette:{background:color(p.background,'#f8fafc'),ink:color(p.ink,'#17202f'),accent:color(p.accent,'#166534')},
    hero:{eyebrow:clean(h.eyebrow,100),headline:clean(h.headline||value.title,160),
      description:clean(h.description,500),cta:clean(h.cta,72)},
    sections:(Array.isArray(value.sections)?value.sections:[]).slice(0,6).map(s=>({
      heading:clean(s.heading,120),description:clean(s.description,500),
      bullets:(Array.isArray(s.bullets)?s.bullets:[]).slice(0,4).map(v=>clean(v,160)).filter(Boolean),
    })).filter(s=>s.heading&&s.description),
  }
  if (!result.hero.headline || result.sections.length<2) throw new DesignStudioError('Incomplete design plan.',502)
  return result
}

export function toBlockSpecs(input) {
  const p=normalizePlan(input)
  const heading=(txt,lvl)=>({name:'core/heading',attributes:{level:lvl},
    content:'<h'+lvl+' class="wp-block-heading">'+html(txt)+'</h'+lvl+'>'})
  const para=txt=>({name:'core/paragraph',content:'<p>'+html(txt)+'</p>'})
  const out=[]
  if(p.hero.eyebrow) out.push({name:'core/paragraph',content:'<p><strong>'+html(p.hero.eyebrow)+'</strong></p>'})
  out.push(heading(p.hero.headline,1))
  if(p.hero.description) out.push(para(p.hero.description))
  if(p.hero.cta) out.push({name:'core/buttons',inner:[
    {name:'core/button',content:'<div class="wp-block-button"><span class="wp-block-button__link wp-element-button">'+html(p.hero.cta)+'</span></div>'},
  ]})
  out.push({name:'core/separator',content:'<hr class="wp-block-separator has-alpha-channel-opacity"/>'})
  for(const s of p.sections){
    out.push(heading(s.heading,2),para(s.description))
    if(s.bullets.length) out.push({name:'core/list',content:'<ul>'+s.bullets.map(v=>'<li>'+html(v)+'</li>').join('')+'</ul>'})
  }
  return out
}

function toolData(result) {
  if(result?.isError) throw new DesignStudioError('WordPress tool rejected the request.',502)
  const raw=result?.content?.find?.(x=>x?.type==='text')?.text
  let data=result?.structuredContent||result
  if(typeof raw==='string') { try{data=JSON.parse(raw)}catch{data={message:raw}} }
  if(data?.ok===false) throw new DesignStudioError(clean(data.message||'WordPress rejected the blocks.'),502)
  return data
}
function rate(userId){
  const now=Date.now(), old=(attempts.get(userId)||[]).filter(t=>t>now-3600000)
  if(old.length>=6) throw new DesignStudioError('Limit: 6 visual previews per hour.',429)
  attempts.set(userId,[...old,now])
}

export async function generateDesign(site,userId,input,{modelRequest=fetch,callTool=connector.callTool,model=config.assistant,dnsResolver=lookup}={}) {
  const ref=validateReference(input)
  if(input?.consent!==true)throw new DesignStudioError('Reference processing consent is required.')
  if(!model?.url||!model?.key) throw new DesignStudioError('Vision assistant is not configured.',503)
  if(!config.live||!site?.paired||!site?.secret||!site?.url) throw new DesignStudioError('Live paired site required.',409)
  if(ref.kind==='url')await assertPublicReferenceHost(new URL(ref.url).hostname,dnsResolver)
  rate(String(userId))
  const target={url:site.url,secret:site.secret,siteKey:site.site_key, hosting: site.hosting}
  const comparison=await inspectBuilders(site,{callTool})
  const choice=String(input?.builder||'auto')
  if(choice!=='auto' && !BUILDER_IDS.includes(choice)) throw new DesignStudioError('Unknown builder.',400)
  const builder=choice==='auto'?comparison.recommended:choice
  const selected=comparison.builders.find(b=>b.id===builder)
  if(!selected?.available) {
    throw new DesignStudioError('This builder is not available on the connected site. Inspect builders for alternatives.',409)
  }
  let imageData=ref.imageData
  if(ref.kind==='url'){
    const shot=toolData(await callTool(target,'screenshot',{url:ref.url,width:960,inline:true}))
    if(!shot?.ready) throw new DesignStudioError('Public screenshot is not ready; retry shortly.',409)
    if(typeof shot.base64!=='string'||shot.base64.length>MAX_IMAGE*4) throw new DesignStudioError('Screenshot is too large.',413)
    imageData='data:image/png;base64,'+shot.base64
  }
  const instructions=[
    'Create an ORIGINAL editable WordPress landing page inspired by this visual reference.',
    'Respect visual hierarchy, colors and spacing; never copy logos, original illustrations, trademarks or proprietary copy.',
    'Never invent metrics, testimonials, pricing or customer names. Use neutral placeholders if business details are absent.',
    'Return only strict JSON: {"title":"string","palette":{"background":"#RRGGBB","ink":"#RRGGBB","accent":"#RRGGBB"},"hero":{"eyebrow":"string","headline":"string","description":"string","cta":"string"},"sections":[{"heading":"string","description":"string","bullets":["string"]}]}',
    'Use 3-5 useful distinctive sections, original text, no HTML, scripts or external images.',
    'Language: '+clean(input?.locale,8)+'; Business brief: '+clean(input?.brief,600),
    'Reference: '+(ref.url||'user image'),
  ].join('\n')
  let response
  try {
    response=await modelRequest(completionsEndpoint(model.url),{
      method:'POST',headers:{'Content-Type':'application/json',Authorization:'Bearer '+model.key},
      body:JSON.stringify({model:model.model,temperature:0.2,max_tokens:2400,messages:[
        {role:'system',content:'Return strict JSON only; original accessible Gutenberg page plan.'},
        {role:'user',content:[{type:'text',text:instructions},{type:'image_url',image_url:{url:imageData,detail:'high'}}]},
      ]}),signal:AbortSignal.timeout(75000),
    })
  } catch { throw new DesignStudioError('Vision provider unavailable.',502) }
  if(!response.ok) throw new DesignStudioError('Vision provider HTTP '+response.status,502)
  const data=await response.json().catch(()=>null)
  const parts=data?.choices?.[0]?.message?.content
  const raw=typeof parts==='string'?parts:Array.isArray(parts)?parts.map(x=>x.text||'').join(''):''
  let parsed
  try { const from=raw.indexOf('{'),to=raw.lastIndexOf('}'); parsed=JSON.parse(raw.slice(from,to+1)) }
  catch { throw new DesignStudioError('Vision provider returned invalid JSON.',502) }
  const plan=normalizePlan(parsed), payload=createBuilderPayload(builder,plan)
  let verified=false
  let warning='This is a structural design plan, not yet a rendered screenshot. Review the WordPress draft before publishing.'
  if(['gutenberg','custom'].includes(builder)){
    const specs=payload.args.specs
    const checked=toolData(await callTool(target,'render_blocks',{specs}))
    if(checked?.ok!==true || checked?.empty_blocks?.length ||
        checked?.parsed_blocks!=null && checked.parsed_blocks!==specs.length) {
      throw new DesignStudioError('WordPress did not validate the preview; no draft created.',502)
    }
    verified=true
    if(checked.warning)warning+=' '+clean(checked.warning,300)
  }
  if(builder==='ux_builder')warning+=' Flatsome UX Builder shortcode mode is experimental and needs editor verification.'
  if(builder==='wpbakery')warning+=' WPBakery shortcode mode is experimental and needs editor verification.'
  for(const [k,v] of plans) if(v.expires<Date.now()) plans.delete(k)
  if(plans.size>=100) plans.delete(plans.keys().next().value)
  const id=randomUUID()
  plans.set(id,{siteId:site.id,userId:String(userId),payload,builder,expires:Date.now()+EXPIRES_MS,used:false})
  return {id,plan,builder,comparison,previewValidated:verified,
    blocks:builder==='elementor'?payload.args.sections.length:payload.args.specs?.length||plan.sections.length,
    sourceType:ref.kind,warning,expiresInSeconds:EXPIRES_MS/1000}
}

export async function createDesignDraft(site,userId,id,{callTool=connector.callTool}={}) {
  const entry=plans.get(id)
  if(!entry||entry.siteId!==site?.id||entry.userId!==String(userId)||entry.used||entry.expires<=Date.now())
    throw new DesignStudioError('Preview expired or already used; generate again.',409)
  if(!config.live||!site.paired||!site.secret) throw new DesignStudioError('Live connector unavailable.',409)
  entry.used=true // No automatic retry after a possibly-successful remote request.
  const result=toolData(await callTool({url:site.url,secret:site.secret,siteKey:site.site_key, hosting: site.hosting},
    entry.payload.tool,entry.payload.args))
  const postId=Number(result.post_id??result.id??result.data?.id)
  const status=result.status??result.data?.status
  if(result?.ok===false || status!=='draft'||!Number.isSafeInteger(postId)||postId<1)
    throw new DesignStudioError('Could not verify that WordPress created a draft. Check your drafts before retrying.',502)
  events.record({siteId:site.id,kind:'action',severity:'info',title:'Design Studio created draft',
    detail:{by:String(userId),postId,builder:entry.builder,status:'draft'}}).catch(()=>{})
  return {ok:true,status:'draft',builder:entry.builder,postId,
    editUrl:/^https?:\/\//.test(result.edit_url||'')?result.edit_url:null}
}
export const designStudioReady=site=>({configured:Boolean(config.assistant?.url&&config.assistant?.key),
  paired:Boolean(config.live&&site?.paired&&site?.secret&&site?.url),maxUploadBytes:MAX_IMAGE,draftOnly:true})
