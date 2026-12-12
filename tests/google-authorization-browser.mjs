// Run with generated admin/theme directories and the SQLite PHP fixture command.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve, sep } from 'node:path';
import { createInterface } from 'node:readline';

const [adminDir, themeDir, command, ...args] = process.argv.slice(2);
const fixture = spawn(command, args, { stdio: ['pipe', 'pipe', 'inherit'] });
const lines = createInterface({ input: fixture.stdout })[Symbol.asyncIterator]();
async function read() {
  const { value, done } = await lines.next();
  assert(!done, 'The PHP fixture stopped unexpectedly');
  return JSON.parse(value);
}
let pending = Promise.resolve();
function call(input) {
  const result = pending.then(() => { fixture.stdin.write(JSON.stringify(input) + '\n'); return read(); });
  pending = result.catch(() => {});
  return result;
}

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright-core');
const origin = 'https://test.example';
const backup = 'https://backup.example';
const themeHtml = readFileSync(resolve(themeDir, 'dashboard.blade.php'), 'utf8')
  .replace(/@json\(\$title\)/g, JSON.stringify('ZINC test')).replace(/\{\{\$title\}\}/g, 'ZINC test');
const entry = JSON.parse(readFileSync(resolve(adminDir, 'manifest.json'), 'utf8'))['index.html'];
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, args: ['--no-sandbox'] });

try {
  const { memberAuth, adminAuth, admin } = await read();
  const adminPath = '/' + admin.split('/')[3];
  const context = await browser.newContext({ locale: 'zh-CN' });
  const events = [];
  let start = 0;
  let loginOrigin = origin;
  const html = body => ({ contentType: 'text/html; charset=utf-8', body });
  const redirect = url => '<script>location.replace(' + JSON.stringify(url) + ')</script>';
  const asset = (root, path) => {
    const file = resolve(root, path);
    assert(file.startsWith(resolve(root) + sep));
    return { path: file };
  };

  await context.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin === 'https://accounts.google.com') {
      assert.equal(url.pathname, '/o/oauth2/v2/auth');
      assert.equal(url.searchParams.get('redirect_uri'), loginOrigin + '/api/v1/passport/google/callback');
      await call({ sign: Object.fromEntries(url.searchParams) });
      const callback = new URL(url.searchParams.get('redirect_uri'));
      callback.search = new URLSearchParams({ code: 'local-' + ++start, state: url.searchParams.get('state') });
      return route.fulfill(html(redirect(callback.href)));
    }
    if (![origin, backup].includes(url.origin)) return route.abort();
    if (url.pathname === '/') return route.fulfill(html(themeHtml));
    if (url.pathname === adminPath) {
      const settings = JSON.stringify({ secure_path: adminPath.slice(1), base_url: '/', title: 'ZINC test' });
      const locales = ['en-US', 'zh-CN', 'ru-RU'].map(lang => '<script src="/assets/admin/locales/' + lang + '.js"></script>').join('');
      return route.fulfill(html('<div id="root"></div><script>window.settings=' + settings + '</script>' + locales +
        '<script type="module" src="/assets/admin/' + entry.file + '"></script>' +
        entry.css.map(css => '<link rel="stylesheet" href="/assets/admin/' + css + '">').join('')));
    }
    if (url.pathname.startsWith('/assets/admin/')) return route.fulfill(asset(adminDir, url.pathname.slice('/assets/admin/'.length)));
    if (url.pathname.startsWith('/theme/Xboard/')) return route.fulfill(asset(themeDir, url.pathname.slice('/theme/Xboard/'.length)));

    if (url.pathname.startsWith(admin) || /^\/api\/v1\/(user|passport)\/google\//.test(url.pathname)) {
      const headers = await request.allHeaders();
      const browserCookie = headers.cookie?.match(/(?:^|; )__Host-xboard-google=([^;]+)/)?.[1];
      const result = await call({ path: url.pathname + url.search, method: request.method(), data: request.postDataJSON(),
        auth: headers.authorization, origin: headers.origin, site: url.origin, browser: browserCookie });
      events.push([url.pathname, result.status]);
      const replyHeaders = Object.fromEntries(Object.entries(result.headers).map(([key, values]) => [key, values.join('\n')]));
      if (result.status === 303) {
        assert(browserCookie, 'Browser did not send the SameSite cookie on callback');
        const target = replyHeaders.location;
        assert(target.startsWith(url.origin + '/#/'));
        delete replyHeaders.location;
        return route.fulfill({ status: 200, headers: replyHeaders, ...html(redirect(target)) });
      }
      return route.fulfill({ status: result.status, headers: replyHeaders, body: result.body });
    }

    if (url.pathname.startsWith('/api/')) {
      const data = url.pathname.endsWith('/info') ? { email: 'member@example.test' }
        : url.pathname.endsWith('/checkLogin') ? { is_login: true } : [];
      return route.fulfill({ json: { data } });
    }
    return route.fulfill({ status: 404 });
  });

  const backend = await context.newPage();
  const errors = [];
  backend.on('pageerror', error => errors.push(error.message));
  await backend.addInitScript(token => {
    localStorage.setItem('i18nextLng', 'zh-CN');
    localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value: token, time: Date.now(), expire: null }));
  }, adminAuth);
  await backend.goto(origin + adminPath + '#/config/authorization');
  await backend.getByRole('heading', { name: '第三方授权' }).waitFor({ timeout: 12000 }).catch(async error => {
    throw new Error('Admin did not load: ' + await backend.locator('body').innerText() + ' ' + errors.join('; '), { cause: error });
  });
  const google = backend.getByRole('listitem').filter({ hasText: /^Google/ });
  await google.getByRole('checkbox', { name: '启用登录' }).click();
  await google.getByRole('checkbox', { checked: true }).waitFor();

  const member = await context.newPage();
  await member.goto(origin + '/#/login');
  await member.evaluate(token => {
    localStorage.setItem('language', 'zh-CN');
    localStorage.setItem('auth_data', token);
    localStorage.setItem('token', token);
  }, memberAuth);
  await member.goto(origin + '/#/profile');
  await member.reload();
  const account = member.locator('.google-account');
  const disconnect = account.getByRole('button', { name: '解除绑定', exact: true });
  await account.getByRole('button', { name: '绑定 Google', exact: true }).click();
  await account.getByLabel('确认当前密码').fill('local-test-password');
  await account.getByRole('button', { name: '继续绑定' }).click();
  await disconnect.waitFor();

  await context.clearCookies();
  await member.evaluate(() => { localStorage.removeItem('token'); localStorage.removeItem('auth_data'); sessionStorage.clear(); });
  loginOrigin = backup;
  await member.goto(backup + '/#/login');
  await member.evaluate(() => localStorage.setItem('language', 'zh-CN'));
  await member.reload();
  await member.getByRole('button', { name: '使用 Google 登录', exact: true }).click();
  await member.waitForURL(backup + '/#/dashboard');
  const googleAuth = await member.evaluate(() => localStorage.getItem('auth_data'));
  assert(googleAuth?.startsWith('Bearer ') && googleAuth !== memberAuth);
  await member.goto(backup + '/#/profile');
  await disconnect.click();
  await account.getByLabel('确认当前密码').fill('local-test-password');
  await Promise.all([
    member.waitForEvent('load'),
    account.getByRole('button', { name: '确认解绑', exact: true }).click(),
  ]);
  await member.waitForURL('**/#/login');
  assert.equal(await member.evaluate(() => localStorage.getItem('auth_data')), null);
  assert.equal(start, 2);
  for (const path of [admin + 'google', '/api/v1/user/google/finish', '/api/v1/passport/google/finish', '/api/v1/user/google/unlink']) {
    assert(events.some(([seen, status]) => seen === path && status === 200), 'Missing successful browser request: ' + path);
  }
  const revoked = await call({ path: '/api/v1/user/google/status', method: 'GET', auth: googleAuth });
  assert.equal(revoked.status, 403, 'Revoked Google session still worked on the server');
} finally {
  await browser.close();
  await pending;
  fixture.stdin.end();
}
console.log('Google authorization integrated browser: PASS');
