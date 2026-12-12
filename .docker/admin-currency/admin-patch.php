<?php
// Reapply the currency UI to the installed admin bundle without changing its original asset.
[$script, $mode, $root] = $argv;
$manifestPath = "$root/manifest.json";
$manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
$entry = 'assets/index-CEIYH7i8.js';
$previous = ['assets/index-zinc-admin-currency-v1.js', 'assets/index-zinc-admin-currency-v2.js', 'assets/index-zinc-admin-currency-v3.js', 'assets/index-zinc-admin-currency-v4.js', 'assets/index-zinc-admin-currency-v5.js', 'assets/index-zinc-admin-currency-v6.js', 'assets/index-zinc-admin-currency-v7.js'];
$previous[] = 'assets/index-zinc-admin-currency-v8.js';
$previous[] = 'assets/index-zinc-admin-subscription-domains-v1.js';
$previous[] = 'assets/index-zinc-admin-subscription-domains-v2.js';
$previous[] = 'assets/index-zinc-admin-subscription-links-v1.js';
$previous[] = 'assets/index-zinc-admin-machine-quota-v1.js';
$previous[] = 'assets/index-zinc-admin-machine-quota-v2.js';
$previous[] = 'assets/index-zinc-admin-machine-quota-v3.js';
$previous[] = 'assets/index-zinc-admin-machine-quota-v4.js';
$previous[] = 'assets/index-zinc-admin-disposable-email-v1.js';
$previous[] = 'assets/index-zinc-admin-disposable-email-v2.js';
$previous[] = 'assets/index-zinc-admin-disposable-email-v3.js';
$previous[] = 'assets/index-zinc-admin-authorization-v1.js';
$previous[] = 'assets/index-zinc-admin-daily-traffic-v1.js';
$previous[] = 'assets/index-zinc-admin-daily-traffic-v2.js';
$previous[] = 'assets/index-zinc-admin-daily-traffic-v3.js';
$previous[] = 'assets/index-zinc-admin-daily-traffic-v4.js';
$previous[] = 'assets/index-zinc-admin-captcha-scope-v1.js';
$previous[] = 'assets/index-zinc-admin-daily-traffic-v5.js';
$previous[] = 'assets/index-zinc-admin-captcha-bottom-v1.js';
$patched = 'assets/index-zinc-admin-traffic-user-details-v1.js';
if (!in_array($manifest['index.html']['file'] ?? '', [$entry, ...$previous, $patched], true)) {
    if ($mode === 'startup') {
        fwrite(STDERR, "Admin bundle changed; skipping ZINC currency UI patch.\n");
        exit;
    }
    throw new RuntimeException('Admin bundle changed; review currency patch anchors.');
}
$js = file_get_contents("$root/$entry");
$replace = static function (string $before, string $after, int $count = 1) use (&$js): void {
    if (substr_count($js, $before) !== $count) {
        throw new RuntimeException('Unexpected admin bundle anchor: ' . $before);
    }
    $js = str_replace($before, $after, $js);
};
// Render the storefront quote from USD plan prices using the same cent rounding as PricingCurrency.
$replace('n6t=(e,t)=>', 'zincPlanPrice=(price,code)=>{const cents=Math.round(Number(price)*100);return ((code==="CNY"?Math.floor((cents*147+11)/22):cents)/100).toFixed(2)},n6t=(e,t,zincPricing)=>');
$replace('title:t("plan.columns.price")', 'title:t("plan.columns.price")+(zincPricing?" ("+zincPricing+")":"")');
$replace('children:[e," ¥",n[t],i]', 'children:[e," ",zincPricing==="CNY"?"¥":"$",zincPlanPrice(n[t],zincPricing),i.replace(/^元/,"")]');
$replace('];return n?Q.jsx("div",{className:"flex flex-wrap items-center gap-2",children:i.map', '];return !zincPricing?null:n?Q.jsx("div",{className:"flex flex-wrap items-center gap-2",children:i.map');
$replace('function l6t(){', <<<'JS'
function zincCnyToUsd(value){
    const cents=Math.round(Number(value)*100);
    return Number.isSafeInteger(cents*147)&&Number(value)>=0?(Math.floor((cents*22+73)/147)/100).toFixed(2):null;
}
function zincPlanDefaults(plan,code){
    if(code!=="CNY"||!plan)return {...s6t,...plan};
    const prices=Object.fromEntries(Object.entries(plan.prices||{}).map(([period,price])=>[period,price==null||price===""?price:zincPlanPrice(price,code)]));
    return {...s6t,...plan,prices};
}
function l6t({currency:zincPricing}){
    const{isOpen}=Q3t();
    return isOpen&&zincPricing?Q.jsx(zincPlanEditor,{code:zincPricing}):null;
}
function zincPlanEditor({code:zincPricing}){
    const [zincCode]=H.useState(zincPricing),zincCurrency={code:zincCode,symbol:zincCode==="CNY"?"¥":"$"},{i18n:zincI18n}=jy(),zincZh=zincI18n.language?.startsWith("zh");
JS);
$replace('defaultValues:{...s6t,...n||{}},mode:"onChange"});H.useEffect(()=>{n?d.reset({...s6t,...n}):d.reset(s6t)},[n,d]);', 'defaultValues:zincPlanDefaults(n,zincCode),mode:"onChange"});H.useEffect(()=>{d.reset(zincPlanDefaults(n,zincCode))},[n,d,zincCode]);');
$replace('o(!0),OD(e).then(({data:e})=>{e&&(gE.success(c(n?', <<<'JS'
if(zincCode==="CNY"){
    const prices={};
    for(const [period,price] of Object.entries(e.prices)){
        if(price==null||price===""){prices[period]=null;continue;}
        const usd=zincCnyToUsd(price),quote=usd===null?null:zincPlanPrice(usd,"CNY");
        if(quote===null||Number(quote)!==Number(price)){
            const message=quote===null?(zincZh?"请输入有效的人民币金额":"Enter a valid CNY amount"):(zincZh?"该金额无法按固定汇率精确保存，最接近 ¥"+quote:"This price cannot be saved exactly. Nearest: ¥"+quote);
            d.setError("prices."+period,{type:"validate",message},{shouldFocus:true});gE.error(message);return;
        }
        const original=n?.prices?.[period];
        prices[period]=original!=null&&original!==""&&zincPlanPrice(original,"CNY")===quote?original:usd;
    }
    e={...e,prices};
}
o(!0),OD(e).then(({data:e})=>{e&&(gE.success(c(n?
JS);
$replace('const r=e*i.months*i.discount;return{...t,[n]:r.toFixed(2)}', 'const r=e*i.months*i.discount;return{...t,[n]:zincCode==="CNY"?zincPlanPrice(r.toFixed(2),"CNY"):r.toFixed(2)}');
$replace('})(parseFloat(e.target.value))', '})(zincCode==="CNY"?parseFloat(zincCnyToUsd(parseFloat(e.target.value))):parseFloat(e.target.value))');
$replace('children:c("plan.form.price.title")', 'children:c("plan.form.price.title")+(zincCurrency.code?" ("+zincCurrency.code+")":"")');
$replace('className:"absolute left-2 top-1/2 -translate-y-1/2 text-xs text-muted-foreground",children:"¥"', 'className:"absolute left-2 top-1/2 -translate-y-1/2 text-xs text-muted-foreground",children:zincCurrency.symbol');
$replace('step:"0.01",prefix:"¥"', 'step:"0.01",unit:zincCurrency.symbol', 2);
$replace('type:s="text",unit:o,className:a,disabled:l,required:c,extra:d,children:u,onChangeCustom:h,valueCustom:g', 'type:s="text",unit:o,step:j,className:a,disabled:l,required:c,extra:d,children:u,onChangeCustom:h,valueCustom:g');
$replace('...e,type:s,placeholder:i,disabled:l,className:Im("h-9 font-mono text-xs transition-all focus-visible:ring-1"', '...e,type:s,step:j,placeholder:i,disabled:l,className:Im("h-9 font-mono text-xs transition-all focus-visible:ring-1"');
$replace('function c6t(){const{t:e}=jy("subscribe"),', 'function c6t(){const{t:e}=jy("subscribe"),{data:zincSettings}=pC({queryKey:["settings","site"],queryFn:()=>kT.getSettings("site")}),zincSite=zincSettings?.data?.site,zincPricing=zincSite?.pricing_currency,');
$replace('columns:n6t(m,e)', 'columns:n6t(m,e,zincPricing)');
$replace('Q.jsx(l6t,{})', 'Q.jsx(l6t,{currency:zincPricing})');
$replace('zincPricing=zincSite?.pricing_currency,', <<<'JS'
zincPricing=zincSite?.pricing_currency,zincQC=lC(),{i18n:zincI18n}=jy(),zincZh=zincI18n.language?.startsWith("zh"),{mutateAsync:zincSave,isPending:zincSaving}=mC({mutationFn:kT.saveSettings}),zincSwitch=async(code)=>{if(!zincSite||zincSaving||zincPricing===code)return;if(!window.confirm(zincZh?"将商店计价币种切换为 "+code+"？新报价按 $0.88 = ¥5.88 换算。已生成的订单、付款链接和美元账本保留原币种。":"Switch storefront pricing to "+code+"? New quotes use $0.88 = ¥5.88. Existing orders, payment links and the USD ledger keep their currency."))return;const changes={pricing_currency:code};try{const response=await zincSave(changes);if(response?.data!==true)throw Error();zincQC.setQueryData(["settings","site"],previous=>({...previous,data:{...previous?.data,site:{...previous?.data?.site,...changes}}}));gE.success(zincZh?"已保存计价币种":"Pricing currency saved")}catch{gE.error(zincZh?"币种保存失败，请重试":"Could not save pricing currency. Try again.")}},
JS);
$replace('return Q.jsx(i6t,{refreshData:m,children:Q.jsxs("div",{className:"space-y-4",children:[Q.jsx(HGt,', <<<'JS'
return Q.jsx(i6t,{refreshData:m,children:Q.jsxs("div",{className:"space-y-4",children:[Q.jsxs("div",{role:"group","aria-label":zincZh?"商店计价币种":"Storefront pricing currency",className:"flex flex-wrap items-center gap-2",children:[Q.jsx("span",{className:"text-sm font-medium",children:zincZh?"商店计价币种":"Storefront pricing currency"}),...[["USD","$"],["CNY","¥"]].map(([code,symbol])=>{const active=zincPricing===code;return Q.jsx(Lf,{type:"button",variant:active?"default":"outline",size:"sm","aria-pressed":active,disabled:!zincSite||zincSaving,onClick:()=>zincSwitch(code),children:code+" ("+symbol+")"},code)})]}),Q.jsx(HGt,
JS);
$replace('function TS(e,t=!0){', 'function TS(e,t=!0,zincCode="USD"){const zincSymbol=zincCode==="CNY"?"¥":"$";');
$replace('t?"¥0.00":"0.00"', 't?zincSymbol+"0.00":"0.00"', 2);
$replace('return t?`¥${i}`:i', 'return t?zincSymbol+i:i');
$replace('children:["¥",n]', 'children:[e.original.ledger_currency==="CNY"?"¥":"$",n]');
$replace('children:t?`¥${n}`:"-"', 'children:t?TS(t,true,e.original.ledger_currency):"-"');
$replace('children:"CNY"', 'children:"USD"');
$replace('TS(r?.total_amount||0)', 'TS(r?.total_amount||0,true,r?.ledger_currency)');
$replace('TS(r?.balance_amount||0)', 'TS(r?.balance_amount||0,true,r?.ledger_currency)');
$replace('TS(r?.discount_amount||0)', 'TS(r?.discount_amount||0,true,r?.ledger_currency)');
$replace('TS(r?.refund_amount||0)', 'TS(r?.refund_amount||0,true,r?.ledger_currency)');
$replace('TS(r?.surplus_amount||0)', 'TS(r?.surplus_amount||0,true,r?.ledger_currency)');
$replace('TS(r?.commission_balance||0)', 'TS(r?.commission_balance||0,true,r?.ledger_currency)');
$replace('TS(r?.actual_commission_balance||0)', 'TS(r?.actual_commission_balance||0,true,r?.ledger_currency)');
$replace('`¥${H$t(e.value)}`', '`$${H$t(e.value)}`');
$replace('`¥${H$t(t)}`', '`$${H$t(t)}`');
$replace('children:["¥",H$t(d?.summary?', 'children:["$",H$t(d?.summary?', 2);
$replace('" ¥",H$t(d?.summary?.avg_paid_amount', '" $",H$t(d?.summary?.avg_paid_amount');
$replace('==oqt.AMOUNT?"¥":"%"', '==oqt.AMOUNT?"$":"%"');
$replace('unit:"¥"', 'unit:"$"', 2);
$replace('i.balance?`¥${(i.balance/100).toFixed(2)}`:"¥0.00"', 'TS(i.balance)');
$replace('i.commission_balance?`¥${(i.commission_balance/100).toFixed(2)}`:"¥0.00"', 'TS(i.commission_balance)');
$replace('className:"text-sm text-muted-foreground",children:"¥"', 'className:"text-sm text-muted-foreground",children:"$"', 2);
$replace('border-input px-3 py-1 shadow-sm",children:"¥"', 'border-input px-3 py-1 shadow-sm",children:"$"', 2);
$replace('mZt=py({plan_change_enable:', 'mZt=py({checkout_protection_minutes:yy().int().min(0).max(1440).default(60),plan_change_enable:');
$replace('fZt={plan_change_enable:', 'fZt={checkout_protection_minutes:60,plan_change_enable:');
$replace('function _Zt(){const{t:e}=jy("settings"),', 'function _Zt(){const{t:e,i18n:zincI18n}=jy("settings"),zincZh=zincI18n.language?.startsWith("zh"),[zincMinutes,zincSetMinutes]=H.useState(null),');
$replace('children:[Q.jsx($y,{control:r.control,name:"plan_change_enable"', <<<'JS'
children:[Q.jsx($y,{control:r.control,name:"checkout_protection_minutes",render:({field})=>Q.jsxs(Gy,{children:[
    Q.jsx(Zy,{className:"text-base",children:zincZh?"付款链接生成后，多久可以取消订单（分钟）":"Wait before cancelling an order with a payment link (minutes)"}),
    Q.jsx(Xy,{children:zincZh?"默认 60 分钟，可填 0–1440。填 0 后，用户可立即取消待支付订单。":"Default: 60 minutes. Enter 0–1440. Set 0 to let users cancel unpaid orders immediately."}),
    Q.jsx(Yy,{children:Q.jsx(u8e,{...field,type:"number",min:0,max:1440,step:1,disabled:!s?.data?.subscribe,className:"max-w-40",value:zincMinutes??field.value,onChange:event=>zincSetMinutes(event.target.value),onBlur:event=>{const value=event.target.valueAsNumber;if(!Number.isInteger(value)||value<0||value>1440){r.setError(field.name,{type:"validate",message:zincZh?"请输入 0 到 1440 之间的整数。":"Enter a whole number from 0 to 1440."});return;}r.clearErrors(field.name);zincSetMinutes(null);field.onChange(value);field.onBlur();}})}),
    Q.jsx(Qy,{})]})}),Q.jsx($y,{control:r.control,name:"plan_change_enable"
JS);
$replace(<<<'BEFORE0'
const n=await TT(t);
BEFORE0, <<<'AFTER0'
const n=await TT({...t,traffic_settings:{limit_gib:Number(document.getElementById("quota-limit").value),reset_day:Number(document.getElementById("quota-day").value),reset_time:document.getElementById("quota-time").value,warning_percent:Number(document.getElementById("quota-warning").value),mode:document.getElementById("quota-mode").value}});
AFTER0);
$replace(<<<'BEFORE1'
Q.jsx($y,{control:s.control,name:"is_active",render:({field:e})=>Q.jsxs(Gy,{className:"flex flex-row items-center justify-between rounded-lg border p-3"
BEFORE1, <<<'AFTER1'
Q.jsx(zincQuotaFields,{key:n?.id??"new",value:n?.traffic_settings}),Q.jsx($y,{control:s.control,name:"is_active",render:({field:e})=>Q.jsxs(Gy,{className:"flex flex-row items-center justify-between rounded-lg border p-3"
AFTER1);
$replace(<<<'BEFORE2'
const n=e.load_status;if(!n)return Q.jsx("span",{className:"text-xs text-muted-foreground",children:t("columns.noData")});const{cpu:i,mem:r,disk:s}=p5t(e)
BEFORE2, <<<'AFTER2'
const n=e.load_status;if(!n)return Q.jsx(zincQuotaUsage,{quota:e.traffic_quota});const{cpu:i,mem:r,disk:s}=p5t(e)
AFTER2);
$replace(<<<'BEFORE3'
children:[Q.jsx(l3t,{label:"CPU",value:i,icon:Aat,tone:f5t(i,"cpu")})
BEFORE3, <<<'AFTER3'
children:[Q.jsx(zincQuotaUsage,{quota:e.traffic_quota}),Q.jsx(l3t,{label:"CPU",value:i,icon:Aat,tone:f5t(i,"cpu")})
AFTER3);
$nodes = 'Q.jsx(M3t,{machineId:e.id,machineName:e.name,open:t,t:i,onNavigate:d})';
$token = 'Q.jsx(I3t,{machineId:e.id,t:i})';
$install = 'Q.jsx(R3t,{machineId:e.id,open:t,t:i})';
$replace(implode(',', [$token, $install, $nodes]), implode(',', [str_replace('machineId:e.id', 'quota:e.traffic_quota,settings:e.traffic_settings,machineId:e.id', $nodes), $token, $install]));
$replace('function M3t({machineId:e,', 'function M3t({quota:zincQuota,settings:zincSettings,machineId:e,');
$replace('g=h.filter(e=>e.enabled).length;return Q.jsxs(s8e,{children:[Q.jsx(o8e,', 'g=h.filter(e=>e.enabled).length;return Q.jsxs(Q.Fragment,{children:[Q.jsx(zincMachineUsage,{quota:zincQuota,settings:zincSettings}),Q.jsxs(s8e,{children:[Q.jsx(o8e,');
$replace('Q.jsx(O3t,{machineId:e,machineName:t,open:l,onOpenChange:c,t:i})]})}', 'Q.jsx(O3t,{machineId:e,machineName:t,open:l,onOpenChange:c,t:i})]})]})}');
$js .= "\n" . <<<'QUOTA'
function zincQuotaFields({value = {}}) {
  const { i18n } = jy();
  const zh = (i18n.resolvedLanguage || i18n.language || '').startsWith('zh');
  const label = (id, title, control) => Q.jsxs('label', {htmlFor:id,className:'grid gap-1 text-xs',children:[title,control]});
  const input = (id,title,type,defaultValue,min,max,step) => label(id,title,Q.jsx('input',{id,type,defaultValue,min,max,step,required:true,className:'rounded-md border bg-background p-2'}));
  return Q.jsxs('fieldset',{className:'grid grid-cols-2 gap-2 rounded-lg border p-3',children:[
    Q.jsx('legend',{children:zh?'整机流量配额':'Server traffic quota'}),
    input('quota-limit',zh?'流量上限（GiB，0 不限）':'Limit GiB (0 = unlimited)','number',value.limit_gib??0,0,8000000,'any'),
    input('quota-warning',zh?'剩余流量告警 (%)':'Remaining traffic warning (%)','number',value.warning_percent??5,0,100,1),
    input('quota-day',zh?'每月重置日（0 不重置）':'Monthly reset day (0 = never)','number',value.reset_day??1,0,31,1),
    input('quota-time',zh?'重置时间（面板时区）':'Reset time (panel timezone)','time',value.reset_time??'00:00'),
    label('quota-mode',zh?'流量计算方式':'Accounting mode',Q.jsx('select',{id:'quota-mode',defaultValue:value.mode??'total',className:'rounded-md border bg-background p-2',children:[['total',zh?'上行＋下行':'Upload + download'],['ul',zh?'仅上行':'Upload'],['dl',zh?'仅下行':'Download'],['max',zh?'取上行与下行较大值':'Higher of upload and download']].map(([key,title])=>Q.jsx('option',{value:key,children:title},key))}))
  ]});
}
function zincQuotaUsage({quota}) {
  const { i18n } = jy();
  if (!quota) return null;
  return Q.jsx('div',{className:quota.status?'text-xs text-amber-600':'text-xs text-muted-foreground',children:
    ((i18n.resolvedLanguage || i18n.language || '').startsWith('zh')?'流量 ':'Traffic ')+(quota.used_bytes==null?'—':RS(quota.used_bytes))+' / '+(quota.limit_bytes?RS(quota.limit_bytes):'∞')});
}
function zincMachineUsage({quota,settings}) {
  const {i18n} = jy();
  const zh = (i18n.resolvedLanguage || i18n.language || '').startsWith('zh');
  const used = quota?.used_bytes == null ? '—' : RS(quota.used_bytes);
  const day = Number(settings?.reset_day);
  const time = settings?.reset_time;
  const reset = day === 0 ? (zh?'不重置':'Never') : day > 0 && time ? (
    zh ? (day === 31 ? '每月最后一天' : '每月 ' + day + ' 日') + ' ' + time
       : (day === 31 ? 'Last day of each month' : 'Day ' + day + ' of each month') + ' at ' + time
  ) : '—';
  return Q.jsxs(s8e,{children:[Q.jsx(o8e,{className:'pb-3',children:Q.jsx(a8e,{className:'text-sm',children:zh?'服务器流量':'Server traffic'})}),Q.jsx(c8e,{children:Q.jsxs('dl',{className:'grid grid-cols-2 gap-3 text-sm sm:grid-cols-3',children:[
    Q.jsxs('div',{children:[Q.jsx('dt',{children:zh?'流量总量':'Traffic limit'}),Q.jsx('dd',{className:'font-mono font-semibold',children:quota?.limit_bytes ? RS(quota.limit_bytes) : '∞'})]}),
    Q.jsxs('div',{children:[Q.jsx('dt',{children:zh?'整机已用流量':'Machine traffic used'}),Q.jsx('dd',{className:'font-mono font-semibold',children:used})]}),
    Q.jsxs('div',{children:[Q.jsx('dt',{children:zh?'重置日期':'Reset date'}),Q.jsx('dd',{className:'font-mono font-semibold',children:reset})]})
  ]})})]});
}
QUOTA;
require __DIR__ . '/disposable-email-patch.php';
require __DIR__ . (is_file(__DIR__ . '/disposable-email-test-patch.php') ? '/disposable-email-test-patch.php' : '/test-patch.php');
require __DIR__ . '/authorization-patch.php';
$trafficStart = 'N8t=[{accessorKey:"record_at"';
$trafficEnd = 'function L8t({user:e,trigger:t,onSuccess:n})';
if (substr_count($js, $trafficStart) !== 1 || substr_count($js, $trafficEnd) !== 1 ||
    ($end = strpos($js, $trafficEnd)) <= ($start = strpos($js, $trafficStart))) {
    throw new RuntimeException('Unexpected admin traffic dialog anchors.');
}
// Keep the preceding icon declaration and the existing user menu trigger.
$replace(',' . substr($js, $start, $end - $start), <<<'TRAFFIC'
;
function E8t({user_id, dialogTrigger}) {
    const {t, i18n} = jy('traffic');
    const zh = (i18n.resolvedLanguage || i18n.language || '').startsWith('zh');
    const tr = (cn, en) => zh ? cn : en;
    const [open, setOpen] = H.useState(false);
    const [page, setPage] = H.useState(1);
    const [expanded, setExpanded] = H.useState(null);
    const pageSize = 10;
    const {data, isLoading, isError, refetch} = pC({
        queryKey: ['userStatsByDay', user_id, page], enabled: open,
        queryFn: () => dT({user_id, page, pageSize, group_by_day: true}),
    });
    const pages = Math.max(1, Math.ceil((data?.total ?? 0) / pageSize));
    const go = next => {setPage(next); setExpanded(null);};
    const numeric = 'whitespace-nowrap p-2 text-right tabular-nums';
    const cell = value => Q.jsx('td', {className: numeric, children: value == null ? '—' : RS(value)});
    const head = (label, n) => Q.jsx('th', {scope: 'col', className: n ? numeric : 'whitespace-nowrap p-2 text-left', style: n ? undefined : {width: '24%'}, children: label}, n);
    const up = tr('上行', 'Upload');
    const down = tr('下行', 'Download');
    const combined = tr('上行 + 下行', 'Upload + download');
    const billed = tr('计费流量', 'Billed traffic');
    const thead = (label, className = 'sticky top-0 bg-muted text-xs text-muted-foreground') => Q.jsx('thead', {className, children:
        Q.jsx('tr', {children: [label, up, down, combined, billed].map(head)})});
    const daily = Array.isArray(data?.data) && data.data.every(day => Array.isArray(day.records));
    return Q.jsxs(htt, {open, onOpenChange: value => {setOpen(value); if (!value) go(1);}, children: [
        Q.jsx(gtt, {asChild: true, children: dialogTrigger}),
        Q.jsxs(ptt, {className: 'max-w-[90vw] sm:max-w-[700px] overflow-hidden', children: [
            Q.jsxs(mtt, {children: [
                Q.jsx(_tt, {children: t('trafficRecord.title')}),
                Q.jsx(vtt, {children: tr('上行和下行为按倍率反推的折算前用量，计费流量为套餐扣量。', 'Upload and download are estimates before applying the multiplier. Billed traffic is deducted from the plan.')})
            ]}),
            isLoading ? Q.jsx('p', {role: 'status', className: 'py-6 text-center text-sm', children: tr('正在加载…', 'Loading…')}) :
            isError || (data && !daily) ? Q.jsxs('div', {role: 'alert', className: 'flex items-center gap-3 py-3 text-sm', children: [
                tr('流量记录加载失败。', 'Could not load traffic records.'),
                Q.jsx(xtt, {variant: 'outline', size: 'sm', onClick: () => refetch(), children: tr('重试', 'Retry')})
            ]}) :
            !data?.data?.length ? Q.jsx('p', {className: 'py-6 text-center text-sm text-muted-foreground', children: t('trafficRecord.noRecords')}) :
            Q.jsx('div', {className: 'overflow-auto rounded-md border', role: 'region', 'aria-label': t('trafficRecord.title'), tabIndex: 0, style: {height: '55dvh', scrollbarWidth: 'none'}, children:
                Q.jsxs('table', {className: 'w-full text-sm', style: {tableLayout: 'fixed', minWidth: '30rem'}, children: [thead(tr('日期', 'Date')), ...data.data.map(day => {
                    const lines = day.records.map(row => {
                        const rate = Number(row.server_rate), u = Number(row.u), d = Number(row.d);
                        return {label: row.server_rate + '×', u: rate > 0 ? u / rate : null, d: rate > 0 ? d / rate : null, combined: rate > 0 ? (u + d) / rate : null, total: u + d};
                    });
                    const sum = key => lines.some(row => row[key] == null) ? null : lines.reduce((total, row) => total + row[key], 0);
                    const active = expanded === day.date;
                    const detailsId = 'traffic-' + user_id + '-' + day.date;
                    return Q.jsxs('tbody', {className: 'border-t', children: [
                        Q.jsxs('tr', {children: [
                            Q.jsx('th', {scope: 'row', className: 'whitespace-nowrap p-2 text-left font-medium', children:
                                Q.jsxs('button', {type: 'button', className: 'rounded px-1 py-1 hover:bg-muted focus-visible:ring-2', 'aria-expanded': active, 'aria-controls': detailsId,
                                    onClick: () => setExpanded(active ? null : day.date), children: [
                                        Q.jsx('span', {'aria-hidden': true, className: 'mr-1 text-muted-foreground', children: active ? '▾' : '▸'}), day.date,
                                        Q.jsx('span', {className: 'sr-only', children: tr(' 倍率明细', ' multiplier details')})
                                    ]})}), cell(sum('u')), cell(sum('d')), cell(sum('combined')),
                            Q.jsx('td', {className: numeric + ' font-semibold', children: RS(sum('total'))})
                        ]}),
                        Q.jsx('tr', {id: detailsId, hidden: !active, children: active && Q.jsx('td', {colSpan: 5, className: 'bg-muted', children:
                            Q.jsxs('table', {'aria-label': tr('倍率明细', 'Multiplier details'), className: 'w-full text-xs', style: {tableLayout: 'fixed'}, children: [
                                Q.jsx('colgroup', {children: Q.jsx('col', {style: {width: '24%'}})}),
                                thead(tr('倍率', 'Multiplier'), 'sr-only'), Q.jsx('tbody', {children: lines.map((row, n) => Q.jsxs('tr', {children: [
                                    Q.jsx('th', {scope: 'row', className: 'p-2 text-left font-medium', children: row.label}), cell(row.u), cell(row.d), cell(row.combined), cell(row.total)
                                ]}, n))})
                            ]})})})
                    ]}, day.date);
                })]})}),
            daily && (data.total > 0 || page > 1) && Q.jsxs('div', {className: 'flex items-center justify-between gap-2 text-sm', children: [
                Q.jsx(xtt, {variant: 'outline', size: 'sm', onClick: () => go(page - 1), disabled: page === 1, children: tr('上一页', 'Previous')}),
                Q.jsx('span', {className: 'text-muted-foreground', children: t('trafficRecord.page', {current: page, total: pages})}),
                Q.jsx(xtt, {variant: 'outline', size: 'sm', onClick: () => go(page + 1), disabled: page >= pages, children: tr('下一页', 'Next')})
            ]})
        ]})
    ]});
}

TRAFFIC);
require __DIR__ . '/captcha-scope-patch.php';
// Reuse the read-only user dialog; fetch the exact ranking user only when opened.
$replace('function R8t({user:e,trigger:t}){const{t:n}=jy("user"),[i,r]=z.useState(e);return z.useEffect(()=>{r(e)},[e]),Q.jsxs(htt,{children:', <<<'JS'
function R8t({user:e,trigger:t,lookupId:zincId}){
    const {t:n,i18n:zincI18n}=jy("user"), [zincOpen,zincSetOpen]=z.useState(false);
    const zincUser=pC({queryKey:["zincTrafficRankUser",zincId],enabled:!!zincId&&zincOpen,retry:false,queryFn:async()=>{
        const result=await oT({current:1,pageSize:1,filter:[{id:"id",value:[zincId]}]});
        return result?.data?.find(user=>String(user.id)===zincId)??null;
    }});
    const i=zincId?zincUser.data:e;
    return Q.jsxs(htt,{...(zincId?{open:zincOpen,onOpenChange:zincSetOpen}:{}),children:
JS);
$replace('Q.jsxs(ptt,{className:"max-w-xl",children:[Q.jsxs(mtt,{className:"space-y-2",children:[Q.jsx(_tt,{className:"text-lg font-medium",children:n("dialog.title")})', <<<'JS'
Q.jsxs(ptt,{className:"max-w-xl",children:!i?Q.jsxs(mtt,{children:[Q.jsx(_tt,{children:n("dialog.title")}),Q.jsx("p",{role:"status",children:zincUser.isPending?n("common:loading"):zincUser.isError?n("common:http.unknownError"):n("dialog.missingUser",{defaultValue:zincI18n.language?.startsWith("zh")?"用户已不存在。":"User no longer exists."})})]}):[Q.jsxs(mtt,{className:"space-y-2",children:[Q.jsx(_tt,{className:"text-lg font-medium",children:n("dialog.title")})
JS);
$replace('children:m.map(e=>Q.jsx(Zot,{children:Q.jsxs(Yot,{children:[Q.jsx(Xot,{asChild:!0,children:Q.jsx("div",{className:"flex cursor-pointer items-center justify-between space-x-2 rounded-lg bg-muted/50 p-2 transition-colors hover:bg-muted/70",children:Q.jsxs("div",{className:"min-w-0 flex-1",children:[Q.jsxs("div",{className:"flex items-center justify-between",children:[Q.jsx("span",{className:"truncate text-sm font-medium",children:e.name}),', <<<'JS'
children:m.map(e=>Q.jsx(Zot,{children:Q.jsxs(Yot,{children:[Q.jsx(Xot,{asChild:!0,children:Q.jsx("div",{className:"flex items-center justify-between space-x-2 rounded-lg bg-muted/50 p-2 transition-colors hover:bg-muted/70",children:Q.jsxs("div",{className:"min-w-0 flex-1",children:[Q.jsxs("div",{className:"flex items-center justify-between",children:[Q.jsx(R8t,{lookupId:String(e.id),trigger:Q.jsx("button",{type:"button",className:"min-w-0 truncate rounded-sm text-left text-sm font-medium hover:text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring",children:e.name})}),
JS);
if ($mode === 'emit') {
    echo $js;
    exit;
}
if (!in_array($mode, ['stage', 'apply', 'startup'], true)) {
    throw new RuntimeException('Expected emit, stage, apply or startup.');
}
// Publish the new entry before switching the manifest. Keep the old file for open tabs.
$manifest['index.html']['file'] = $patched;
$files = ["$root/$patched" => $js];
if ($mode !== 'stage') {
    $files[$manifestPath] = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}
foreach ($files as $file => $content) {
    $tmp = $file . '.tmp';
    if (file_put_contents($tmp, $content, LOCK_EX) !== strlen($content) || !chmod($tmp, 0644) || !rename($tmp, $file)) {
        throw new RuntimeException('Could not publish admin asset: ' . $file);
    }
}
