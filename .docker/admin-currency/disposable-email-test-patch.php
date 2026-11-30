<?php
// Run against the current admin entry after the disposable-email settings patch.
$anchor = 'Q.jsx($y,{control:o.control,name:"captcha_enable",render:';
$replace($anchor, 'Q.jsx(ZincTestDisposableEmail,{zh:zincMailZh}),' . $anchor);
$replace('function gZt(){', <<<'JS'
function ZincTestDisposableEmail({zh}) {
    const [value,setValue]=H.useState(''),[result,setResult]=H.useState(null),[busy,setBusy]=H.useState(false);
    const label=zh?'测试邮箱拦截':'Test email blocking';
    async function check(){
        if(busy||!value.trim())return;
        setBusy(true);setResult(null);
        try {
            const domain=value.trim().split('@').pop().toLowerCase();
            const {data}=await RL(CT+'/config/testDisposableEmail',{domain});
            if(!data||typeof data.blocked!=='boolean')throw new Error();
            setResult(data.blocked?(zh?'会被临时邮箱黑名单拦截':'Blocked by the disposable email list'):
                !data.enabled?(zh?'临时邮箱黑名单未开启':'The disposable email list is disabled'):
                !data.ready?(zh?'名单尚未同步，无法判断':'The list has not synced yet'):
                (zh?'未命中临时邮箱黑名单':'Does not match the disposable email list'));
        } catch {
            setResult(zh?'测试失败，请检查邮箱或域名后重试':'Check the email or domain and try again');
        } finally {setBusy(false)}
    }
    return Q.jsxs('section',{'aria-label':label,className:'space-y-2',children:[
        Q.jsx('div',{className:'text-base font-medium',children:label}),
        Q.jsx('p',{className:'text-sm text-muted-foreground',children:zh?'只检查当前黑名单，不发送邮件。':'Checks the current blocklist without sending email.'}),
        Q.jsxs('div',{className:'flex items-center gap-2',children:[
            Q.jsx(u8e,{'aria-label':zh?'邮箱或域名':'Email or domain',placeholder:'euploading.com',value,disabled:busy,onChange:event=>{setValue(event.target.value);setResult(null)},onKeyDown:event=>{if(event.key==='Enter'){event.preventDefault();check()}}}),
            Q.jsx('button',{type:'button',className:'shrink-0 rounded-md border px-4 py-2 disabled:opacity-50',disabled:busy||!value.trim(),onClick:check,children:busy?(zh?'检查中…':'Checking…'):(zh?'检查':'Check')})
        ]}),
        Q.jsx('p',{role:'status',className:'text-sm',children:result})
    ]});
}
function gZt(){
JS
);
