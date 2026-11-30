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
            setResult(data.blocked?{text:zh?'已拦截':'Blocked',color:'#991b1b',background:'#fef2f2'}:
                !data.enabled?{text:zh?'黑名单未开启':'Blocklist is off',color:'#854d0e',background:'#fefce8'}:
                !data.ready?{text:zh?'名单尚未同步':'List not synced',color:'#854d0e',background:'#fefce8'}:
                {text:zh?'未命中黑名单':'Not on the blocklist',color:'#166534',background:'#f0fdf4'});
        } catch {
            setResult({text:zh?'测试失败，请检查邮箱或域名后重试':'Check the email or domain and try again',color:'#991b1b',background:'#fef2f2'});
        } finally {setBusy(false)}
    }
    return Q.jsxs('section',{'aria-label':label,className:'space-y-2',children:[
        Q.jsx('div',{className:'text-base font-medium',children:label}),
        Q.jsx('p',{className:'text-sm text-muted-foreground',children:zh?'只检查当前黑名单，不发送邮件。':'Checks the current blocklist without sending email.'}),
        Q.jsxs('div',{className:'flex items-center gap-2',children:[
            Q.jsx(u8e,{'aria-label':zh?'邮箱或域名':'Email or domain',placeholder:'euploading.com',value,disabled:busy,onChange:event=>{setValue(event.target.value);setResult(null)},onKeyDown:event=>{if(event.key==='Enter'){event.preventDefault();check()}}}),
            Q.jsx('button',{type:'button',className:'shrink-0 rounded-md border px-4 py-2 disabled:opacity-50',disabled:busy||!value.trim(),onClick:check,children:busy?(zh?'检查中…':'Checking…'):(zh?'检查':'Check')})
        ]}),
        Q.jsx('p',{role:'status',className:'text-sm',children:result&&Q.jsx('span',{className:'inline-block rounded-md px-2 py-1 font-medium',style:{color:result.color,backgroundColor:result.background},children:result.text})})
    ]});
}
function gZt(){
JS
);
