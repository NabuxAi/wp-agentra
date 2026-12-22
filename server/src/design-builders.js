// Verified WordPress builder adapters. No page builder is silently installed or switched.
import { DesignStudioError, toBlockSpecs, normalizePlan } from './design-studio.js'
import * as connector from './connector.js'

const LABELS={
  gutenberg:'Gutenberg / WordPress Blocks',
  elementor:'Elementor',
  wpbakery:'WPBakery Page Builder',
  visual_composer:'Visual Composer Website Builder',
  bricks:'Bricks Builder',
  divi:'Divi Builder',
  beaver:'Beaver Builder',
  oxygen:'Oxygen Builder',
  ux_builder:'UX Builder (Flatsome)',
  avada:'Avada / Fusion Builder',
  breakdance:'Breakdance',
  brizy:'Brizy',
  siteorigin:'SiteOrigin Page Builder',
  thrive:'Thrive Architect',
  themify:'Themify Builder',
  cornerstone:'Cornerstone',
  kadence:'Kadence Blocks',
  spectra:'Spectra',
  generateblocks:'GenerateBlocks',
  custom:'Custom HTML (WordPress block)',
}
const DETECT=[
  ['avada',/^(fusion-builder|avada-builder)\//i],
  ['breakdance',/^breakdance\//i],
  ['brizy',/^brizy\//i],
  ['siteorigin',/^siteorigin-panels\//i],
  ['thrive',/^thrive-visual-editor\//i],
  ['themify',/^themify-builder\//i],
  ['cornerstone',/^cornerstone\//i],
  ['kadence',/^kadence-blocks\//i],
  ['spectra',/^ultimate-addons-for-gutenberg\//i],
  ['generateblocks',/^generateblocks\//i],
  ['elementor',/elementor\/elementor\.php$/i],
  ['wpbakery',/(?:js_composer\/js_composer\.php|wpbakery\/)/i],
  ['visual_composer',/visualcomposer\/|visual-composer\/|visual_composer\//i],
  ['bricks',/bricks\/|bricks-builder\//i],
  ['divi',/divi-builder\/|et-builder\//i],
  ['beaver',/bb-plugin\/|beaver-builder\//i],
  ['oxygen',/oxygen\/|oxygen-builder\//i],
]
export const BUILDER_IDS=Object.freeze(Object.keys(LABELS))
const verified={gutenberg:true,elementor:true,wpbakery:true,ux_builder:true,custom:true}
function parseTool(result){
  if(result?.isError) throw new DesignStudioError('WordPress connector returned an error.',502)
  const text=result?.content?.find?.(v=>v.type==='text')?.text
  if(typeof text==='string'){try{return JSON.parse(text)}catch{}}
  return result?.structuredContent||result
}
export function compareBuilders(plugins=[],widgets=[],opts={}){
  const active=(plugins||[]).filter(x=>x.active===true)
  const present=new Set(DETECT.filter(([,re])=>active.some(x=>re.test(x.plugin||''))).map(([id])=>id))
  const themes=(opts.themes||[]).filter(t=>t.active)
  for(const theme of themes) {
    const tag=String(theme.stylesheet||'')+' '+String(theme.name||'')+' '+String(theme.template||'')
    if(/(?:^|[\s_-])flatsome(?:$|[\s_-])/i.test(tag))present.add('ux_builder')
    if(/bricks/i.test(tag))present.add('bricks')
    if(/divi/i.test(tag))present.add('divi')
    if(/oxygen/i.test(tag))present.add('oxygen')
  }
  const supportedWidgets=new Set((widgets||[]).map(x=>x.widget))
  const canElementor=present.has('elementor')&&['heading','text-editor','button'].every(w=>supportedWidgets.has(w))
  const available={
    gutenberg:opts.gutenberg!==false,
    elementor:canElementor,
    wpbakery:present.has('wpbakery'),
    ux_builder:present.has('ux_builder'),
    custom:opts.gutenberg!==false&&opts.html!==false,
  }
  return BUILDER_IDS.map(id=>{
    const installed=id==='gutenberg'||id==='custom'||present.has(id)
    const supported=Boolean(verified[id])
    const usable=Boolean(available[id])
    const native=present.has(id)
    const fidelity=id==='custom'?80:id==='elementor'?86:id==='ux_builder'?72:id==='wpbakery'?68:id==='gutenberg'?73:60
    const editability=id==='elementor'?95:id==='gutenberg'?95:id==='ux_builder'?86:id==='wpbakery'?83:id==='custom'?45:75
    const maintainability=id==='gutenberg'?98:id==='custom'?68:id==='elementor'?78:id==='ux_builder'?65:id==='wpbakery'?55:65
    const fit=native?20:id==='gutenberg'?8:0
    const score=Math.min(100,Math.round(fidelity*.4+editability*.3+maintainability*.3+fit))
    return {id,label:LABELS[id],installed,supported,available:usable,
      experimental:['wpbakery','ux_builder'].includes(id),score,criteria:{visualFidelity:fidelity,editability,maintainability},
      reason:!installed?'Not installed on this WordPress site':!supported?
        'Detected but requires a native verified adapter; no fake direct-write support':
        id==='elementor'&&!canElementor?'Required widgets not available from the connected Elementor site':
        id==='ux_builder'?'Experimental Flatsome shortcode draft; verify in UX Builder before publishing':
        id==='wpbakery'?'Experimental shortcode draft only; verify in WPBakery editor before publishing':
        usable?'Creates a draft without changing the live theme':'WordPress block tools unavailable',
      tool:id==='elementor'?'elementor_page_create':['wpbakery','ux_builder'].includes(id)?'create_pages':'create_block_page',
    }
  }).sort((a,b)=>Number(b.available)-Number(a.available)||b.score-a.score)
}
export async function inspectBuilders(site,{callTool=connector.callTool}={}){
  const target={url:site.url,secret:site.secret,siteKey:site.site_key, hosting: site.hosting}
  let plugins=[]
  let pluginInventoryKnown=false
  try {
    const list=parseTool(await callTool(target,'list_plugins',{}))
    if(Array.isArray(list?.plugins)){ plugins=list.plugins; pluginInventoryKnown=true }
  } catch { /* unavailable is not the same as absent */ }
  let widgets=[]
  if(plugins.some(p=>p.active&&/elementor\/elementor\.php$/i.test(p.plugin||''))){
    try {widgets=parseTool(await callTool(target,'list_elementor_widgets',{}))?.widgets||[]}catch{}
  }
  let gutenberg=false
  let html=false
  let themes=[]
  let themeInventoryKnown=false
  try {
    const response=parseTool(await callTool(target,'list_block_types',{}))
    const registry=new Set((response?.block_types||[]).map(b=>b.name))
    gutenberg=response?.ok===true && ['core/paragraph','core/heading','core/list',
      'core/separator','core/buttons','core/button'].every(v=>registry.has(v))
    html=gutenberg&&registry.has('core/html')
  } catch {}
  try {
    const list=parseTool(await callTool(target,'list_themes',{}))
    if(Array.isArray(list?.themes)){themes=list.themes;themeInventoryKnown=true}
  }catch{}
  const builders=compareBuilders(plugins,widgets,{gutenberg,html,themes}).map(b=>{
    if(['gutenberg','custom'].includes(b.id))return b
    if(pluginInventoryKnown&&themeInventoryKnown)return b
    if(b.installed===true)return b
    return {...b,installed:null,available:false,reason:'Builder installation not confirmed: plugin/theme inventory unavailable'}
  })
  return {builders,recommended:builders.find(b=>b.available&&!b.experimental)?.id||null,
    inventory:{pluginsKnown:pluginInventoryKnown,themesKnown:themeInventoryKnown},
    detectedPlugins:plugins.filter(p=>p.active&&DETECT.some(([,re])=>re.test(p.plugin||''))).map(p=>({name:p.name,version:p.version})),
    detectedTheme:themes.find(t=>t.active)?.name||null,
    policy:'Compare active editors first; create draft only; do not change the current theme or builder.'}
}
const safe=v=>String(v||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;')
export function toElementorSections(input){
  const plan=normalizePlan(input), out=[]
  const widget=(name,settings)=>({widget:name,settings})
  const section=widgets=>({settings:{},columns:[{settings:{},widgets}]})
  const hero=[widget('heading',{title:safe(plan.hero.headline),header_size:'h1'})]
  if(plan.hero.eyebrow) hero.unshift(widget('heading',{title:safe(plan.hero.eyebrow),header_size:'h5'}))
  if(plan.hero.description) hero.push(widget('text-editor',{editor:'<p>'+safe(plan.hero.description)+'</p>'}))
  if(plan.hero.cta) hero.push(widget('button',{text:safe(plan.hero.cta),link:{url:''}}))
  out.push(section(hero))
  for(const s of plan.sections){
    const ws=[widget('heading',{title:safe(s.heading),header_size:'h2'}),
      widget('text-editor',{editor:'<p>'+safe(s.description)+'</p>'})]
    if(s.bullets.length) ws.push(widget('text-editor',{editor:'<ul>'+s.bullets.map(v=>'<li>'+safe(v)+'</li>').join('')+'</ul>'}))
    out.push(section(ws))
  }
  return out
}
export function toWPBakeryShortcodes(input){
  const p=normalizePlan(input)
  const escape=s=>safe(s).replace(/\[/g,'&#91;').replace(/\]/g,'&#93;')
  const text=v=>'[vc_row][vc_column][vc_column_text]'+v+'[/vc_column_text][/vc_column][/vc_row]'
  const all=[]
  let hero='<h1>'+escape(p.hero.headline)+'</h1>'
  if(p.hero.eyebrow) hero='<p><strong>'+escape(p.hero.eyebrow)+'</strong></p>'+hero
  if(p.hero.description) hero+='<p>'+escape(p.hero.description)+'</p>'
  if(p.hero.cta) hero+='<p><strong>'+escape(p.hero.cta)+'</strong></p>'
  all.push(text(hero))
  for(const s of p.sections){
    let body='<h2>'+escape(s.heading)+'</h2><p>'+escape(s.description)+'</p>'
    if(s.bullets.length)body+='<ul>'+s.bullets.map(v=>'<li>'+escape(v)+'</li>').join('')+'</ul>'
    all.push(text(body))
  }
  return all.join('\n')
}
export function toUXBuilderShortcodes(input){
  const p=normalizePlan(input)
  const esc=v=>safe(v).replace(/\[/g,'&#91;').replace(/\]/g,'&#93;')
  const wrap=body=>'[section][row][col span="12" span__sm="12"][ux_text]'+body+'[/ux_text][/col][/row][/section]'
  let hero='<h1>'+esc(p.hero.headline)+'</h1>'
  if(p.hero.eyebrow)hero='<p><strong>'+esc(p.hero.eyebrow)+'</strong></p>'+hero
  if(p.hero.description)hero+='<p>'+esc(p.hero.description)+'</p>'
  if(p.hero.cta)hero+='<p><strong>'+esc(p.hero.cta)+'</strong></p>'
  return [wrap(hero),...p.sections.map(s=>wrap('<h2>'+esc(s.heading)+'</h2><p>'+esc(s.description)+'</p>'+
    (s.bullets.length?'<ul>'+s.bullets.map(v=>'<li>'+esc(v)+'</li>').join('')+'</ul>':'')))].join('\n')
}
export function createBuilderPayload(builder,plan){
  if(builder==='ux_builder')return {tool:'create_pages',args:{title:plan.title,status:'draft',content:toUXBuilderShortcodes(plan)}}
  if(builder==='elementor')return {tool:'elementor_page_create',args:{title:plan.title,status:'draft',sections:toElementorSections(plan)}}
  if(builder==='wpbakery')return {tool:'create_pages',args:{title:plan.title,status:'draft',content:toWPBakeryShortcodes(plan)}}
  if(builder==='custom')return {tool:'create_block_page',args:{title:plan.title,status:'draft',post_type:'page',
    specs:[{name:'core/html',content:'<div class="digiwp-custom-page"><h1>'+safe(plan.hero.headline)+'</h1><p>'+
      safe(plan.hero.description)+'</p>'+plan.sections.map(s=>'<section><h2>'+safe(s.heading)+'</h2><p>'+safe(s.description)+'</p></section>').join('')+'</div>'}]}}
  if(builder!=='gutenberg')throw new DesignStudioError('No native adapter available for this builder.',409)
  return {tool:'create_block_page',args:{title:plan.title,status:'draft',post_type:'page',specs:toBlockSpecs(plan)}}
}
