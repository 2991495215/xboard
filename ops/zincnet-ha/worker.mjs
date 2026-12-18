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

// Only the XBoard backend can sign configuration requests. Never forward them to an origin.
async function routingControl(request, env) {
  if (request.method !== 'POST') return new Response(null, {status:405});
  const reject = () => new Response(null, {status:403});
  const signature = request.headers.get('X-Routing-Signature');
  if (!signature || signature.length !== 88 || Number(request.headers.get('content-length')) > 16384) return reject();
  const body = await request.text();
  let payload;
  try {
    const bytes = s => Uint8Array.from(atob(s), c => c.charCodeAt(0));
    const key = await crypto.subtle.importKey('raw', bytes(env.ROUTING_PUBLIC), 'Ed25519', false, ['verify']);
    if (!await crypto.subtle.verify('Ed25519', key, bytes(signature), new TextEncoder().encode(body))) return reject();
    payload = JSON.parse(body);
    if (!Number.isInteger(payload.time) || Math.abs(Date.now()/1000 - payload.time) > 60) return reject();
  } catch { return reject(); }
  const id = env.ROUTING_ADMIN.idFromName('zincnet');
  return env.ROUTING_ADMIN.get(id).fetch('https://routing/config', {method:'POST', body});
}

function configuredOrigins(env) {
  return typeof env.ORIGINS === 'string' ? JSON.parse(env.ORIGINS) : env.ORIGINS;
}

// Match by ID; origin hosts and secret names never leave the Worker.
export function weightedOrigins(origins, config) {
  const weights = new Map(config?.weights?.map(({id,weight}) => [id,weight]));
  const nodes = origins.map(n => ({...n, weight:weights.get(n.id) ?? n.weight}));
  return nodes.some(n => n.weight > 0) ? nodes : origins;
}

function percentages(origins, config) {
  const nodes = weightedOrigins(origins, config);
  const total = nodes.reduce((sum,n) => sum+n.weight,0);
  if (!total) return nodes.map(({id}) => ({id,weight:0}));
  const values = nodes.map(n => n.weight*100/total);
  const rounded = values.map(Math.floor);
  const order = nodes.map((_,i)=>i).sort((i,j) => (values[j]-rounded[j])-(values[i]-rounded[i]));
  const remainder = 100-rounded.reduce((sum,v)=>sum+v,0);
  for (const i of order.slice(0,remainder)) rounded[i]++;
  return nodes.map(({id},i)=>({id,weight:rounded[i]}));
}

export function validRouting(c, origins) {
  return c && Array.isArray(c.weights) && c.weights.length === origins.length &&
    c.weights.every((n,i) => n?.id === origins[i].id && Number.isInteger(n.weight) && n.weight >= 0 && n.weight <= 100) &&
    c.weights.reduce((sum,n)=>sum+n.weight,0) === 100 &&
    typeof c.auto === 'boolean' && typeof c.maintenance === 'boolean' &&
    Number.isInteger(c.timeout) && c.timeout >= 1 && c.timeout <= 60000 &&
    Array.isArray(c.sites) && c.sites.length >= 1 && c.sites.length <= 50 &&
    new Set(c.sites).size === c.sites.length && c.sites.every(h => typeof h === 'string' && h.length <= 253 &&
      /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/.test(h));
}

// Serialize admin edits only. Ordinary traffic reads KV without contacting the object.
export class RoutingAdmin {
  constructor(state, env) { this.state = state; this.kv = env.ROUTING; this.env = env; }
  async fetch(request) {
    const {config} = await request.json();
    return this.state.blockConcurrencyWhile(async () => {
      const db = this.state.storage;
      let current = await db.get('config') || await this.kv.get('config', 'json');
      const origins = configuredOrigins(this.env);
      if (!current) return new Response(null, {status:503});
      const {version,auto,maintenance,sites,timeout} = current;
      current = {version,auto,maintenance,sites,timeout,weights:percentages(origins,current)};
      if (!validRouting(current,origins)) return new Response(null, {status:503});
      if (config !== null) {
        if (!validRouting(config,origins)) return new Response(null, {status:422});
        if (config.version !== current.version) return new Response(null, {status:409});
        const {auto,maintenance,sites,timeout} = config;
        const weights = config.weights.map(({id,weight})=>({id,weight}));
        const next = {weights,auto,maintenance,sites,timeout,version:current.version+1};
        try { await this.kv.put('config', JSON.stringify(next)); }
        catch { return new Response(null, {status:503}); }
        await db.put('config', next);
        current = next;
      }
      return Response.json(current, {headers:{'Cache-Control':'private, no-store'}});
    });
  }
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
    if (!agent && url.pathname === '/_zinc/routing') return routingControl(request, env);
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
    const config = await env.ROUTING?.get('config','json').catch(() => null);
    const visitor = !agent && url.pathname === '/' && ['GET','HEAD'].includes(request.method);
    const maintenance = () => env.MAINTENANCE.fetch('https://maintenance/', {method:request.method});
    if (visitor && config?.maintenance) return maintenance();
    const automatic = config?.auto !== false;
    const nodes = weightedOrigins(configuredOrigins(env),config)
      .filter(n => n.weight > 0 && (!n.secret || env[n.secret]));
    const safe = ['GET','HEAD'].includes(request.method) && !request.headers.has('Upgrade') &&
      !/payment|notify|callback|oauth|telegram|logout|reset|authorization/i.test(url.pathname);
    // Apply the per-IP verification limit on one origin in normal operation.
    const verification = url.pathname.toLowerCase().includes('sendemailverify');
    if (verification) {
      nodes.sort((a,b) => a.id.localeCompare(b.id));
    }
    const pool = automatic ? nodes.filter(n => !(downUntil.get(n.id) > Date.now())) : [...nodes];
    // A recently failed host may have recovered since the previous request.
    const deferred = nodes.filter(n => !pool.includes(n));
    let failed = deferred.length > 0;
    while (pool.length || deferred.length) {
      if (!pool.length) pool.push(...deferred.splice(0));
      let pick = (verification ? 0 : Math.random()) * pool.reduce((sum,n) => sum + n.weight, 0);
      const [node] = pool.splice(pool.findIndex(n => (pick -= n.weight) < 0), 1);
      if (!automatic) pool.length = 0;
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
      if (visitor && automatic && res.status >= 500) {
        await res.body?.cancel().catch(() => {});
        return maintenance();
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
    if (visitor && automatic) return maintenance();
    return new Response('Temporarily unavailable', {status:503,headers:{'Cache-Control':'no-store'}});
  }
};
