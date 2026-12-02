import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve, sep } from 'node:path';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE || 'playwright-core');
const assets = resolve(process.argv[2]);
const entry = JSON.parse(readFileSync(resolve(assets, 'manifest.json'), 'utf8'))['index.html'];
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });

try {
  const page = await browser.newPage({ locale: 'zh-CN', viewport: { width: 390, height: 660 } });
  await page.addInitScript(() => {
    localStorage.setItem('i18nextLng', 'zh-CN');
    localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value: 'Bearer mock', time: Date.now(), expire: null }));
    window.settings = { secure_path: 'admin-test', base_url: '/', title: 'ZINC NET' };
  });
  const errors = [], queries = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin !== 'https://admin.test') return route.abort();
    if (url.pathname === '/admin-test') {
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><div id="root"></div>' +
        '<script src="/assets/admin/locales/zh-CN.js"></script><script src="/assets/admin/locales/en-US.js"></script>' +
        '<script type="module" src="/assets/admin/' + entry.file + '"></script>' +
        entry.css.map(css => '<link rel="stylesheet" href="/assets/admin/' + css + '">').join('') });
    }
    if (url.pathname.startsWith('/assets/admin/')) {
      const file = resolve(assets, url.pathname.slice('/assets/admin/'.length));
      assert(file.startsWith(assets + sep));
      return route.fulfill({ path: file });
    }
    if (url.pathname.endsWith('/user/fetch')) {
      return route.fulfill({ json: { data: [{ id: 12, email: 'fixture@example.test', u: 0, d: 0, transfer_enable: 1024 }], total: 1 } });
    }
    if (url.pathname.endsWith('/stat/getStatUser')) {
      const body = request.postDataJSON();
      queries.push(body);
      assert.equal(request.headers().authorization, 'Bearer mock');
      const records = [{ server_rate: '0.10', u: '1024', d: '2048' }, { server_rate: '2.00', u: '2048', d: '4096' }];
      const data = Array.from({ length: body.page === 1 ? 10 : 1 }, (_, i) => ({
        date: '2026-12-' + (body.page === 1 ? 20 - i : 10), records,
      }));
      return route.fulfill({ json: { data, total: 11 } });
    }
    return route.fulfill({ json: { data: [] } });
  });

  await page.goto('https://admin.test/admin-test#/user/manage');
  await page.getByText('fixture@example.test', { exact: true }).waitFor();
  await page.locator('div.text-center[aria-haspopup="menu"]').getByRole('button', { name: '操作', exact: true }).click({ timeout: 8000 });
  await page.getByRole('button', { name: 'TA的流量记录' }).click();
  const dialog = page.getByRole('dialog', { name: '流量使用记录' });
  const day = dialog.getByRole('button', { name: '2026-12-20 倍率明细' });
  await day.waitFor();
  const columns = ['上行', '下行', '上行 + 下行', '计费流量'];
  assert.deepEqual(await dialog.getByRole('columnheader').allTextContents(), ['日期', ...columns]);
  assert.deepEqual(await day.locator('xpath=ancestor::tr').getByRole('cell').allTextContents(), ['11 KB', '22 KB', '33 KB', '9 KB']);
  assert.equal(await dialog.getByRole('table', { name: '倍率明细' }).count(), 0);
  await dialog.evaluate(el => Promise.allSettled(el.getAnimations().map(animation => animation.finished)));
  const position = async () => ({
    dialog: await dialog.boundingBox(),
    headers: await dialog.locator('table').first().locator(':scope > thead th').evaluateAll(cells => cells.map(cell => {
      const { x, width } = cell.getBoundingClientRect();
      return [x, width];
    })),
    footer: await dialog.getByRole('button', { name: '下一页' }).boundingBox(),
  });
  const collapsed = await position();
  await day.click();
  const details = dialog.getByRole('table', { name: '倍率明细' });
  await details.waitFor({ timeout: 5000 });
  assert.deepEqual(await position(), collapsed);
  assert.deepEqual(await details.getByRole('rowheader').allTextContents(), ['0.10×', '2.00×']);
  assert.deepEqual(await details.getByRole('columnheader').allTextContents(), ['倍率', ...columns]);
  assert.equal(await details.locator('thead').evaluate(el => el.getBoundingClientRect().height), 1);
  const detailColumns = await details.getByRole('row').nth(1).locator('th,td').evaluateAll(cells => cells.map(cell => {
    const { x, width } = cell.getBoundingClientRect();
    return [x, width];
  }));
  assert.equal(detailColumns.length, collapsed.headers.length);
  assert(detailColumns.every((column, i) => column.every((n, j) => Math.abs(n - collapsed.headers[i][j]) <= 1)));
  assert.deepEqual(await details.getByRole('cell').allTextContents(), ['10 KB', '20 KB', '30 KB', '3 KB', '1 KB', '2 KB', '3 KB', '6 KB']);
  const scroll = dialog.getByRole('region', { name: '流量使用记录' });
  assert.equal(await scroll.evaluate(el => getComputedStyle(el).scrollbarWidth), 'none');
  await scroll.press('End');
  await page.waitForFunction(() => document.querySelector('[role="region"][aria-label="流量使用记录"]').scrollTop > 0);
  const next = dialog.getByRole('button', { name: '下一页' });
  assert((await next.boundingBox()).y + (await next.boundingBox()).height < 660);
  const bounds = await dialog.boundingBox();
  assert(bounds.x >= 0 && bounds.x + bounds.width <= 390);
  await next.click();
  await dialog.getByRole('button', { name: '2026-12-10 倍率明细' }).waitFor();
  assert(await next.isDisabled());
  assert.deepEqual(queries, [1, 2].map(page => ({ user_id: 12, page, pageSize: 10, group_by_day: true })));
  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'hidden' });
  assert.deepEqual(errors, []);
  console.log('Admin daily traffic browser: PASS');
} finally {
  await browser.close();
}
