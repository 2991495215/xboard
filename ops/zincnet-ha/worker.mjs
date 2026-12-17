// Keep the primary on the incoming route. Extra hosts require a Worker secret.
const downUntil = new Map();
const verifiedUntil = new Map();
const nodeVerifiedUntil = new Map();
const healthPath = '/api/v1/guest/healthz';

function originRequest(request, node, env) {
  const url = new URL(request.url);
  if (node.secret || url.hostname !== 'node.zinc.run') url.hostname = node.host;
  const out = new Request(url, request);
  out.headers.delete('X-Zinc-Origin');
  if (node.secret) out.headers.set('X-Zinc-Origin', env[node.secret]);
  return out;
}

async function ready(node, env) {
  if (verifiedUntil.get(node.id) > Date.now()) return true;
  try {
    const req = new Request('https://net.zinc.run' + healthPath);
    const res = await fetch(originRequest(req, node, env), {
      signal: AbortSignal.timeout(4000), redirect: 'manual', cache: 'no-store'
    });
    if (res.ok && (await res.json()).status === 'success') {
      verifiedUntil.set(node.id, Date.now() + 10000);
      return true;
    }
  } catch {}
  return false;
}

function unhealthy(id) {
  verifiedUntil.delete(id);
  nodeVerifiedUntil.delete(id);
  downUntil.set(id, Date.now() + 15000);
}

export default {
  async fetch(request, env, ctx) {
    const url = new URL(request.url);
    const agent = url.hostname === 'node.zinc.run';
    if (agent ? !/^\/(api\/v[12]\/server\/|ws$)/.test(url.pathname) : url.hostname !== 'net.zinc.run') {
      return new Response(null, {status: 404});
    }
    if (url.protocol !== 'https:') {
      url.protocol = 'https:';
      return Response.redirect(url, 308);
    }
    // ACME challenges and non-YAML tools are local to the original host.
    if (url.pathname.startsWith('/.well-known/') ||
        (url.pathname.startsWith('/ruleset/') && !url.pathname.endsWith('.yaml'))) return fetch(request);
    const asset = !agent && request.method === 'GET' && !url.search &&
      !['Range','Authorization','Upgrade'].some(h => request.headers.has(h)) &&
      /^\/theme\/Xboard\/static\/[\w.-]+-[\w-]{8}\.(js|css|woff2|png|webp|svg)$/.exec(url.pathname);
    const key = asset && new Request(url.origin + url.pathname + '?theme-cache=v1');
    if (key) {
      const hit = await caches.default.match(key).catch(() => null);
      if (hit) {
        const cached = new Response(hit.body, hit);
        cached.headers.set('X-ZincNet-Route', 'asset-hit');
        return cached;
      }
    }
    const nodes = (typeof env.ORIGINS === 'string' ? JSON.parse(env.ORIGINS) : env.ORIGINS).filter(n => n.weight > 0 && (!n.secret || env[n.secret]));
    const safe = ['GET','HEAD'].includes(request.method) && !request.headers.has('Upgrade') &&
      !/payment|notify|callback|oauth|telegram|logout|reset|authorization/i.test(url.pathname);
    // Apply the per-IP verification limit on one origin in normal operation.
    const verification = url.pathname.toLowerCase().includes('sendemailverify');
    if (verification) {
      nodes.sort((a,b) => a.id.localeCompare(b.id));
    }
    const pool = nodes.filter(n => !(downUntil.get(n.id) > Date.now()));
    // A recently failed host may have recovered since the previous request.
    const deferred = nodes.filter(n => !pool.includes(n));
    let failed = deferred.length > 0;
    while (pool.length || deferred.length) {
      if (!pool.length) pool.push(...deferred.splice(0));
      let pick = (verification ? 0 : Math.random()) * pool.reduce((sum,n) => sum + n.weight, 0);
      const [node] = pool.splice(pool.findIndex(n => (pick -= n.weight) < 0), 1);
      // Before a write, choose a healthy node without replaying the body.
      const report = agent && request.method === 'POST';
      const recentReport = report && nodeVerifiedUntil.get(node.id) > Date.now();
      if (!safe && !recentReport && !(await ready(node, env))) {
        unhealthy(node.id);
        failed = true;
        continue;
      }
      let res;
      try {
        res = await fetch(originRequest(request, node, env), {
          redirect: 'manual', ...(request.headers.has('Upgrade') ? {} : {signal: AbortSignal.timeout(safe ? 15000 : 65000)}),
          ...(node.secret || url.pathname.startsWith('/api/') || url.pathname.startsWith('/s/') ? {cache:'no-store'} : {})
        });
      } catch {
        unhealthy(node.id);
        if (!safe) break;
        failed = true;
        continue;
      }
      if (report && res.ok && res.headers.get('content-type')?.includes('application/json')) {
        // Reports can vouch only for other reports. Recheck at least every 30s.
        const checked = verifiedUntil.get(node.id);
        if (checked) nodeVerifiedUntil.set(node.id, Math.min(Date.now() + 10000, checked + 20000));
      }
      if (res.status < 500) downUntil.delete(node.id);
      if (res.status === 101) return res;
      if (res.status >= 500 && !request.headers.has('Upgrade')) {
        unhealthy(node.id);
        if (safe && (pool.length || deferred.length)) {
          await res.body?.cancel().catch(() => {});
          failed = true;
          continue;
        }
      }
      const out = new Response(res.body, res);
      out.headers.set('X-ZincNet-Origin',node.id);
      out.headers.set('X-ZincNet-Route',failed ? 'fallback' : 'weighted');
      if (key && res.status === 200 && !out.headers.has('Set-Cookie') &&
          !/private|no-store|no-cache/i.test(out.headers.get('Cache-Control') || '')) {
        const types = {js:['text/javascript','application/javascript'],css:['text/css'],woff2:['font/woff2'],png:['image/png'],webp:['image/webp'],svg:['image/svg+xml']};
        if (types[asset[1]].includes(out.headers.get('Content-Type')?.split(';')[0])) {
          out.headers.set('Cache-Control', 'public, max-age=31536000, immutable');
          ctx.waitUntil(caches.default.put(key, out.clone()).catch(() => {}));
        }
      }
      return out;
    }
    return new Response('Temporarily unavailable', {status:503,headers:{'Cache-Control':'no-store'}});
  }
};
