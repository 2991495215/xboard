<?php

$replace('{id:"plugin-management",title:', '{id:"third-party-authorization",title:"nav:thirdPartyAuthorization",label:"",href:"/config/authorization",icon:Q.jsx(qm,{size:18})},{id:"plugin-management",title:');
$replace('path:"config",errorElement:Q.jsx(Df,{}),children:[{path:"system",', 'path:"config",errorElement:Q.jsx(Df,{}),children:[{path:"authorization",Component:zincAuthorizationPage},{path:"system",');
$js .= <<<'JS'

function zincAuthorizationPage() {
  const { i18n } = jy();
  const zh = (i18n.resolvedLanguage || i18n.language || '').startsWith('zh');
  const tr = (cn,en) => zh ? cn : en;
  const [providers,setProviders] = H.useState(null);
  const [busy,setBusy] = H.useState(false);
  const [error,setError] = H.useState(false);
  const endpoint = CT + '/authorization/';
  H.useEffect(() => {
    let active = true;
    IL(endpoint+'list').then(result => {if(active)setProviders(result.data)}).catch(() => {if(active)setError(true)});
    return () => {active=false};
  }, [endpoint]);
  async function update(enabled) {
    setBusy(true);
    setError(false);
    try {
      const result = await RL(endpoint+'google',{enabled});
      setProviders(result.data);
    } catch {
      setError(true);
    } finally {
      setBusy(false);
    }
  }
  return Q.jsxs('section',{className:'space-y-4 p-4',children:[
    Q.jsx('h1',{className:'text-2xl font-semibold',children:tr('第三方授权','Third-party authorization')}),
    Q.jsx('p',{className:'text-sm text-muted-foreground',children:tr('管理可用于登录的第三方服务。用户先登录本站，再绑定 Google。','Manage third-party sign-in providers. Users sign in to this site before connecting Google.')}),
    error&&Q.jsx('p',{role:'alert',children:tr('请求失败。请刷新页面后重试。','Request failed. Refresh the page and try again.')}),
    !providers&&!error&&Q.jsx('p',{role:'status',children:tr('正在加载…','Loading…')}),
    providers&&Q.jsx('ul',{className:'space-y-3',children:providers.map(row=>Q.jsxs('li',{className:'space-y-3 rounded-lg border p-4',children:[
      Q.jsxs('div',{className:'flex flex-wrap items-center justify-between gap-3',children:[
        Q.jsx('h2',{className:'text-lg font-semibold',children:row.provider}),
        Q.jsxs('label',{className:'flex items-center gap-2',children:[Q.jsx('input',{type:'checkbox',checked:row.switch_on,disabled:busy||(!row.configured&&!row.switch_on),onChange:e=>update(e.target.checked)}),tr('启用登录','Enable sign-in')]})
      ]}),
      Q.jsxs('dl',{className:'space-y-1 text-sm break-all',children:[
        Q.jsx('dt',{children:tr('配置状态','Configuration')}),Q.jsx('dd',{children:row.configured?tr('已配置','Configured'):tr('未配置','Not configured')}),
        Q.jsx('dt',{children:'Client ID'}),Q.jsx('dd',{children:row.client_id||'—'}),
        Q.jsx('dt',{children:tr('回调地址','Callback URLs')}),Q.jsx('dd',{children:row.callbacks?.length?Q.jsx('ul',{children:row.callbacks.map(url=>Q.jsx('li',{children:url},url))}):'—'})
      ]}),
      Q.jsx('p',{className:'text-sm text-muted-foreground',children:tr('Client Secret 在服务端配置。关闭登录不会删除用户的绑定。','Client Secret is configured on the server. Turning off sign-in leaves existing connections in place.')})
    ]},row.provider))})
  ]});
}
JS;

$replace('const DL=["/passport/auth/login"', 'lL.addResource("zh-CN","nav","thirdPartyAuthorization","第三方授权");lL.addResource("en-US","nav","thirdPartyAuthorization","Third-party authorization");lL.addResource("ru-RU","nav","thirdPartyAuthorization","Сторонняя авторизация");const DL=["/passport/auth/login"');
