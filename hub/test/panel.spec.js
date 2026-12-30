import { readFileSync } from 'node:fs'
import { test, expect } from '@playwright/test'

const { version } = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8'))

const user = { id: 'panel-owner', name: 'Ali', initials: 'A', email: 'owner@example.com', role: 'owner', lang: 'en' }
const sites = [
  { id: 'shop', name: 'shop.example.com', title: 'WordPress store', url: 'https://shop.example.com', status: 'healthy', authority: 'confirm', paired: true, incidents: 0, pendingUpdates: null, uptime: null },
  { id: 'blog', name: 'example.com/blog', title: 'WordPress blog', url: 'https://example.com/blog', status: 'warning', authority: 'report', paired: true, incidents: 1, pendingUpdates: null, uptime: null },
]

async function setup(page, { lang = 'en', theme = 'dark', path = '/app' } = {}) {
  await page.addInitScript(({ lang, theme }) => {
    localStorage.setItem('digiwp.token', 'panel-test-session')
    localStorage.setItem('digiwp.lang', lang)
    if (!localStorage.getItem('digiwp.panel.theme')) localStorage.setItem('digiwp.panel.theme', theme)
  }, { lang, theme })
  const requests = []
  await page.route('**/api/**', async (route) => {
    const path = new URL(route.request().url()).pathname
    requests.push(path)
    if (path === '/api/auth/me' || path === '/api/profile') return route.fulfill({ json: { ...user, lang } })
    if (path === '/api/sites') return route.fulfill({ json: sites })
    if (path === '/api/account/activity') return route.fulfill({ json: { events: [] } })
    if (path === '/api/sites/shop/settings') return route.fulfill({ status: 503, json: { message: 'No reading available in this fixture.' } })
    if (path === '/api/auth/logout') return route.fulfill({ json: { ok: true } })
    return route.fulfill({ json: {} })
  })
  await page.goto(path)
  await expect(page.locator('.panel-frame')).toBeVisible()
  return requests
}

test('Alerts reviews and approves a stored MCP proposal on a narrow screen', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 780 })
  await setup(page, { lang: 'fa' })
  const proposal = { id: 'prop_42', tool: 'edit_file', args: { path: 'plugins/shop/includes/merchant-ip.php', search: 'old', replace: 'new' } }
  let pending = [proposal]
  let approved = 0
  await page.route('**/api/sites/shop/incidents', (route) => route.fulfill({ json: {
    featured: null, list: [], canManage: true, proposals: pending,
  } }))
  await page.route('**/api/sites/shop/proposals/prop_42/approve', (route) => {
    expect(route.request().method()).toBe('POST')
    expect(route.request().postData()).toBeNull()
    approved += 1
    pending = []
    return route.fulfill({ json: { ok: true, relayed: true } })
  })
  await page.goto('/site/shop/incidents')
  await page.getByText('بررسی جزئیات تغییر', { exact: true }).click()
  await expect(page.locator('pre')).toContainText('"replace": "new"')
  await expect(page.getByRole('button', { name: 'نادیده گرفتن' })).toHaveCount(0)
  await page.getByRole('button', { name: 'تأیید و اجرا' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'روی سایت اجرا شد' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'درخواست‌های منتظر تأیید' })).toHaveCount(0)
  expect(approved).toBe(1)
})

test('Alerts keeps approval and execution separate after reload', async ({ page }) => {
  await setup(page)
  const error = 'Private temporary storage must be on the same filesystem as the file.'
  const result = (id, execution, extra = {}) => ({ id, status: 'approved', tool: 'edit_file_with_backup', execution, decidedAt: Date.now(), ...extra })
  await page.route('**/api/sites/shop/incidents', (route) => route.fulfill({ json: {
    featured: null, list: [], canManage: true,
    proposals: [{ id: 'prop_create', tool: 'create_plugin', args: { slug: 'sample-plugin' } }],
    proposalDecisions: [
      result('prop_failed', 'failed', { path: 'themes/shop/style.css', error }),
      result('prop_succeeded', 'ran'),
      result('prop_waiting', 'unconfirmed'),
    ],
  } }))
  await page.goto('/site/shop/incidents')
  await page.reload()
  await expect(page.getByText('ساخت افزونهٔ تازه تأیید لازم دارد. مجوز ویرایش فایل فقط برای فایل‌های موجود است.')).toBeVisible()
  const failed = page.getByRole('article').filter({ hasText: 'prop_failed' })
  await expect(failed.getByText('تأیید شد', { exact: true })).toBeVisible()
  await expect(failed.getByText('اجرا ناموفق بود', { exact: true })).toBeVisible()
  await expect(failed.getByText('themes/shop/style.css', { exact: true })).toBeVisible()
  await expect(failed.getByText(error, { exact: true })).toBeVisible()
  await expect(failed.getByText('اجرا شد', { exact: true })).toHaveCount(0)
  await expect(page.getByRole('article').filter({ hasText: 'prop_succeeded' })).toContainText('اجرا شد')
  await expect(page.getByRole('article').filter({ hasText: 'prop_waiting' })).toContainText('نتیجهٔ اجرا تأیید نشده')
})

test('MCP page submits the selected site and exact paths for a direct edit token', async ({ page }) => {
  await setup(page)
  await page.route('**/api/sites', (route) => route.fulfill({ json: sites.map((site, i) => ({ ...site, role: i ? 'admin' : 'owner' })) }))
  const mcpUrl = 'https://api.example.com/v1/mcp'
  const fileEdit = { siteId: 'shop', paths: ['plugins/shop/main.php', 'themes/child/style.css'] }
  const record = { id: 'mcpt_42', name: 'Editor', createdAt: Date.now(), fileEdit }
  let tokens = []
  await page.route('**/api/account/mcp-tokens', (route) => {
    if (route.request().method() === 'GET') return route.fulfill({ json: { tokens, mcpUrl } })
    expect(route.request().postDataJSON()).toEqual({ name: 'Editor', fileEdit })
    tokens = [record]
    return route.fulfill({ status: 201, json: { token: 'dwmcp_example', record, mcpUrl } })
  })
  await page.goto('/app/mcp')
  await page.getByRole('checkbox', { name: 'اجازهٔ اجرای اقدام‌های انتخابی بدون تأیید جداگانه' }).check()
  await expect(page.getByRole('option', { name: 'example.com/blog' })).toHaveCount(0)
  await page.getByRole('combobox', { name: 'سایت*', exact: true }).selectOption('shop')
  await page.getByLabel('مسیر دقیق فایل‌ها نسبت به wp-content، هر فایل در یک خط').fill(fileEdit.paths.join('\n'))
  await page.getByRole('textbox', { name: 'نام، مثلاً Claude روی لپ‌تاپ' }).fill('Editor')
  await page.getByRole('button', { name: 'ساخت توکن' }).click()
  await expect(page.getByText('همین حالا کپی کنید', { exact: false })).toBeVisible()
  await expect(page.getByText('ویرایش مستقیم فایل در shop')).toBeVisible()
})

test('Alerts confirms only the chosen batch, keeps its order, and reports individual failures', async ({ page }) => {
  await setup(page)
  const proposal = (id, created_at) => ({
    id, created_at, tool: 'edit_file', args: { path: `plugins/shop/${id}.php` },
  })
  let pending = [proposal('newest', 4), proposal('later', 3), proposal('middle', 2), proposal('oldest', 1)]
  const calls = []
  await page.route('**/api/sites/shop/incidents', (route) => route.fulfill({
    json: { featured: null, list: [], canManage: true, proposals: pending },
  }))
  await page.route('**/api/sites/shop/proposals/*/approve', (route) => {
    const id = new URL(route.request().url()).pathname.split('/').at(-2)
    calls.push(id)
    pending = pending.filter((item) => item.id !== id)
    if (id === 'oldest') return route.fulfill({ status: 409, json: { message: 'The file changed on WordPress.' } })
    if (id === 'later') return route.fulfill({ status: 409, json: { code: 'proposal_already_settled' } })
    return route.fulfill({ json: { ok: true, relayed: true } })
  })
  await page.goto('/site/shop/incidents')
  const dialog = page.getByRole('dialog')
  const approveAll = page.getByRole('button', { name: 'تأیید همهٔ درخواست‌ها' })
  await approveAll.click()
  await expect(dialog.getByText('از اجرای ۴ درخواست مطمئنید؟')).toBeVisible()
  await dialog.getByRole('button', { name: 'انصراف' }).click()
  expect(calls).toEqual([])

  const selectAll = page.getByRole('checkbox', { name: 'انتخاب همه' })
  await selectAll.check()
  await expect(page.getByRole('button', { name: 'تأیید موارد انتخاب‌شده (۴)' })).toBeEnabled()
  for (const id of ['newest', 'later']) await page.getByRole('checkbox', { name: `انتخاب درخواست plugins/shop/${id}.php` }).uncheck()
  await expect(selectAll).toHaveAttribute('aria-checked', 'mixed')
  await page.getByRole('button', { name: 'تأیید موارد انتخاب‌شده (۲)' }).click()
  await expect(dialog.getByRole('listitem')).toHaveText([
    'edit_file · plugins/shop/oldest.php',
    'edit_file · plugins/shop/middle.php',
  ])
  await dialog.getByRole('button', { name: 'تأیید و اجرا' }).click()
  await expect(page.getByRole('alert')).toContainText('The file changed on WordPress.')
  await expect(page.getByRole('alert')).toContainText('۱ اجرا شد، ۱ خطا داشت یا نتیجه‌اش تأیید نشد، ۰ قبلاً تعیین تکلیف شده بود.')
  await expect(page.getByRole('checkbox', { name: 'انتخاب درخواست plugins/shop/oldest.php' })).toHaveCount(0)
  expect(calls).toEqual(['oldest', 'middle'])

  await approveAll.click()
  await expect(dialog.getByText('از اجرای ۲ درخواست مطمئنید؟')).toBeVisible()
  await dialog.getByRole('button', { name: 'تأیید و اجرا' }).click()
  await expect(page.getByText('۱ اجرا شد، ۰ خطا داشت یا نتیجه‌اش تأیید نشد، ۱ قبلاً تعیین تکلیف شده بود.')).toBeVisible()
  await expect(approveAll).toHaveCount(0)
  expect(calls).toEqual(['oldest', 'middle', 'later', 'newest'])
})

test('MCP supports file edits and new post drafts on an existing token', async ({ page }) => {
  await setup(page)
  const record = { id: 'mcpt_existing', name: 'Editor', createdAt: Date.now() }
  const paths = ['plugins/shop/main.php', 'themes/child/style.css']
  let editWindow = null
  let changes = 0
  await page.route('**/api/sites', (route) => route.fulfill({ json: sites.map((site, i) => ({ ...site, role: i ? 'admin' : 'owner' })) }))
  await page.route('**/api/account/mcp-tokens', (route) => {
    expect(route.request().method()).toBe('GET')
    return route.fulfill({ json: { tokens: [{ ...record, editWindow }] } })
  })
  await page.route('**/api/account/mcp-tokens/mcpt_existing/edit-window', (route) => {
    changes += 1
    if (route.request().method() === 'POST') {
      const scope = changes === 1 ? { paths, hours: 48 }
        : changes === 3 ? { allFiles: true, hours: 24 } : { postDrafts: true, hours: 72 }
      expect(route.request().postDataJSON()).toEqual({ siteId: 'shop', ...scope })
      editWindow = {
        siteId: 'shop', paths: scope.allFiles ? null : scope.paths || [], expiresAt: Date.now() + scope.hours * 3600_000,
        ...(scope.postDrafts ? { postDrafts: true } : {}),
      }
      return route.fulfill({ json: { editWindow } })
    }
    expect(route.request().method()).toBe('DELETE')
    expect(route.request().postDataJSON()).toEqual({ expiresAt: editWindow.expiresAt })
    editWindow = null
    return route.fulfill({ json: { ok: true } })
  })
  await page.route('**/api/sites/shop/incidents', (route) => route.fulfill({ json: { featured: null, list: [], canManage: true } }))
  await page.goto('/site/shop/incidents')
  await page.getByRole('link', { name: 'مجوزهای موقت MCP' }).click()
  await expect(page).toHaveURL(/\/app\/mcp\?site=shop$/)
  const grantButton = page.getByRole('button', { name: 'مجوز موقت MCP', exact: true })
  await grantButton.click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByRole('combobox', { name: 'سایت*' })).toHaveValue('shop')
  await expect(dialog.getByRole('option', { name: 'WordPress blog' })).toHaveCount(0)
  const duration = dialog.getByRole('combobox', { name: 'مدت مجوز' })
  await expect(duration.getByRole('option')).toHaveText(['۲۴ ساعت', '۴۸ ساعت', '۷۲ ساعت'])
  const scope = dialog.getByRole('combobox', { name: 'اقدام مجاز' })
  const pathField = dialog.getByLabel('مسیر دقیق فایل‌ها نسبت به wp-content، هر فایل در یک خط')
  const start = dialog.getByRole('button', { name: 'فعال‌کردن مجوز موقت' })
  await expect(scope).toHaveValue('paths')
  await expect(start).toBeDisabled()
  await expect(duration).toHaveValue('24')
  await duration.selectOption('48')
  await pathField.fill(paths.join('\n'))
  await start.click()
  await expect(page.getByText('فعال تا', { exact: false })).toBeVisible()
  await page.reload()
  await expect(page.getByText('فعال تا', { exact: false })).toBeVisible()
  await page.getByRole('button', { name: 'پایان‌دادن به مجوز موقت' }).click()
  await expect(page.getByText('مجوز موقت MCP پایان یافت.')).toBeVisible()
  await grantButton.click()
  await scope.selectOption('all')
  await expect(pathField).toHaveCount(0)
  await duration.selectOption('24')
  await start.click()
  await expect(page.getByText('همهٔ فایل‌های موجودِ قابل‌ویرایش در shop')).toBeVisible()
  await page.reload()
  await expect(page.getByText('همهٔ فایل‌های موجودِ قابل‌ویرایش در shop')).toBeVisible()
  await page.getByRole('button', { name: 'پایان‌دادن به مجوز موقت' }).click()
  await expect(page.getByText('همهٔ فایل‌های موجودِ قابل‌ویرایش در shop')).toHaveCount(0)
  await grantButton.click()
  await scope.selectOption({ label: 'ساخت پیش‌نویس نوشتهٔ جدید' })
  await expect(pathField).toHaveCount(0)
  await duration.selectOption('72')
  await start.click()
  await expect(page.getByText('ساخت پیش‌نویس نوشته در shop')).toBeVisible()
  await expect(page.getByText('همهٔ فایل‌های موجودِ قابل‌ویرایش در shop')).toHaveCount(0)
  expect(changes).toBe(5)
})

test('MCP creates a site-bound token with temporary edits and no path list', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 780 })
  await setup(page, { lang: 'fa' })
  const mcpUrl = 'https://panel.example.test/api/mcp'
  const editWindow = { siteId: 'shop', paths: null, expiresAt: Date.now() + 72 * 3600_000 }
  let record
  let posts = 0
  await page.route('**/api/sites', (route) => route.fulfill({ json: sites.map((site, i) => ({ ...site, role: i ? 'admin' : 'owner' })) }))
  await page.route('**/api/account/mcp-tokens', (route) => {
    if (route.request().method() === 'GET') return route.fulfill({ json: { tokens: record ? [record] : [], mcpUrl } })
    expect(route.request().method()).toBe('POST')
    expect(route.request().postDataJSON()).toEqual({ name: 'Editor', fileEdit: { siteId: 'shop', allFiles: true, hours: 72 } })
    posts += 1
    record = { id: 'mcpt_created', name: 'Editor', createdAt: Date.now(), siteScope: 'shop', editWindow }
    return route.fulfill({ status: 201, json: { token: 'dwmcp_test-fixture', record, mcpUrl } })
  })
  await page.goto('/app/mcp')
  await page.getByRole('textbox', { name: 'نام، مثلاً Claude روی لپ‌تاپ' }).fill('Editor')
  const allow = page.getByRole('checkbox', { name: 'اجازهٔ اجرای اقدام‌های انتخابی بدون تأیید جداگانه' })
  await allow.focus()
  await page.keyboard.press('Space')
  await expect(allow).toBeChecked()
  const site = page.getByRole('combobox', { name: 'سایت*' })
  await expect(site.getByRole('option', { name: 'WordPress blog' })).toHaveCount(0)
  await site.selectOption('shop')
  const pathField = page.getByLabel('مسیر دقیق فایل‌ها نسبت به wp-content، هر فایل در یک خط')
  await expect(pathField).toHaveAttribute('required', '')
  const scope = page.getByRole('combobox', { name: 'اقدام مجاز' })
  await expect(scope).toHaveValue('paths')
  await scope.selectOption({ label: 'همهٔ فایل‌های قابل‌ویرایش (موقت)' })
  await expect(pathField).toHaveCount(0)
  const duration = page.getByRole('combobox', { name: 'مدت مجوز' })
  await expect(duration.getByRole('option')).toHaveText(['۲۴ ساعت', '۴۸ ساعت', '۷۲ ساعت'])
  await duration.selectOption('72')
  await page.getByRole('button', { name: 'ساخت توکن' }).click()
  await expect(page.getByText('همهٔ فایل‌های موجودِ قابل‌ویرایش در shop')).toBeVisible()
  await expect(page.getByRole('textbox', { name: 'توکن (به‌صورت Authorization: Bearer … بفرستید)' })).toHaveValue('dwmcp_test-fixture')
  await expect(page.getByRole('button', { name: 'پایان‌دادن به مجوز موقت' })).toBeVisible()
  await page.reload()
  await expect(page.getByText('همهٔ فایل‌های موجودِ قابل‌ویرایش در shop')).toBeVisible()
  expect(posts).toBe(1)
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(375)
  await page.setViewportSize({ width: 1440, height: 900 })
  await expect(page.getByRole('button', { name: 'پایان‌دادن به مجوز موقت' })).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(1440)
})

test('theme and collapsed menu persist across page switches and reloads', async ({ page }) => {
  await setup(page)
  await page.getByRole('button', { name: 'فعال‌سازی تم روشن' }).click()
  await expect(page.locator('.panel-frame')).toHaveAttribute('data-panel-theme', 'light')
  await page.getByRole('button', { name: 'جمع کردن منو' }).click()
  await expect(page.locator('.panel-frame')).toHaveClass(/is-collapsed/)
  await page.getByRole('navigation').getByRole('link', { name: 'سایت‌های من', exact: true }).click()
  await expect(page).toHaveURL(/\/app\/sites$/)
  await expect(page.locator('.panel-frame')).toHaveClass(/is-collapsed/)
  await page.reload()
  await expect(page.getByRole('link', { name: `گزارش تغییرات — نسخهٔ ${version}` })).toContainText(`v${version}`)
  await expect(page.locator('.panel-frame')).toHaveAttribute('data-panel-theme', 'light')
  await expect(page.locator('.panel-frame')).toHaveClass(/is-collapsed/)
})

test('menu stays compact without search and panel links never underline on hover', async ({ page }) => {
  await setup(page)
  await expect(page.getByRole('searchbox')).toHaveCount(0)
  const link = page.getByRole('navigation').getByRole('link', { name: 'سایت‌های من', exact: true })
  await link.hover()
  await expect(link).toHaveCSS('text-decoration-line', 'none')
  const quick = page.locator('.panel-quick-link').first()
  await quick.hover()
  await expect(quick).toHaveCSS('text-decoration-line', 'none')
  const footer = page.locator('.panel-sidebar__footer')
  expect((await footer.boundingBox()).height).toBeLessThan(65)
})

test('page changes and refresh fetch data without a new document; progress follows pending data', async ({ page }) => {
  const requests = await setup(page)
  await expect(page.getByRole('heading', { name: 'سلام، Ali' })).toBeVisible()
  await expect(page.locator('.panel-progress')).toHaveAttribute('data-active', 'false')
  await page.evaluate(() => { window.panelLifetime = 'same-document' })
  let release
  const pending = new Promise((resolve) => { release = resolve })
  await page.route('**/api/sites', async (route) => { await pending; await route.fulfill({ json: sites }) })
  await page.getByRole('navigation').getByRole('link', { name: 'سایت‌های من', exact: true }).click()
  await expect(page.locator('.panel-progress')).toHaveAttribute('data-active', 'true')
  await expect(page.getByRole('navigation')).toBeVisible()
  expect(await page.evaluate(() => window.panelLifetime)).toBe('same-document')
  release()
  await expect(page.getByText('shop.example.com', { exact: true })).toBeVisible()
  await expect(page.locator('.panel-progress')).toHaveAttribute('data-active', 'false')
  await page.unroute('**/api/sites')
  const before = requests.filter((path) => path === '/api/sites').length
  await page.getByRole('button', { name: 'تازه‌سازی اطلاعات صفحه' }).click()
  await expect.poll(() => requests.filter((path) => path === '/api/sites').length).toBeGreaterThan(before)
  expect(await page.evaluate(() => window.panelLifetime)).toBe('same-document')
})

test('a lazy route keeps the shell visible while its module loads', async ({ page }) => {
  await setup(page)
  let release
  let held = false
  const pending = new Promise((resolve) => { release = resolve })
  await page.route(/\/assets\/Sites-[^/]+\.js(?:\?.*)?$/, async (route) => { held = true; await pending; await route.continue() })
  await page.getByRole('navigation').getByRole('link', { name: 'سایت‌های من', exact: true }).click()
  await expect.poll(() => held).toBe(true)
  await expect(page.locator('.panel-topbar')).toBeVisible()
  await expect(page.getByRole('navigation')).toBeVisible()
  await expect(page.locator('.panel-progress')).toHaveAttribute('data-active', 'true')
  release()
  await expect(page.getByText('shop.example.com', { exact: true })).toBeVisible()
})

test('failed AJAX data requests finish the progress indicator and keep navigation usable', async ({ page }) => {
  await setup(page)
  await expect(page.locator('.gd-metric')).toHaveCount(4)
  await page.route('**/api/sites', (route) => route.fulfill({ status: 503, json: { message: 'Site data is temporarily unavailable.' } }))
  await page.getByRole('navigation').getByRole('link', { name: 'سایت‌های من', exact: true }).click()
  await expect(page.getByText('Site data is temporarily unavailable.')).toBeVisible()
  await expect(page.locator('.panel-progress')).toHaveAttribute('data-active', 'false')
  await expect(page.getByRole('navigation')).toBeVisible()
  await expect(page.getByRole('button', { name: 'تلاش دوباره' })).toBeEnabled()
})

test('an expired trial can be renewed from billing on the same plan', async ({ page }) => {
  const plan = { id: 'pro', name: 'Pro', price: 490000, siteLimit: 5 }
  const expired = {
    plan, status: 'trialing', trialState: 'expired', isTrialing: false,
    trialEndsAt: Date.UTC(2020, 0, 1), sitesUsed: 0,
  }
  await setup(page)
  await page.route('**/api/billing', (route) => route.fulfill({ json: { subscription: expired } }))
  await page.route('**/api/billing/plans', (route) => route.fulfill({ json: [plan] }))
  await page.route('**/api/billing/request-pilot', (route) => route.fulfill({
    json: {
      ok: true,
      subscription: { ...expired, trialState: 'trialing', isTrialing: true, daysLeftInTrial: 14 },
    },
  }))

  await page.getByRole('navigation').getByRole('link', { name: 'اشتراک و صورت‌حساب' }).click()
  await expect(page.getByText('دسترسی آزمایشی شما به پایان رسیده است.')).toBeVisible()
  const request = page.waitForRequest('**/api/billing/request-pilot')
  await page.getByRole('button', { name: 'تمدید دسترسی آزمایشی' }).click()
  const renewal = await request
  expect(renewal.method()).toBe('POST')
  expect(renewal.postDataJSON()).toEqual({ plan: 'pro' })

  await expect(page.getByText('دسترسی آزمایشی شما به پایان رسیده است.')).toHaveCount(0)
  await expect(page.getByText('۱۴ روز دیگر تا پایان دسترسی آزمایشی')).toBeVisible()
  await expect(page.getByRole('button', { name: 'پلن فعلی شما' })).toBeDisabled()
})

test('the site menu retains its own routes and real authority, including unknown data', async ({ page }) => {
  await setup(page, { path: '/site/shop/settings' })
  await expect(page.getByRole('navigation').getByRole('link', { name: 'تنظیمات', exact: true })).toHaveAttribute('aria-current', 'page')
  await expect(page.getByRole('navigation').getByRole('link', { name: 'بکاپ‌ها', exact: true })).toHaveAttribute('href', '/site/shop/backups')
  await expect(page.locator('.panel-nav__caption')).toHaveText('مدیریت سایت shop.example.com')
  const help = page.getByRole('button', { name: 'راهنمای حالت اختیار' })
  await expect(page.getByRole('tooltip')).toHaveCount(0)
  await help.hover()
  await expect(page.getByRole('tooltip')).toContainText('با تأیید')
  await expect(page.getByRole('tooltip')).toContainText('تغییرات پس از تأیید شما اجرا می‌شوند.')
  await page.keyboard.press('Escape')
  await page.mouse.move(800, 400)
  await expect(page.getByRole('tooltip')).toHaveCount(0)
  await expect(page.getByRole('navigation').locator('.panel-nav__badge')).toHaveCount(0)
})

test('mobile menu traps focus, closes on Escape, and can navigate without reloading', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 850 })
  await setup(page)
  const burger = page.getByRole('button', { name: 'منو', exact: true })
  await burger.click()
  const dialog = page.getByRole('dialog', { name: 'منوی پنل' })
  await expect(dialog).toBeVisible()
  await expect(dialog).toHaveAttribute('aria-modal', 'true')
  await dialog.getByRole('link', { name: `گزارش تغییرات — نسخهٔ ${version}` }).focus()
  await page.keyboard.press('Tab')
  await expect(dialog.getByRole('button', { name: 'بستن', exact: true })).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(burger).toBeFocused()
  await expect(page.locator('.panel-frame')).not.toHaveClass(/is-open/)
  await burger.click()
  await dialog.getByRole('link', { name: 'سایت‌های من', exact: true }).click()
  await expect(page).toHaveURL(/\/app\/sites$/)
  await expect(page.locator('.panel-frame')).not.toHaveClass(/is-open/)
})

for (const lang of ['fa', 'en']) {
  for (const theme of ['dark', 'light']) {
    for (const width of [320, 768, 1440]) {
      test(`${lang} ${theme} preference renders the Persian dashboard at ${width}px and preserves unmeasured metrics`, async ({ page }) => {
        await page.setViewportSize({ width, height: 1000 })
        await setup(page, { lang, theme })
        await expect(page.locator('.gd-metric')).toHaveCount(4)
        await expect(page.locator('.gd-metric').nth(3).locator('.gd-metric__value')).toContainText('—')
        await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
        const color = await page.locator('.panel-frame').evaluate((element) => getComputedStyle(element).getPropertyValue('--gd-primary').trim())
        expect(color).toBe(theme === 'dark' ? '#30d56b' : '#15803d')
      })
    }
  }
}

test.describe('touch authority help', () => {
  test.use({ hasTouch: true })
  test('authority help opens on touch and dismisses outside on mobile', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 850 })
    await setup(page, { path: '/site/shop/settings', lang: 'fa' })
    await page.getByRole('button', { name: 'منو', exact: true }).click()
    const help = page.getByRole('button', { name: 'راهنمای حالت اختیار' })
    await help.tap()
    await expect(help).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByRole('tooltip')).toContainText('تغییرات پس از تأیید شما اجرا می‌شوند.')
    await help.tap()
    await expect(page.getByRole('tooltip')).toHaveCount(0)
    await help.tap()
    await page.locator('.panel-nav__caption').click()
    await expect(page.getByRole('tooltip')).toHaveCount(0)
    await help.focus()
    await page.keyboard.press('Escape')
    await expect(page.getByRole('tooltip')).toHaveCount(0)
  })

})

test('Persian typography uses local Vazirmatn faces and one variable Yekan Bakh WOFF2', async ({ page }) => {
  const fontRequests = []
  page.on('request', (request) => { if (request.resourceType() === 'font') fontRequests.push(request.url()) })
  await setup(page, { lang: 'fa' })
  await page.evaluate(() => document.fonts.ready)
  const fonts = fontRequests.map(url => {
    expect(new URL(url).origin).toBe(new URL(page.url()).origin)
    return new URL(url).pathname
  })
  expect(fonts.sort()).toEqual([
    expect.stringMatching(/^\/assets\/YekanBakhNoEnVF-[^/]+\.woff2$/),
    '/fonts/Vazirmatn-Bold.woff2', '/fonts/Vazirmatn-Medium.woff2',
    '/fonts/Vazirmatn-Regular.woff2', '/fonts/Vazirmatn-SemiBold.woff2',
  ])
  const face = await page.evaluate(() => [...document.fonts].find((font) => font.family.includes('Yekan Bakh'))?.weight)
  expect(face).toBe('100 950')
  await expect(page.locator('.panel-frame')).toHaveCSS('font-family', /Vazirmatn/)
})

test('Persian Alerts explains previous WordPress failures without replaying them', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 780 })
  const requests = await setup(page, { lang: 'fa' })
  const failed = (tool, error) => ({ id: 'prop_' + tool, status: 'approved', tool, execution: 'failed', error })
  await page.route('**/api/sites/shop/incidents', (route) => route.fulfill({ json: {
    list: [], canManage: true, proposals: [],
    proposalDecisions: [
      failed('edit_file_with_backup', 'Private temporary storage must be on the same filesystem as the file.'),
      failed('edit_file', 'A non-empty search string and a replacement string are required.'),
      failed('get_pages', 'id is required.'), failed('get_posts', 'id is required.'),
    ],
  } }))
  await page.goto('/site/shop/incidents')
  await expect(page.getByText(/۳\.۹\.۱۳/)).toBeVisible()
  await expect(page.getByText(/read_file.*search.*replace/)).toBeVisible()
  for (const list of ['list_pages', 'list_posts']) await expect(page.getByText(new RegExp(list))).toBeVisible()
  await expect(page.getByText('اجرا ناموفق بود', { exact: true })).toHaveCount(4)
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  expect(requests.filter(path => path.includes('/proposals/') || path.endsWith('/actions'))).toEqual([])
})

test('file edit tool validates text before confirmation and permits an empty replacement', async ({ page }) => {
  await setup(page)
  await page.route('**/api/sites', route => route.fulfill({ json: [{ ...sites[0], role: 'owner' }] }))
  await page.route('**/api/sites/shop/tool-catalog', route => route.fulfill({ json: {
    tools: [{ name: 'edit_file_with_backup', kind: 'sensitive' }],
  } }))
  const edits = []
  await page.route('**/api/sites/shop/actions', route => {
    const body = route.request().postDataJSON()
    if (body.action !== 'list_themes') edits.push(body)
    return route.fulfill({ json: { ok: true, relayed: true, result: { structuredContent: { themes: [] } } } })
  })
  let confirmations = 0
  page.on('dialog', async dialog => { confirmations++; await dialog.accept() })
  await page.goto('/site/shop/tools')
  await page.locator('.st-tool').click()
  const path = 'themes/sample/header.php'
  const args = page.locator('#st-args')
  const run = page.getByRole('button', { name: 'اجرای ابزار', exact: true })
  await args.fill(JSON.stringify({ path }))
  await run.click()
  await expect(page.getByRole('alert').filter({ hasText: 'search' })).toBeVisible()
  expect(confirmations).toBe(0)
  const valid = { path, search: 'old', replace: '' }
  await args.fill(JSON.stringify(valid))
  await run.click()
  await expect.poll(() => edits.length).toBe(1)
  expect(confirmations).toBe(1)
  expect(edits[0].args).toEqual(valid)
})
