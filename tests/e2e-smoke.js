const { chromium } = require('playwright');
const BASE = 'http://127.0.0.1:8090';
const OUT = process.argv[2];
(async () => {
  const b = await chromium.launch();
  const page = await b.newPage({ viewport: { width: 1440, height: 900 } });
  const problems = [];
  page.on('pageerror', e => problems.push(['pageerror', page.url(), e.message]));
  page.on('console', m => { if (m.type() === 'error' && !/401/.test(m.text())) problems.push(['console', page.url(), m.text().slice(0, 200)]); });
  page.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 400 && !(r.status() === 401 && u.endsWith('/auth/me'))) problems.push(['api', r.status(), r.request().method() + ' ' + u.replace(BASE, '')]); });
  await page.goto(BASE + '/app/register');
  const email = 'e2e' + Date.now() + '@test.test';
  const reg = await page.evaluate(async (email) => {
    const c = await (await fetch('/api/v1/auth/csrf')).json();
    const r = await fetch('/api/v1/auth/register', { method: 'POST', headers: { 'content-type': 'application/json', 'x-csrf-token': c.csrf }, body: JSON.stringify({ name: 'E2E Test', email, password: 'GucluSifre123', company_name: 'E2E Firma', accept_terms: true }) });
    const j = await r.json();
    const d = await fetch('/api/v1/demo/start', { method: 'POST', headers: { 'content-type': 'application/json', 'x-csrf-token': j.csrf } });
    return [r.status, d.status, (await d.text()).slice(0, 200)];
  }, email);
  console.log('register/demo', reg);
  const routes = ['', 'orders', 'products', 'costs', 'profitability', 'marketplaces', 'commissions', 'shipping', 'returns', 'ads', 'expenses', 'pricing', 'settlements', 'reports', 'reports/product_profit', 'reports/operating_profit', 'notifications', 'settings', 'billing', 'onboarding'];
  for (const r of routes) {
    await page.goto(BASE + '/app/' + r, { waitUntil: 'networkidle' });
    await page.waitForTimeout(600);
    await page.screenshot({ path: `${OUT}/${(r || 'dashboard').replace('/', '_')}.png`, fullPage: false });
  }
  // open first order detail
  await page.goto(BASE + '/app/orders', { waitUntil: 'networkidle' });
  const row = page.locator('table tbody tr').first();
  if (await row.count()) { await row.click(); await page.waitForTimeout(1200); await page.screenshot({ path: `${OUT}/order_detail.png` }); }
  const u={}; for (const p of problems) { const k=p.join(" | ").replace(/http:\/\/127.0.0.1:8090/g,""); u[k]=(u[k]||0)+1;} console.log(Object.entries(u).map(([k,v])=>v+"x "+k).join("\n"));
  await b.close();
})();
