'use strict';
// Entirely fictional fixtures. No school sessions, endpoints or storage.
const $=id=>document.getElementById(id);
let teacher=false,end=0,historyD=[],month=0,filter='all';
const classes=['3 «А»','5 «Б»','7 «А»','8 «Б»','10 «А»'];
const people=['Алиса Леснова','Марк Берегов','Полина Крылова','Тимур Орлов','Мира Веснина','Лев Волков','Вера Зорина','Олег Быстров','Софья Кленова','Денис Серов','Дарья Луговая','Глеб Холмов','Яна Тихая','Роман Соколов','Ирина Полевая','Антон Белкин','Арина Мирная','Семён Соснов','Ева Круглова','Кирилл Озеров'];
const names=classes.map((_,c)=>people.map((p,i)=>p.split(' ')[0]+' '+people[(i+2*c)%20].split(' ')[1]));
const methods=['Социально-психологический климат','Социометрия','Матрицы Равена'];
const today=new Date(),date=n=>new Date(today.getFullYear(),today.getMonth(),today.getDate()+n).toLocaleDateString('ru-RU');
const button=(id,t)=>'<button class="read" data-go="'+id+'">'+t+'</button>';
const tile=(id,t,p='')=>'<button class="mini" data-go="'+id+'"><strong>'+t+'</strong><p>'+p+'</p></button>';
const grid=(...items)=>'<div class="gridD">'+items.join('')+'</div>';
const line=(t,v)=>'<div class="line"><span>'+t+'</span>'+v+'</div>';
const pill=t=>'<span class="pill">'+t+'</span>';
const blocked=t=>line(t,'<button class="blocked" disabled>В демодоступе недоступно</button>');
const h=t=>'<h2>'+t+'</h2>';
const ids=()=>teacher?[2]:classes.map((_,i)=>i);
const consultations=c=>[0,1,2].map((n)=>({title:['Адаптация в коллективе','Учебная мотивация','Взаимодействие в классе'][n],person:n===2?'Классный руководитель':names[c][n+1],day:date(-n*3-c-1)}));
const schedule=c=>[ [0,'09:30','Классный час'],[0,'13:00','Консультация'],[2,'11:00','Групповое занятие'],[5,'12:30','Психодиагностика'] ].map(([d,time,title],i)=>({d:d+(c===2?0:c+1),time,title,c,i}));
const appointments=()=>ids().flatMap(schedule);
const teacherSections=['top','students','class','student','diagnostics','consult','journal','requests','visit','calendar','event','library','resources','resource','week','activity','emergency','request','planDay'];
const actions={students:'Учащиеся',diagnostics:'Психодиагностика',consult:'Консультации',prevention:'Сопровождение',calendar:'Календарь',trust:'Ящик доверия',library:'Методическая библиотека',analytics:'Отчёты и аналитика',week:'Неделя психологии',emergency:'Экстренная помощь'};
const score=(c,i,m)=>m===0?4+(i*3+c)%5:m===1?((i+c)%4)+1:23+(i*7+c)%26;
const testLink=(c,m)=>tile('result:'+c+':'+m,methods[m],classes[c]+' · '+date(-2-m-c)+' · 20 участников');
const resources=[['Знакомство в парах','Упражнение · 10 минут','Разделите класс на пары. За две минуты каждый рассказывает о любимом занятии. Затем участники с согласия партнёра представляют друг друга группе.'],['Круг поддержки','Практика · 15 минут','Участники по очереди называют поступок одноклассника, который помог им на этой неделе. Можно пропустить ход.'],['Памятка для педагога','Адаптация в классе','Заранее обозначьте план урока, дайте возможность выбрать напарника и обсудите впечатления после занятия.']];
const letters=[['Как познакомиться с классом?','Я недавно перешла в школу. На переменах все уже общаются группами. Как мне найти друзей?','Новое'],['Много заданий','Боюсь не успеть подготовиться к контрольным. Можно обсудить план на неделю?','В работе'],['Спасибо за встречу','После беседы стало легче выступать перед классом. Спасибо!','Закрыто']];
function report(){
 const chosen=classes.map((_,i)=>i).filter(i=>filter==='all'||filter===String(i)||filter===['junior','middle','middle','middle','senior'][i]);
 const count=chosen.length,vals=chosen.flatMap(c=>names[c].map((_,i)=>score(c,i,0))),pct=Math.round(100*vals.filter(x=>x>=6).length/vals.length);
 return h(actions.analytics)+'<label>Обзор &nbsp;<select id="scope">'+[['all','Вся школа'],['junior','Начальная школа'],['middle','Средняя школа'],['senior','Старшая школа'],...classes.map((v,i)=>[String(i),v])].map(([k,v])=>'<option value="'+k+'" '+(filter===k?'selected':'')+'>'+v+'</option>').join('')+'</select></label>'+
 grid(...[['Учащиеся',count*20],['Завершённые тестирования',count*3],['Консультации',count*3],['Сопровождение',count*2],['Экстренные случаи',chosen.includes(2)?1:0],['События в календаре',count*4]].map(([t,n])=>'<div class="mini">'+t+'<div class="statD">'+n+'</div></div>'))+
 grid(...[['Климат класса',pct,'Доля ответивших с результатом от 6 из 8'],['Участие в диагностике',100,'Все ученики прошли три методики'],['На сопровождении',10,'Доля учащихся с открытыми карточками']].map(([title,n,t])=>'<div class="mini"><strong>'+title+'</strong><div class="donut" style="background:conic-gradient(#298360 '+n+'%,#e1eeec 0)"><b>'+n+'%</b></div>'+t+'</div>'))+
 chosen.map(c=>line(classes[c],button('tests:'+c,'Результаты класса'))).join('')+blocked('Выгрузить отчёт');
}
function calendar(){
 const d=new Date(today.getFullYear(),today.getMonth()+month,1),offset=(d.getDay()+6)%7;
 let str=h('Календарь')+line('<button class="read" id="earlier">‹</button> '+d.toLocaleDateString('ru-RU',{month:'long',year:'numeric'}),'<button class="read" id="later">›</button>')+'<div class="daysD">'+['Пн','Вт','Ср','Чт','Пт','Сб','Вс'].map(x=>'<b>'+x+'</b>').join('')+'<span></span>'.repeat(offset);
 for(let i=1;i<=new Date(d.getFullYear(),d.getMonth()+1,0).getDate();i++){
  const n=Math.round((new Date(d.getFullYear(),d.getMonth(),i)-new Date(today.getFullYear(),today.getMonth(),today.getDate()))/86400000);
  str+='<button class="'+(n===0?'now':appointments().some(e=>e.d===n)?'mark':'')+'" data-go="planDay:'+n+'">'+i+'</button>';
 }
 return str+'</div>'+agenda(0)+blocked('Добавить событие');
}
function agenda(n){
 const events=appointments().filter(e=>e.d===n);
 return '<h3>'+date(n)+'</h3>'+(events.map(e=>line(e.time+' · '+classes[e.c],button('event:'+e.c+':'+e.i,e.title))).join('')||'<p>На этот день событий нет.</p>');
}
function page(key){
 const [k,x,y,z]=key.split(':'),c=Number(x),i=Number(y),m=Number(z);
 if(teacher&&(!teacherSections.includes(k)||(['class','student','visit','event'].includes(k)&&c!==2)))return '';
 switch(k){
 case 'analytics':return report();
 case 'students':return h(teacher?'Мой класс':'Мои классы')+grid(...ids().map(j=>tile('class:'+j,classes[j],'20 учащихся')))+blocked('Добавить учащегося');
 case 'class':return h(classes[c])+names[c].map((v,n)=>line((n+1)+'. '+v,button('student:'+c+':'+n,'Карточка'))).join('');
 case 'student':return h(names[c][i])+pill(classes[c])+(teacher?blocked('Запросить консультацию'):grid(...methods.map((v,n)=>tile('detail:'+c+':'+i+':'+n,v,'Результат · '+score(c,i,n))))+ (i<2?button('case:'+c+':'+i,'Перейти к сопровождению'):'')+blocked('Изменить карточку'));
 case 'diagnostics':return h(actions[k])+(teacher?grid(tile('request','Запросить тестирование'),tile('requests','Мои заявки')):grid(tile('create','Создать тестирование'),tile('front','Провести фронтальное тестирование'),tile('tests','Результаты тестирований','15 завершённых тестирований'),tile('current','Активные тестирования')) );
 case 'create':case 'front':case 'request':return h(k==='request'?'Запросить тестирование':k==='front'?'Фронтальное тестирование':'Создать тестирование')+grid(...methods.map((v,n)=>tile('resource:'+(n+3),v,'Описание методики')))+blocked(k==='request'?'Отправить заявку':'Создать тестирование и QR-код');
 case 'current':return h('Активные тестирования')+line('7 «А» · Социометрия',pill('12 из 20 подключились'))+blocked('Показать QR-код')+blocked('Скопировать ссылку')+blocked('Завершить тестирование');
 case 'tests':return h('Результаты тестирований')+grid(...(x===undefined?ids():[c]).flatMap(j=>methods.map((_,n)=>testLink(j,n))));
 case 'result':return h(methods[i])+pill(classes[c]+' · 20 из 20')+grid(tile('summary:'+c+':'+i,'Анализ класса'),tile('roster:'+c+':'+i,'Индивидуальные результаты'),...(i===1?[tile('graph:'+c,'Социограмма')]:[]))+blocked('Скачать результаты');
 case 'roster':return h(methods[i])+names[c].map((v,n)=>line(v,button('detail:'+c+':'+n+':'+i,score(c,n,i)+' · Подробнее'))).join('');
 case 'summary':return h('Анализ класса · '+classes[c])+'<p>'+methods[i]+'</p>'+line('Среднее значение',pill((names[c].reduce((v,_,n)=>v+score(c,n,i),0)/20).toFixed(1)))+'<p>'+['Обсудить в классе, какие совместные задания помогают включаться в работу всем участникам.','В группе видны взаимные выборы. Для следующего занятия предусмотрена смена состава пар.','Показаны баллы за серии B–E. Возрастные нормы в демонстрации не применяются.'][i]+'</p>'+button('roster:'+c+':'+i,'Посмотреть по ученикам');
 case 'detail':return h(names[c][i])+'<p>'+classes[c]+' · '+methods[m]+'</p>'+line(['Положительные ответы','Полученные выборы','Решённые задания'][m],pill(score(c,i,m)+[' из 8','',' из 48'][m]))+(m===1?'<p>Выбрали этого ученика</p>'+Array.from({length:score(c,i,1)},(_,n)=>line(names[c][(i+1+n)%20],pill('Выбор'))).join(''):Array.from({length:m===0?8:4},(_,n)=>line(m===0?'Вопрос '+(n+1):'Серия '+'BCDE'[n],pill(m===0?(n<score(c,i,m)?'Да':'Нет'):Math.floor((score(c,i,m)+n)/4)+' из 12'))).join(''));
 case 'graph':return h('Социограмма · '+classes[c])+graph(c);
 case 'consult':return h(actions[k])+grid(tile('journal','Журнал консультаций'),tile('requests','Мои заявки'),...teacher?[]:[tile('inbox','Заявки на консультацию')])+blocked(teacher?'Запросить консультацию':'Запланировать консультацию');
 case 'journal':return h('Журнал консультаций')+ids().flatMap(j=>consultations(j).map((v,n)=>line(v.day+' · '+classes[j]+' · '+v.person,button('visit:'+j+':'+n,v.title)))).join('');
 case 'visit':{const v=consultations(c)[i];return h(v.title)+line(v.person,pill(v.day))+'<p>Итог встречи · договорились провести повторную беседу через две недели.</p>'+blocked('Изменить запись')}
 case 'inbox':case 'requests':return h(k==='requests'?'Мои заявки':'Входящие заявки')+line('7 «А» · Тестирование климата',pill('На рассмотрении'))+line('7 «А» · Консультация',pill('Согласовано'))+blocked(teacher?'Отправить заявку':'Подтвердить заявку');
 case 'prevention':return h('Сопровождение')+grid(tile('support:0','Сопровождение учащихся с ОВЗ'),tile('support:1','Индивидуальное сопровождение'),tile('archive','История сопровождений'))+blocked('Создать карточку');
 case 'archive':return h('История сопровождений')+line('Адаптация · 5 «Б» · '+date(-28),pill('Закрыто'));
 case 'support':return h(c?'Индивидуальное сопровождение':'Сопровождение учащихся с ОВЗ')+ids().map(j=>line(classes[j]+' · '+names[j][c],button('case:'+j+':'+c,'В работе'))).join('');
 case 'case':return h(names[c][i])+pill('В работе')+line('Наблюдения','Адаптация к новому расписанию')+line('Безопасность','Определён взрослый для обращения за помощью')+line('Оказанная помощь','Индивидуальная встреча')+line('Контакт','Классный руководитель')+'<h3>История сопровождения</h3>'+line(date(-14),'Открыта карточка')+line(date(-5),'Согласован план встреч')+blocked('Добавить запись')+blocked('Закрыть сопровождение');
 case 'calendar':return calendar();
 case 'planDay':return h('Расписание')+agenda(c)+blocked('Запланировать событие');
 case 'event':{const e=schedule(c)[i];return h(e.title)+line(classes[c],pill(date(e.d)+' · '+e.time))+'<p>Место проведения · кабинет 204</p>'+blocked('Изменить событие')}
 case 'trust':return h('Ящик доверия')+grid(tile('letters:0','Входящие','2 обращения'),tile('letters:1','История','1 обращение'))+blocked('Создать QR-код');
 case 'letters':return h(c?'История':'Входящие')+letters.map(([t,_,status],n)=>(n===2)===!!c?line(button('letter:'+n,t),pill(status)):'').join('');
 case 'letter':return h(letters[c][0])+pill('Анонимно · '+letters[c][2])+'<p>'+letters[c][1]+'</p>'+(c===1?'<p><b>Психолог</b> · Давайте начнём с расписания ближайших контрольных и выделим время на отдых.</p>':'')+blocked('Ответить на обращение');
 case 'library':return h(actions[k])+grid(tile('resources:0','Диагностические материалы'),tile('resources:1','Практики и упражнения'),tile('resources:2','Методические материалы'));
 case 'resources':return h('Материалы')+grid(...(c===0?methods.map((v,n)=>tile('resource:'+(n+3),v)):c===1?resources.slice(0,2).map(([v,p],n)=>tile('resource:'+n,v,p)):[tile('resource:2',resources[2][0])]));
 case 'resource':return c<3?h(resources[c][0])+pill(resources[c][1])+'<p>'+resources[c][2]+'</p>':h(methods[c-3])+'<p>'+['Восемь вопросов о взаимоотношениях и поддержке в классе.','Исследование выборов в коллективе и взаимных связей между участниками.','Задания на поиск закономерностей в последовательностях фигур.'][c-3]+'</p>'+blocked(teacher?'Запросить тестирование':'Запустить тестирование');
 case 'week':return h('Неделя психологии')+grid(...['Знакомство','Командная работа','Эмоции','Поддержка','Итоги'].map((v,n)=>tile('activity:'+n,['Понедельник','Вторник','Среда','Четверг','Пятница'][n],v)))+line('Участники',pill('5 классов · 100 учеников'))+blocked('Сформировать постер');
 case 'activity':return h(['Знакомство','Командная работа','Эмоции','Поддержка','Итоги'][c])+'<p>'+['Беседа в парах и представление одноклассника.','Создание общего плаката класса.','Обсуждение способов справляться с волнением.','Круг благодарности в малых группах.','Выставка работ и обратная связь.'][c]+'</p>'+blocked('Изменить программу');
 case 'emergency':return h(actions[k])+blocked('Вызвать психолога')+(teacher?'':line('История случаев · 7 «А»',button('incident','Закрыт')));
 case 'incident':return h('История случая')+line('Обращение','Конфликт на перемене')+line('Время реакции','1 мин 24 сек')+line('Итог','Проведена беседа, согласована встреча')+blocked('Изменить статус');
 }
 return '';
}
function graph(c){
 const pts=names[c].map((_,i)=>[260+211*Math.cos(i*Math.PI/10),235+207*Math.sin(i*Math.PI/10)]);
 let edges='',nodes='';
 pts.forEach(([x,y],i)=>{
  for(let n=1;n<=score(c,i,1);n++){
   const [u,v]=pts[(i+n)%20];edges+='<path d="M'+u+' '+v+' Q260 235 '+x+' '+y+'" fill="none" stroke="#77a89a" opacity=".55"/>';
  }
  nodes+='<circle cx="'+x+'" cy="'+y+'" r="16" fill="#287d54"/><text x="'+x+'" y="'+(y+5)+'" text-anchor="middle" fill="white">'+(i+1)+'</text>';
 });
 return '<svg viewBox="0 0 520 470" width="520">'+edges+nodes+'</svg>'+names[c].map((n,i)=>line((i+1)+'. '+n,button('detail:'+c+':'+i+':1','Выборы'))).join('');
}
function render(){
 const k=historyD[historyD.length-1]||'top';
 $('dash').hidden=k!=='top';$('work').hidden=k==='top';
 document.querySelectorAll('.nav button').forEach(b=>b.classList.toggle('active',b.dataset.go===(historyD[0]||'top').split(':')[0]));
 $('view').innerHTML=k==='top'?'':page(k);window.scrollTo(0,0);
}
function exitDemo(msg=''){
 end=0;teacher=false;historyD=[];$('view').replaceChildren();$('cabinet').hidden=true;$('loginBox').hidden=false;$('loginBox').reset();$('error').textContent=msg;
}
$('loginBox').onsubmit=e=>{
 e.preventDefault();const user=$('login').value.trim(),pass=$('pass').value;
 if(!(user==='psycholog'&&pass==='DemoP15'||user==='teacher'&&pass==='DemoT15')){$('error').textContent='Проверьте демологин и пароль выбранной роли.';return}
 teacher=user==='teacher';end=Date.now()+900000;filter='all';month=0;$('pass').value='';$('loginBox').hidden=true;$('cabinet').hidden=false;
 $('who').innerHTML=teacher?'Ирина Берёзова<small>Классный руководитель · 7 «А»</small>':'Анна Луговая<small>Педагог-психолог</small>';
 document.querySelectorAll('#cabinet [data-go]').forEach(b=>b.hidden=teacher&&!teacherSections.includes(b.dataset.go.split(':')[0]));
 $('todayDemo').innerHTML=grid('<div class="board">'+h('Сегодня в работе')+agenda(0)+'</div>','<div class="board">'+h('Календарь')+agenda(2)+button('calendar','Всё расписание')+'</div>');
 tick();render();
};
function tick(){if(!end)return;const t=Math.ceil((end-Date.now())/1000);if(t<=0)return exitDemo('Время просмотра истекло. Можно войти снова.');$('timer').textContent='Осталось '+Math.floor(t/60)+':'+String(t%60).padStart(2,'0')}
setInterval(tick,1000);document.addEventListener('visibilitychange',tick);
$('leave').onclick=()=>exitDemo();
$('prev').onclick=()=>{historyD.pop();render()};
$('root').onclick=()=>{historyD=historyD.slice(0,1);render()};
$('cabinet').addEventListener('click',e=>{
 tick();if(!end)return;
 if(['earlier','later'].includes(e.target.id)){month+=e.target.id==='later'?1:-1;render();return}
 const b=e.target.closest('[data-go]');if(!b||b.hidden)return;
 if(b.closest('nav')||b.closest('#dash')){historyD=[];month=0;}
 if(b.dataset.go!=='top')historyD.push(b.dataset.go);render();
});
$('view').onchange=e=>{if(e.target.id==='scope'){filter=e.target.value;render()}};
document.addEventListener('keydown',e=>{if(e.target.matches('.tile')&&['Enter',' '].includes(e.key)){e.preventDefault();e.target.click()}});
