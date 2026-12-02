<?php
// shortcut: the stock admin ships a compiled bundle; port these fields when its source is available.
$replace('captcha_enable:uy().nullable(),captcha_type:', 'captcha_enable:uy().nullable(),captcha_login_enable:uy().nullable(),captcha_registration_enable:uy().nullable(),captcha_reset_enable:uy().nullable(),captcha_type:');
$replace('captcha_enable:!1,captcha_type:', 'captcha_enable:!1,captcha_login_enable:!0,captcha_registration_enable:!0,captcha_reset_enable:!0,captcha_type:');
$replace('t&&Q.jsx("div",{className:"text-sm text-muted-foreground",children:e("safe.form.saving")})', <<<'JS'
...[['captcha_login_enable','登录','Password login'],['captcha_registration_enable','注册及发送邮箱验证码','Registration and email code'],['captcha_reset_enable','找回密码','Password reset']].map(([name,zh,en])=>Q.jsx($y,{control:o.control,name,render:({field})=>Q.jsxs(Gy,{children:[Q.jsx(Zy,{className:"text-base",children:zincMailZh?zh:en}),Q.jsx(Yy,{children:Q.jsx(oZt,{checked:!!field.value,onCheckedChange:value=>{field.onChange(value);d(o.getValues())}})}),Q.jsx(Qy,{})]})},name)),t&&Q.jsx("div",{className:"text-sm text-muted-foreground",children:e("safe.form.saving")})
JS);
