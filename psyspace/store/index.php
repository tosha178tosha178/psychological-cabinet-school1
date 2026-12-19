<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Личный кабинет</title><style>
*{box-sizing:border-box}body{margin:0;background:#f4f8f6;color:#1d3441;font:15px/1.5 system-ui}.wrap{max-width:900px;margin:auto;padding:28px 20px}.top{display:flex;justify-content:space-between}.card{max-width:680px;margin:48px auto;background:#fff;border:1px solid #dce8e5;border-radius:24px;padding:clamp(22px,5vw,42px);box-shadow:0 20px 60px #193b3010}button,.btn{border:0;border-radius:13px;padding:14px 20px;background:#287d54;color:#fff;font-weight:750;cursor:pointer;text-decoration:none;display:inline-flex}.light{background:#edf5f1;color:#102b3b}.muted{color:#637983}.hidden{display:none!important}.status{margin-top:16px;min-height:24px;color:#637983}.row{display:flex;gap:12px;margin-top:22px;flex-wrap:wrap}.profile{display:flex;gap:16px;align-items:center}.avatar{width:64px;height:64px;border-radius:50%;object-fit:cover;background:#e7f3ed}.balance{font-size:30px;font-weight:850;color:#287d54} .section{border-top:1px solid #dce8e5;margin-top:26px;padding-top:22px}.demo-card{border:1px solid #dce8e7;border-radius:16px;background:linear-gradient(145deg,#f8fcf9,#edf6f1);padding:17px;margin-top:14px}.demo-form{display:grid;gap:12px;margin-top:16px}.demo-form label{display:grid;gap:6px;color:#526b76;font-size:13px;font-weight:650}.demo-form input{width:100%;padding:13px;border:1px solid #d5e3dc;border-radius:11px;font:inherit;color:#1d3441;background:white}.demo-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:14px}.demo-result{border-top:1px solid #dce8e5;margin-top:14px;padding-top:14px}.demo-result p{margin:6px 0;color:#526b76;font-size:13px}.demo-answer{display:flex;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid #e8efeb;font-size:13px}.demo-answer span:last-child{font-weight:750;color:#287d54}.demo-timer{font-size:12px;color:#a06a14;font-weight:700;margin-top:8px}.demo-list{display:grid;gap:12px;margin-top:14px}.demo-card h3{margin:0 0 7px;font-size:16px}.demo-card .muted{font-size:13px}.demo-card button:disabled{opacity:.45;cursor:not-allowed}.pay-row{align-items:center;justify-content:space-between;padding:12px 0;border-top:1px solid #e1ece7;margin:0}#orders{overflow-wrap:anywhere}#plans{margin-top:16px}</style></head><body><main class="wrap"><div class="top"><b>Цифровая психологическая служба</b><a class="btn light" href="../vitrina.html">На витрину</a></div><section class="card"><div id="login"><h1>Личный кабинет</h1><p class="muted">Войдите через MAX. На этом устройстве вход будет автоматически сохраняться между посещениями сайта.</p><button id="loginBtn">Войти через MAX</button><div class="status" id="status" role="status"></div><div class="row hidden" id="confirm"><a class="btn" id="maxLink" target="_blank" rel="noopener">Открыть MAX и подтвердить вход</a></div></div><div id="account" class="hidden"><div id="accountMain"><div class="profile"><img class="avatar" id="avatar" alt=""><div><h1 id="name">Пользователь</h1><span class="muted">Аккаунт MAX подтверждён</span></div></div><div class="section"><div class="muted">Баланс</div><div class="balance" id="balance">0 ₽</div></div><div class="section"><h2>Мой кабинет</h2><p class="muted" id="paymentStatus" role="status">Загружаем данные…</p><div id="orders"></div><p class="muted">Оплачивая индивидуальный тариф, вы принимаете условия <a href="../oferta.html" target="_blank" rel="noopener">публичной оферты</a>. Активация вручную в течение одного рабочего дня после подтверждения оплаты. <a href="../oferta.html#s4" target="_blank" rel="noopener">Отказ и возврат</a></p><div id="plans"></div></div><div class="section"><h2>Демонстрация методики</h2><p class="muted">Попробуйте авторскую методику «Социально-психологический климат» на одном участнике.</p><button id="startDemoBtn" type="button">Запустить тест</button></div><div class="row"><button class="light" id="logoutBtn">Выйти из аккаунта</button></div><div class="section"><h2>Мои демо-тестирования</h2><div class="muted">Завершённые тестирования доступны здесь в течение 15 минут после завершения.</div><div id="demoList" class="demo-list"></div></div></div><section id="demoCreate" class="hidden"><h1>Создание тестирования</h1><p class="muted">Методика уже выбрана: Социально-психологический климат.</p><form id="demoForm" class="demo-form"><label>Класс<input id="demoClass" maxlength="80" placeholder="Например, 7А" required></label><label>ФИО ученика<input id="demoStudent" maxlength="160" placeholder="Фамилия Имя Отчество" required></label><label>Название тестирования<input id="demoTitle" maxlength="150" value="Демо-тестирование: социально-психологический климат" required></label><div class="demo-actions"><button id="launchDemoBtn" type="submit" disabled>Запустить тестирование</button><button id="cancelDemoBtn" type="button" class="light">Назад в профиль</button></div><div class="status" id="demoFormStatus" role="status"></div></form></section></div></section></main><script>
const api='../api/store-auth.php',E=id=>document.getElementById(id);
async function req(url,opt={}){const r=await fetch(url,{credentials:'same-origin',cache:'no-store',...opt});const d=await r.json();if(!r.ok||!d.ok)throw Error(d.error||'Ошибка запроса');return d}
function show(u){E('login').classList.add('hidden');E('account').classList.remove('hidden');E('accountMain').classList.remove('hidden');E('demoCreate').classList.add('hidden');E('name').textContent=u.display_name||'Пользователь MAX';E('balance').textContent=Number(u.balance||0).toLocaleString('ru-RU')+' ₽';if(u.avatar_url)E('avatar').src=u.avatar_url;loadPurchases();loadDemoTests()}
async function restore(){try{const ticket=new URLSearchParams(location.search).get('ticket');if(ticket){const body=new URLSearchParams({ticket});const d=await req(api+'?action=redeem',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});history.replaceState(null,'',location.pathname);show(d.user);return}const d=await req(api+'?action=me');if(d.authenticated)show(d.user)}catch(e){E('status').textContent='Не удалось открыть профиль: '+e.message}}
const demoApi='../api/store-demo.php';let demoRefresh=null;
async function loadDemoTests(){try{const d=await req(demoApi+'?action=list');const root=E('demoList');root.replaceChildren();if(!d.tests.length){root.innerHTML='<p class="muted">Пока нет завершённых демо-тестирований.</p>';return}d.tests.forEach(t=>{const card=document.createElement('article');card.className='demo-card';const h=document.createElement('h3');h.textContent=t.test_title;const meta=document.createElement('p');meta.className='muted';meta.textContent=t.class_name+' · '+t.student_name;card.append(h,meta);if(t.status==='completed'){const timer=document.createElement('div');timer.className='demo-timer';const button=document.createElement('button');button.type='button';button.className='light';button.textContent='Открыть карточку результатов';button.onclick=()=>{location.href='demo-result.php?id='+encodeURIComponent(t.id)};card.append(timer,button);const update=()=>{const left=Math.max(0,Number(t.expires_at)-Math.floor(Date.now()/1000));timer.textContent='Карточка будет удалена через '+Math.floor(left/60)+' мин. '+String(left%60).padStart(2,'0')+' сек.';if(left<=0){clearInterval(countdown);loadDemoTests();}};update();const countdown=setInterval(update,1000);}else{const state=document.createElement('p');state.textContent='Тестирование не завершено';card.append(state)}root.append(card)});}catch(e){E('demoList').textContent='Не удалось загрузить историю: '+e.message}}
E('startDemoBtn').onclick=()=>{E('accountMain').classList.add('hidden');E('demoCreate').classList.remove('hidden');E('demoFormStatus').textContent='';};
E('cancelDemoBtn').onclick=()=>{E('demoCreate').classList.add('hidden');E('accountMain').classList.remove('hidden')};
['demoClass','demoStudent','demoTitle'].forEach(id=>E(id).addEventListener('input',()=>{E('launchDemoBtn').disabled=![...['demoClass','demoStudent','demoTitle']].every(k=>E(k).value.trim().length>0)}));
E('demoForm').onsubmit=async ev=>{ev.preventDefault();if(E('launchDemoBtn').disabled)return;E('launchDemoBtn').disabled=true;E('demoFormStatus').textContent='Создаём тестирование…';try{const d=await req(demoApi,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'create',class_name:E('demoClass').value.trim(),student_name:E('demoStudent').value.trim(),test_title:E('demoTitle').value.trim()})});location.href=d.manage_url}catch(e){E('demoFormStatus').textContent=e.message;E('launchDemoBtn').disabled=false}};
if(!demoRefresh)demoRefresh=setInterval(loadDemoTests,30000);
E('loginBtn').onclick=async()=>{try{E('loginBtn').disabled=true;E('status').textContent='Создаём запрос…';const d=await req(api+'?action=start',{method:'POST'});E('maxLink').href=d.link;E('confirm').classList.remove('hidden');E('status').textContent='Откройте MAX и нажмите «Начать» у бота. Ожидаем подтверждение…';const until=Date.now()+600000;while(Date.now()<until){await new Promise(r=>setTimeout(r,2000));const s=await req(api+'?action=status&challenge='+encodeURIComponent(d.challenge));if(s.status==='authorized'){show(s.user);return}if(s.status==='expired'||s.status==='used')break}E('status').textContent='Срок подтверждения истёк. Попробуйте войти снова.'}catch(e){E('status').textContent='Ошибка входа: '+e.message}finally{E('loginBtn').disabled=false}};
E('logoutBtn').onclick=async()=>{try{await req(api+'?action=logout',{method:'POST'});location.reload()}catch(e){alert('Не удалось завершить сеанс.')}};
const rkApi='../api/robokassa.php?action=';
const paymentParams=new URLSearchParams(location.search);
const selectedPlan=paymentParams.get('plan');
let checkoutBusy=false;
async function checkout(plan,button){
 if(checkoutBusy)return;
 checkoutBusy=true;
 button.disabled=true;
 E('paymentStatus').textContent='Создаём заказ…';
 try{
  const {fields}=await req(rkApi+'create',{method:'POST',headers:{'X-PsySpace-Checkout':'1'},body:new URLSearchParams({plan})});
  const form=document.createElement('form');
  form.method='post';
  form.action='https://auth.robokassa.ru/Merchant/Index.aspx';
  for(const [name,value] of Object.entries(fields)){
   const input=document.createElement('input');
   input.type='hidden';input.name=name;input.value=value;form.append(input);
  }
  try{sessionStorage.setItem('rkOrder',fields.InvId)}catch{}
  document.body.append(form);
  form.submit();
 }catch{
  checkoutBusy=false;
  button.disabled=false;
  E('paymentStatus').textContent='Не удалось создать заказ. Обновите страницу и проверьте вход в профиль.';
 }
}
async function loadPurchases(attempt=0){
 const status=E('paymentStatus'), list=E('orders'), choices=E('plans');
 try{
  const d=await req(rkApi+'info');
  if(!d.enabled){
   status.textContent='Здесь будут отображаться приобретённые и подключённые пакеты.';
   return;
  }
  const returning=paymentParams.get('payment');
  const id=paymentParams.get('InvId') || paymentParams.get('InvID');
  let expected=id;
  if(!expected)try{expected=sessionStorage.getItem('rkOrder')}catch{}
  const confirmed=d.orders.some(o=>o.id===expected);
  status.textContent=returning && confirmed ? (d.test?'Тестовый платёж подтверждён.':'Оплата подтверждена. Доступ подключит администратор.')
   :returning==='fail'?'Оплата не подтверждена. Проверьте историю перед повторной попыткой.'
   :returning==='success'?'Ожидаем подтверждения от Robokassa. Если платёж уже прошёл, не оплачивайте повторно. Обновите страницу позже.'
   :d.test?'Тестовый режим. Деньги не списываются, доступ не активируется.':'После оплаты доступ подключит администратор. Срок действия начнётся с момента активации.';
  list.replaceChildren();
  if(d.orders.length){
   const h=document.createElement('h3');h.textContent=d.test?'Тестовые платежи':'Последние оплаты';list.append(h);
   for(const o of d.orders){
    const row=document.createElement('p');
    row.textContent=(d.plans[o.plan]?.[0]||o.plan)+' · '+o.amount+' ₽ · №'+o.id+' · '+o.paid_at;
    list.append(row);
   }
  }
  choices.replaceChildren();
  if(returning==='success'&&!confirmed){
   if(attempt<6)setTimeout(()=>loadPurchases(attempt+1),3000);
   return;
  }
  const entries=Object.entries(d.plans);
  for(const [plan,[name,price,term]] of entries){
   if(entries.some(([k])=>k===selectedPlan)&&selectedPlan!==plan)continue;
   const row=document.createElement('div');row.className='row pay-row';
   const label=document.createElement('strong');label.textContent=name+' · '+term;
   const b=document.createElement('button');b.type='button';
   b.textContent=(d.test?'Тест · ':'Оплатить ')+price+' ₽';
   b.onclick=()=>checkout(plan,b);
   row.append(label,b);choices.append(row);
  }
 }catch{status.textContent='История оплат временно недоступна. Обновите страницу позже.'}
}
window.addEventListener('pageshow',e=>{
 if(e.persisted&&!E('account').classList.contains('hidden')){
  checkoutBusy=false;loadPurchases();
 }
});

restore();
</script></body></html>