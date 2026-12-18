<?php
// Extend the bundled settings screen after payment-monitor.php.
$root = $argv[1];
$file = "$root/manifest.json";
$manifest = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
$old = $manifest['index.html']['file'];
$new = 'assets/index-zinc-admin-routing-v3.js';
if ($old === $new) exit;
if (in_array($old, ['assets/index-zinc-admin-routing-v1.js','assets/index-zinc-admin-routing-v2.js'], true)) $old = 'assets/index-zinc-admin-payment-v1.js';
$js = file_get_contents("$root/$old");
$route = '{path:"email",lazy:async()=>({Component:(await xp(async()=>{const{default:e}=await Promise.resolve().then(()=>xYt)';
$menu = '{title:"email.title",key:"email",icon:Q.jsx(uf,{size:18}),href:"/config/system/email"';
$anchor = 'const KGt=[';
foreach ([$route, $menu, $anchor, 'aZt=H.forwardRef', 'function ZincPaymentMonitor('] as $needle) {
    if (substr_count($js, $needle) !== 1) throw new RuntimeException('Settings bundle changed: ' . $needle);
}
// Move fields out of auto-saving forms, including older bundled payment builds.
$once = static function ($from, $to) use (&$js) {
    if (substr_count($js, $from) !== 1) throw new RuntimeException('Settings anchor changed: ' . $from);
    $js = str_replace($from, $to, $js);
};
$removeField = static function ($control, $key, $next) use (&$js) {
    $prefix = 'Q.jsx($y,{control:' . $control . '.control,name:"';
    $start = strpos($js, $prefix . $key . '"');
    $end = strpos($js, $prefix . $next . '"', $start ?: 0);
    if (!$start || !$end || $end-$start > 1600) throw new RuntimeException('Cannot move '.$key);
    $js = substr_replace($js, '', $start, $end-$start);
};
$removeField('o','app_url','force_https');
$removeField('o','subscribe_url','tos_url');
$once('app_url:cy().nullable().default(""),subscribe_url:cy().nullable().default(""),','');
if (str_contains($js, 'name:"checkout_protection_minutes"')) {
    $removeField('r','checkout_protection_minutes','plan_change_enable');
    $once('checkout_protection_minutes:yy().int().min(0).max(1440).default(60),','');
    $once('checkout_protection_minutes:60,','');
    $once('i18n:zincI18n}=jy("settings"),zincZh=zincI18n.language?.startsWith("zh"),[zincMinutes,zincSetMinutes]=H.useState(null),','i18n:zincI18n}=jy("settings"),');
}
$once('Q.jsx($y,{control:o.control,name:"app_name"','Q.jsx(ZincOption,{kind:"maintenance"}),Q.jsx($y,{control:o.control,name:"app_name"');
$once('Q.jsx($y,{control:o.control,name:"safe_mode_enable"','Q.jsx(ZincOption,{kind:"mail"}),Q.jsx($y,{control:o.control,name:"safe_mode_enable"');
$once('Q.jsx(ZincPaymentMonitor,{})','Q.jsx(ZincPaymentMonitor,{}),Q.jsx(ZincOption,{kind:"payment"})');
$once('e("safe.form.safeMode.description")','ZincHint("仅允许主域名和备用域名访问首页。","Only configured sites may serve the homepage.")');
$once('a=o?.data?.site?.site_url||""','a="wss://"+(o?.data?.site?.app_url?.split("/")[2]||location.host)+"/ws"');
$once('!e.server_ws_url&&a&&r.setValue("server_ws_url",a),','');
$once('e("server.server_ws_url.description")','ZincHint("留空时使用节点请求的域名。","Leave blank to use the request host.")');
$ui = <<<'JS'
function ZincHint(zh,en){return lL.language?.startsWith('zh')?zh:en}
function ZincOption({kind}){
  const el=H.createElement,{i18n}=jy('settings'),zh=i18n.language?.startsWith('zh');
  const t=(a,b)=>zh?a:b,routing=kind==='maintenance',payment=kind==='payment',url=CT+'/config/routing';
  const key=routing?'maintenance':payment?'checkout_protection_minutes':'login_with_mail_link_enable';
  const group=payment?'payment':'safe';
  const [data,set]=H.useState(null),[busy,lock]=H.useState(false),[error,fail]=H.useState(false);
  const load=async()=>{
    try{
      const row=routing?(await IL(url)).data:(await kT.getSettings(group)).data[group];
      if(row?.[key]==null)throw Error();set(row);fail(false);
    }catch{fail(true)}
  };
  H.useEffect(()=>{load()},[]);
  async function save(value){
    if(!data||busy||value===data[key])return;
    if(routing&&value&&!confirm(t('确认开启维护模式？','Enable maintenance mode?')))return;
    lock(true);
    try{
      if(routing){
        const result=await RL(url,{...data,maintenance:value});
        if(result.data?.maintenance!==value)throw Error();set(result.data);
      }else{
        if(!(await kT.saveSettings({[key]:value})).data)throw Error();set({...data,[key]:value});
      }
      gE.success(t('已保存','Saved'));
    }catch{fail(true)}finally{lock(false)}
  }
  if(error)return el(xtt,{type:'button',variant:'outline',onClick:load},t('重新读取设置','Reload settings'));
  if(!data)return null;
  const id='zn-'+key;
  if(payment)return el('form',{className:'flex items-center gap-2 flex-wrap my-4',method:'post','aria-label':t('订单保护','Order protection'),onSubmit:e=>{e.preventDefault();save(e.currentTarget.elements.namedItem(key).valueAsNumber)}},
    el('label',{htmlFor:id,className:'text-sm font-medium'},t('订单保护时间（分钟）','Order protection (minutes)')),
    el(u8e,{id,name:key,type:'number',min:0,max:1440,step:1,required:true,disabled:busy,defaultValue:data[key],className:'max-w-40'}),
    el(xtt,{type:'submit',size:'sm',disabled:busy},t('保存','Save')),
    el('span',{className:'text-sm text-muted-foreground'},t('从生成付款链接起计算，填 0 可立即取消。','Set 0 to allow immediate cancellation.')));
  return el('div',{className:'space-y-2'},
    el('label',{htmlFor:id,className:'text-base font-medium'},routing?t('维护模式','Maintenance mode'):t('邮件链接登录','Email link login')),
    el('p',{className:'text-sm text-muted-foreground'},routing?t('仅暂停访客网页，保留后台、订阅、节点上报和支付回调。','Pause visitor pages only.'):t('允许通过邮件中的一次性链接登录。','Allow sign-in using a one-time email link.')),
    el(oZt,{id,name:key,checked:!!data[key],disabled:busy,onCheckedChange:save}));
}
function ZincRouting(){
  const el=H.createElement,{i18n}=jy('settings'),zh=i18n.language.startsWith('zh');
  const t=(a,b)=>zh?a:b,url=CT+'/config/routing';
  const [form,set]=H.useState(null),[busy,lock]=H.useState(false),[error,fail]=H.useState('');
  const [initial,remember]=H.useState(null);
  function apply(c){
    if(!c?.weights?.length||!c?.sites?.length||!Number.isInteger(c.version))throw Error();
    const next={...c,subscription:(c.subscriptions||[]).join('\n'),main:c.sites[0],backup:c.sites.slice(1).join('\n')};
    set(next);remember(next);fail('');
  }
  const load=()=>IL(url).then(r=>apply(r.data)).catch(()=>fail(t('读取失败，点击重试','Load failed. Retry')));
  H.useEffect(()=>{load()},[]);
  if(!form)return error?el(xtt,{variant:'outline',onClick:load},error):el('span',null,'…');
  const change=patch=>{set({...form,...patch});fail('')};
  async function save(e){
    e.preventDefault();if(busy)return;
    const {weights,auto,maintenance,timeout,version}=form;
    if(weights.some(n=>!Number.isInteger(n.weight))||weights.reduce((sum,n)=>sum+n.weight,0)!==100)return fail(t('源站权重合计须为 100%','Weights must total 100%'));
    const sites=[form.main,...form.backup.split(/\s+/).filter(Boolean)].map(v=>v.trim().toLowerCase());
    if(new Set(sites).size!==sites.length||sites.length>50||sites.some(v=>v.length>253||!/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/.test(v)))return fail(t('请检查域名格式和重复项','Check domain names and duplicates'));
    const subscriptions=form.subscription.split(/[\n,]+/).map(x=>x.trim()).filter(Boolean).map(x=>x.includes('://')?x:'https://'+x);
    if(new Set(subscriptions).size!==subscriptions.length||subscriptions.some(x=>{try{const u=new URL(x);return !['https:','http:'].includes(u.protocol)||!!u.username||!!u.password}catch{return true}}))return fail(t('请检查订阅地址','Check subscription URLs'));
    lock(true);
    try{
      apply((await RL(url,{weights,auto,maintenance,timeout,sites,version,subscriptions})).data);
      gE.success(t('已保存，边缘节点将逐步生效','Saved. Changes will propagate shortly.'));
    }catch{fail(t('保存未确认，请刷新核对后重试','Save not confirmed. Refresh and check before retrying.'))}
    finally{lock(false)}
  }
  const field=(key,title,props={},note)=>el('div',{className:'space-y-2'},
    el('label',{htmlFor:'zn-'+key,className:'text-base font-medium'},title),
    note&&el('p',{className:'text-sm text-muted-foreground'},note),
    el(props.switch?oZt:['backup','subscription'].includes(key)?aZt:u8e,{id:'zn-'+key,name:key,disabled:busy,...(props.switch?
      {checked:form[key],onCheckedChange:v=>change({[key]:v})}:
      {...props,required:!['backup','subscription'].includes(key),value:form[key],onChange:e=>{
        const v=e.target.value===''?'':props.type==='number'?Number(e.target.value):e.target.value;
        change({[key]:v});
      }})}));
  const origin=(node,index)=>{
    const id='zn-weight-'+index;
    return el('div',{key:node.id,className:'space-y-2'},
      el('label',{htmlFor:id,className:'text-base font-medium'},node.id.toUpperCase()+t(' 权重 (%)',' weight (%)')),
      el(u8e,{id,type:'number',min:0,max:100,required:true,disabled:busy||form.weights.length===1,value:node.weight,
        onChange:e=>{
          const value=e.target.value===''?'':Number(e.target.value);
          const weights=form.weights.map((n,i)=>{
            if(i===index)return {...n,weight:value};
            if(form.weights.length===2&&value!==''&&value>=0&&value<=100)return {...n,weight:100-value};
            return n;
          });
          change({weights});
        }}));
  };
  return el('form',{method:'post','aria-label':t('域名与分流','Domains and routing'),className:'space-y-4',onSubmit:save},
    el('div',null,el('h3',{className:'text-lg font-medium'},t('域名与分流','Routing')),
      el('p',{className:'text-sm text-muted-foreground'},t('管理官网、订阅地址和源站权重。','Manage domains, subscriptions and origin weights.'))),el($f,{className:'my-6'}),
    field('main',t('主域名','Primary domain')),
    field('backup',t('备用域名','Alternate entry domains'),{rows:3,placeholder:t('每行一个域名','One domain per line')}),
    field('subscription',t('订阅地址','Subscription URLs'),{rows:4,placeholder:t('每行一个地址','One URL per line')}),
    field('timeout',t('订阅回源超时（毫秒）','Subscription timeout (ms)'),{type:'number',min:1,max:60000}),
    el('div',{className:'grid grid-cols-2 gap-4'},form.weights.map(origin)),
    field('auto',t('自动切换','Automatic failover'),{switch:true},t('全部可用源站均失败时，官网显示维护页。','Show maintenance when all active origins fail.')),
    error&&el('p',{role:'alert',className:'text-sm text-destructive'},error),
    el(xtt,{type:'submit',disabled:busy||FT.isEqual(form,initial)},t('保存','Save')));
}
JS;
$js = str_replace([$anchor,$route,$menu], [
    $ui."\n".$anchor,
    '{path:"routing",Component:ZincRouting},'.$route,
    '{title:"域名与分流",key:"routing",icon:Q.jsx(qm,{size:18}),href:"/config/system/routing"},'.$menu,
], $js);
$manifest['index.html']['file'] = $new;
foreach (["$root/$new"=>$js, $file=>json_encode($manifest, JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n"] as $path=>$content) {
    if (file_put_contents($path.'.tmp',$content,LOCK_EX)!==strlen($content) || !chmod($path.'.tmp',0644) || !rename($path.'.tmp',$path)) throw new RuntimeException('Routing UI write failed');
}
