<?php
// Extend the active admin bundle after the existing ZINC admin patches.
[$script, $root] = $argv;
$manifestPath = "$root/manifest.json";
$manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
$entry = $manifest['index.html']['file'];
$patched = 'assets/index-zinc-admin-node-status-v6.js';
if ($entry === 'assets/index-zinc-admin-node-status-v8.js') exit;
if ($entry === 'assets/index-zinc-admin-node-status-v7.js') { require '/www/plugins/ZincTelegramNotify/admin-binding-assets.php'; exit; }
if ($entry === $patched) {
    require '/www/plugins/ZincTelegramNotify/admin-binding-assets.php';
    exit;
}
$js = file_get_contents("$root/$entry");
$replace = static function (string $before, string $after) use (&$js): void {
    if (substr_count($js, $before) !== 1) {
        throw new RuntimeException('Unexpected Telegram settings anchor: ' . $before);
    }
    $js = str_replace($before, $after, $js);
};
$fields = 'server_status_alerts_enabled:uy(),server_status_check_interval:yy().int().min(1).max(1440),server_status_push_threshold:yy().int().min(1).max(1440),';
$replace('wYt=py({telegram_bot_enable:', 'wYt=py({' . $fields . 'telegram_bot_enable:');
$replace('CYt={telegram_bot_enable:', 'CYt={server_status_alerts_enabled:!1,server_status_check_interval:10,server_status_push_threshold:12,telegram_bot_enable:');
$replace('function SYt(){const{t:e}=jy("settings")', 'function SYt(){const{t:e,i18n:zincI18n}=jy("settings")');
$replace('children:e("telegram.bot_enable.title")', 'children:zincZh?"显示旧版 Telegram 绑定引导":"Show legacy Telegram binding guide"');
$replace('children:e("telegram.bot_enable.description")', 'children:zincZh?"只控制用户端旧版绑定引导。此开关不控制节点告警或服务通知机器人。":"Controls the legacy user guide only. It does not control node alerts or the service bot."');
$replace('children:e("telegram.discuss_link.title")', 'children:zincZh?"Telegram 群组链接":"Telegram group link"');
$replace('children:e("telegram.discuss_link.description")', 'children:zincZh?"选填。用来接收系统通知，也会在个人中心显示入口。支持公开群组或频道链接，以及私密群组或频道的消息链接。请确保机器人有发消息权限。":"Optional. Receives system notifications and provides a link in the user profile. Use a public group or channel link, or a private message link. Make sure the bot can post."');
$replace('function SYt(){const{t:e,i18n:zincI18n}=jy("settings")', 'function SYt(){const{t:e,i18n:zincI18n}=jy("settings"),zincZh=(zincI18n.resolvedLanguage || zincI18n.language || "").startsWith("zh")');
$anchor = 'Q.jsx($y,{control:r.control,name:"telegram_discuss_link"';
$ui = <<<'JS'
Q.jsxs("div",{className:"border-t pt-4",children:[Q.jsx("h4",{className:"text-base font-semibold",children:zincZh?"节点状态告警":"Node status alerts"}),Q.jsx("p",{className:"text-sm text-muted-foreground",children:zincZh?"只检查启用的主节点。详细告警私发给已绑定 Telegram 的管理员；客户可见节点的状态也会发到下方配置的 Telegram 群组或频道。":"Checks enabled root nodes. Administrators get full details; the configured group or channel gets customer-visible node status."})]}),
Q.jsx($y,{control:r.control,name:"server_status_alerts_enabled",render:({field})=>Q.jsxs(Gy,{children:[
  Q.jsx(Zy,{className:"text-base",children:zincZh?"启用节点状态告警":"Enable node status alerts"}),
  Q.jsx(Yy,{children:Q.jsx(oZt,{checked:field.value===true,onCheckedChange:field.onChange})}),
  Q.jsx(Xy,{children:zincZh?"关闭后停止发送节点失联和恢复通知。":"Turn off to stop sending node outage and recovery notifications."}),Q.jsx(Qy,{})
]})}),
...[
  ["server_status_check_interval", "节点检查间隔（分钟）", "Check interval (minutes)", "每隔多少分钟检查一次节点是否仍在上报。默认 10 分钟。", "How often to check each node."],
  ["server_status_push_threshold", "连续确认次数（失联与恢复）", "Notification threshold (checks)", "默认 12 次。连续失联达到次数才发一条失联通知；发过失联后，连续正常达到次数才发一条恢复通知。状态反转重新计数，状态不变不重复通知。", "A node must stay offline for this many consecutive checks before one alert is sent. After an alert, recovery takes the same number of healthy checks. A reversal resets the count."]
].map(([name, zhLabel, enLabel, zhHelp, enHelp]) => Q.jsx($y,{control:r.control,name,render:({field})=>{
  const zh = (zincI18n.resolvedLanguage || zincI18n.language || "").startsWith("zh");
  return Q.jsxs(Gy,{children:[Q.jsx(Zy,{className:"text-base",children:zh?zhLabel:enLabel}),
    Q.jsx(Yy,{children:Q.jsx(u8e,{type:"number",min:1,max:1440,step:1,name,ref:field.ref,defaultValue:field.value,onBlur:event=>{
      const input = event.target, value = input.valueAsNumber;
      if(Number.isInteger(value) && input.validity.valid){field.onChange(value)} else {input.value=field.value}
      field.onBlur();
    }},String(field.value))}),
    Q.jsx(Xy,{children:zh?zhHelp:enHelp}),Q.jsx(Qy,{})]});
}},name)),
JS;
$replace($anchor, $ui . $anchor);
$replace('Q.jsx(SYt,{})]})}},Symbol.toStringTag', 'Q.jsx(SYt,{}),Q.jsx(zincTelegramBindingAdmin,{})]})}},Symbol.toStringTag');
$replace('function SYt(){', <<<'JS'
function zincTelegramBindingAdmin(){
  const {i18n}=jy("settings"), zh=(i18n.resolvedLanguage || i18n.language || "").startsWith("zh");
  const [email,setEmail]=H.useState(""),[result,setResult]=H.useState(null),[confirm,setConfirm]=H.useState(false),[busy,setBusy]=H.useState(false);
  const run=async action=>{
    const target=email.trim();
    if(!target || busy) return;
    setBusy(true);setConfirm(false);setResult(null);
    try {
      const res=await RL(CT+"/telegram/service-binding",{email:target,action});
      if(typeof res?.data?.linked!=="boolean") throw new Error();
      setResult({linked:res.data.linked,removed:action==="unbind"&&!res.data.linked});
    } catch(err){setResult({error:err?.response?.status===404?(zh?"未找到该邮箱对应的账户。":"No account found for this email."):(zh?"操作失败，请检查邮箱或稍后重试。":"Check the email and try again.")});}
    finally{setBusy(false);}
  };
  const button=(label,action,disabled=false)=>Q.jsx("button",{type:"button",className:"rounded-md border px-3 py-2 text-sm disabled:opacity-50",disabled,onClick:action,children:label},label);
  return Q.jsxs("section",{className:"space-y-3 border-t pt-4",children:[
    Q.jsx("h4",{className:"text-base font-semibold",children:zh?"用户服务通知 · 绑定管理":"Service notifications · Manage bindings"}),
    Q.jsx("p",{className:"text-sm text-muted-foreground",children:zh?"管理 BOT 的用户绑定。":"Manage user bindings for the bot."}),
    Q.jsx("label",{htmlFor:"zinc-service-binding-email",className:"text-sm font-medium",children:zh?"用户登录邮箱":"Account email"}),
    Q.jsxs("div",{className:"flex flex-wrap items-center gap-2",children:[
      Q.jsx(u8e,{id:"zinc-service-binding-email",type:"email",className:"w-full sm:max-w-sm",value:email,disabled:busy,onChange:e=>{setEmail(e.target.value);setResult(null);setConfirm(false)}}),
      button(zh?"查询绑定":"Check binding",()=>run("status"),busy||!email.trim()),
      result?.linked&&!confirm&&button(zh?"解除绑定":"Unlink",()=>setConfirm(true),busy),
      confirm&&button(zh?"确认解除绑定":"Confirm unlink",()=>run("unbind"),busy),
      confirm&&button(zh?"取消":"Cancel",()=>setConfirm(false),busy)
    ]}),
    Q.jsx("p",{role:"status",className:"text-sm",children:busy?(zh?"处理中…":"Working…"):confirm?(zh?"确认解除此邮箱账户的服务 Bot 绑定？":"Unlink the service bot for this account?"):result?.error??(result?.removed?(zh?"已解除绑定。":"Binding removed."):result?(result.linked?(zh?"已绑定。":"Linked."):(zh?"未绑定。":"Not linked.")):"")})
  ]});
}
function SYt(){
JS);


$manifest['index.html']['file'] = $patched;
foreach (["$root/$patched" => $js, $manifestPath => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"] as $path => $content) {
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $content, LOCK_EX) !== strlen($content) || !chmod($tmp, 0644) || !rename($tmp, $path)) {
        throw new RuntimeException('Could not publish admin asset: ' . $path);
    }
}

require '/www/plugins/ZincTelegramNotify/admin-binding-assets.php';
