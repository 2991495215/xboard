<?php
// Extend the active admin bundle after the existing ZINC admin patches.
[$script, $root] = $argv;
$manifestPath = "$root/manifest.json";
$manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
$entry = $manifest['index.html']['file'];
$patched = 'assets/index-zinc-admin-node-status-v1.js';
if ($entry === $patched) {
    exit;
}
$js = file_get_contents("$root/$entry");
$replace = static function (string $before, string $after) use (&$js): void {
    if (substr_count($js, $before) !== 1) {
        throw new RuntimeException('Unexpected Telegram settings anchor: ' . $before);
    }
    $js = str_replace($before, $after, $js);
};
$fields = 'server_status_check_interval:yy().int().min(1).max(1440),server_status_push_threshold:yy().int().min(1).max(1440),';
$replace('wYt=py({telegram_bot_enable:', 'wYt=py({' . $fields . 'telegram_bot_enable:');
$replace('CYt={telegram_bot_enable:', 'CYt={server_status_check_interval:10,server_status_push_threshold:12,telegram_bot_enable:');
$replace('function SYt(){const{t:e}=jy("settings")', 'function SYt(){const{t:e,i18n:zincI18n}=jy("settings")');
$anchor = 'Q.jsx($y,{control:r.control,name:"telegram_discuss_link"';
$ui = <<<'JS'
...[
  ["server_status_check_interval", "检查间隔（分钟）", "Check interval (minutes)", "每隔多少分钟检查一次节点状态。", "How often to check each node."],
  ["server_status_push_threshold", "推送阈值（次）", "Notification threshold (checks)", "连续多少次失联或恢复正常后发一次 Telegram 通知。", "Consecutive offline or online checks required for one Telegram notification."]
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

$manifest['index.html']['file'] = $patched;
foreach (["$root/$patched" => $js, $manifestPath => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"] as $path => $content) {
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $content, LOCK_EX) !== strlen($content) || !chmod($tmp, 0644) || !rename($tmp, $path)) {
        throw new RuntimeException('Could not publish admin asset: ' . $path);
    }
}
