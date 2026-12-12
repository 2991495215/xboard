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
    if (req.url.endsWith('/comm/config')) return Response.json({status:'success'});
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
