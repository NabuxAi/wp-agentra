import {test,expect} from '@playwright/test'

test('OAuth consent requires explicit confirmation and returns to the registered client',async({page})=>{
  await page.addInitScript(()=>{
    localStorage.setItem('digiwp.token','test-session')
    localStorage.setItem('digiwp.lang','en')
  })
  let approved=null
  await page.route('**/api/**',async route=>{
    const req=route.request(),path=new URL(req.url()).pathname
    if(path==='/api/auth/me')return route.fulfill({json:{id:'u1',name:'User',email:'user@example.com',lang:'en'}})
    if(path==='/api/oauth/consent/req_test'&&req.method()==='GET')return route.fulfill({json:{clientName:'Claude Test',redirectUri:'https://client.example/callback',resource:'https://api.digiwp.com/v1/mcp',scope:'mcp'}})
    if(path==='/api/oauth/consent/req_test'&&req.method()==='POST'){
      approved=req.postDataJSON().approve
      return route.fulfill({json:{redirectTo:'https://client.example/callback?code=one-time'}})
    }
    return route.fulfill({json:{}})
  })
  await page.route('https://client.example/**',route=>route.fulfill({contentType:'text/html',body:'<h1>Connected</h1>'}))
  await page.goto('/oauth/authorize?request=req_test')
  await expect(page.getByText('Claude Test')).toBeVisible()
  await expect(page.getByText('https://client.example/callback',{exact:true})).toBeVisible()
  expect(approved).toBe(null)
  await page.getByRole('button',{name:'Authorize connection'}).click()
  await expect(page).toHaveURL('https://client.example/callback?code=one-time')
  expect(approved).toBe(true)
})

test('signed-out authorization redirects to the existing sign-in screen',async({page})=>{
  await page.route('**/api/**',route=>route.fulfill({json:{captchaRequired:false}}))
  await page.goto('/oauth/authorize?request=req_test')
  await expect(page).toHaveURL(/\/login$/)
})
