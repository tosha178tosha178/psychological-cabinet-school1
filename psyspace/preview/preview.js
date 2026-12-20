'use strict';
// Entirely fictional fixtures. No school sessions or endpoints. Only fictional role and expiry in tab storage.
const $=id=>document.getElementById(id);
let teacher=false,end=0,historyD=[],month=0,filter='all';
const classes=['3 «А»','5 «Б»','7 «А»','8 «Б»','10 «А»'];
const people=['Алиса Леснова','Марк Берегов','Полина Крылова','Тимур Орлов','Мира Веснина','Лев Волков','Вера Зорина','Олег Быстров','Софья Кленова','Денис Серов','Дарья Луговая','Глеб Холмов','Яна Тихая','Роман Соколов','Ирина Полевая','Антон Белкин','Арина Мирная','Семён Соснов','Ева Круглова','Кирилл Озеров'];
const names=classes.map((_,c)=>people.map((p,i)=>p.split(' ')[0]+' '+people[(i+2*c)%20].split(' ')[1]));
const methods=['Социально-психологический климат','Социометрия','Матрицы Равена'];
const today=new Date(),date=n=>new Date(today.getFullYear(),today.getMonth(),today.getDate()+n).toLocaleDateString('ru-RU');
const button=(id,t)=>'<button class="read" data-go="'+id+'">'+t+'</button>';
const diagnosticViews=["<div class=\"classes-grid direction-entry-grid consultations-orbit-cards\" id=\"diagnosticsLanding\">\n          <button class=\"class-card front-test-launch-card\" data-go=\"front\" type=\"button\"><span class=\"class-card-icon\" aria-hidden=\"true\"><svg viewBox=\"0 0 24 24\" width=\"21\" height=\"21\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><rect x=\"6\" y=\"4\" width=\"12\" height=\"18\" rx=\"2\"/><path d=\"M9 4.5V3a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v1.5\"/><path d=\"M9 10h6M9 14h6M9 18h3\"/></svg></span><strong>Провести фронтальное тестирование</strong><span>Объединить несколько методик в один запуск с единым PIN-кодом</span><span class=\"front-test-launch-badge\">Единый запуск</span><span class=\"class-card-arrow\">↗</span></button>\n          <button class=\"class-card create-testing-card\" data-go=\"create\" type=\"button\"><span class=\"class-card-icon\">＋</span><strong>Создать тестирование</strong><span>Выберите методику и перейдите к подготовке нового тестирования</span><span class=\"class-card-arrow\">↗</span></button>\n          \n          <button class=\"class-card\" data-go=\"tests\" type=\"button\"><span class=\"class-card-icon\">📊</span><strong>Результаты тестирований</strong><span>Открыть результаты проведённых тестирований по классам</span><span class=\"class-card-arrow\">↗</span></button>\n          <button class=\"class-card testing-requests-inbox-launch\" data-go=\"requests\" type=\"button\"><span class=\"class-card-icon\">📨</span><strong>Заявки на тестирование</strong><span>Просмотр поступивших запросов и принятие решения психологической службой</span><span class=\"class-card-arrow\">↗</span></button>\n        </div>","<div class=\"classes-grid direction-entry-grid consultations-orbit-cards\" id=\"diagnosticsLanding\">\n          \n          \n          <button class=\"class-card testing-request-launch\" data-go=\"request\" type=\"button\"><span class=\"class-card-icon\" aria-hidden=\"true\">🧠</span><strong>Запросить тестирование</strong><span>Предложить психологам провести выбранную методику для вашего класса в удобное время</span><span class=\"class-card-arrow\">↗</span></button>\n          \n          <button class=\"class-card testing-requests-inbox-launch\" data-go=\"requests\" type=\"button\"><span class=\"class-card-icon\">📨</span><strong>Мои заявки</strong><span>Запросы на тестирование вашего класса</span><span class=\"class-card-arrow\">↗</span></button>\n        </div>"];
const supportFolders=[["ovz","Сопровождение учащихся с ОВЗ","Организация психолого-педагогического сопровождения учащихся с ОВЗ","<svg viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"9\"/><circle cx=\"12\" cy=\"7.5\" r=\"1.5\"/><path d=\"M12 10v5m-3.5-2.5L12 15l3.5-2.5M9 19l3-4 3 4\"/></svg>"],["individual","Индивидуальное сопровождение","Работа с действующими случаями индивидуального сопровождения учащихся","<svg viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M7 3.8h7l4 4V20a1.5 1.5 0 0 1-1.5 1.5h-9A1.5 1.5 0 0 1 6 20V5.3A1.5 1.5 0 0 1 7.5 3.8Z\"/><path d=\"M14 4v4h4M9 13h6m-6 3h3\"/><path d=\"M16.8 12.2c-.9-1.1-2.7-.5-2.7.8 0 1.4 2.7 2.8 2.7 2.8s2.7-1.4 2.7-2.8c0-1.3-1.8-1.9-2.7-.8Z\"/></svg>"]];
const sectionsD={students:'Списки учащихся и карточки по классам',diagnostics:'Методики и результаты диагностической работы',consult:'Журнал консультаций и заявки',prevention:'Направления работы и история сопровождения',trust:'Анонимные обращения и история переписки',library:'Методики, практики и материалы для работы',calendar:'Расписание консультаций, занятий и мероприятий',analytics:'Обзор работы психологической службы',week:'Программа мероприятий и итоги недели',emergency:'Карточки ситуаций и история обращений'};
const iconsD={journal:'📘',requests:'📨',inbox:'📥',letters:'✉',class:'📁',tests:'📊',roster:'👥',summary:'📊',graph:'◎',resources:'📚',activity:'🗓',resource:'📖',current:'◷',archive:'🗂',result:'📋'};
function tile(key,title,desc='',icon=''){
 return '<button class="class-card" data-go="'+key+'"><span class="class-card-icon">'+(icon||iconsD[key.split(':')[0]]||'📋')+'</span><strong>'+title+'</strong>'+(desc?'<span>'+desc+'</span>':'')+'<span class="class-card-arrow">↗</span></button>';
}
function corrections(){
 return '<div class="omw-cards">'+supportFolders.map(([kind,title,desc,icon],i)=>'<button class="omw-folder-card '+kind+'" data-go="support:'+i+'"><span class="omw-folder-icon-wrap">'+icon+'</span><strong>'+title+'</strong><p>'+desc+'</p><span class="omw-folder-arrow">↗</span></button>').join('')+'</div>';
}
let selectedD=0,taskD=0;
const dayD=n=>new Date(today.getFullYear(),today.getMonth(),today.getDate()+n);
const prettyD=n=>dayD(n).toLocaleDateString('ru-RU',{weekday:'long',day:'numeric',month:'long'});
function widgets(){
 const start=selectedD-(dayD(selectedD).getDay()+6)%7,short=n=>dayD(n).toLocaleDateString('ru-RU',{day:'numeric',month:'short'});
 $('calendar-week-label').textContent=short(start)+' — '+short(start+6);
 const events=appointments(),at=n=>events.filter(e=>e.d===n);
 $('calendar-week-days').innerHTML=Array.from({length:7},(_,i)=>{
 const n=start+i;
 return '<button data-day="'+n+'" aria-label="'+prettyD(n)+'" class="'+(n===0?'today ':'')+(n===selectedD?'selected ':'')+(at(n).length?'has-events':'')+'">'+dayD(n).getDate()+'</button>';
 }).join('');
 const rows=at(selectedD).map(e=>'<div class="agenda-row" data-go="event:'+e.c+':'+e.i+'"><i class="dot'+(e.i===1?' blue':'')+'"></i><span>'+e.time+' · '+e.title+' · '+classes[e.c]+'</span></div>').join('');
 $('calendar-day-agenda').innerHTML='<div class="agenda-row" style="font-weight:700">'+prettyD(selectedD)+'</div>'+(rows||'<div class="agenda-row">На выбранную дату записей нет.</div>');
 $('htw-date-label').textContent=prettyD(taskD);
 const personal=taskD===0?['Подготовить материалы для 7 «А»','Согласовать расписание встреч']:[];
 $('htw-widget-list').innerHTML=personal.map((t,i)=>'<div class="task"><button disabled aria-label="В демодоступе недоступно" class="htw-check'+(i?' done':'')+'">'+(i?'✓':'')+'</button><span class="htw-task-title'+(i?' done':'')+'">'+t+'</span></div>').join('')+at(taskD).map(e=>'<div class="task htw-calendar-task" data-go="event:'+e.c+':'+e.i+'"><span class="htw-task-title">'+e.time+' · '+e.title+' · '+classes[e.c]+'</span></div>').join('')||'<div class="htw-empty">На эту дату задач пока нет.</div>';
 $('home-kpi-panel').hidden=teacher;
 document.querySelectorAll('[data-kpi]').forEach(n=>n.textContent=({support:10,diagnostics:15,events:20,trust:1,consultations:15,emergency:1})[n.dataset.kpi]);
}
$('calendar-week-days').onclick=e=>{if(e.target.dataset.day!==undefined){selectedD=Number(e.target.dataset.day);widgets()}};
$('calendar-prev').onclick=()=>{selectedD-=7;widgets()};
$('calendar-next').onclick=()=>{selectedD+=7;widgets()};
$('htw-prev').onclick=()=>{taskD--;widgets()};
$('htw-next').onclick=()=>{taskD++;widgets()};
$('htw-today').onclick=()=>{taskD=0;widgets()};
for(const id of ['htw-open','htw-manage','htw-add'])$(id).onclick=()=>{historyD=['tasks'];render()};
const grid=(...items)=>'<div class="consultations-orbit-cards gridD">'+items.join('')+'</div>';
const line=(t,v)=>'<div class="line"><span>'+t+'</span>'+v+'</div>';
const pill=t=>'<span class="pill">'+t+'</span>';
const blocked=t=>line(t,'<button class="blocked" disabled>В демодоступе недоступно</button>');
const h=t=>'<h2>'+t+'</h2>';
const ids=()=>teacher?[2]:classes.map((_,i)=>i);
const consultations=c=>[0,1,2].map((n)=>({title:['Адаптация в коллективе','Учебная мотивация','Взаимодействие в классе'][n],person:n===2?'Классный руководитель':names[c][n+1],day:date(-n*3-c-1)}));
const schedule=c=>[ [0,'09:30','Классный час'],[0,'13:00','Консультация'],[2,'11:00','Групповое занятие'],[5,'12:30','Психодиагностика'] ].map(([d,time,title],i)=>({d:d+(c===2?0:c+1),time,title,c,i}));
const appointments=()=>ids().flatMap(schedule);
const teacherSections=['settings','tasks','top','students','level','class','studentRoster','diagnostics','consult','journal','requests','visit','calendar','event','library','resources','resource','week','activity','emergency','request','planDay'];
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
 let str=h('Календарь')+'<div class="psy-calendar-shell"><div class="psy-calendar-toolbar"><div class="psy-calendar-month-controls"><button class="read" id="earlier">‹</button><h3>'+d.toLocaleDateString('ru-RU',{month:'long',year:'numeric'})+'</h3><button class="read" id="later">›</button></div><button class="read" id="calNow">Сегодня</button></div><div class="psy-calendar-grid-wrap"><div class="psy-calendar-weekdays">'+['Пн','Вт','Ср','Чт','Пт','Сб','Вс'].map(x=>'<span>'+x+'</span>').join('')+'</div><div class="psy-calendar-grid">'+'<span></span>'.repeat(offset);
 for(let i=1;i<=new Date(d.getFullYear(),d.getMonth()+1,0).getDate();i++){
  const n=Math.round((new Date(d.getFullYear(),d.getMonth(),i)-new Date(today.getFullYear(),today.getMonth(),today.getDate()))/86400000);
  const items=appointments().filter(e=>e.d===n);
  str+='<button class="psy-calendar-day '+(n===0?'is-today ':n<0?'is-past ':'')+((i+offset-1)%7>4?'weekend ':'')+(items.length?'has-events':'')+'" data-go="planDay:'+n+'"><span class="psy-calendar-day-number">'+i+'</span><span class="psy-calendar-day-dots">'+items.map(e=>'<i class="psy-calendar-dot '+(e.i===1?'consult':'')+'"></i>').join('')+'</span></button>';
 }
 return str+'</div></div><div class="psy-calendar-day-panel">'+agenda(month===0?0:Math.round((d-new Date(today.getFullYear(),today.getMonth(),today.getDate()))/86400000))+'</div></div>'+blocked('Добавить событие');
}
function agenda(n){
 const events=appointments().filter(e=>e.d===n);
 return '<h3>'+date(n)+'</h3>'+(events.map(e=>line(e.time+' · '+classes[e.c],button('event:'+e.c+':'+e.i,e.title))).join('')||'<p>На этот день событий нет.</p>');
}
const studentLevels=[['Начальная школа','1–4 классы','🌱'],['Средняя школа','5–9 классы','📚'],['Старшая школа','10–11 классы','🎓']];
const studentLevel=j=>j===0?0:j===4?2:1;
function studentFolder(key,title,desc,icon,search=''){return '<button type="button" class="osw-class-card" data-go="'+key+'" data-student-search="'+title+' '+search+'"><span class="osw-folder-icon">'+icon+'</span><span><strong>'+title+'</strong><small>'+desc+'</small></span></button>'}
function studentRows(c,support){return names[c].map((v,n)=>{if(support&&n>=2)return '';const tag=teacher?'div':'button';return '<'+tag+' class="osw-roster-row '+(n%2?'is-boy':'is-girl')+'" data-student-search="'+v+'" '+(teacher?'':'data-go="'+(support?'case':'student')+':'+c+':'+n+'"')+'><span class="osw-roster-number">'+(n+1)+'</span><span class="osw-gender-icon">'+(n%2?'♂':'♀')+'</span><span class="osw-roster-name">'+v+'</span><span class="osw-roster-gender">'+(n%2?'Мужской':'Женский')+'</span></'+tag+'>'}).join('')}
function studentShell(title,content,rows=false,extra=''){const key=historyD[historyD.length-1]||'students',parts=key.split(':'),scope=parts[0]==='level'?ids().filter(j=>studentLevel(j)===Number(parts[1])):parts.length>1?[Number(parts[1])]:ids();return '<div class="osw-statbar">'+[[scope.length*20,'учащихся','♧'],[scope.length,'классов','▦'],[scope.length*2,'учащихся на сопровождении','🤝']].map(([n,t,icon])=>'<div class="osw-stat"><span class="osw-stat-icon">'+icon+'</span><div><strong>'+n+'</strong><small>'+t+'</small></div></div>').join('')+'</div><div class="osw-main"><div class="osw-toolbar"><div class="osw-buttons">'+button('students','Списки учащихся')+(teacher?'':button('studentSupportHome','Сопровождение'))+'</div><div class="osw-search-wrap"><input id="demo-student-search" type="search" placeholder="'+(rows?'Поиск по ФИО…':'Поиск по классам…')+'"></div></div><h3>'+title+'</h3>'+extra+'<div class="'+(rows?'osw-roster':'osw-class-grid')+'">'+content+'</div></div>'}
const demoDiagnosticForms={"testingRequestForm":"<form id=\"testingRequestForm\" class=\"form-grid testing-request-form\">\n            <div class=\"form-field\"><label for=\"testingRequestClass\">Класс</label><select id=\"testingRequestClass\" class=\"field\" required><option value=\"\">Выберите значение</option></select></div>\n            <div class=\"form-field\"><label for=\"testingRequestMethod\">Методика</label><select id=\"testingRequestMethod\" class=\"field\" required><option value=\"\">Выберите значение</option></select></div>\n            <div class=\"form-field\"><label for=\"testingRequestDate\">Дата</label><input id=\"testingRequestDate\" class=\"field\" type=\"date\" required></div>\n            <div class=\"form-field\"><label for=\"testingRequestTime\">Время</label><input id=\"testingRequestTime\" class=\"field\" type=\"time\" required value=\"10:00\"></div>\n            <div class=\"form-field testing-request-submit\"><button class=\"secondary-btn\" type=\"button\" disabled>В демодоступе недоступно</button></div>\n          </form>","frontTestCreateForm":"<form id=\"frontTestCreateForm\" class=\"form-grid front-test-create-form\">\n            <div class=\"form-field\"><label for=\"frontTestCreateClass\">Класс</label><select id=\"frontTestCreateClass\" class=\"field\" required><option value=\"\">Выберите значение</option></select></div>\n            <div class=\"form-field\"><label for=\"frontTestTitle\">Название комплекса</label><input id=\"frontTestTitle\" class=\"field\" maxlength=\"150\" value=\"Фронтальное тестирование\"></div>\n            <div class=\"form-field front-test-source-field\">\n              <label class=\"front-test-section-label\">Способ подключения методик</label>\n              <div class=\"front-test-source-grid\">\n                <label class=\"front-test-source-card\" for=\"frontTestSourceConfigured\">\n                  <input id=\"frontTestSourceConfigured\" type=\"radio\" name=\"frontTestMethodSource\" value=\"configured\" checked>\n                  <span class=\"front-test-source-icon\" aria-hidden=\"true\">📚</span>\n                  <span class=\"front-test-source-copy\"><strong>Готовый набор</strong><small>Использовать сохранённую последовательность методик</small></span>\n                  <span class=\"front-test-source-check\" aria-hidden=\"true\">✓</span>\n                </label>\n                <label class=\"front-test-source-card\" for=\"frontTestSourceCustom\">\n                  <input id=\"frontTestSourceCustom\" type=\"radio\" name=\"frontTestMethodSource\" value=\"custom\">\n                  <span class=\"front-test-source-icon\" aria-hidden=\"true\">✳</span>\n                  <span class=\"front-test-source-copy\"><strong>Свой набор</strong><small>Выбрать методики только для этого запуска</small></span>\n                  <span class=\"front-test-source-check\" aria-hidden=\"true\">✓</span>\n                </label>\n              </div>\n              <div id=\"frontTestConfiguredSummary\" class=\"front-test-selected-panel\" aria-live=\"polite\"></div>\n              <div id=\"frontTestCustomMethods\" class=\"front-test-custom-panel\" hidden></div>\n              <small class=\"front-test-source-note\">Готовый набор задаёт администратор. Его состав нельзя изменить при запуске. Свой набор можно собрать отдельно. Ученики проходят методики последовательно по одной ссылке и PIN-коду.</small>\n            </div>\n            <div class=\"form-field front-test-submit-row\"><button class=\"secondary-btn\" type=\"button\" disabled>В демодоступе недоступно</button></div>\n          </form>","sociometryCreateForm":"<form id=\"sociometryCreateForm\" class=\"form-grid\">\n            <div class=\"form-field\"><label for=\"sociometryCreateClass\">Класс для тестирования</label><select id=\"sociometryCreateClass\" class=\"field\" required><option value=\"\">Выберите значение</option></select></div>\n            <div class=\"form-field\"><label for=\"sociometryTitle\">Название тестирования</label><input id=\"sociometryTitle\" class=\"field\" maxlength=\"150\" value=\"Социометрия\"></div>\n            <div class=\"form-field\"><button class=\"secondary-btn\" type=\"button\" disabled>В демодоступе недоступно</button></div>\n          </form>"};
function demoDiagnosticForm(id){let f=demoDiagnosticForms[id];return f.replace(/(<select[^>]*id="[^"]*Class"[^>]*>)[\s\S]*?<\/select>/g,(_,tag)=>tag+ids().map(j=>'<option>'+classes[j]+'</option>').join('')+'</select>').replace(/(<select[^>]*id="testingRequestMethod"[^>]*>)[\s\S]*?<\/select>/g,(_,tag)=>tag+methods.map(v=>'<option>'+v+'</option>').join('')+'</select>').replace(/<form\b/g,'<div').replace(/<\/form>/g,'</div>');}
function demoHistory(c,active){const rows=active?((c===99||c===2)?[[2,1]]:[]):(c===99?ids():[c]).flatMap(j=>methods.map((_,n)=>[j,n]));return '<div class="od-history-list"><section class="sociometry-session-group '+(active?'active':'completed')+'">'+(rows.length?rows.map(([j,n])=>'<button type="button" class="sociometry-session-card '+(active?'is-active':'is-completed')+'" data-go="'+(active?'current':'result:'+j+':'+n)+'"><span class="sociometry-session-card-top"><small class="sociometry-method-label">'+methods[n]+'</small><small class="sociometry-session-state">'+(active?'● В РАБОТЕ':'✓ ЗАВЕРШЕНО')+'</small></span><strong class="sociometry-session-name">'+methods[n]+'</strong><span class="sociometry-session-dates"><span class="sociometry-session-date">▶ Начато: '+date(-2-n-j)+'</span>'+(active?'':'<span class="sociometry-session-completed-date">✓ Завершено: '+date(-1-n-j)+'</span>')+'</span><span class="sociometry-session-class">Класс: '+classes[j]+'</span></button>').join(''):'<div class="od-alert">Активных тестирований сейчас нет.</div>')+'</section></div>';}
const demoCatalog=[
 {key:"author",title:"Авторские методики",icon:"📝",description:"Авторские опросники для изучения психологического состояния, учебной деятельности, личностного развития и общения школьников.",items:[
  ["class_climate","Социально-психологический климат","Ощущение поддержки, доверия, принятия и комфорта в классе.","5–11 классы"],
  ["conflict_strategies","Поведение в конфликте","Обычные способы действовать при разногласиях и сложностях общения.","5–11 классы"],
  ["leadership_potential","Инициативность и организаторские навыки","Проявление инициативы, ответственности и готовности организовать совместную работу.","5–11 классы"],
  ["school_anxiety","Школьное волнение","Ситуации, которые могут вызывать напряжение в школе.","3–11 классы"],
  ["psychological_safety","Психологическая безопасность","Ощущение защищённости и доступности помощи в школе.","4–11 классы"],
  ["emotional_wellbeing","Эмоциональное благополучие","Самооценка повседневного эмоционального состояния и доступности поддержки.","3–11 классы"],
  ["learning_motivation","Учебная мотивация","Интерес к знаниям, настойчивость и отношение к учебным задачам.","2–11 классы"],
   ["school_subject_interests","Мир моих учебных интересов","Любимые, интересные и важные для ученика школьные предметы.","1–11 классы"],
  ["school_adaptation","Адаптация к школьной жизни","Комфорт, включённость и освоение школьных правил и нагрузки.","1–5 классы"],
  ["self_esteem","Уверенность в себе","Самовосприятие, уверенность в действиях и отношение к собственным успехам.","3–11 классы"],
  ["values_orientation","Личные ценности и жизненные ориентиры","Принципы и отношения, которые ученик считает важными.","5–11 классы"],
  ["career_interests","Профессиональные интересы","Предварительное знакомство с направлениями деятельности, которые вызывают интерес.","7–11 классы"],
  ["communication_skills","Навыки общения и сотрудничества","Умение слушать, договариваться, сотрудничать и обращаться за помощью.","3–11 классы"]
 ],categories:[
  {key:"school-wellbeing",title:"Психологическое благополучие и школьная среда",icon:"🌿",description:"Самочувствие, чувство безопасности, адаптация и восприятие психологического климата.",methodKeys:["class_climate","psychological_safety","emotional_wellbeing","school_anxiety","school_adaptation"]},
  {key:"communication-relations",title:"Общение и межличностные отношения",icon:"🤝",description:"Коммуникация, сотрудничество, поведение в конфликте и инициативность в группе.",methodKeys:["conflict_strategies","communication_skills","leadership_potential"]},
  {key:"personal-development",title:"Личностное развитие и самовосприятие",icon:"✨",description:"Уверенность в себе, представления о собственных возможностях и личные ценности.",methodKeys:["self_esteem","values_orientation"]},
  {key:"learning-career",title:"Учебная мотивация и профессиональные интересы",icon:"🎓",description:"Отношение к учёбе, познавательная активность и интерес к будущей профессиональной деятельности.",methodKeys:["learning_motivation","career_interests"]}
 ]},
 {key:"standardized",title:"Стандартизированные методики",icon:"📊",description:"Методики, вынесенные в каталог стандартизированных инструментов психодиагностики.",items:[
  ["sociometry","Социометрия","Изучение межличностных предпочтений и структуры отношений в классе.","2–11 классы"],
  ["tree_with_little_people","Дерево с человечками","Выбор положения, которое отражает состояние ученика сейчас, и положения, к которому он хотел бы стремиться.","По решению педагога-психолога"],
  ["luscher","Цветовой тест Люшера (адаптированный опрос)","Субъективные цветовые предпочтения в школьной, домашней и временной перспективах.","5–11 классы"],
  ["spielberger_state_anxiety","Шкала ситуативной тревожности Спилбергера","Оценка текущего эмоционального состояния по 20 утверждениям.","По решению психолога"],
  ["spielberger_andreeva_learning_motivation","Диагностика мотивации учения и эмоционального отношения к учению (Спилбергер — Андреева)","40 утверждений; четыре шкалы: ПА, МД, ТР и ГН; рассчитывается интегральный показатель.","10–17 лет"],
  ["mipt_khvan_zaitseva","МИПТ Хван — Зайцева","Оценка тревожности в значимых жизненных ситуациях: отношения со сверстниками и родителями, будущее и самооценка.","15–17 лет"],
  ["raven_spm_a","Прогрессивные матрицы Равена — серия A","12 невербальных заданий на выявление закономерностей.","По решению психолога"],
  ["raven_spm_b","Прогрессивные матрицы Равена — серия B","12 невербальных заданий на выявление закономерностей.","По решению психолога"],
  ["raven_spm_c","Прогрессивные матрицы Равена — серия C","12 невербальных заданий на выявление закономерностей.","По решению психолога"],
  ["raven_spm_d","Прогрессивные матрицы Равена — серия D","12 невербальных заданий на выявление закономерностей.","По решению психолога"],
  ["raven_spm_e","Прогрессивные матрицы Равена — серия E","12 невербальных заданий на выявление закономерностей.","По решению психолога"],
  ["intellectual_lability","Интеллектуальная лабильность (модификация С. Н. Костроминой)","Электронный бланк 5 × 5 для заполнения во время очного проведения психологом.","12–15 лет"]
 ],categories:[
  {key:"sociometry-relations",title:"Межличностные отношения и положение в коллективе",icon:"🤝",description:"Социометрическое изучение системы выборов, взаимных предпочтений и структуры отношений в классе.",methodKeys:["sociometry"]},
  {key:"tree-self-position",title:"Самовосприятие и желаемое положение",icon:"🌳",description:"Выбор человечка, который отражает текущее положение, и того, на чьём месте ученик хотел бы оказаться.",methodKeys:["tree_with_little_people"]},
  {key:"color-preferences",title:"Цветовые предпочтения и жизненные контексты",icon:"🎨",description:"Субъективные цветовые ассоциации с разными сторонами жизни и временными перспективами.",methodKeys:["luscher"]},
  {key:"state-anxiety",title:"Эмоциональное состояние и ситуативная тревожность",icon:"🫧",description:"Оценка того, как ученик чувствует себя непосредственно в момент обследования.",methodKeys:["spielberger_state_anxiety"]},
  {key:"learning-motivation-andreeva",title:"Мотивация учения и эмоциональное отношение к учению",icon:"📚",description:"Четыре шкалы: познавательная активность, мотивация достижения, тревожность и гнев; дополнительно рассчитывается интегральный показатель.",methodKeys:["spielberger_andreeva_learning_motivation"]},
  {key:"mipt-anxiety",title:"Тревожность в значимых жизненных ситуациях",icon:"🧭",description:"Четыре частные шкалы: отношения со сверстниками, отношения с родителями, тревожность будущего и тревожность самооценки; также рассчитывается общий показатель.",methodKeys:["mipt_khvan_zaitseva"]},
  {key:"raven-matrices",title:"Невербальный интеллект · Матрицы Равена",icon:"🧩",description:"Пять самостоятельных серий по 12 заданий. Каждую серию можно проводить отдельным тестированием.",methodKeys:["raven_spm_a","raven_spm_b","raven_spm_c","raven_spm_d","raven_spm_e"]},
  {key:"intellectual-lability",title:"Внимание и интеллектуальная лабильность",icon:"🧠",description:"Методики оценки переключения внимания и интеллектуальной работоспособности.",methodKeys:["intellectual_lability"]}
 ]}
];
function page(key){
 const [k,x,y,z]=key.split(':'),c=Number(x),i=Number(y),m=Number(z);
 if(teacher&&(!teacherSections.includes(k)||(['class','studentRoster','student','visit','event'].includes(k)&&c!==2)))return '';
 switch(k){
 case 'settings':return h('Настройки')+line('Профиль',pill(teacher?'Классный руководитель':'Педагог-психолог'))+blocked('Изменить профиль')+blocked('Настроить уведомления');
 case 'analytics':return report();
 case 'students':return h('Учащиеся и сопровождение')+studentShell('Списки учащихся по классам',studentLevels.map((l,n)=>studentFolder('level:'+n,l[0],ids().filter(j=>studentLevel(j)===n).length+' классов · '+l[1],l[2],classes.filter((_,j)=>ids().includes(j)&&studentLevel(j)===n).join(' '))).filter((_,n)=>ids().some(j=>studentLevel(j)===n)).join(''));
 case 'level':return h(studentLevels[c][0])+studentShell(studentLevels[c][1]+' · выберите класс',ids().filter(j=>studentLevel(j)===c).map(j=>studentFolder('class:'+j,classes[j],'Состав учащихся и сопровождение класса','📁')).join(''));
 case 'class':return h('Класс '+classes[c])+studentShell('Рабочее пространство класса',studentFolder('studentRoster:'+c,'Списки учеников','Активный состав класса и индивидуальные карточки','📋')+(teacher?'':studentFolder('studentSupport:'+c,'Индивидуальное сопровождение','Учащиеся класса на сопровождении','🤝')+studentFolder('studentArchive:'+c,'Архив учащихся','Архивные записи класса','▣')));
 case 'studentRoster':return h('Класс '+classes[c]+' · список учащихся')+studentShell('Активный состав выбранного класса',studentRows(c,false),true,teacher?'':blocked('Добавить учащегося')+blocked('Excel / CSV'));
 case 'studentSupportHome':return h('Индивидуальное сопровождение')+studentShell('Действующие записи сопровождения, сгруппированные по классам',ids().map(j=>studentFolder('studentSupport:'+j,classes[j],'2 учащихся на сопровождении','🤝')).join(''));
 case 'studentSupport':return h('Индивидуальное сопровождение · '+classes[c])+studentShell('Учащиеся на сопровождении',studentRows(c,true),true,blocked('Добавить ученика'));
 case 'studentArchive':return h('Архив учащихся · '+classes[c])+studentShell('Архивные записи класса','<p>В демонстрационном классе нет архивных записей.</p>',true);
 case 'student':return h('Карточка учащегося')+studentShell(names[c][i],'<div class="osw-form-grid"><label>ФИО<input disabled value="'+names[c][i]+'"></label><label>Класс<input disabled value="'+classes[c]+'"></label><label>Пол<input disabled value="'+(i%2?'Мужской':'Женский')+'"></label><label>Примечания<textarea disabled>Демонстрационная карточка</textarea></label></div>'+ (i<2?button('case:'+c+':'+i,'Перейти к сопровождению'):'')+blocked('Сохранить')+blocked('Архивировать'),true);
 case 'diagnostics':return h(actions[k])+'<div id="page-diagnostics">'+diagnosticViews[+teacher]+'</div>';
 case 'tasks':return h('Сегодня в работе')+'<div class="tasklist">'+$('htw-widget-list').innerHTML+'</div>'+blocked('Добавить задачу');
 case 'create':return h('Каталог методик')+'<div class="diagnostics-method-filter-row"><input class="search" type="search" id="demo-method-search" placeholder="Поиск по названию методики"></div><div class="classes-grid">'+demoCatalog.map((g,n)=>tile('demoMethodCategory:'+n,g.title,g.description,g.icon)).join('')+'</div><div id="demo-method-matches" class="classes-grid"></div>';
 case 'demoMethodCategory':return h(demoCatalog[c].title)+'<div class="classes-grid">'+demoCatalog[c].categories.map((v,n)=>tile('demoMethodGroup:'+c+':'+n,v.title,v.description,v.icon)).join('')+'</div>';
 case 'demoMethodGroup':{const g=demoCatalog[c],cat=g.categories[i];return h(cat.title)+'<div class="classes-grid">'+g.items.map((v,n)=>cat.methodKeys.includes(v[0])?tile('demoMethod:'+c+':'+n,v[1],v[2],'📋'):'').join('')+'</div>';}
 case 'demoMethod':{const v=demoCatalog[c].items[i];return h(v[1])+'<section class="od-create-guide"><div class="od-create-guide-head"><span class="od-create-guide-eyebrow">ПОДГОТОВКА ОБСЛЕДОВАНИЯ</span><h3 class="od-create-guide-title">Как создать тестирование</h3></div><div class="od-create-guide-steps">'+['Выберите класс','Ознакомьтесь с методикой','Создайте тестирование'].map((t,n)=>'<article class="od-create-guide-step"><span class="od-create-guide-number">0'+(n+1)+'</span><strong>'+t+'</strong></article>').join('')+'</div><details class="od-method-description"><summary class="od-method-description-summary">О методике</summary><div class="od-method-description-body"><p>'+v[2]+'</p><p>'+v[3]+'</p></div></details></section><div class="od-diagnostics-create-host"><h3>Параметры тестирования</h3><div class="od-form od-form-create-testing"><div class="od-field"><label>Класс</label><select>'+ids().map(j=>'<option>'+classes[j]+'</option>').join('')+'</select></div><div class="od-field"><label>Название тестирования</label><input value="'+v[1]+'"></div>'+blocked('Создать тестирование и QR-код')+'</div></div>';}
 case 'front':return h('Провести фронтальное тестирование')+demoDiagnosticForm('frontTestCreateForm');
 case 'request':return h('Запросить тестирование')+demoDiagnosticForm('testingRequestForm');
 case 'current':return h('Активные тестирования')+line('7 «А» · Социометрия',pill('12 из 20 подключились'))+blocked('Показать QR-код')+blocked('Скопировать ссылку')+blocked('Завершить тестирование');
 case 'tests':return h('Результаты тестирований')+'<section id="diagnosticsClassesDropdown" class="diagnostics-classes-page"><div class="page-intro diagnostics-results-intro"><div class="diagnostics-results-copy"><span class="diagnostics-results-eyebrow">АРХИВ ДИАГНОСТИКИ</span><p>Выберите класс, чтобы просмотреть историю проведённых психодиагностических тестирований и их результаты.</p></div><span class="diagnostics-class-count"><strong>'+ids().length+'</strong><small>классов</small></span></div><div class="classes-grid class-level-picker" id="diagnosticsClassFolders">'+studentLevels.map((l,n)=>ids().some(j=>studentLevel(j)===n)?tile('testLevel:'+n,l[0],ids().filter(j=>studentLevel(j)===n).length+' классов',l[2]):'').join('')+'</div><div class="diagnostics-all-entry-wrap"><button class="diagnostics-all-entry" data-go="testClass:99"><span class="diagnostics-all-entry-icon">▤</span><span>Показать все тестирования</span><span>↗</span></button></div></section>';
 case 'testLevel':return h(studentLevels[c][0])+'<div class="class-level-content"><div class="class-level-inner">'+ids().filter(j=>studentLevel(j)===c).map(j=>tile('testClass:'+j,classes[j],'Материалы и результаты класса','📁')).join('')+'</div></div>';
 case 'testClass':return h(c===99?'Все тестирования':'Результаты тестирований · '+classes[c])+'<div class="classes-grid direction-entry-grid diagnostics-aggregate-entry-grid">'+['active','completed'].map((status,n)=>'<button class="class-card diagnostics-aggregate-entry diagnostics-aggregate-entry--'+status+'" data-go="'+(n?'testCompleted:':'testActive:')+c+'"><span class="class-card-icon diagnostics-aggregate-icon">'+(n?'✓':'◷')+'</span><strong>'+(n?'Завершённые тестирования':'Активные тестирования')+'</strong><span class="diagnostics-aggregate-description">'+(n?'Общий архив завершённых тестирований':'Все тестирования, которые ещё продолжаются')+'</span><span class="diagnostics-aggregate-count">'+(n?(c===99?ids().length*methods.length:methods.length):(c===99||c===2?1:0))+' тестирований</span><span class="class-card-arrow">↗</span></button>').join('')+'</div>';
 case 'testActive':return h('Активные тестирования'+(c===99?' всех классов':' · '+classes[c]))+demoHistory(c,true);
 case 'testCompleted':return h('Завершённые тестирования'+(c===99?' всех классов':' · '+classes[c]))+demoHistory(c,false);
 case 'result':return h(methods[i])+'<section class="sociometry-session-detail"><div class="panel-head"><div><span class="muted-tag">Завершено</span></div></div><div class="sociometry-session-overview">'+[['Класс',classes[c]],['Участники','20 из 20'],['Начато',date(-2-i-c)],['Завершено',date(-1-i-c)]].map(([label,value])=>'<div class="sociometry-session-stat"><small>'+label+'</small><strong>'+value+'</strong></div>').join('')+'</div><div class="sociometry-actions-layout">'+tile('summary:'+c+':'+i,'Анализ класса','Сводные результаты','📊')+tile('roster:'+c+':'+i,'Индивидуальные результаты','Результаты учащихся','📋')+(i===1?tile('graph:'+c,'Социограмма','Структура отношений','◎'):'')+'</div>'+blocked('Скачать результаты')+'</section>';
 case 'roster':return h(methods[i])+names[c].map((v,n)=>line(v,button('detail:'+c+':'+n+':'+i,score(c,n,i)+' · Подробнее'))).join('');
 case 'summary':return h('Анализ класса · '+classes[c])+'<p>'+methods[i]+'</p>'+line('Среднее значение',pill((names[c].reduce((v,_,n)=>v+score(c,n,i),0)/20).toFixed(1)))+'<p>'+['Обсудить в классе, какие совместные задания помогают включаться в работу всем участникам.','В группе видны взаимные выборы. Для следующего занятия предусмотрена смена состава пар.','Показаны баллы за серии B–E. Возрастные нормы в демонстрации не применяются.'][i]+'</p>'+button('roster:'+c+':'+i,'Посмотреть по ученикам');
 case 'detail':return h(names[c][i])+'<p>'+classes[c]+' · '+methods[m]+'</p>'+line(['Положительные ответы','Полученные выборы','Решённые задания'][m],pill(score(c,i,m)+[' из 8','',' из 48'][m]))+(m===1?'<p>Выбрали этого ученика</p>'+Array.from({length:score(c,i,1)},(_,n)=>line(names[c][(i+1+n)%20],pill('Выбор'))).join(''):Array.from({length:m===0?8:4},(_,n)=>line(m===0?'Вопрос '+(n+1):'Серия '+'BCDE'[n],pill(m===0?(n<score(c,i,m)?'Да':'Нет'):Math.floor((score(c,i,m)+n)/4)+' из 12'))).join(''));
 case 'graph':return h('Социограмма · '+classes[c])+graph(c);
 case 'consult':return h(actions[k])+grid(tile('journal','Журнал консультаций'),tile('requests','Мои заявки'),...teacher?[]:[tile('inbox','Заявки на консультацию')])+blocked(teacher?'Запросить консультацию':'Запланировать консультацию');
 case 'journal':return h('Журнал консультаций')+ids().flatMap(j=>consultations(j).map((v,n)=>line(v.day+' · '+classes[j]+' · '+v.person,button('visit:'+j+':'+n,v.title)))).join('');
 case 'visit':{const v=consultations(c)[i];return h(v.title)+line(v.person,pill(v.day))+'<p>Итог встречи · договорились провести повторную беседу через две недели.</p>'+blocked('Изменить запись')}
 case 'inbox':case 'requests':return h(k==='requests'?'Мои заявки':'Входящие заявки')+line('7 «А» · Тестирование климата',pill('На рассмотрении'))+line('7 «А» · Консультация',pill('Согласовано'))+blocked(teacher?'Отправить заявку':'Подтвердить заявку');
 case 'prevention':return h(actions[k])+corrections()+line('Завершённые случаи',button('archive','История сопровождений'))+blocked('Создать карточку');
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
 const view=$('view'),section=(historyD[0]||'top').split(':')[0];
 document.body.classList.toggle('osw-active',section==='students');
 document.body.classList.toggle('demo-diagnostics',section==='diagnostics');
 view.innerHTML=k==='top'?'':section==='diagnostics'&&k!=='diagnostics'?'<div id="page-diagnostics">'+page(k)+'</div>':page(k);
 const ms=$('demo-method-search');if(ms)ms.oninput=()=>{const q=ms.value.trim().toLowerCase();$('demo-method-matches').innerHTML=q?demoCatalog.flatMap((g,c)=>g.items.map((v,i)=>v[1].toLowerCase().includes(q)?tile('demoMethod:'+c+':'+i,v[1],v[2],'📋'):'')).join(''):'';};
 const search=$('demo-student-search');if(search)search.oninput=()=>view.querySelectorAll('[data-student-search]').forEach(el=>{el.hidden=!el.dataset.studentSearch.toLowerCase().includes(search.value.trim().toLowerCase());el.style.display=el.hidden?'none':''});
 const heading=view.querySelector('h2');
 $('omw-title').textContent=heading?.textContent||actions[section]||'Задачи';
 heading?.remove();
 $('omw-description').textContent=historyD.length>1?(actions[section]||''):(sectionsD[section]||'');
 $('omw-description').hidden=!$('omw-description').textContent;
 $('root').disabled=historyD.length<2;
 view.querySelectorAll('.line').forEach(row=>row.classList.add('omw-row'));
 if(k==='analytics'){view.className='oa-shell';view.querySelectorAll('.mini').forEach(el=>el.className='oa-card');view.querySelectorAll('.statD').forEach(el=>el.className='oa-kpi-value');view.querySelector('label').className='oa-tools'}
 else view.className='';
 if(k.startsWith('letter:'))view.querySelectorAll('p').forEach((el,i)=>el.className='obx-message '+(i?'is-staff':'is-student'));
 window.scrollTo(0,0);
}
const demoSessionKey='school-cabinet-preview-session-v1';
function clearDemoSession(){try{sessionStorage.removeItem(demoSessionKey)}catch{}}
function clearLogin(){ $('loginBox').reset();$('login').value='';$('pass').value=''; }
function exitDemo(msg=''){
 clearDemoSession();end=0;teacher=false;historyD=[];$('view').replaceChildren();$('cabinet').hidden=true;$('loginBox').hidden=false;clearLogin();$('error').textContent=msg;
}
function enterDemo(role,deadline){
 teacher=role==='teacher';end=deadline;filter='all';month=0;historyD=[];clearLogin();$('error').textContent='';$('loginBox').hidden=true;$('cabinet').hidden=false;
 $('mobileRole').textContent=teacher?'Классный руководитель · 7 «А»':'Педагог-психолог';
 $('who').innerHTML=teacher?'Ирина Берёзова<small>Классный руководитель · 7 «А»</small>':'Анна Луговая<small>Педагог-психолог</small>';
 document.querySelectorAll('#cabinet [data-go]').forEach(b=>b.hidden=teacher&&!teacherSections.includes(b.dataset.go.split(':')[0]));
 selectedD=taskD=0;widgets();tick();render();
}
$('loginBox').onsubmit=e=>{
 e.preventDefault();const user=$('login').value.trim(),pass=$('pass').value;
 if(!(user==='psycholog'&&pass==='DemoP15'||user==='teacher'&&pass==='DemoT15')){$('error').textContent='Проверьте демологин и пароль выбранной роли.';return}
 const deadline=Date.now()+900000;
 try{sessionStorage.setItem(demoSessionKey,JSON.stringify({role:user,end:deadline}))}catch{}
 enterDemo(user,deadline);
};
function restoreDemo(){
 clearLogin();
 try{
 const saved=JSON.parse(sessionStorage.getItem(demoSessionKey)||'null'),now=Date.now();
 if(saved&&['teacher','psycholog'].includes(saved.role)&&Number.isFinite(saved.end)&&saved.end>now&&saved.end<=now+900000){enterDemo(saved.role,saved.end);return}
 }catch{}
 clearDemoSession();
}
function tick(){if(!end)return;const t=Math.ceil((end-Date.now())/1000);if(t<=0)return exitDemo('Время просмотра истекло. Можно войти снова.');$('timer').textContent='Осталось '+Math.floor(t/60)+':'+String(t%60).padStart(2,'0')}
setInterval(tick,1000);document.addEventListener('visibilitychange',tick);
$('leave').onclick=()=>exitDemo();
$('prev').onclick=()=>{historyD.pop();render()};
$('root').onclick=()=>{historyD=historyD.slice(0,1);render()};
$('cabinet').addEventListener('click',e=>{
 tick();if(!end)return;
 if(e.target.id==='calNow'){month=0;render();return}
 if(['earlier','later'].includes(e.target.id)){month+=e.target.id==='later'?1:-1;render();return}
 const b=e.target.closest('[data-go]');if(!b||b.hidden)return;
 e.preventDefault();if(b.closest('nav')||b.closest('#dash')){historyD=[];month=0;}
 if(b.dataset.go==='students')historyD=['students'];else if(b.dataset.go==='studentSupportHome')historyD=['students','studentSupportHome'];else if(b.dataset.go!=='top')historyD.push(b.dataset.go);render();
});
$('view').onchange=e=>{if(e.target.id==='scope'){filter=e.target.value;render()}};
document.addEventListener('keydown',e=>{if(e.target.matches('.tile')&&['Enter',' '].includes(e.key)){e.preventDefault();e.target.click()}});

restoreDemo();
window.addEventListener('pageshow',()=>{if(!end)clearLogin();else tick()});
