import test from 'node:test'
import assert from 'node:assert/strict'
import { config } from '../src/config.js'
import { DesignStudioError, validateReference, assertPublicReferenceHost, normalizePlan, toBlockSpecs, generateDesign, createDesignDraft } from '../src/design-studio.js'
import { BUILDER_IDS, compareBuilders, inspectBuilders, toElementorSections, toWPBakeryShortcodes, createBuilderPayload } from '../src/design-builders.js'
import { STUDIO_WORKFLOWS } from '../../hub/src/data/studioWorkflows.js'

const plan={
  title:'Original Studio', palette:{background:'#fafafa',ink:'#123456',accent:'#147D64'},
  hero:{eyebrow:'Made for humans',headline:'An original page',description:'Editable layout',cta:'Learn more'},
  sections:[
    {heading:'First section',description:'A useful description',bullets:['Feature A','Feature B']},
    {heading:'Second section',description:'Another section',bullets:[]},
    {heading:'Third section',description:'Final proof',bullets:[]},
  ],
}
const png='data:image/png;base64,'+Buffer.from([137,80,78,71,13,10,26,10,0,0,0,0]).toString('base64')
const site={id:'test-site',url:'https://example.com',secret:'secret',paired:true,site_key:'key'}
const jsonResponse={ok:true,status:200,json:async()=>({choices:[{message:{content:JSON.stringify(plan)}}]})}
function toolStub({elementor=false,wpbakery=false}={}){
  const names=[]
  const call=async (_site,name,args)=>{
    names.push(name)
    if(name==='list_plugins')return {plugins:[
      ...(elementor?[{plugin:'elementor/elementor.php',active:true,name:'Elementor'}]:[]),
      ...(wpbakery?[{plugin:'js_composer/js_composer.php',active:true,name:'WPBakery'}]:[]),
    ]}
    if(name==='list_themes')return {themes:[{stylesheet:'twentytwentyfive',name:'Twenty Twenty Five',active:true}]}
    if(name==='list_block_types')return {ok:true,block_types:['core/paragraph','core/heading','core/list','core/separator','core/buttons','core/button','core/html'].map(name=>({name}))}
    if(name==='list_elementor_widgets')return {ok:true,widgets:['heading','text-editor','button'].map(widget=>({widget}))}
    if(name==='render_blocks')return {ok:true,parsed_blocks:args.specs.length,empty_blocks:[],warning:''}
    if(name==='create_block_page')return {ok:true,status:'draft',post_id:12,edit_url:'https://example.com/wp-admin/post.php?post=12&action=edit'}
    if(name==='elementor_page_create')return {ok:true,status:'draft',post_id:13}
    if(name==='create_pages')return {id:14,status:'draft'}
    throw new Error('Unexpected call '+name)
  }
  return {call,names}
}
const model={url:'https://vision.example/v1',key:'dummy',model:'vision'}
test('builder selector uses twenty distinct editors',()=>{
  assert.equal(BUILDER_IDS.length,20)
  assert.equal(new Set(BUILDER_IDS).size,20)
})
test('workflow catalog contains 50 unique guided tasks in five categories',()=>{
  assert.equal(STUDIO_WORKFLOWS.length,50)
  assert.equal(new Set(STUDIO_WORKFLOWS.map(x=>x.id)).size,50)
  assert.equal(new Set(STUDIO_WORKFLOWS.map(x=>x.category)).size,5)
  assert.ok(STUDIO_WORKFLOWS.every(x=>x.title.fa&&x.title.en&&x.prompt.fa&&x.prompt.en))
})
test('reference rejects private/non-HTTPS/credential URLs and malformed images',()=>{
  for(const url of ['http://example.com','https://localhost/admin','https://127.0.0.1','https://user:pass@example.com',
    'https://192.168.1.1','https://example.com:8443','file:///etc/passwd','https://[::1]']) {
    assert.throws(()=>validateReference({url}),DesignStudioError,url)
  }
  assert.equal(validateReference({url:'https://example.com/page#details'}).url,'https://example.com/page')
  assert.equal(validateReference({imageData:png}).kind,'image')
  assert.throws(()=>validateReference({imageData:'data:image/png;base64,SGVsbG8='}),DesignStudioError)
  assert.throws(()=>validateReference({url:'https://example.com',imageData:png}),DesignStudioError)
})
test('DNS guard rejects private and reserved hostname resolutions',async()=>{
  await assert.rejects(assertPublicReferenceHost('example.org',async()=>[{address:'127.0.0.1'}]),DesignStudioError)
  await assert.rejects(assertPublicReferenceHost('example.org',async()=>[{address:'192.168.1.1'}]),DesignStudioError)
  await assert.rejects(assertPublicReferenceHost('example.org',async()=>[{address:'fc00::1'}]),DesignStudioError)
  await assert.rejects(assertPublicReferenceHost('local.nip.io',async()=>[{address:'8.8.8.8'}]),DesignStudioError)
  assert.equal(await assertPublicReferenceHost('example.org',async()=>[{address:'8.8.8.8'}]),true)
})
test('normalize visual plan and Gutenberg markup safely',()=>{
  const normalized=normalizePlan({...plan,sections:[...plan.sections,{heading:'X',description:'Y',bullets:[]}]})
  assert.equal(normalized.sections.length,4)
  const b=toBlockSpecs({...plan,hero:{...plan.hero,headline:'<script>alert("test")</script> Brand'}})
  assert.ok(b.find(x=>x.name==='core/heading').content.includes('scriptalert'))
  assert.ok(!b.find(x=>x.name==='core/heading').content.includes('<script>'))
  assert.ok(b.some(x=>x.name==='core/list'))
  assert.throws(()=>normalizePlan({title:'No sections'}),DesignStudioError)
})
test('compare builder support without mistaking installed-but-disabled plugins for active',()=>{
  const choices=compareBuilders([{plugin:'elementor/elementor.php',active:false}],[],{gutenberg:true})
  assert.equal(choices.find(v=>v.id==='elementor').available,false)
  const enabled=compareBuilders([{plugin:'elementor/elementor.php',active:true}],
    ['heading','text-editor','button'].map(widget=>({widget})),{gutenberg:true})
  assert.equal(enabled.find(v=>v.id==='elementor').available,true)
  const bricks=compareBuilders([],[],{gutenberg:true,themes:[{name:'Bricks',stylesheet:'bricks',active:true}]})
  assert.equal(bricks.find(v=>v.id==='bricks').installed,true)
  assert.equal(bricks.find(v=>v.id==='bricks').available,false)
  assert.equal(bricks.find(v=>v.id==='visual_composer').available,false)
})
test('Elementor and WPBakery payloads are native drafts, without auto-publish',()=>{
  const e=createBuilderPayload('elementor',plan)
  assert.equal(e.tool,'elementor_page_create')
  assert.equal(e.args.status,'draft')
  assert.equal(toElementorSections(plan)[0].columns[0].widgets[0].widget,'heading')
  const v=createBuilderPayload('wpbakery',plan)
  assert.equal(v.tool,'create_pages')
  assert.equal(v.args.status,'draft')
  assert.ok(toWPBakeryShortcodes(plan).includes('[vc_row][vc_column]'))
  assert.ok(!toWPBakeryShortcodes({...plan,hero:{...plan.hero,headline:'<script>bad</script>'}}).includes('<script>'))
})
test('generate Gutenberg preview then create a verified draft only on explicit action',async()=>{
  const live=config.live
  config.live=true
  try{
    const {call,names}=toolStub()
    const response=await generateDesign(site,'owner-one',{imageData:png,builder:'gutenberg',locale:'fa',consent:true},
      {callTool:call,model,modelRequest:async()=>jsonResponse})
    assert.equal(response.builder,'gutenberg')
    assert.equal(response.previewValidated,true)
    assert.ok(names.includes('render_blocks'))
    assert.ok(!names.includes('create_block_page'))
    await assert.rejects(createDesignDraft(site,'owner-two',response.id,{callTool:call}),DesignStudioError)
    const draft=await createDesignDraft(site,'owner-one',response.id,{callTool:call})
    assert.equal(draft.postId,12)
    assert.equal(draft.status,'draft')
    assert.equal(names.filter(n=>n==='create_block_page').length,1)
    await assert.rejects(createDesignDraft(site,'owner-one',response.id,{callTool:call}),DesignStudioError)
  } finally {config.live=live}
})
test('auto builder uses installed Elementor when registered widgets exist',async()=>{
  const live=config.live
  config.live=true
  try{
    const {call,names}=toolStub({elementor:true})
    const response=await generateDesign({...site,id:'other-site'},'owner-b',{imageData:png,builder:'auto',consent:true},
      {callTool:call,model,modelRequest:async()=>jsonResponse})
    assert.equal(response.builder,'elementor')
    assert.equal(response.previewValidated,false)
    assert.ok(!names.includes('elementor_page_create'))
    const draft=await createDesignDraft({...site,id:'other-site'},'owner-b',response.id,{callTool:call})
    assert.equal(draft.builder,'elementor')
    assert.equal(draft.postId,13)
  } finally {config.live=live}
})
test('WPBakery requires explicit choice and produces a draft shortcode page',async()=>{
  const live=config.live; config.live=true
  try{
    const {call,names}=toolStub({wpbakery:true})
    const source=await generateDesign({...site,id:'wpbakery-site'},'owner-c',
      {imageData:png,builder:'wpbakery',consent:true},
      {callTool:call,model,modelRequest:async()=>jsonResponse})
    assert.equal(source.builder,'wpbakery')
    assert.equal(source.previewValidated,false)
    assert.ok(!names.includes('create_pages'))
    const result=await createDesignDraft({...site,id:'wpbakery-site'},'owner-c',source.id,{callTool:call})
    assert.equal(result.status,'draft')
    assert.equal(result.postId,14)
  } finally {config.live=live}
})
test('failed builder inventory remains unknown rather than falsely absent',async()=>{
  const siteData=await inspectBuilders(site,{callTool:async(_site,name)=>{
    if(name==='list_plugins'||name==='list_themes')throw new Error('network unavailable')
    if(name==='list_block_types')return {ok:false}
    throw new Error('unexpected')
  }})
  const b=siteData.builders.find(v=>v.id==='elementor')
  assert.equal(b.installed,null)
  assert.equal(b.available,false)
  assert.equal(siteData.inventory.pluginsKnown,false)
})
test('unknown or unavailable builder creates no draft and no provider request',async()=>{
  const live=config.live
  config.live=true
  try{
    const {call,names}=toolStub()
    const modelRequest=async()=>{throw new Error('Should not call model')}
    await assert.rejects(generateDesign(site,'someone',{imageData:png,builder:'bricks',consent:true},
      {callTool:call,model,modelRequest}),DesignStudioError)
    assert.ok(!names.some(v=>v.startsWith('create_')))
  } finally {config.live=live}
})

test('Flatsome UX Builder is available only on active Flatsome; other detected builders cannot fake native drafts',()=>{
  const rows=compareBuilders([{plugin:'breakdance/plugin.php',active:true}],[],{themes:[{name:'Flatsome Child',stylesheet:'flatsome-child',active:true}]})
  const ux=rows.find(x=>x.id==='ux_builder')
  assert.equal(ux.available,true)
  assert.equal(ux.experimental,true)
  assert.equal(rows.find(x=>x.id==='breakdance').available,false)
  assert.equal(compareBuilders([],[],{themes:[{name:'Flatsome',active:false}]}).find(x=>x.id==='ux_builder').available,false)
  const payload=createBuilderPayload('ux_builder',plan)
  assert.equal(payload.tool,'create_pages')
  assert.equal(payload.args.status,'draft')
  assert.ok(payload.args.content.includes('[section][row][col'))
  assert.ok(!createBuilderPayload('ux_builder',{...plan,hero:{...plan.hero,headline:'[bad]<script>x</script>'}}).args.content.includes('[bad]'))
  assert.throws(()=>createBuilderPayload('breakdance',plan),DesignStudioError)
})
