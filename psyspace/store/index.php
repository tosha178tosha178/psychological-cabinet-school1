<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Личный кабинет</title><style>
*{box-sizing:border-box}body{margin:0;background:#f4f8f6;color:#1d3441;font:15px/1.5 system-ui}.wrap{max-width:900px;margin:auto;padding:28px 20px}.top{display:flex;justify-content:space-between}.card{max-width:680px;margin:48px auto;background:#fff;border:1px solid #dce8e5;border-radius:24px;padding:clamp(22px,5vw,42px);box-shadow:0 20px 60px #193b3010}button,.btn{border:0;border-radius:13px;padding:14px 20px;background:#287d54;color:#fff;font-weight:750;cursor:pointer;text-decoration:none;display:inline-flex}.light{background:#edf5f1;color:#102b3b}.muted{color:#637983}.hidden{display:none!important}.status{margin-top:16px;min-height:24px;color:#637983}.row{display:flex;gap:12px;margin-top:22px;flex-wrap:wrap}.profile{display:flex;gap:16px;align-items:center}.avatar{width:64px;height:64px;border-radius:50%;object-fit:cover;background:#e7f3ed}.balance{font-size:30px;font-weight:850;color:#287d54} .section{border-top:1px solid #dce8e5;margin-top:26px;padding-top:22px}.demo-card{border:1px solid #dce8e7;border-radius:16px;background:linear-gradient(145deg,#f8fcf9,#edf6f1);padding:17px;margin-top:14px}.demo-form{display:grid;gap:12px;margin-top:16px}.demo-form label{display:grid;gap:6px;color:#526b76;font-size:13px;font-weight:650}.demo-form input{width:100%;padding:13px;border:1px solid #d5e3dc;border-radius:11px;font:inherit;color:#1d3441;background:white}.demo-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:14px}.demo-result{border-top:1px solid #dce8e5;margin-top:14px;padding-top:14px}.demo-result p{margin:6px 0;color:#526b76;font-size:13px}.demo-answer{display:flex;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #e8efeb;font-size:13px}.demo-answer span:last-child{font-weight:750;color:#287d54}.demo-timer{font-size:12px;color:#a06a14;font-weight:700;margin-top:8px}.demo-list{display:grid;gap:12px;margin-top:14px}.demo-card h3{margin:0 0 7px;font-size:16px}.demo-card .muted{font-size:13px}.demo-card button:disabled{opacity:.45;cursor:not-allowed}.pay-row{align-items:center;justify-content:space-between;padding:12px 0;border-top:1px solid #e1ece7;margin:0}#orders{overflow-wrap:anywhere}#plans{margin-top:16px}
#checkoutProgress{width:min(390px,calc(100% - 36px));max-width:none;max-height:calc(100% - 36px);overflow:auto;border:1px solid #d5e8dd;border-radius:26px;padding:36px 25px 32px;background:linear-gradient(155deg,#fff,#f2f9f5);color:#1d3441;text-align:center;box-shadow:0 28px 90px #0b302d45}
#checkoutProgress::backdrop{background:#163b3a65;backdrop-filter:blur(7px);-webkit-backdrop-filter:blur(7px)}
#checkoutProgress[open]{animation:checkoutAppear .24s cubic-bezier(.2,.8,.2,1) both}
.checkout-spinner{position:relative;width:76px;height:76px;margin:0 auto 22px;display:grid;place-items:center;border-radius:50%;background:#e8f5ed;color:#287d54}
.checkout-spinner::before{content:"";position:absolute;inset:0;border:4px solid #cce5d7;border-top-color:#287d54;border-right-color:#6ab58e;border-radius:50%;animation:checkoutSpin .9s linear infinite}
.checkout-spinner svg{width:32px;height:32px}
#checkoutProgress h2{margin:0 0 8px;font-size:23px;line-height:1.3;letter-spacing:-.4px}
#checkoutProgress p{margin:0 auto;max-width:290px;color:#637983;font-size:14px;line-height:1.55}
.checkout-pulse{display:flex;justify-content:center;gap:6px;margin-top:22px}
.checkout-pulse span{width:6px;height:6px;border-radius:50%;background:#3d9b70;animation:checkoutPulse 1.4s infinite ease-in-out}
.checkout-pulse span:nth-child(2){animation-delay:.15s}.checkout-pulse span:nth-child(3){animation-delay:.3s}
@keyframes checkoutSpin{to{transform:rotate(360deg)}}
@keyframes checkoutAppear{from{opacity:0;transform:translateY(8px) scale(.98)}to{opacity:1;transform:translateY(0) scale(1)}}
@keyframes checkoutPulse{0%,80%,100%{opacity:.35;transform:scale(.8)}40%{opacity:1;transform:scale(1.15)}}
@media(prefers-reduced-motion:reduce){#checkoutProgress[open],.checkout-pulse span{animation:none}.checkout-spinner::before{animation-duration:2s}}
.packages-grid{display:grid;gap:12px;margin:16px 0}.package-card{padding:18px;border:1px solid #d5e8dd;border-radius:18px;background:linear-gradient(145deg,#fff,#f2f9f5);display:grid;gap:12px}
.package-head,.package-foot{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}.package-name{margin:0;font-size:17px;color:#1d3441}.package-price{font-size:20px;font-weight:800;color:#287d54;white-space:nowrap}.package-meta{font-size:13px;color:#637983;overflow-wrap:anywhere}.package-badge{display:inline-flex;align-items:center;font-size:11px;font-weight:750;color:#246548;background:#e0f1e7;border-radius:20px;padding:5px 10px}.package-badge.test{background:#fff1d9;color:#895a14}.package-remove{padding:8px 12px;border:1px solid #ead3d1;background:white;color:#a43f3b;font-size:13px}.package-remove:hover{background:#fff1ef}.package-remove:disabled{opacity:.5}
#packageDeleteDialog{width:min(440px,calc(100% - 32px));border:1px solid #e6e9e6;border-radius:24px;padding:26px;background:#fff;color:#1d3441;box-shadow:0 24px 80px #173a3740}#packageDeleteDialog::backdrop{background:#163b3a65;backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px)}#packageDeleteDialog h2{margin:0 0 10px;font-size:22px}#packageDeleteDialog p{color:#637983;font-size:14px}#packageDeleteDialog .row{justify-content:flex-end;gap:8px}#packageDeleteConfirm{background:#ae4141}#packageDeleteConfirm:disabled,#packageDeleteCancel:disabled{opacity:.6}
.package-badge.expired{background:#fff1d9;color:#895a14}.package-actions{display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end}.package-renew{padding:9px 13px;font-size:13px}.package-expiry{font-size:13px;font-weight:650;color:#385d4c}.package-expiry.expired{color:#895a14}
.package-remaining{display:inline-flex;align-items:center;gap:7px;align-self:start;justify-self:start;padding:7px 11px;border:1px solid #cfe7d7;border-radius:10px;background:#e8f5ed;color:#246548;font-size:13px;font-weight:750;font-variant-numeric:tabular-nums}
.package-remaining::before{content:"";width:7px;height:7px;border-radius:50%;background:#359665;flex:none}

.wrap{max-width:1240px;padding:24px clamp(16px,4vw,48px) 100px}.top{align-items:center;gap:16px}.top b{font-size:clamp(14px,2vw,19px);color:#164d40}.top .btn{flex:none;padding:10px 16px}.card:has(#account:not(.hidden)){max-width:none;margin:28px 0 0;padding:0;background:transparent;border:0;box-shadow:none}.account-hero{display:flex;align-items:center;justify-content:space-between;gap:24px;padding:clamp(20px,4vw,36px);border-radius:26px;background:linear-gradient(120deg,#103e36,#237c59);color:white}.account-hero h1{font-size:clamp(23px,3vw,34px);line-height:1.15;margin:6px 0 9px;overflow-wrap:anywhere}.profile{min-width:0}.avatar{flex:none;width:76px;height:76px;border:3px solid #ffffff80}.avatar:not([src]){visibility:hidden;width:0;border:0}.eyebrow{font-size:11px;font-weight:750;letter-spacing:.09em;text-transform:uppercase;color:#287d54}.account-hero .eyebrow,.verified{color:#d4f1e0}.verified{font-size:13px}.wallet{flex:none;min-width:175px;border:1px solid #ffffff35;background:#ffffff14;border-radius:18px;padding:16px 22px;display:grid;gap:3px}.wallet span{font-size:13px;color:#d4f1e0}.wallet .balance{color:white;line-height:1.2}.account-nav{display:flex;flex-wrap:wrap;gap:8px;margin:18px 0}.account-nav a{color:#215b49;background:white;border:1px solid #dce8e5;border-radius:12px;padding:10px 16px;text-decoration:none;font-weight:650;font-size:14px}.account-nav a:hover{background:#e5f3eb}.account-nav a:focus-visible,#accountMain button:focus-visible{outline:2px solid #287d54;outline-offset:3px}#accountMain .section{min-width:0;margin:0 0 18px;padding:clamp(18px,3vw,28px);border:1px solid #dce8e5;border-radius:22px;background:white;box-shadow:0 8px 26px #193b3008;scroll-margin-top:16px}#accountMain h2{margin:5px 0 12px;font-size:22px;letter-spacing:-.4px}#accountMain p{margin:8px 0 14px}.account-columns{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.packages-grid{grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));margin-bottom:0}.package-card{min-width:0;align-content:start}.package-foot{align-items:center}.package-actions{justify-content:flex-start}.pay-row{gap:10px}.pay-row strong{flex:1;min-width:120px}.pay-row button{font-size:13px;padding:10px 14px;justify-content:center}.demo-card{margin-top:10px;padding:14px;overflow-wrap:anywhere}.demo-card h3{color:#195c48}.demo-card b{font-family:ui-monospace,monospace;font-size:13px}.account-footer{display:flex;justify-content:flex-end;padding:6px 0}.account-footer button{font-size:13px}.account-columns .row .btn{justify-content:center;text-align:center;flex:1 1 160px;padding:12px}.account-columns .muted{font-size:13px}#packagesStatus:only-child{margin-bottom:0}@media(max-width:780px){.account-columns{grid-template-columns:1fr;gap:0}.account-hero{align-items:stretch;flex-direction:column;gap:16px}.wallet{min-width:0;display:flex;align-items:center;justify-content:space-between}.avatar{width:58px;height:58px}.account-nav a{flex:1 1 40%;text-align:center}.package-foot{align-items:flex-start}.top .btn{font-size:12px}.wrap{padding-top:16px}.card:has(#account:not(.hidden)){margin-top:18px}}@media(max-width:420px){.pay-row button{width:100%}.package-actions{width:100%}.package-actions button{flex:1;justify-content:center}.wallet .balance{font-size:24px}}
 .account-columns.demo-only{grid-template-columns:1fr}.package-empty{padding:24px;border:1px dashed #c9ded2;border-radius:16px;background:#f5faf7;text-align:center}.package-empty .btn{margin-top:8px;justify-content:center} .top .storefront-return{position:relative;isolation:isolate;align-items:center;justify-content:center;gap:8px;white-space:nowrap;min-height:46px;padding:12px 20px;border:1px solid #ffffff55;border-radius:15px;color:#fff;background:linear-gradient(115deg,#145647,#31966a,#176c58);background-size:220% 100%;box-shadow:0 5px 20px #25885b55;animation:storefrontGlow 4s ease-in-out infinite;font-size:14px}.storefront-return svg,.account-logout svg{width:20px;height:20px;flex:none}.top .storefront-return:hover{filter:brightness(1.08)}.account-footer{justify-content:center;padding:18px 0 12px}.account-footer .account-logout{align-items:center;justify-content:center;gap:10px;width:min(100%,340px);min-height:54px;padding:15px 24px;border:1px solid #b63b40;border-radius:16px;background:linear-gradient(135deg,#d34b50,#ac2934);color:white;font-size:16px;font-weight:750;box-shadow:0 6px 18px #b43c4030}.account-footer .account-logout:hover{filter:brightness(1.06)}.storefront-return:focus-visible,.account-logout:focus-visible{outline:3px solid #527d70;outline-offset:4px}@keyframes storefrontGlow{0%,100%{background-position:0% 50%;box-shadow:0 4px 14px #25885b40}50%{background-position:100% 50%;box-shadow:0 5px 24px #25885b70}}@media(max-width:480px){.top{gap:10px}.top .storefront-return{padding:10px 12px;font-size:13px;gap:5px}.top .storefront-return svg{width:16px;height:16px}.top b{min-width:0;line-height:1.35}.account-footer .account-logout{width:min(100%,320px)}}@media(prefers-reduced-motion:reduce){.top .storefront-return{animation:none}}#orders{display:grid;gap:12px}#orders h3{margin:8px 0 2px;font-size:16px;color:#365b50}.payment-card{display:grid;gap:12px;padding:17px;border:1px solid #dce8e1;border-radius:17px;background:linear-gradient(145deg,#fff,#f5faf7);min-width:0}.payment-head{display:flex;align-items:center;gap:10px}.payment-mark{display:grid;place-items:center;flex:none;width:34px;height:34px;border-radius:11px;background:#e1f1e8;color:#287d54;font-size:19px;font-weight:800}.payment-name{flex:1;min-width:0;font-size:15px;line-height:1.35}.payment-amount{flex:none;color:#237451;font-size:19px;white-space:nowrap}.payment-meta{display:flex;flex-wrap:wrap;justify-content:space-between;gap:5px 16px;padding-top:10px;border-top:1px solid #e0ebe5;color:#637983;font-size:12px;font-variant-numeric:tabular-nums}.payment-state{justify-self:start;padding:4px 10px;border-radius:8px;background:#e1f1e8;color:#216548;font-size:12px;font-weight:700}.payment-state.is-test{background:#fff1d9;color:#805b20}@media(max-width:480px){.payment-card{padding:13px;gap:10px}.payment-head{gap:8px}.payment-mark{width:29px;height:29px}.payment-amount{font-size:17px}.payment-meta{flex-direction:column}.payment-name{font-size:14px}}.older-payments{display:grid;gap:12px}.older-payments[hidden]{display:none}.payment-history-toggle{justify-self:center;display:flex;justify-content:center;align-items:center;width:min(100%,340px);min-height:44px;background:#edf5f1;color:#216548;border:1px solid #cce2d5;border-radius:12px;font-size:14px;padding:12px 16px}.payment-history-toggle:hover{background:#e0efe6}.payment-history-toggle:focus-visible{outline:2px solid #287d54;outline-offset:3px}</style><link rel="stylesheet" href="../support.css?v=3"><script defer src="../support.js?v=4"></script></head><body><main class="wrap"><div class="top"><b>Цифровая психологическая служба</b><a class="btn storefront-return" href="../vitrina.html"><span>На витрину</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6"/></svg></a></div><section class="card"><div id="restoring" role="status">Открываем профиль…</div><div id="login" class="hidden"><h1>Личный кабинет</h1><p class="muted">Войдите через MAX. На этом устройстве вход будет автоматически сохраняться между посещениями сайта.</p><button id="loginBtn">Войти через MAX</button><div class="status" id="status" role="status"></div><div class="row hidden" id="confirm"><a class="btn" id="maxLink" target="_blank" rel="noopener">Открыть MAX и подтвердить вход</a></div></div><div id="account" class="hidden"><div id="accountMain">
<header class="account-hero"><div class="profile"><img class="avatar" id="avatar" alt=""><div><div class="eyebrow">Личный кабинет</div><h1 id="name">Пользователь</h1><span class="verified">✓ Аккаунт MAX подтверждён</span></div></div><div class="wallet"><span>Ваш баланс</span><strong class="balance" id="balance">0 ₽</strong></div></header>
<nav class="account-nav" aria-label="Разделы кабинета"><a href="#packagesPanel">Мои пакеты</a><a href="#demoAccess">Демодоступ</a><a href="#paymentsPanel">История оплат</a></nav>
<section class="section" id="packagesPanel" aria-labelledby="myPackagesTitle"><div class="eyebrow">Ваши услуги</div><h2 id="myPackagesTitle">Мои пакеты</h2><p class="muted" id="packagesStatus" role="status">Загружаем приобретённые пакеты…</p><div id="myPackages" class="packages-grid"></div></section>
<div class="account-columns demo-only"><section class="section" id="demoAccess"><h2>Демодоступ</h2><p class="muted">Откройте кабинет школы «Маяк» на 15 минут. Все данные вымышлены. Для смены роли выйдите из демоверсии и войдите под другим логином.</p>
<div class="demo-card"><h3>Педагог-психолог</h3>Логин <b>psycholog</b> · Пароль <b>DemoP15</b></div>
<div class="demo-card"><h3>Классный руководитель</h3>Логин <b>teacher</b> · Пароль <b>DemoT15</b></div>
<div class="row"><a class="btn" target="_blank" rel="noopener" href="../preview/index.html">Открыть в браузере</a><a class="btn light" href="../preview/SchoolDemo.zip" download>Скачать для Windows x64</a></div>
<p class="muted">Для Windows распакуйте архив и запустите SchoolDemo.exe. Для просмотра нужен интернет. Изменения, рассылка и создание QR-кодов отключены.</p></section></div>
<section class="section" id="paymentsPanel"><div class="eyebrow">Операции</div><h2>История оплат</h2><p class="muted" id="paymentStatus" role="status">Загружаем данные…</p><div id="orders"></div></section>
<div class="account-footer"><button class="account-logout" id="logoutBtn"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 17l5-5-5-5m5 5H3m9-8h7a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-7"/></svg><span>Выйти из аккаунта</span></button></div></div></div></section></main>
<dialog id="checkoutProgress" aria-labelledby="checkoutTitle" aria-describedby="checkoutDetail">
 <div class="checkout-spinner" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18M7 15h4"/></svg></div>
 <div role="status" aria-live="polite" aria-atomic="true">
  <h2 id="checkoutTitle">Создаём заказ</h2>
  <p id="checkoutDetail">Подготавливаем платёж. Пожалуйста, не закрывайте страницу.</p>
 </div>
 <div class="checkout-pulse" aria-hidden="true"><span></span><span></span><span></span></div>
</dialog>
<dialog id="packageDeleteDialog" aria-labelledby="packageDeleteTitle" aria-describedby="packageDeleteWarning">
 <h2 id="packageDeleteTitle">Удалить пакет?</h2>
 <p id="packageDeleteName"></p>
 <p id="packageDeleteWarning">Вы точно уверены, что хотите удалить пакет из профиля? Если пакет был удалён по ошибке, обратитесь в службу поддержки. Информация об оплате сохранится. Удаление не оформляет возврат средств.</p>
 <p id="packageDeleteError" role="status"></p>
 <div class="row"><button id="packageDeleteCancel" type="button" class="light" autofocus>Отмена</button><button id="packageDeleteConfirm" type="button">Удалить пакет</button></div>
</dialog>
<script>
const api='../api/store-auth.php',E=id=>document.getElementById(id);
async function req(url,opt={}){const r=await fetch(url,{credentials:'same-origin',cache:'no-store',...opt});const d=await r.json();if(!r.ok||!d.ok)throw Error(d.error||'Ошибка запроса');return d}
function show(u){E('restoring').classList.add('hidden');E('login').classList.add('hidden');E('account').classList.remove('hidden');E('accountMain').classList.remove('hidden');E('name').textContent=u.display_name||'Пользователь MAX';E('balance').textContent=Number(u.balance||0).toLocaleString('ru-RU')+' ₽';if(u.avatar_url)E('avatar').src=u.avatar_url;else E('avatar').removeAttribute('src');loadPurchases();loadMyPackages();if(location.hash==='#demoAccess')E('demoAccess').scrollIntoView();else if(location.hash==='#packagesPanel'||new URLSearchParams(location.search).has('payment'))E('packagesPanel').scrollIntoView()}
async function restore(){
 const notice=E('restoring');
 notice.classList.remove('hidden');
 notice.textContent='Открываем профиль…';
 const url=new URL(location.href);
 const ticket=url.searchParams.get('ticket');
 let ticketFailed=false;
 if(ticket){
  try{
   const d=await req(api+'?action=redeem',{method:'POST',body:new URLSearchParams({ticket})});
   url.searchParams.delete('ticket'); history.replaceState(null,'',url);
   show(d.user);return;
  }catch{ticketFailed=true}
 }
 for(let attempt=0;attempt<3;attempt++){
  try{
   const d=await req(api+'?action=me',{signal:AbortSignal.timeout(10000)});
   if(d.authenticated){show(d.user);return}
   notice.classList.add('hidden');
   E('login').classList.remove('hidden');
   if(ticketFailed)E('status').textContent='Не удалось подтвердить ссылку. Войдите через MAX.';
   return;
  }catch{if(attempt<2)await new Promise(r=>setTimeout(r,700*(attempt+1)))}
 }
 notice.textContent='Не удалось проверить вход. ';
 const retry=document.createElement('button');
 retry.textContent='Повторить'; retry.onclick=restore; notice.append(retry);
}
E('loginBtn').onclick=async()=>{try{E('loginBtn').disabled=true;E('status').textContent='Создаём запрос…';const d=await req(api+'?action=start',{method:'POST'});E('maxLink').href=d.link;E('confirm').classList.remove('hidden');E('status').textContent='Откройте MAX и нажмите «Начать» у бота. Ожидаем подтверждение…';const until=Date.now()+600000;while(Date.now()<until){await new Promise(r=>setTimeout(r,2000));const s=await req(api+'?action=status&challenge='+encodeURIComponent(d.challenge));if(s.status==='authorized'){show(s.user);return}if(s.status==='used'){await restore();return}if(s.status==='expired')break}E('status').textContent='Срок подтверждения истёк. Попробуйте войти снова.'}catch(e){E('status').textContent='Ошибка входа: '+e.message}finally{E('loginBtn').disabled=false}};
E('logoutBtn').onclick=async()=>{try{await req(api+'?action=logout',{method:'POST'});location.reload()}catch(e){alert('Не удалось завершить сеанс.')}};
const rkApi='../api/robokassa.php?action=';
const paymentParams=new URLSearchParams(location.search);
const selectedPlan=paymentParams.get('plan');
let purchaseStarted=false;
let packagesVersion=0, packageToDelete=null, deletingPackage=false, packageExpiryTimer=null, packageCountdownTimer=null;
function packageTimeUnit(n,forms){
 const tail=n%10, lastTwo=n%100;
 return n+' '+(lastTwo>=11&&lastTwo<=14?forms[2]:tail===1?forms[0]:tail>=2&&tail<=4?forms[1]:forms[2]);
}
function packageRemaining(seconds){
 if(seconds<=0)return 'Срок истёк';
 if(seconds<60)return 'Осталось меньше минуты';
 const minutes=Math.floor(seconds/60), hours=Math.floor(minutes/60), days=Math.floor(hours/24);
 if(days>0){
  const remainder=hours%24;
  return 'Осталось '+packageTimeUnit(days,['день','дня','дней'])+(remainder?' '+packageTimeUnit(remainder,['час','часа','часов']):'');
 }
 const remainder=minutes%60;
 if(hours>0)return 'Осталось '+packageTimeUnit(hours,['час','часа','часов'])+(remainder?' '+packageTimeUnit(remainder,['минута','минуты','минут']):'');
 return 'Осталось '+packageTimeUnit(minutes,['минута','минуты','минут']);
}
const packageDialog=E('packageDeleteDialog');
async function loadMyPackages(){
 clearTimeout(packageExpiryTimer);
 clearInterval(packageCountdownTimer);
 const version=++packagesVersion, root=E('myPackages'), status=E('packagesStatus');
 try{
  const d=await req(rkApi+'packages');
  if(version!==packagesVersion)return;
  root.replaceChildren();
  status.textContent=d.packages.length?'Приобретённые пакеты и сведения об оплате.':'';
  if(!d.packages.length){const empty=document.createElement('div');empty.className='package-empty';const p=document.createElement('p');p.textContent='У вас пока нет ни одного пакета. Приобретите подходящий пакет на витрине.';const link=document.createElement('a');link.className='btn';link.href='../vitrina.html#prices';link.textContent='Выбрать пакет';empty.append(p,link);root.append(empty);}
  let nextExpiry=Infinity;
  const countdowns=[];
  const serverStart=Number(d.server_now)*1000, clockStart=performance.now();
  function updateCountdowns(){
   const now=serverStart+(performance.now()-clockStart);
   for(const {node,expiresAt} of countdowns){
    const value=packageRemaining((expiresAt*1000-now)/1000);
    if(node.textContent!==value)node.textContent=value;
   }
  }
  for(const item of d.packages){
   const card=document.createElement('article');card.className='package-card';
   const head=document.createElement('div');head.className='package-head';
   const name=document.createElement('h3');name.className='package-name';name.textContent=item.name;
   const price=document.createElement('strong');price.className='package-price';price.textContent=Number(item.amount).toLocaleString('ru-RU')+' ₽';
   head.append(name,price);
   const meta=document.createElement('div');meta.className='package-meta';
   meta.textContent=(item.term?item.term+' · ':'')+'Последняя оплата №'+item.last_order_id+' · '+item.paid_at;
   const active=item.status==='active';
   const expiry=document.createElement('div');expiry.className='package-expiry'+(active?'':' expired');
   const expiryDate=new Date(item.expires_at*1000).toLocaleString('ru-RU',{dateStyle:'medium',timeStyle:'short'});
   expiry.textContent=(active?'Действует до ':'Срок истёк ')+expiryDate;
   let remaining=null;
   if(active){
    nextExpiry=Math.min(nextExpiry,item.expires_at);
    remaining=document.createElement('div');remaining.className='package-remaining';
    countdowns.push({node:remaining,expiresAt:item.expires_at});
   }
   const foot=document.createElement('div');foot.className='package-foot';
   const badges=document.createElement('div');badges.className='package-actions';
   const badge=document.createElement('span');badge.className='package-badge'+(active?'':' expired');
   badge.textContent=active?'Активен':'Требуется продление';
   badges.append(badge);
   if(item.mode==='test'){
    const test=document.createElement('span');test.className='package-badge test';test.textContent='Тестовый · без реального доступа';badges.append(test);
   }
   const actions=document.createElement('div');actions.className='package-actions';
   if(item.can_renew){
    const renew=document.createElement('button');renew.type='button';renew.className='package-renew';
    renew.textContent=(item.mode==='test'?'Тестовое продление — ':'Продлить — ')+Number(item.renewal_price).toLocaleString('ru-RU')+' ₽';
    renew.onclick=()=>checkout(item.plan,renew,item.id);actions.append(renew);
   }
   const remove=document.createElement('button');remove.type='button';remove.className='package-remove';remove.textContent='Удалить пакет';
   remove.onclick=()=>openPackageDelete(item,remove);
   actions.append(remove);foot.append(badges,actions);card.append(head,meta,expiry);if(remaining)card.append(remaining);card.append(foot);root.append(card);
  }
  if(countdowns.length){
   updateCountdowns();
   packageCountdownTimer=setInterval(updateCountdowns,1000);
  }
  if(Number.isFinite(nextExpiry))packageExpiryTimer=setTimeout(loadMyPackages,Math.max(1000,Math.min(2147483000,(nextExpiry-d.server_now)*1000+100)));
 }catch{
  if(version!==packagesVersion)return;
  root.replaceChildren();
  status.textContent='Не удалось загрузить пакеты. Обновите страницу позже.';
 }
}
function openPackageDelete(item,button){
 if(deletingPackage||packageDialog.open)return;
 packageToDelete={id:item.id,button};
 E('packageDeleteName').textContent=item.name+' · '+item.amount+' ₽';
 E('packageDeleteError').textContent='';
 packageDialog.showModal();
}
packageDialog.addEventListener('cancel',e=>{if(deletingPackage)e.preventDefault()});
packageDialog.addEventListener('close',()=>{if(!deletingPackage&&!packageDialog.open)packageToDelete=null});
E('packageDeleteCancel').onclick=()=>{if(!deletingPackage)packageDialog.close()};
E('packageDeleteConfirm').onclick=async()=>{
 if(!packageToDelete||deletingPackage)return;
 const item=packageToDelete;
 deletingPackage=true;
 E('packageDeleteConfirm').disabled=true;
 E('packageDeleteCancel').disabled=true;
 E('packageDeleteError').textContent='';
 try{
  await req(rkApi+'hide-package',{method:'POST',headers:{'X-PsySpace-Checkout':'1'},body:new URLSearchParams({id:item.id})});
  packageDialog.close();
  packageToDelete=null;
  await loadMyPackages();
 }catch{
  E('packageDeleteError').textContent='Не удалось удалить пакет. Попробуйте ещё раз.';
 }finally{
  deletingPackage=false;
  E('packageDeleteConfirm').disabled=false;
  E('packageDeleteCancel').disabled=false;
 }
};
let checkoutBusy=false, checkoutController=null, checkoutForm=null, checkoutButton=null;
const checkoutProgress=E('checkoutProgress');
let previousOverflow='';
checkoutProgress.addEventListener('cancel',e=>e.preventDefault());
function openCheckoutProgress(){
 E('checkoutTitle').textContent='Создаём заказ';
 E('checkoutDetail').textContent='Подготавливаем платёж. Пожалуйста, не закрывайте страницу.';
 previousOverflow=document.body.style.overflow;
 checkoutProgress.showModal();
 document.body.style.overflow='hidden';
}
function resetCheckout(){
 if(checkoutController)checkoutController.abort();
 checkoutController=null;
 checkoutBusy=false;
 if(checkoutProgress.open){
  checkoutProgress.close();
  document.body.style.overflow=previousOverflow;
 }
 if(checkoutButton)checkoutButton.disabled=false;
 checkoutButton=null;
 if(checkoutForm)checkoutForm.remove();
 checkoutForm=null;
}
async function checkout(plan,button,renewalId=''){
 if(checkoutBusy)return;
 checkoutBusy=true;
 checkoutButton=button;
 button.disabled=true;
 const controller=new AbortController();
 checkoutController=controller;
 const timeout=setTimeout(()=>controller.abort(),30000);
 try{
  openCheckoutProgress();
  const orderParams=new URLSearchParams({plan});
  if(renewalId)orderParams.set('renewal_of',renewalId);
  const {fields}=await req(rkApi+'create',{method:'POST',headers:{'X-PsySpace-Checkout':'1'},body:orderParams,signal:controller.signal});
  if(checkoutController!==controller)return;
  if(!fields?.InvId||!fields?.SignatureValue)throw Error('Некорректный ответ');
  const form=document.createElement('form');
  checkoutForm=form;
  form.method='post';
  form.action='https://auth.robokassa.ru/Merchant/Index.aspx';
  for(const [name,value] of Object.entries(fields)){
   const input=document.createElement('input');
   input.type='hidden';input.name=name;input.value=value;form.append(input);
  }
  try{sessionStorage.setItem('rkOrder',fields.InvId)}catch{}
  E('checkoutTitle').textContent='Заказ создан';
  E('checkoutDetail').textContent='Переходим на защищённую страницу Robokassa…';
  document.body.append(form);
  form.submit();
 }catch{
  if(checkoutController!==controller)return;
  resetCheckout();
  E('paymentStatus').textContent='Не удалось создать заказ. Обновите страницу и проверьте вход в профиль.';
 }finally{
  clearTimeout(timeout);
 }
}
async function loadPurchases(attempt=0){
 const status=E('paymentStatus'), list=E('orders');
 try{
  const d=await req(rkApi+'info');
  if(!d.enabled){
   list.replaceChildren();
   status.textContent='Оформление новых заказов сейчас недоступно.';
   return;
  }
  const returning=paymentParams.get('payment');
  const id=paymentParams.get('InvId') || paymentParams.get('InvID');
  let expected=id;
  if(!expected)try{expected=sessionStorage.getItem('rkOrder')}catch{}
  const confirmed=d.orders.some(o=>o.id===expected);
  // SuccessURL may omit the custom payment parameter. Never treat a redirect as proof of payment.
  const checkingReturn=returning==='success'||(!returning&&!selectedPlan&&!!expected);
  if(confirmed){
   try{sessionStorage.removeItem('rkOrder')}catch{}
   loadMyPackages();
  }
  status.textContent=confirmed ? (d.test?'Тестовый платёж подтверждён.':'Оплата подтверждена. Доступ подключит администратор.')
   :returning==='fail'?'Оплата не подтверждена. Проверьте историю перед повторной попыткой.'
   :checkingReturn?'Ожидаем подтверждения от Robokassa. Если платёж уже прошёл, не оплачивайте повторно. Обновите страницу позже.'
   :d.test?'Тестовый режим. Деньги не списываются, доступ не активируется.':'После оплаты доступ подключит администратор. Срок пакета отсчитывается с момента подтверждения оплаты.';
  list.replaceChildren();
  if(d.orders.length){
   const h=document.createElement('h3');h.textContent=d.test?'Тестовые платежи':'Последние оплаты';list.append(h);
   let paymentIndex=0;
   const older=document.createElement('div');older.className='older-payments';older.hidden=true;older.id='olderPayments';
   for(const o of d.orders){
    const row=document.createElement('article');row.className='payment-card';
    const head=document.createElement('div');head.className='payment-head';
    const mark=document.createElement('span');mark.className='payment-mark';mark.setAttribute('aria-hidden','true');mark.textContent='✓';
    const title=document.createElement('strong');title.className='payment-name';title.textContent=d.plans[o.plan]?.[0]||o.plan;
    const amount=document.createElement('strong');amount.className='payment-amount';amount.textContent=new Intl.NumberFormat('ru-RU').format(o.amount)+' ₽';
    head.append(mark,title,amount);
    const meta=document.createElement('div');meta.className='payment-meta';
    const number=document.createElement('span');number.textContent='Заказ №'+o.id;
    const date=document.createElement('span');const m=String(o.paid_at||'').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}:\d{2})/);date.textContent=m?m[3]+'.'+m[2]+'.'+m[1]+' · '+m[4]:String(o.paid_at||'');
    meta.append(number,date);
    const badge=document.createElement('span');badge.className='payment-state'+(d.test?' is-test':'');badge.textContent=d.test?'Тестовый платёж':'Оплачено';
    row.append(head,meta,badge);(paymentIndex++<3?list:older).append(row);
   }
   if(d.orders.length>3){
    list.append(older);
    const toggle=document.createElement('button');toggle.type='button';toggle.className='payment-history-toggle';toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-controls',older.id);toggle.textContent='Посмотреть всю историю ↓';
    toggle.onclick=()=>{older.hidden=!older.hidden;toggle.setAttribute('aria-expanded',String(!older.hidden));toggle.textContent=older.hidden?'Посмотреть всю историю ↓':'Свернуть историю ↑';if(older.hidden)toggle.scrollIntoView({block:'nearest'});};
    list.append(toggle);
   }
  }
  
  if(checkingReturn&&!confirmed){
   if(attempt<6){
    setTimeout(()=>loadPurchases(attempt+1),3000);
    return;
   }
   status.textContent='Оплата ещё не подтверждена. Проверьте раздел «Мои пакеты» позже. Если платёж прошёл, обратитесь в поддержку перед повторной оплатой.';
   if(!returning&&!selectedPlan)try{sessionStorage.removeItem('rkOrder')}catch{}
   return;
  }
  if(selectedPlan && !returning && Object.hasOwn(d.plans,selectedPlan) && !checkoutBusy && !purchaseStarted){
   purchaseStarted=true;
   const url=new URL(location.href);url.searchParams.delete('plan');history.replaceState(null,'',url);
   const button=document.createElement('button');await checkout(selectedPlan,button);
  }
 }catch{list.replaceChildren();status.textContent='История оплат временно недоступна. Обновите страницу позже.'}
}
window.addEventListener('pagehide',()=>{resetCheckout();clearTimeout(packageExpiryTimer);clearInterval(packageCountdownTimer);packagesVersion++});
document.addEventListener('visibilitychange',()=>{
 if(!document.hidden&&!E('account').classList.contains('hidden'))loadMyPackages();
});
window.addEventListener('pageshow',e=>{
 if(e.persisted){resetCheckout(); E('account').classList.add('hidden');E('login').classList.add('hidden');restore()}
});

restore();
</script><button type="button" id="supportFloat" aria-label="Связаться с поддержкой" title="Связаться с поддержкой" aria-haspopup="dialog"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a9 9 0 0 1-13 8L3 21l1.5-5A9 9 0 1 1 21 11.5Z"/><path d="M8 10h8m-8 4h5"/></svg></button><dialog id="supportChat" aria-labelledby="supportTitle"></dialog></body></html>