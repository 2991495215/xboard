<?php
// Apply after the Telegram settings patch. Keep the old entry for cached pages.
$root = $argv[1];
$file = "$root/manifest.json";
$manifest = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
$old = $manifest['index.html']['file'];
$new = 'assets/index-zinc-admin-payment-v1.js';
if ($old === $new) exit;
$js = file_get_contents("$root/$old");
$anchor = 'const _Qt=Object.freeze';
$section = 'children:Q.jsx(fQt,{})';
if (substr_count($js, $anchor) !== 1 || substr_count($js, $section) !== 1 || !str_contains($js, 'uD=()=>IL(dD+"/payment/fetch")')) {
    throw new RuntimeException('Payment page has changed');
}
$ui = <<<'JS'
function ZincPaymentMonitor(){
  const [data,setData]=H.useState(null),[busy,setBusy]=H.useState(false),[error,setError]=H.useState(false);
  const {i18n}=jy('payment'),zh=(i18n.resolvedLanguage||i18n.language||'').startsWith('zh');
  const t=(a,b)=>zh?a:b,el=H.createElement;
  const load=async(action='status',enabled)=>{
    setBusy(true);
    try{
      const res=await RL(dD+'/payment/monitor',{action,enabled});
      if(typeof res?.data?.pending!=='boolean')throw Error();
      setData(res.data);setError(false);
    }catch{setError(true)}finally{setBusy(false)}
  };
  H.useEffect(()=>{load()},[]);
  H.useEffect(()=>{if(!data?.pending||busy||error)return;const id=setTimeout(()=>load(),6000);return()=>clearTimeout(id)},[data,busy,error]);
  const r=data?.result,fmt=n=>new Date(n*1000).toLocaleString(zh?'zh-CN':'en-US',{month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'});
  const detail=error?t('加载失败，请重试','Unable to load. Retry'):data?.pending?t('核对中…','Checking…'):r?
    [fmt(r.time),t('已核对 ','Checked ')+(r.counts.matched||0),t('补发 ','Recovered ')+(r.counts.recovered||0),r.alerts.length?t('需处理','Review'):t('正常','OK')].join(' · '):data?t('暂无记录','No checks yet'):'…';
  return el('div',{className:'mb-4 rounded-lg border p-4'},
    el('div',{className:'flex flex-wrap items-center justify-between gap-3'},
      el('div',null,el('div',{className:'text-sm font-medium'},t('支付对账','Payment checks')),
        el('div',{className:'text-xs text-muted-foreground mt-1','aria-live':'polite'},detail)),
      el('div',{className:'flex flex-wrap items-center gap-4 text-sm'},
        data&&el('span',{className:'text-xs text-muted-foreground'},data.telegram?t('异常时 Telegram 私信','Telegram alerts'):t('管理员未绑定 Telegram','Telegram unavailable')),
        data&&el('label',{className:'flex items-center gap-2'},el('input',{type:'checkbox',checked:data.daily,disabled:busy,onChange:e=>load('daily',e.target.checked)}),t('每日兜底','Daily check')),
        el('button',{type:'button',className:'rounded-md border px-3 py-2 text-sm font-medium hover:bg-muted disabled:opacity-50',disabled:busy||(!error&&data?.pending),onClick:()=>load(error?'status':'check')},error?t('重试','Retry'):t('立即对账','Check now')))),
    data?.incident&&el('p',{className:'mt-2 text-xs text-muted-foreground'},t('最近异常 ','Last incident ')+fmt(data.incident.time)+' · '+data.incident.message),
    r?.alerts.map((msg,i)=>el('p',{key:i,className:'text-sm mt-2 text-destructive'},msg)));
}
JS;
$js = str_replace([$anchor,$section],[$ui."\n".$anchor,'children:Q.jsxs(H.Fragment,{children:[Q.jsx(ZincPaymentMonitor,{}),Q.jsx(fQt,{})]})'],$js);
$manifest['index.html']['file'] = $new;
foreach (["$root/$new"=>$js, $file=>json_encode($manifest, JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n"] as $path=>$content) {
    if (file_put_contents($path.'.tmp',$content,LOCK_EX)!==strlen($content) || !chmod($path.'.tmp',0644) || !rename($path.'.tmp',$path)) throw new RuntimeException('Payment UI write failed');
}
