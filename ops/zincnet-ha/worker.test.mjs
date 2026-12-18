import test from 'node:test';
import assert from 'node:assert/strict';

const origins = [{id:'s3',host:'net.zinc.run',weight:40},
  {id:'s22',host:'secondary.example.org',weight:60,secret:'SECONDARY_KEY'}];
const env = {ORIGINS: JSON.stringify(origins), SECONDARY_KEY: 'fixture'};
const url = 'https://net.zinc.run/api/v1/guest/plan/fetch';
async function setup(t, handler) {
  t.mock.method(globalThis, 'fetch', handler);
  t.mock.method(Math, 'random', () => 0);
  return (await import('./worker.mjs?' + encodeURIComponent(t.name))).default;
}

test('node reports renew only node health and cannot defer probes indefinitely', async t => {
  let now = 1000, checks = 0;
  t.mock.method(Date, 'now', () => now);
  const app = await setup(t, req => {
    if (req.method === 'GET') {
      assert.equal(new URL(req.url).pathname, '/api/v1/guest/healthz');
      checks++;
    }
    return Response.json({status:'success'});
  });
  const post = (target='https://node.zinc.run/api/v2/server/report') => app.fetch(new Request(target,{method:'POST'}),env);
  for (now of [1000,9000,17000,25000]) await post();
  assert.equal(checks,1);
  now=31001;
  await post();
  assert.equal(checks,2);
  now=39000;
  await post();
  now=42000;
  await post(url);
  assert.equal(checks,3);
});

test('alternating outages still try a recently recovered origin', async t => {
  let bad = origins[0].host;
  const app = await setup(t, req => new Response('data', {status: new URL(req.url).hostname === bad ? 503 : 200}));
  for (const node of origins) {
    bad = node.host;
    const res = await app.fetch(new Request(url),env);
    assert.equal(res.status,200);
    assert.notEqual(res.headers.get('X-ZincNet-Origin'),node.id);
    assert.equal(res.headers.get('X-ZincNet-Route'),'fallback');
  }
});

test('writes choose a healthy host before sending the body and never replay', async t => {
  let writes = 0;
  const app = await setup(t, async req => {
    if (req.method === 'GET') return Response.json({status: 'success'}, {status: req.headers.has('X-Zinc-Origin') ? 200 : 503});
    writes++;
    assert.equal(await req.text(),'sample');
    assert.equal(req.headers.get('X-Zinc-Origin'),'fixture');
    return new Response(null,{status:502});
  });
  const res = await app.fetch(new Request(url,{method:'POST',body:'sample'}),env);
  assert.equal(writes,1);
  assert.equal(res.status,502);
});

test('do not replay payment callbacks after timeout', async t => {
  let sends=0;
  const app=await setup(t, req => {
    if (req.url.endsWith('/guest/healthz')) return Response.json({status:'success'});
    sends++; throw new Error('lost response');
  });
  const res=await app.fetch(new Request('https://net.zinc.run/api/v1/guest/payment/notify/test'),env);
  assert.equal(res.status,503);
  assert.equal(sends,1);
});

test('node hostname cannot expose user APIs; client cannot set origin secret', async t => {
  const app=await setup(t,req=>{
    assert.equal(req.headers.get('X-Zinc-Origin'),null);
    return new Response(null,{status:403});
  });
  assert.equal((await app.fetch(new Request('https://node.zinc.run/api/v1/user/info'),env)).status,404);
  const r=await app.fetch(new Request(url,{headers:{'X-Zinc-Origin':'spoof'}}),{ORIGINS:origins});
  assert.equal(r.status,403);
  assert.equal(r.headers.get('X-ZincNet-Origin'),'s3');
});

test('zero weight drains an origin',async t=>{
  const app=await setup(t,()=>new Response('ok'));
  const r=await app.fetch(new Request(url),{...env,ORIGINS:[{...origins[0],weight:0},origins[1]]});
  assert.equal(r.headers.get('X-ZincNet-Origin'),'s22');
});

test('only successful versioned public assets enter edge cache', async t => {
  const saved = new Map();
  globalThis.caches = {default:{match:async key=>saved.get(key.url)?.clone(),put:async(key,res)=>saved.set(key.url,res)}};
  t.after(()=>delete globalThis.caches);
  let headers={'Content-Type':'application/javascript'};
  const app=await setup(t,()=>new Response('asset',{headers}));
  const get=(path,options)=>app.fetch(new Request('https://net.zinc.run'+path,options),env,{waitUntil(){}});
  const path='/theme/Xboard/static/index-12345678.js';
  for(const route of ['/','/api/v1/user/info','/s/example',path+'?v=1','/theme/Xboard/static/index.js']) await get(route);
  await get(path,{headers:{Authorization:'fixture'}});
  await get(path,{headers:{Range:'bytes=0-3'}});
  headers['Set-Cookie']='fixture'; await get(path);
  headers={'Content-Type':'text/html'}; await get(path);
  assert.equal(saved.size,0);
  headers={'Content-Type':'application/javascript; charset=utf-8'};
  assert.match((await get(path)).headers.get('Cache-Control'),/immutable/);
  assert.equal((await get(path)).headers.get('X-ZincNet-Route'),'asset-hit');
  assert.equal(saved.size,1);
});


test('manual maintenance affects the visitor page only; automatic mode uses 503 on total failure', async t => {
  const config = {weights:[{id:'s3',weight:0},{id:'s22',weight:100}], maintenance:true, auto:true};
  let calls = 0;
  const app = await setup(t, req => {
    calls++;
    if (!config.weights[0].weight) assert.equal(new URL(req.url).hostname, 'secondary.example.org');
    return new Response('origin', {status:502});
  });
  const e = {...env, ROUTING:{get:async()=>config}, MAINTENANCE:{fetch:async()=>new Response('maintenance',{status:503})}};
  const get = p => app.fetch(new Request('https://net.zinc.run'+p), e);
  assert.equal(await (await get('/?test')).text(), 'maintenance');
  assert.equal(calls, 0);
  for (const p of ['/admin','/s/test','/api/v1/guest/comm/config']) assert.equal((await get(p)).status,502);
  config.maintenance = false;
  config.weights = origins;
  assert.equal(await (await get('/')).text(), 'maintenance');
  config.auto = false;
  const before = calls;
  assert.equal((await get('/')).status,502);
  assert.equal(calls-before,1);
  assert.equal((await app.fetch(new Request('https://net.zinc.run/_zinc/routing',{method:'POST'}),e)).status,403);
});

test('admin edits reject stale versions, invalid weights and unsafe domains', async () => {
  const {RoutingAdmin} = await import('./worker.mjs');
  const pair = n => [{id:'s3',weight:n},{id:'s22',weight:100-n}];
  const initial = {version:1,weights:pair(40),maintenance:false,auto:true,timeout:4000,sites:['net.zinc.run']};
  let saved;
  const obj = new RoutingAdmin({blockConcurrencyWhile:f=>f(),storage:{get:()=>saved,put:(_,c)=>saved=c}},
    {ORIGINS:origins,ROUTING:{get:()=>initial,put:()=>{}}});
  const edit = patch => obj.fetch({json:()=>({config:{...initial,...patch}})});
  assert.equal((await edit({weights:pair(101)})).status,422);
  assert.equal((await edit({sites:['bad.example/<script>']})).status,422);
  assert.equal((await edit({weights:pair(50)})).status,200);
  assert.equal((await edit({weights:pair(10)})).status,409);
});


test('origin list follows bindings and preserves edits by ID across reordering', async () => {
  const {RoutingAdmin,weightedOrigins} = await import('./worker.mjs');
  const source = [{id:'east',weight:50},{id:'west',weight:30},{id:'north',weight:20}];
  let saved = {version:2,auto:true,maintenance:false,sites:['net.zinc.run'],timeout:4000};
  const obj = new RoutingAdmin({blockConcurrencyWhile:f=>f(),storage:{get:()=>saved,put:(_,c)=>saved=c}},
    {ORIGINS:source,ROUTING:{put:()=>{}}});
  const send = config=>obj.fetch({json:()=>({config})});
  const config = await (await send(null)).json();
  assert.deepEqual(config.weights,source);
  config.weights[0].weight=10;
  assert.equal((await send(config)).status,422);
  config.weights[2].weight=60;
  assert.equal((await send(config)).status,200);
  source.reverse();
  assert.deepEqual(weightedOrigins(source,saved).map(n=>n.weight),[60,30,10]);
  assert.equal((await send({...saved,weights:[{id:'unknown',weight:100}]})).status,422);
  source.push({id:'new',weight:20});
  const updated=await (await send(null)).json();
  assert.deepEqual(updated.weights.map(n=>n.weight),[50,25,8,17]);
});
