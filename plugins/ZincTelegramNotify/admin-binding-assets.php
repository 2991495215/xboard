<?php

// Run after the existing Telegram admin bundle patch.
(static function (string $root): void {
    $path = "$root/manifest.json";
    $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $entry = $manifest['index.html']['file'];
    $next = 'assets/index-zinc-admin-node-status-v8.js';
    if ($entry === $next) return;
    if (!in_array($entry, ['assets/index-zinc-admin-node-status-v6.js', 'assets/index-zinc-admin-node-status-v7.js'], true)) throw new RuntimeException('Unexpected admin bundle');
    $js = file_get_contents("$root/$entry");
    $edits = [
        'setResult({linked:res.data.linked,removed:' => 'setResult({linked:res.data.linked,id:res.data.telegram_id,removed:',
        '用户服务通知 · 绑定管理' => 'Telegram 登录与服务通知 · 绑定管理',
        'Service notifications · Manage bindings' => 'Telegram login and notifications · Manage bindings',
        '管理 BOT 的用户绑定。' => '按登录邮箱查询 Telegram 绑定。解绑后，旧 Telegram 不能再用于登录或接收到期提醒；用户可以在个人中心重新绑定。',
        'Manage user bindings for the bot.' => 'Look up a Telegram binding by account email. Unlinking disables Telegram sign-in and expiry reminders for that account. The user can link again in their profile.',
        '确认解除此邮箱账户的服务 Bot 绑定？' => '确认解除此账户的 Telegram 登录及服务通知绑定？',
        'Unlink the service bot for this account?' => 'Unlink Telegram login and notifications for this account?',
        'result.linked?(zh?"已绑定。":"Linked.")' => 'result.linked?((zh?"已绑定 · Telegram ID：":"Linked · Telegram ID: ")+(result.id??"—"))',
    ];
    if ($entry === 'assets/index-zinc-admin-node-status-v7.js') $edits = [];
    $edits += [
        'async function update(enabled)' => 'async function update(provider, enabled)',
        "RL(endpoint+'google',{enabled})" => 'RL(endpoint+provider.toLowerCase(),{enabled})',
        'onChange:e=>update(e.target.checked)' => 'onChange:e=>update(row.provider,e.target.checked)',
        '管理可用于登录的第三方服务。用户先登录本站，再绑定 Google。' => '管理可用于登录的第三方服务。用户先登录本站，再绑定 Google 或 Telegram。',
        'Manage third-party sign-in providers. Users sign in to this site before connecting Google.' => 'Manage third-party sign-in providers. Users sign in to this site before connecting Google or Telegram.',
    ];
    foreach ($edits as $before => $after) {
        if (substr_count($js, $before) !== 1) throw new RuntimeException('Unexpected Telegram binding UI');
        $js = str_replace($before, $after, $js);
    }
    $manifest['index.html']['file'] = $next;
    foreach (["$root/$next" => $js, $path => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"] as $file => $content) {
        $temp = "$file.telegram-binding.tmp";
        if (file_put_contents($temp, $content, LOCK_EX) !== strlen($content) || !chmod($temp, 0644) || !rename($temp, $file)) throw new RuntimeException('Could not publish Telegram admin assets');
    }
})($argv[1]);
