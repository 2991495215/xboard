// Run against a disposable copy of the admin assets after admin-patch.php apply.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve, sep } from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright-core');
const assets = resolve(process.argv[2]);
const manifest = JSON.parse(readFileSync(resolve(assets, 'manifest.json'), 'utf8'));
const entry = manifest['index.html'];
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, args: ['--no-sandbox'] });

try {
  const page = await browser.newPage({ locale: 'zh-CN' });
  await page.addInitScript(() => {
    localStorage.setItem('i18nextLng', 'zh-CN');
    localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value: 'Bearer mock', time: Date.now(), expire: null }));
    window.settings = { secure_path: 'admin-test', base_url: '/', title: 'ZINC NET' };
  });
  const errors = [], mutations = [];
  page.on('pageerror', error => errors.push(error.message));
  let enabled = false;
  let configured = false;
  await page.route('**/*', route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin !== 'https://admin.test') return route.abort();
    if (url.pathname === '/admin-test') {
      const locales = ['en-US', 'zh-CN', 'ru-RU'].map(lang => '<script src="/assets/admin/locales/' + lang + '.js"></script>').join('');
      return route.fulfill({ contentType: 'text/html', body: '<div id="root"></div>' + locales +
        '<script type="module" src="/assets/admin/' + entry.file + '"></script>' +
        entry.css.map(css => '<link rel="stylesheet" href="/assets/admin/' + css + '">').join('') });
    }
    if (url.pathname.startsWith('/assets/admin/')) {
      const file = resolve(assets, url.pathname.slice('/assets/admin/'.length));
      assert(file.startsWith(assets + sep));
      return route.fulfill({ path: file });
    }
    if (url.pathname.startsWith('/api/v2/admin-test/authorization/')) {
      assert.equal(request.headers().authorization, 'Bearer mock');
      if (request.method() === 'POST') {
        assert.equal(url.pathname, '/api/v2/admin-test/authorization/google');
        enabled = request.postDataJSON().enabled;
        mutations.push(enabled);
      }
      return route.fulfill({ json: { status: 'success', data: [{ provider: 'Google', enabled, switch_on: enabled, configured,
        client_id: configured ? 'test-client-id' : null, callbacks: [
          'https://theme.test/api/v1/passport/google/callback', 'https://backup.test/api/v1/passport/google/callback',
        ] }] } });
    }
    return route.fulfill({ json: { data: [] } });
  });

  await page.goto('https://admin.test/admin-test#/config/authorization');
  await page.getByRole('heading', { name: '第三方授权' }).waitFor();
  assert.equal(await page.getByRole('link', { name: '第三方授权' }).count(), 1);
  const toggle = page.getByRole('checkbox', { name: '启用登录' });
  await toggle.waitFor();
  assert(await toggle.isDisabled());
  configured = true;
  await page.reload();
  await page.getByText('test-client-id').waitFor();
  await page.getByText('https://backup.test/api/v1/passport/google/callback', { exact: true }).waitFor();
  await toggle.click();
  await page.waitForFunction(() => {
    const toggle = document.querySelector('section input[type=checkbox]');
    return toggle?.checked && !toggle.disabled;
  });
  await toggle.click();
  await page.waitForFunction(() => {
    const toggle = document.querySelector('section input[type=checkbox]');
    return toggle && !toggle.checked && !toggle.disabled;
  });
  assert.deepEqual(mutations, [true, false]);
  assert.deepEqual(errors, []);
  console.log('Admin Google authorization browser: PASS');
} finally {
  await browser.close();
}
