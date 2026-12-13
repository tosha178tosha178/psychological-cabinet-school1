<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#edf5f3"><title>Демонстрационное тестирование</title>
<style>
:root{font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif;color:#172b3b;background:#edf5f3;--green:#27844d;--line:#dce8e7;--muted:#607782}
*{box-sizing:border-box}body{margin:0;min-height:100vh;padding:24px 14px;background:linear-gradient(180deg,#e9f4f3,#f5f9f8 55%,#e8f2f1)}
.card{width:min(100%,760px);margin:18px auto;background:#fff;border:1px solid #dce8e7;border-radius:23px;padding:clamp(20px,5vw,38px);box-shadow:0 12px 30px #214a4115,inset 0 1px 0 #fff}
.kicker{font-size:11px;letter-spacing:1px;text-transform:uppercase;color:#27844d;font-weight:800;margin:0 0 8px}
h1{font-size:clamp(23px,4vw,30px);margin:0 0 8px;color:#172b3b;letter-spacing:-.5px}.intro{margin:0;color:var(--muted);line-height:1.6;font-size:14px}
.meta{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px;margin:22px 0}.meta div{background:#f3f8f7;border:1px solid #e1ece9;border-radius:13px;padding:11px}.meta small{display:block;color:#71858c;font-size:11px;margin-bottom:3px}.meta strong{font-size:13px;overflow-wrap:anywhere}
.progress{margin:24px 0}.progress-meta{display:flex;justify-content:space-between;color:var(--muted);font-size:12px;margin-bottom:9px}.progress-meta b{color:var(--green)}.track{height:7px;background:#edf2ee;border-radius:20px;overflow:hidden}.fill{height:100%;width:0;background:linear-gradient(90deg,#2c8054,#8bc99f);transition:width .2s}
.question{min-height:250px}.question h2{font-size:clamp(19px,3vw,23px);line-height:1.4;color:#20392c;margin:12px 0 20px}
.choices{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.choice{display:flex;align-items:center;gap:11px;min-height:58px;padding:13px;border:1px solid var(--line);border-radius:13px;background:#fbfdfb;cursor:pointer;line-height:1.4;font-size:14px}.choice:has(input:checked){border-color:#65aa7c;background:#edf7ef;box-shadow:0 0 0 2px #26734d12}.choice input{accent-color:#28774d;width:18px;height:18px;flex:0 0 18px}
.nav{display:flex;justify-content:space-between;gap:12px;margin-top:24px;padding-top:20px;border-top:1px solid #edf1ed}.btn{min-height:46px;border:0;border-radius:12px;padding:12px 19px;background:#287d54;color:#fff;font:inherit;font-weight:750;cursor:pointer}.btn:disabled{opacity:.42;cursor:not-allowed}.back{border:1px solid var(--line);border-radius:12px;background:#fff;color:#52645a;padding:11px 16px;font-weight:650;cursor:pointer}.status{padding:12px 14px;border-radius:11px;background:#f2f7f3;margin-top:17px;color:#64766a;font-size:12px;line-height:1.5}.status.error{background:#fff1ef;color:#963e35}
.privacy{margin-top:22px;padding:13px;border:1px solid #e5eee6;border-radius:12px;background:#f8fbf8;color:#718078;font-size:11px;line-height:1.55}
@media(max-width:560px){body{padding:8px}.card{margin:8px auto;border-radius:17px;padding:21px 17px}.choices{grid-template-columns:1fr}.meta{grid-template-columns:1fr}.question{min-height:220px}}
</style></head><body>
<main class="card">
 <p class="kicker">Демонстрационная методика</p><h1 id="title">Социально-психологический климат</h1>
 <p class="intro">Оценка ощущений поддержки, доверия, принятия и комфорта в коллективе. Выберите один ответ для каждого утверждения.</p>
 <div class="meta"><div><small>Класс</small><strong id="className">—</strong></div><div><small>Участник</small><strong id="studentName">—</strong></div><div><small>Тестирование</small><strong id="testTitle">—</strong></div></div>
 <div class="progress"><div class="progress-meta"><span id="stepLabel">Загрузка…</span><b id="percent">0%</b></div><div class="track"><div class="fill" id="fill"></div></div></div>
 <section class="question"><p class="kicker" id="number">Утверждение</p><h2 id="question">Загружаем методику…</h2><div class="choices" id="choices"></div></section>
 <div class="nav"><button class="back" id="back" type="button" hidden>Назад</button><button class="btn" id="next" type="button" disabled>Далее</button></div>
 <div class="privacy">Ответы используются только для демонстрации работы методики в личном кабинете. Результат не является диагнозом и не заменяет профессиональную оценку психолога.</div>
 <div class="status" id="status" role="status" aria-live="polite"></div>
</main>
<script>
(()=>{'use strict';
const token=new URLSearchParams(location.search).get('token')||'',api='../api/store-demo.php';
const $=id=>document.getElementById(id);let method=null,test=null,index=0,answers={};
async function req(url,options={}){const r=await fetch(url,{credentials:'same-origin',cache:'no-store',...options});const d=await r.json();if(!r.ok||!d.ok)throw Error(d.error||'Ошибка запроса');return d}
function render(){const q=method.questions[index];$('number').textContent='Утверждение '+(index+1);$('question').textContent=q.text;$('stepLabel').textContent='Вопрос '+(index+1)+' из '+method.questions.length;const pct=Math.round((index+1)/method.questions.length*100);$('percent').textContent=pct+'%';$('fill').style.width=pct+'%';$('back').hidden=index===0;$('next').textContent=index===method.questions.length-1?'Завершить тестирование':'Далее';$('next').disabled=answers[q.id]===undefined;const wrap=$('choices');wrap.replaceChildren();Object.entries(method.scale||{}).forEach(([value,label])=>{const l=document.createElement('label');l.className='choice';const input=document.createElement('input');input.type='radio';input.name=q.id;input.value=value;input.checked=String(answers[q.id])===String(value);input.addEventListener('change',()=>{answers[q.id]=value;$('next').disabled=false;});l.append(input,document.createTextNode(label));wrap.append(l);});}
async function init(){if(!token)throw Error('Ссылка на тестирование не найдена.');const d=await req(api+'?action=method&token='+encodeURIComponent(token));method=d.method;test=d.test;$('title').textContent=method.title;$('className').textContent=test.class_name;$('studentName').textContent=test.student_name;$('testTitle').textContent=test.test_title;render();}
$('back').onclick=()=>{if(index>0){index--;render();}};
$('next').onclick=async()=>{if(answers[method.questions[index].id]===undefined)return;if(index<method.questions.length-1){index++;render();return;}if(!confirm('Завершить тестирование и сохранить ответы?'))return;$('next').disabled=true;$('next').textContent='Сохраняем…';try{await req(api,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'submit',token,answers})});location.replace('/psyspace/store/');}catch(e){$('status').textContent=e.message;$('status').classList.add('error');$('next').disabled=false;$('next').textContent='Повторить отправку';}};
init().catch(e=>{$('question').textContent='Не удалось открыть тестирование';$('status').textContent=e.message;$('status').classList.add('error');$('next').disabled=true;});
})();
</script></body></html>