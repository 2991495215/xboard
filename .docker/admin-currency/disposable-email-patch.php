<?php
// Load after the existing admin bundle patches and before the bundle is published.
$replace('email_whitelist_enable:uy().nullable(),', 'email_disposable_block_enable:uy(),email_disposable_sync_time:cy(),email_whitelist_enable:uy().nullable(),');
$replace('email_whitelist_enable:!1,email_whitelist_suffix:[]', 'email_disposable_block_enable:!1,email_disposable_sync_time:"04:00",email_whitelist_enable:!1,email_whitelist_suffix:[]');
$replace('function gZt(){const{t:e}=jy("settings")', 'function gZt(){const{t:e,i18n:zincMailLanguage}=jy("settings"),zincMailZh=(zincMailLanguage.resolvedLanguage||zincMailLanguage.language||"").startsWith("zh")');
$anchor = 'Q.jsx($y,{control:o.control,name:"captcha_enable",render:';
$replace($anchor, <<<'JS'
Q.jsx($y,{control:o.control,name:"email_disposable_block_enable",render:({field:f})=>Q.jsxs(Gy,{children:[Q.jsxs("div",{className:"space-y-0.5",children:[Q.jsx(Zy,{className:"text-base",children:zincMailZh?"临时邮箱黑名单":"Disposable email blocklist"}),Q.jsx(Xy,{children:zincMailZh?"自动同步 disposable-email-domains，阻止名单中的邮箱注册。":"Sync disposable-email-domains and block new signups from listed domains."})]}),Q.jsx(Yy,{children:Q.jsx(oZt,{checked:f.value,onCheckedChange:value=>{f.onChange(value);d(o.getValues())}})})]})}),
o.watch("email_disposable_block_enable")&&Q.jsx($y,{control:o.control,name:"email_disposable_sync_time",render:({field:f})=>Q.jsxs(Gy,{children:[Q.jsx(Zy,{className:"text-base",children:zincMailZh?"每日拉取时间（北京时间）":"Daily sync time (Asia/Shanghai)"}),Q.jsx(Yy,{children:Q.jsx(u8e,{...f,type:"time",required:true,value:f.value,onChange:event=>{if(event.target.value){f.onChange(event);d(o.getValues())}}})}),Q.jsx(Qy,{})]})}),
JS
. $anchor);
