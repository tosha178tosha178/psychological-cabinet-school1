<?php
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params(['httponly'=>true,'secure'=>$isHttps,'samesite'=>'Strict','path'=>'/']);
session_start();

if (
    empty($_SESSION['arbr_admin_authenticated']) ||
    empty($_SESSION['arbr_admin_login_time']) ||
    empty($_SESSION['arbr_admin_last_activity']) ||
    time() - (int)$_SESSION['arbr_admin_login_time'] > 28800 ||
    time() - (int)$_SESSION['arbr_admin_last_activity'] > 1800
) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php', true, 303);
    exit;
}

$_SESSION['arbr_admin_last_activity'] = time();

if (empty($_SESSION['arbr_admin_csrf'])) {
    $_SESSION['arbr_admin_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['arbr_admin_csrf'];
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>ARBR — панель администратора</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f3f5f2;color:#263329;font:16px Arial,sans-serif}
header{background:#245d39;color:#fff;padding:18px 16px}
header h1{margin:0;font-size:22px}
header p{margin:7px 0 0;font-size:14px}
main{max-width:1050px;margin:22px auto;padding:0 14px}
.card{background:#fff;border-radius:12px;padding:18px;margin-bottom:16px;box-shadow:0 2px 8px #0000000b}
h2{font-size:19px;margin:0 0 14px}
.toolbar{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px}
button,select,input,textarea{font:inherit}
button{padding:10px 13px;border:0;border-radius:8px;background:#245d39;color:white;cursor:pointer}
button:disabled{opacity:.5;cursor:wait}
button.secondary{background:#e5ebe5;color:#263329}
button.danger{background:#a52d2d}
button.approve{background:#245d39}
button.small{padding:8px 10px;font-size:14px}
input,textarea,select{width:100%;padding:10px;border:1px solid #ccd5cc;border-radius:7px;background:#fff;color:#263329}
textarea{min-height:100px;resize:vertical}
label{display:block;font-size:14px;font-weight:bold;margin:10px 0 5px}
.status{color:#5b655d;line-height:1.5}
.notice{padding:12px;border-radius:8px;background:#eef3ee;margin-bottom:14px;white-space:pre-wrap;overflow-wrap:anywhere}
.notice.error{background:#fff0f0;color:#8b2020}
.notice.success{background:#edf7ed;color:#205c2c}
.tree{border:1px solid #dfe5df;border-radius:10px;padding:15px;margin:14px 0}
.tree h3{margin:0 0 8px;font-size:19px;overflow-wrap:anywhere}
.meta{font-size:13px;color:#5d675e;line-height:1.6;overflow-wrap:anywhere}
.description{white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.5}
.photo{display:block;width:100%;max-height:360px;object-fit:contain;background:#f0f0f0;border-radius:8px;margin:12px 0}
.actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
.fields{display:grid;grid-template-columns:1fr 1fr;gap:0 12px}
.full{grid-column:1/-1}
.editor{border-top:1px solid #e1e6e1;margin-top:15px;padding-top:12px}
.hidden{display:none!important}
.pill{display:inline-block;padding:5px 8px;border-radius:20px;background:#e8eee8;font-size:12px;margin-bottom:9px}
.pill.pending,.pill.new{background:#fff1cc;color:#795500}
.pill.approved{background:#dff2df;color:#245d39}
.pill.rejected{background:#fbe1e1;color:#8b2020}
.photo-editor{margin-top:16px;padding:14px;background:#f6f8f5;border:1px solid #e0e6df;border-radius:9px}
.photo-editor h4{font-size:16px;margin:0 0 8px}
.photo-help{font-size:13px;line-height:1.5;color:#5d675e;margin:7px 0}
.photo-preview{display:block;width:100%;max-height:280px;object-fit:contain;background:#ecefec;border-radius:8px;margin:10px 0}
.maintenance-status{display:flex;align-items:center;gap:9px;margin:0 0 10px;font-weight:bold;line-height:1.5}
.maintenance-dot{width:11px;height:11px;flex:0 0 11px;border-radius:50%;background:#8a948c}
.maintenance-dot.on{background:#c53a32}
.maintenance-dot.off{background:#2c8b4b}
.maintenance-description{margin:0;color:#5b655d;line-height:1.6}
.maintenance-actions{display:flex;flex-wrap:wrap;gap:9px;margin-top:15px}
#maintenanceToggle.enable{background:#a52d2d}
#maintenanceToggle.disable{background:#245d39}
#maintenanceMessage{margin-top:14px;margin-bottom:0}
.report-item{border:1px solid #dfe5df;border-radius:10px;padding:15px;margin:14px 0}
.report-item h3{margin:0 0 8px;font-size:18px;overflow-wrap:anywhere}
.report-text{white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.5;margin:10px 0}
.report-note{background:#f6f8f5;border-radius:8px;padding:10px;margin-top:10px;font-size:13px;white-space:pre-wrap;overflow-wrap:anywhere}
.task-admin-item{border:1px solid #dfe5df;border-radius:10px;padding:15px;margin:14px 0}
.task-admin-item h3{font-size:18px;margin:0 0 8px;overflow-wrap:anywhere}
.task-admin-summary{color:#5d675e;line-height:1.5;white-space:pre-wrap;overflow-wrap:anywhere;margin:8px 0}
.task-admin-description{white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.5}
.task-admin-meta{font-size:13px;color:#5d675e;line-height:1.7;overflow-wrap:anywhere}
.task-admin-form{border:1px solid #dfe5df;border-radius:10px;padding:15px;margin-top:15px}
.task-admin-form h3{margin:0 0 10px;font-size:18px}
.task-admin-form .fields{margin-top:8px}
.task-admin-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}
.task-reward{font-weight:bold;color:#245d39}
.task-status-draft{background:#e8eee8;color:#465349}
.task-status-published{background:#dff2df;color:#245d39}
.task-status-completed{background:#dceafe;color:#234f85}
.task-status-archived{background:#eeeeee;color:#666}
.task-admin-help{font-size:13px;color:#5d675e;line-height:1.5}
.task-admin-item details{margin-top:10px}
.task-admin-item summary{cursor:pointer;color:#245d39;font-weight:bold}
.task-admin-item details[open] summary{margin-bottom:10px}
footer{text-align:center;padding:20px;color:#687168;font-size:13px}
@media(max-width:600px){
 .fields{grid-template-columns:1fr}
 .full{grid-column:auto}
 .card{padding:14px}
 header h1{font-size:20px}
 .actions button,.task-admin-actions button{flex:1 1 auto}
 .maintenance-actions button{flex:1 1 100%}
}
</style>
</head>
<body>
<header>
<h1>ARBR — панель администратора</h1>
<p>Управление деревьями, сообщениями о проблемах и экологическими заданиями</p>
</header>

<main>
<section class="card" id="maintenanceCard">
<h2>Технические работы на сайте</h2>
<div class="maintenance-status" aria-live="polite">
<span class="maintenance-dot" id="maintenanceDot" aria-hidden="true"></span>
<span id="maintenanceStatus">Проверяем состояние...</span>
</div>
<p class="maintenance-description">При включении посетители сайта увидят небольшой информационный баннер о технических работах. Карта и остальные страницы продолжат открываться. Отключить баннер можно в любой момент из этой панели.</p>
<div class="maintenance-actions">
<button type="button" id="maintenanceToggle" disabled>Проверяем состояние...</button>
<button type="button" class="secondary" id="maintenanceRefresh">Обновить статус</button>
</div>
<div id="maintenanceMessage" class="notice hidden" role="status" aria-live="polite"></div>
</section>

<section class="card" id="tasksCard">
<h2>Задания ARBR</h2>
<p class="status">Создавай задания, редактируй условия и вознаграждения, публикуй акции и завершай их. Опубликованные задания будут доступны через публичный API.</p>
<div class="toolbar">
<button type="button" id="tasksRefresh">Обновить задания</button>
<button type="button" id="taskCreateToggle">+ Создать задание</button>
</div>
<div id="tasksMessage" class="notice hidden" role="status" aria-live="polite"></div>
<div class="toolbar">
<select id="taskFilter" aria-label="Фильтр заданий" style="max-width:280px">
<option value="all">Все задания</option>
<option value="draft">Черновики</option>
<option value="published">Опубликованные</option>
<option value="completed">Завершённые</option>
<option value="archived">Архивные</option>
</select>
</div>

<div id="taskCreateForm" class="task-admin-form hidden">
<h3>Новое задание</h3>
<form id="taskCreateFormElement">
<div class="fields">
<div class="full">
<label for="newTaskTitle">Название задания *</label>
<input id="newTaskTitle" name="title" maxlength="200" required>
</div>
<div class="full">
<label for="newTaskSummary">Краткое описание</label>
<textarea id="newTaskSummary" name="summary" maxlength="500" rows="3"></textarea>
</div>
<div class="full">
<label for="newTaskDescription">Описание задания *</label>
<textarea id="newTaskDescription" name="description" required></textarea>
</div>
<div class="full">
<label for="newTaskInstructions">Подробные условия выполнения</label>
<textarea id="newTaskInstructions" name="instructions"></textarea>
</div>
<div>
<label for="newTaskCategory">Категория</label>
<input id="newTaskCategory" name="category" maxlength="100" value="Экология">
</div>
<div>
<label for="newTaskSort">Порядок отображения</label>
<input id="newTaskSort" name="sort_order" type="number" step="1" value="100">
</div>
<div>
<label for="newTaskReward">Вознаграждение, количество</label>
<input id="newTaskReward" name="reward_amount" type="number" min="0" step="1" value="0" required>
</div>
<div>
<label for="newTaskRewardLabel">Единица вознаграждения</label>
<input id="newTaskRewardLabel" name="reward_label" maxlength="100" value="ARBR" required>
</div>
<div>
<label for="newTaskStart">Начало задания</label>
<input id="newTaskStart" name="start_at" type="datetime-local">
</div>
<div>
<label for="newTaskDeadline">Срок выполнения</label>
<input id="newTaskDeadline" name="deadline_at" type="datetime-local">
</div>
<div>
<label for="newTaskButtonText">Текст кнопки</label>
<input id="newTaskButtonText" name="button_text" maxlength="100" value="Открыть карту">
</div>
<div>
<label for="newTaskButtonUrl">Ссылка кнопки</label>
<input id="newTaskButtonUrl" name="button_url" type="url" maxlength="500" placeholder="https://древокоин.рф/map_tree.html">
</div>
</div>
<p class="task-admin-help">Новый материал сохраняется как черновик. Перед публикацией проверь название, условия, вознаграждение и сроки.</p>
<div class="task-admin-actions">
<button type="submit" id="taskCreateSave">Сохранить черновик</button>
<button type="button" class="secondary" id="taskCreateCancel">Отмена</button>
</div>
</form>
</div>

<p id="tasksSummary" class="status">Загрузка заданий...</p>
<div id="tasksList" aria-live="polite"></div>
</section>

<section class="card">
<div class="toolbar">
<button type="button" id="refresh">Обновить список деревьев</button>
<button type="button" class="secondary" id="refreshReports">Обновить сообщения о проблемах</button>
<form action="logout.php" method="post" style="margin-left:auto">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
<button type="submit" class="secondary">Выйти</button>
</form>
</div>
<div id="message" class="notice hidden" role="status" aria-live="polite"></div>
<h2>Деревья</h2>
<div class="toolbar">
<select id="filter" aria-label="Фильтр по статусу" style="max-width:280px">
<option value="pending">Ожидают проверки</option>
<option value="approved">Опубликованные</option>
<option value="rejected">Отклонённые</option>
<option value="all">Все записи</option>
</select>
</div>
<p id="summary" class="status">Загрузка...</p>
<div id="trees" aria-live="polite"></div>
</section>

<section class="card" id="reportsCard">
<h2>Сообщения о проблемах с деревьями</h2>
<p class="status">Подтверждённые сообщения отображаются в публичной карточке дерева. Отклонённые сохраняются в базе, но посетителям не показываются. Красный маркер на карте обозначает наличие сообщения, а не подтверждённую опасность.</p>
<div class="toolbar">
<select id="reportFilter" aria-label="Фильтр сообщений" style="max-width:280px">
<option value="new">Новые — ожидают проверки</option>
<option value="approved">Подтверждённые</option>
<option value="rejected">Отклонённые</option>
<option value="all">Все сообщения</option>
</select>
</div>
<p id="reportsSummary" class="status">Загрузка сообщений...</p>
<div id="reports" aria-live="polite"></div>
</section>
</main>
<footer>ARBR · Панель администратора</footer>

<script>
'use strict';

const CSRF=<?= json_encode($csrf, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;

const LIST_URL='../api/admin-trees.php';
const ACTION_URL='../api/admin-tree-action.php';
const PHOTO_URL='../api/admin-tree-photo.php';
const MAINTENANCE_URL='../api/maintenance.php';
const REPORTS_URL='../api/admin-tree-reports.php';
const REPORT_ACTION_URL='../api/admin-tree-report-action.php';
const TASKS_URL='../api/admin-tasks.php';

const treesEl=document.getElementById('trees');
const filterEl=document.getElementById('filter');
const summaryEl=document.getElementById('summary');
const messageEl=document.getElementById('message');
const refreshEl=document.getElementById('refresh');

const maintenanceStatusEl=document.getElementById('maintenanceStatus');
const maintenanceDotEl=document.getElementById('maintenanceDot');
const maintenanceToggleEl=document.getElementById('maintenanceToggle');
const maintenanceRefreshEl=document.getElementById('maintenanceRefresh');
const maintenanceMessageEl=document.getElementById('maintenanceMessage');

const reportsEl=document.getElementById('reports');
const reportFilterEl=document.getElementById('reportFilter');
const reportsSummaryEl=document.getElementById('reportsSummary');
const refreshReportsEl=document.getElementById('refreshReports');

const tasksEl=document.getElementById('tasksList');
const tasksSummaryEl=document.getElementById('tasksSummary');
const tasksMessageEl=document.getElementById('tasksMessage');
const tasksRefreshEl=document.getElementById('tasksRefresh');
const taskFilterEl=document.getElementById('taskFilter');
const taskCreateToggleEl=document.getElementById('taskCreateToggle');
const taskCreateFormEl=document.getElementById('taskCreateForm');
const taskCreateFormElement=document.getElementById('taskCreateFormElement');
const taskCreateSaveEl=document.getElementById('taskCreateSave');
const taskCreateCancelEl=document.getElementById('taskCreateCancel');

let allTrees=[];
let allReports=[];
let allTasks=[];
let busy=false;
let maintenanceBusy=false;
let maintenanceEnabled=false;
let maintenanceLoaded=false;
let reportsBusy=false;
let tasksBusy=false;
let taskSaving=false;

function esc(value){
 return String(value??'').replace(/[&<>"']/g,ch=>({
  '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'
 }[ch]));
}

function showMessage(text,isError=false){
 messageEl.textContent=text;
 messageEl.className='notice'+(isError?' error':' success');
}
function hideMessage(){
 messageEl.className='notice hidden';
 messageEl.textContent='';
}
function showMaintenanceMessage(text,isError=false){
 maintenanceMessageEl.textContent=text;
 maintenanceMessageEl.className='notice '+(isError?'error':'success');
}
function hideMaintenanceMessage(){
 maintenanceMessageEl.className='notice hidden';
 maintenanceMessageEl.textContent='';
}
function showTasksMessage(text,isError=false){
 tasksMessageEl.textContent=text;
 tasksMessageEl.className='notice '+(isError?'error':' success');
}
function hideTasksMessage(){
 tasksMessageEl.className='notice hidden';
 tasksMessageEl.textContent='';
}

async function readJson(response){
 try{return await response.json();}
 catch{throw new Error('Сервер вернул некорректный ответ. Проверьте PHP-ошибки.');}
}

/* Технические работы */
function renderMaintenance(){
 maintenanceDotEl.className='maintenance-dot '+(maintenanceEnabled?'on':'off');
 maintenanceStatusEl.textContent=maintenanceEnabled?'Технические работы включены':'Технические работы выключены';
 maintenanceToggleEl.textContent=maintenanceEnabled?'Отключить технические работы':'Активировать технические работы';
 maintenanceToggleEl.className=maintenanceEnabled?'disable':'enable';
 maintenanceToggleEl.disabled=maintenanceBusy||!maintenanceLoaded;
 maintenanceRefreshEl.disabled=maintenanceBusy;
}

async function loadMaintenance(showNotice=false){
 if(maintenanceBusy)return;
 maintenanceBusy=true;
 maintenanceToggleEl.disabled=true;
 maintenanceRefreshEl.disabled=true;
 try{
  const response=await fetch(MAINTENANCE_URL,{
   method:'GET',credentials:'same-origin',cache:'no-store',
   headers:{'Accept':'application/json'}
  });
  const data=await readJson(response);
  if(!response.ok||!data.success||typeof data.enabled!=='boolean'){
   throw new Error(data.message||'Не удалось получить состояние технических работ.');
  }
  maintenanceEnabled=data.enabled;
  maintenanceLoaded=true;
  renderMaintenance();
  if(showNotice)showMaintenanceMessage('Статус успешно обновлён.');
 }catch(error){
  maintenanceLoaded=false;
  maintenanceStatusEl.textContent='Не удалось проверить состояние';
  maintenanceDotEl.className='maintenance-dot';
  maintenanceToggleEl.textContent='Повторить проверку';
  maintenanceToggleEl.className='secondary';
  maintenanceToggleEl.disabled=false;
  showMaintenanceMessage(error.message||'Ошибка соединения с сервером.',true);
 }finally{
  maintenanceBusy=false;
  maintenanceRefreshEl.disabled=false;
  if(maintenanceLoaded)renderMaintenance();
 }
}

async function toggleMaintenance(){
 if(maintenanceBusy)return;
 if(!maintenanceLoaded){await loadMaintenance(true);return;}
 const nextAction=maintenanceEnabled?'disable':'enable';
 if(!confirm(nextAction==='enable'?'Включить баннер технических работ для посетителей сайта?':'Отключить баннер технических работ?'))return;
 maintenanceBusy=true;
 hideMaintenanceMessage();
 maintenanceToggleEl.disabled=true;
 maintenanceRefreshEl.disabled=true;
 maintenanceStatusEl.textContent='Сохраняем изменения...';
 try{
  const response=await fetch(MAINTENANCE_URL,{
   method:'POST',credentials:'same-origin',cache:'no-store',
   headers:{
    'Content-Type':'application/json','Accept':'application/json',
    'X-Requested-With':'XMLHttpRequest'
   },
   body:JSON.stringify({action:nextAction,csrf:CSRF})
  });
  if(response.status===401){location.href='login.php';return;}
  const data=await readJson(response);
  if(!response.ok||!data.success)throw new Error(data.message||'Не удалось изменить состояние технических работ.');
  maintenanceEnabled=data.enabled;
  maintenanceLoaded=true;
  renderMaintenance();
  showMaintenanceMessage(data.message||'Состояние сохранено.');
 }catch(error){
  showMaintenanceMessage(error.message||'Ошибка соединения с сервером.',true);
  maintenanceLoaded=false;
  await loadMaintenance();
 }finally{
  maintenanceBusy=false;
  maintenanceRefreshEl.disabled=false;
  renderMaintenance();
 }
}

/* Деревья */
function statusLabel(status){
 if(status==='pending')return'Ожидает проверки';
 if(status==='approved')return'Опубликовано';
 if(status==='rejected')return'Отклонено';
 return status||'Неизвестно';
}
function formatDate(value){return value?String(value):'—';}

function renderTrees(){
 const filter=filterEl.value;
 const visible=allTrees.filter(tree=>filter==='all'||tree.status===filter);
 const pending=allTrees.filter(t=>t.status==='pending').length;
 const approved=allTrees.filter(t=>t.status==='approved').length;
 const rejected=allTrees.filter(t=>t.status==='rejected').length;
 summaryEl.textContent=`Всего: ${allTrees.length}. Ожидают: ${pending}. Опубликовано: ${approved}. Отклонено: ${rejected}.`;
 if(!visible.length){
  treesEl.innerHTML='<p class="status">Записей в этой категории нет.</p>';
  return;
 }
 treesEl.innerHTML=visible.map(tree=>{
  const id=esc(tree.id);
  const status=esc(tree.status);
  const type=tree.tree_type||'';
  const canModerate=tree.status!=='approved';
  const canReject=tree.status!=='rejected';
  const photo=tree.photo_url
   ?`<img class="photo" src="${esc(tree.photo_url)}" alt="Фотография: ${esc(tree.title)}" loading="lazy">`
   :'<p class="meta">Фотография не приложена.</p>';
  const editorPhoto=tree.photo_url
   ?`<img class="photo-preview" src="${esc(tree.photo_url)}" alt="Текущая фотография: ${esc(tree.title)}" loading="lazy">`
   :'<p class="photo-help">У этой записи пока нет фотографии. Выберите изображение, чтобы добавить его.</p>';
  return `<article class="tree" data-id="${id}">
   <span class="pill ${status}">${esc(statusLabel(tree.status))}</span>
   <h3>${esc(tree.title)}</h3>
   <div class="meta">
    <div>Вид: ${esc(type||'Не указан')}</div>
    <div>Координаты: ${esc(tree.latitude)}, ${esc(tree.longitude)}</div>
    <div>Создано: ${esc(formatDate(tree.created_at))}</div>
    <div>ID: ${id}</div>
   </div>
   ${photo}
   <p class="description">${esc(tree.description||'Описание отсутствует.')}</p>
   <div class="meta">
    <div>Имя пользователя: ${esc(tree.submitter_username||'Не указано')}</div>
    <div>Telegram: ${esc(tree.submitter_telegram||'Не указан')}</div>
    <div>Контакт: ${esc(tree.submitter_contact||'Не указан')}</div>
    ${tree.rejection_reason?`<div>Причина отклонения: ${esc(tree.rejection_reason)}</div>`:''}
   </div>
   <div class="actions">
    ${canModerate?`<button class="approve small" data-action="approve" data-id="${id}">Одобрить</button>`:''}
    ${canReject?`<button class="danger small" data-action="reject" data-id="${id}">Отклонить</button>`:''}
    <button class="secondary small" data-action="edit" data-id="${id}">Редактировать</button>
   </div>
   <div class="editor hidden" id="editor-${id}">
    <h3>Редактирование записи</h3>
    <div class="fields">
     <div class="full"><label>Название</label><input name="title" maxlength="255" value="${esc(tree.title)}"></div>
     <div class="full"><label>Вид дерева</label><input name="tree_type" maxlength="255" value="${esc(type)}"></div>
     <div class="full"><label>Описание</label><textarea name="description" maxlength="10000">${esc(tree.description||'')}</textarea></div>
     <div><label>Широта</label><input name="latitude" type="number" step="any" min="-90" max="90" value="${esc(tree.latitude)}"></div>
     <div><label>Долгота</label><input name="longitude" type="number" step="any" min="-180" max="180" value="${esc(tree.longitude)}"></div>
    </div>
    <div class="actions">
     <button class="small" data-action="save" data-id="${id}">Сохранить изменения</button>
     <button class="secondary small" data-action="cancel" data-id="${id}">Отмена</button>
    </div>
    <div class="photo-editor">
     <h4>Фотография дерева</h4>${editorPhoto}
     <label>Добавить или заменить фотографию</label>
     <input type="file" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" data-photo-input="${id}">
     <p class="photo-help">Поддерживаются JPG, PNG и WebP. Максимальный размер — 50 МБ. Новая фотография заменит прежнюю.</p>
     <div class="actions"><button class="small" data-action="upload-photo" data-id="${id}">Заменить фотографию</button></div>
    </div>
   </div>
  </article>`;
 }).join('');
}

async function loadTrees(showNotice=false){
 if(busy)return;
 busy=true;
 refreshEl.disabled=true;
 summaryEl.textContent='Загрузка списка...';
 try{
  const response=await fetch(LIST_URL,{
   method:'GET',credentials:'same-origin',cache:'no-store',
   headers:{'Accept':'application/json'}
  });
  if(response.status===401||response.redirected){location.href='login.php';return;}
  const data=await readJson(response);
  if(!response.ok||!data.success||!Array.isArray(data.trees))throw new Error(data.message||'Не удалось загрузить список.');
  allTrees=data.trees;
  renderTrees();
  if(showNotice)showMessage('Список деревьев обновлён.');
 }catch(error){
  summaryEl.textContent='Не удалось загрузить список деревьев.';
  showMessage(error.message||'Ошибка соединения с сервером.',true);
 }finally{
  busy=false;
  refreshEl.disabled=false;
 }
}

async function sendTreeAction(payload){
 if(busy)return;
 busy=true;
 hideMessage();
 let reload=false;
 try{
  const response=await fetch(ACTION_URL,{
   method:'POST',credentials:'same-origin',cache:'no-store',
   headers:{
    'Content-Type':'application/json','Accept':'application/json',
    'X-Requested-With':'XMLHttpRequest'
   },
   body:JSON.stringify({...payload,csrf:CSRF})
  });
  if(response.status===401||response.redirected){location.href='login.php';return;}
  const data=await readJson(response);
  if(!response.ok||!data.success)throw new Error(data.message||'Операция не выполнена.');
  showMessage(data.message||'Изменения сохранены.');
  reload=true;
 }catch(error){
  showMessage(error.message||'Ошибка соединения с сервером.',true);
 }finally{busy=false;}
 if(reload)await loadTrees();
}

async function uploadPhoto(id){
 if(busy)return;
 const input=document.querySelector(`[data-photo-input="${CSS.escape(id)}"]`);
 const file=input?.files?.[0];
 if(!file){showMessage('Сначала выберите фотографию на устройстве.',true);return;}
 if(!['image/jpeg','image/png','image/webp'].includes(file.type)){
  showMessage('Выберите изображение в формате JPG, PNG или WebP.',true);return;
 }
 if(file.size>50*1024*1024){showMessage('Файл превышает допустимый размер 50 МБ.',true);return;}
 const button=document.querySelector(`button[data-action="upload-photo"][data-id="${CSS.escape(id)}"]`);
 if(!confirm('Добавить эту фотографию или заменить текущую?'))return;
 busy=true;
 hideMessage();
 if(button){button.disabled=true;button.textContent='Загрузка фотографии...';}
 let reload=false;
 try{
  const fd=new FormData();
  fd.append('id',id);
  fd.append('csrf',CSRF);
  fd.append('photo',file);
  const response=await fetch(PHOTO_URL,{
   method:'POST',credentials:'same-origin',cache:'no-store',
   headers:{'Accept':'application/json'},body:fd
  });
  if(response.status===401||response.redirected){location.href='login.php';return;}
  const data=await readJson(response);
  if(!response.ok||!data.success)throw new Error(data.message||'Не удалось загрузить фотографию.');
  showMessage(data.message||'Фотография успешно сохранена.');
  reload=true;
 }catch(error){
  showMessage(error.message||'Ошибка при загрузке фотографии.',true);
 }finally{
  busy=false;
  if(button){button.disabled=false;button.textContent='Заменить фотографию';}
 }
 if(reload)await loadTrees();
}

treesEl.addEventListener('click',async event=>{
 const button=event.target.closest('button[data-action]');
 if(!button)return;
 const action=button.dataset.action,id=button.dataset.id;
 const tree=allTrees.find(item=>String(item.id)===id);
 if(!tree){showMessage('Запись не найдена. Обновите список.',true);return;}
 if(action==='edit'){document.getElementById('editor-'+id)?.classList.remove('hidden');return;}
 if(action==='cancel'){renderTrees();return;}
 if(action==='upload-photo'){await uploadPhoto(id);return;}
 if(action==='approve'){
  if(!confirm(`Опубликовать запись «${tree.title}»?`))return;
  await sendTreeAction({action:'approve',id});
  return;
 }
 if(action==='reject'){
  const reason=prompt('Укажите причину отклонения заявки:');
  if(reason===null)return;
  if(!reason.trim()){showMessage('Укажите причину отклонения.',true);return;}
  await sendTreeAction({action:'reject',id,reason:reason.trim()});
  return;
 }
 if(action==='save'){
  const editor=document.getElementById('editor-'+id);
  if(!editor)return;
  const value=name=>editor.querySelector(`[name="${name}"]`).value.trim();
  const title=value('title'),tree_type=value('tree_type'),description=value('description');
  const latitude=value('latitude'),longitude=value('longitude');
  if(!title||!tree_type||latitude===''||longitude===''){
   showMessage('Заполните название, вид дерева и координаты.',true);return;
  }
  if(!confirm('Сохранить изменения этой записи?'))return;
  await sendTreeAction({action:'update',id,title,tree_type,description,latitude,longitude});
 }
});

/* Сообщения о проблемах */
function reportStatusLabel(status){
 return status==='new'?'Ожидает проверки':status==='approved'?'Подтверждено':status==='rejected'?'Отклонено':status||'Неизвестно';
}

function renderReports(){
 const filter=reportFilterEl.value;
 const visible=allReports.filter(r=>filter==='all'||r.status===filter);
 const counts={
  new:allReports.filter(r=>r.status==='new').length,
  approved:allReports.filter(r=>r.status==='approved').length,
  rejected:allReports.filter(r=>r.status==='rejected').length
 };
 reportsSummaryEl.textContent=`Всего: ${allReports.length}. Новых: ${counts.new}. Подтверждено: ${counts.approved}. Отклонено: ${counts.rejected}.`;
 if(!visible.length){reportsEl.innerHTML='<p class="status">Сообщений в этой категории нет.</p>';return;}
 reportsEl.innerHTML=visible.map(r=>{
  const id=esc(r.id);
  const photo=r.photo_url
   ?`<img class="photo" src="${esc(r.photo_url)}" alt="Фотография проблемы" loading="lazy">`
   :'<p class="meta">Фотография не приложена.</p>';
  return `<article class="report-item">
   <span class="pill ${esc(r.status)}">${esc(reportStatusLabel(r.status))}</span>
   <h3>${esc(r.tree_title||'Дерево')}</h3>
   <div class="meta">
    <div>Категория: ${esc(r.category_label||r.category||'Другая проблема')}</div>
    <div>Вид дерева: ${esc(r.tree_type||'Не указан')}</div>
    <div>Создано: ${esc(r.created_at)}</div>
    <div>Координаты: ${esc(r.latitude)}, ${esc(r.longitude)}</div>
    <div>ID сообщения: ${id}</div>
    <div>ID дерева: ${esc(r.tree_id||'—')}</div>
   </div>
   ${photo}
   <div class="report-text">${esc(r.message||'Описание отсутствует.')}</div>
   ${r.admin_note?`<div class="report-note"><strong>Примечание модератора:</strong> ${esc(r.admin_note)}</div>`:''}
   <div class="actions">
    ${r.status!=='approved'?`<button class="approve small" data-report-action="approve" data-id="${id}">Подтвердить</button>`:''}
    ${r.status!=='rejected'?`<button class="danger small" data-report-action="reject" data-id="${id}">Отклонить</button>`:''}
   </div>
  </article>`;
 }).join('');
}

async function loadReports(showNotice=false){
 if(reportsBusy)return;
 reportsBusy=true;
 refreshReportsEl.disabled=true;
 reportsSummaryEl.textContent='Загрузка сообщений...';
 try{
  const response=await fetch(REPORTS_URL,{
   method:'GET',credentials:'same-origin',cache:'no-store',
   headers:{'Accept':'application/json'}
  });
  if(response.status===401||response.redirected){location.href='login.php';return;}
  const data=await readJson(response);
  if(!response.ok||!data.success||!Array.isArray(data.reports))throw new Error(data.message||'Не удалось загрузить сообщения.');
  allReports=data.reports;
  renderReports();
  if(showNotice)showMessage('Сообщения о проблемах обновлены.');
 }catch(error){
  reportsSummaryEl.textContent='Не удалось загрузить сообщения о проблемах.';
  showMessage(error.message||'Ошибка соединения с сервером.',true);
 }finally{
  reportsBusy=false;
  refreshReportsEl.disabled=false;
 }
}

async function sendReportAction(id,action){
 const report=allReports.find(r=>String(r.id)===id);
 if(!report)return;
 if(action==='approve'&&!confirm(`Подтвердить сообщение о проблеме дерева «${report.tree_title||'Дерево'}»? Оно станет видимым посетителям.`))return;
 let admin_note='';
 if(action==='reject'){
  const note=prompt('Причина отклонения (необязательно):');
  if(note===null)return;
  admin_note=note.trim();
  if(admin_note.length>2000){showMessage('Примечание не должно превышать 2000 символов.',true);return;}
  if(!confirm('Отклонить это сообщение? Оно останется в базе, но не будет опубликовано.'))return;
 }
 hideMessage();
 const buttons=Array.from(reportsEl.querySelectorAll(`button[data-id="${CSS.escape(id)}"]`));
 buttons.forEach(b=>b.disabled=true);
 try{
  const response=await fetch(REPORT_ACTION_URL,{
   method:'POST',credentials:'same-origin',cache:'no-store',
   headers:{
    'Content-Type':'application/json','Accept':'application/json',
    'X-Requested-With':'XMLHttpRequest'
   },
   body:JSON.stringify({id,action,admin_note,csrf:CSRF})
  });
  if(response.status===401||response.redirected){location.href='login.php';return;}
  const data=await readJson(response);
  if(!response.ok||!data.success)throw new Error(data.message||'Не удалось сохранить решение.');
  showMessage(data.message||'Решение сохранено.');
  await loadReports();
 }catch(error){
  showMessage(error.message||'Ошибка соединения с сервером.',true);
  buttons.forEach(b=>b.disabled=false);
 }
}

/* Управление заданиями */
function taskStatusLabel(status){
 const labels={
  draft:'Черновик',
  published:'Опубликовано',
  completed:'Завершено',
  archived:'В архиве'
 };
 return labels[status]||status||'Неизвестно';
}

function taskStatusClass(status){
 return 'task-status-'+(['draft','published','completed','archived'].includes(status)?status:'draft');
}

function taskDateForInput(value){
 if(!value)return '';
 const normalized=String(value).replace(' ','T');
 return normalized.length>=16?normalized.slice(0,16):normalized;
}

function taskDateLabel(value){
 if(!value)return 'Не задано';
 return String(value).replace('T',' ').replace(/:\d\d$/,'');
}

function renderTaskForm(task){
 return `<div class="task-admin-form" id="task-form-${esc(task.id)}">
  <h3>Редактирование задания</h3>
  <form data-task-edit-form="${esc(task.id)}">
   <div class="fields">
    <div class="full">
     <label>Название *</label>
     <input name="title" maxlength="200" required value="${esc(task.title)}">
    </div>
    <div class="full">
     <label>Краткое описание</label>
     <textarea name="summary" maxlength="500" rows="3">${esc(task.summary||'')}</textarea>
    </div>
    <div class="full">
     <label>Описание задания *</label>
     <textarea name="description" required>${esc(task.description||'')}</textarea>
    </div>
    <div class="full">
     <label>Подробные условия выполнения</label>
     <textarea name="instructions">${esc(task.instructions||'')}</textarea>
    </div>
    <div>
     <label>Категория</label>
     <input name="category" maxlength="100" value="${esc(task.category||'Экология')}">
    </div>
    <div>
     <label>Порядок отображения</label>
     <input name="sort_order" type="number" step="1" value="${esc(task.sort_order??100)}">
    </div>
    <div>
     <label>Вознаграждение, количество</label>
     <input name="reward_amount" type="number" min="0" step="1" required value="${esc(task.reward_amount??0)}">
    </div>
    <div>
     <label>Единица вознаграждения</label>
     <input name="reward_label" maxlength="100" required value="${esc(task.reward_label||'ARBR')}">
    </div>
    <div>
     <label>Начало задания</label>
     <input name="start_at" type="datetime-local" value="${esc(taskDateForInput(task.start_at))}">
    </div>
    <div>
     <label>Срок выполнения</label>
     <input name="deadline_at" type="datetime-local" value="${esc(taskDateForInput(task.deadline_at))}">
    </div>
    <div>
     <label>Текст кнопки</label>
     <input name="button_text" maxlength="100" value="${esc(task.button_text||'Открыть карту')}">
    </div>
    <div>
     <label>Ссылка кнопки</label>
     <input name="button_url" type="url" maxlength="500" value="${esc(task.button_url||'')}" placeholder="https://древокоин.рф/map_tree.html">
    </div>
   </div>
   <div class="task-admin-actions">
    <button type="submit">Сохранить изменения</button>
    <button type="button" class="secondary" data-task-action="cancel-edit" data-id="${esc(task.id)}">Отмена</button>
   </div>
  </form>
 </div>`;
}

function renderTasks(){
 const filter=taskFilterEl.value;
 const visible=allTasks.filter(task=>filter==='all'||task.status===filter);
 const counts={
  draft:allTasks.filter(t=>t.status==='draft').length,
  published:allTasks.filter(t=>t.status==='published').length,
  completed:allTasks.filter(t=>t.status==='completed').length,
  archived:allTasks.filter(t=>t.status==='archived').length
 };
 tasksSummaryEl.textContent=`Всего: ${allTasks.length}. Черновики: ${counts.draft}. Опубликовано: ${counts.published}. Завершено: ${counts.completed}. В архиве: ${counts.archived}.`;

 if(!visible.length){
  tasksEl.innerHTML='<p class="status">Заданий в этой категории нет. Можно создать новое задание кнопкой выше.</p>';
  return;
 }

 tasksEl.innerHTML=visible.map(task=>{
  const id=esc(task.id);
  const status=esc(task.status);
  const reward=Number(task.reward_amount||0);
  const rewardLabel=task.reward_label||'ARBR';
  let statusButtons='';

  if(task.status==='draft'){
   statusButtons=`<button class="approve small" data-task-action="set-status" data-id="${id}" data-status="published">Опубликовать</button>`;
  }else if(task.status==='published'){
   statusButtons=`
    <button class="secondary small" data-task-action="set-status" data-id="${id}" data-status="draft">Снять с публикации</button>
    <button class="approve small" data-task-action="set-status" data-id="${id}" data-status="completed">Завершить</button>`;
  }else if(task.status==='completed'){
   statusButtons=`<button class="secondary small" data-task-action="set-status" data-id="${id}" data-status="published">Опубликовать снова</button>`;
  }

  if(task.status!=='archived'){
   statusButtons+=`<button class="danger small" data-task-action="set-status" data-id="${id}" data-status="archived">В архив</button>`;
  }else{
   statusButtons+=`<button class="secondary small" data-task-action="set-status" data-id="${id}" data-status="draft">Восстановить в черновики</button>`;
  }

  return `<article class="task-admin-item">
   <span class="pill ${taskStatusClass(task.status)}">${esc(taskStatusLabel(task.status))}</span>
   <h3>${esc(task.title)}</h3>
   <div class="task-admin-summary">${esc(task.summary||'Краткое описание не задано.')}</div>
   <div class="task-admin-meta">
    <div>Категория: ${esc(task.category||'Экология')}</div>
    <div>Вознаграждение: <span class="task-reward">${esc(reward)} ${esc(rewardLabel)}</span></div>
    <div>Начало: ${esc(taskDateLabel(task.start_at))}</div>
    <div>Срок: ${esc(taskDateLabel(task.deadline_at))}</div>
    <div>Порядок: ${esc(task.sort_order??100)}</div>
    <div>ID: ${id}</div>
    <div>Обновлено: ${esc(task.updated_at||'—')}</div>
   </div>
   <details>
    <summary>Посмотреть описание и условия</summary>
    <div class="task-admin-description">${esc(task.description||'Описание отсутствует.')}</div>
    ${task.instructions?`<h4>Условия выполнения</h4><div class="task-admin-description">${esc(task.instructions)}</div>`:''}
    ${task.button_url?`<p class="task-admin-meta">Ссылка кнопки: ${esc(task.button_url)}</p>`:''}
   </details>
   <div class="task-admin-actions">
    <button class="secondary small" data-task-action="edit" data-id="${id}">Редактировать</button>
    ${statusButtons}
   </div>
   <div class="hidden" id="task-edit-container-${id}">${renderTaskForm(task)}</div>
  </article>`;
 }).join('');
}

async function loadTasks(showNotice=false){
 if(tasksBusy)return;
 tasksBusy=true;
 tasksRefreshEl.disabled=true;
 tasksSummaryEl.textContent='Загрузка заданий...';
 try{
  const response=await fetch(TASKS_URL,{
   method:'GET',credentials:'same-origin',cache:'no-store',
   headers:{'Accept':'application/json'}
  });
  if(response.status===401||response.redirected){location.href='login.php';return;}
  const data=await readJson(response);
  if(!response.ok||!data.success||!Array.isArray(data.tasks)){
   throw new Error(data.message||'Не удалось загрузить задания.');
  }
  allTasks=data.tasks;
  renderTasks();
  if(showNotice)showTasksMessage('Список заданий обновлён.');
 }catch(error){
  tasksSummaryEl.textContent='Не удалось загрузить задания.';
  showTasksMessage(error.message||'Ошибка соединения с сервером.',true);
 }finally{
  tasksBusy=false;
  tasksRefreshEl.disabled=false;
 }
}

function collectTaskForm(form){
 const get=name=>form.elements.namedItem(name)?.value?.trim()??'';
 return {
  title:get('title'),
  summary:get('summary'),
  description:get('description'),
  instructions:get('instructions'),
  category:get('category')||'Экология',
  reward_amount:get('reward_amount')===''?0:Number(get('reward_amount')),
  reward_label:get('reward_label')||'ARBR',
  start_at:get('start_at')?get('start_at').replace('T',' ')+':00':'',
  deadline_at:get('deadline_at')?get('deadline_at').replace('T',' ')+':00':'',
  sort_order:get('sort_order')===''?100:Number(get('sort_order')),
  button_text:get('button_text')||'Открыть карту',
  button_url:get('button_url')
 };
}

async function sendTaskRequest(payload,successText){
 if(taskSaving)return false;
 taskSaving=true;
 hideTasksMessage();
 tasksRefreshEl.disabled=true;
 try{
  /*
   * API ожидает данные создания и редактирования внутри объекта task.
   * Команды set_status по-прежнему передаются в корне запроса.
   */
  let requestPayload;

  if(payload.action==='create'||payload.action==='update'){
   const {action,id,csrf,status,...task}=payload;

   requestPayload={
    action,
    task,
    csrf:CSRF
   };

   if(id!==undefined&&id!==null){
    requestPayload.id=id;
   }
  }else{
   requestPayload={...payload,csrf:CSRF};
  }

  const response=await fetch(TASKS_URL,{
   method:'POST',
   credentials:'same-origin',
   cache:'no-store',
   headers:{
    'Content-Type':'application/json',
    'Accept':'application/json',
    'X-Requested-With':'XMLHttpRequest'
   },
   body:JSON.stringify(requestPayload)
  });

  if(response.status===401||response.redirected){
   location.href='login.php';
   return false;
  }

  const data=await readJson(response);

  if(!response.ok||!data.success){
   throw new Error(data.message||'Не удалось сохранить задание.');
  }

  showTasksMessage(data.message||successText||'Изменения сохранены.');

  /*
   * Дожидаемся окончания обновления списка перед снятием блокировки.
   * loadTasks управляет собственным флагом tasksBusy.
   */
  await loadTasks();

  return true;
 }catch(error){
  showTasksMessage(error.message||'Ошибка соединения с сервером.',true);
  return false;
 }finally{
  taskSaving=false;
  tasksRefreshEl.disabled=false;
 }
}

taskCreateToggleEl.addEventListener('click',()=>{
 const opening=taskCreateFormEl.classList.contains('hidden');
 taskCreateFormEl.classList.toggle('hidden',!opening);
 taskCreateToggleEl.textContent=opening?'Скрыть форму':' + Создать задание';
 if(opening)taskCreateFormEl.scrollIntoView({behavior:'smooth',block:'start'});
});

taskCreateCancelEl.addEventListener('click',()=>{
 taskCreateFormElement.reset();
 taskCreateFormEl.classList.add('hidden');
 taskCreateToggleEl.textContent='+ Создать задание';
});

taskCreateFormElement.addEventListener('submit',async event=>{
 event.preventDefault();
 if(!taskCreateFormElement.reportValidity())return;

 const payload=collectTaskForm(taskCreateFormElement);

 if(!payload.title||!payload.description){
  showTasksMessage('Заполни название и описание задания.',true);
  return;
 }

 if(payload.reward_amount<0||!Number.isFinite(payload.reward_amount)||!Number.isInteger(payload.reward_amount)){
  showTasksMessage('Вознаграждение должно быть целым неотрицательным числом.',true);
  return;
 }

 if(!Number.isFinite(payload.sort_order)||!Number.isInteger(payload.sort_order)){
  showTasksMessage('Порядок отображения должен быть целым числом.',true);
  return;
 }

 const saved=await sendTaskRequest(
  {action:'create',...payload,status:'draft'},
  'Черновик создан.'
 );

 if(saved){
  taskCreateFormElement.reset();
  taskCreateFormEl.classList.add('hidden');
  taskCreateToggleEl.textContent='+ Создать задание';
 }
});

tasksEl.addEventListener('submit',async event=>{
 const form=event.target.closest('form[data-task-edit-form]');
 if(!form)return;

 event.preventDefault();
 if(!form.reportValidity())return;

 const id=form.dataset.taskEditForm;
 const payload=collectTaskForm(form);

 if(!payload.title||!payload.description){
  showTasksMessage('Заполни название и описание задания.',true);
  return;
 }

 if(payload.reward_amount<0||!Number.isFinite(payload.reward_amount)||!Number.isInteger(payload.reward_amount)){
  showTasksMessage('Вознаграждение должно быть целым неотрицательным числом.',true);
  return;
 }

 if(!Number.isFinite(payload.sort_order)||!Number.isInteger(payload.sort_order)){
  showTasksMessage('Порядок отображения должен быть целым числом.',true);
  return;
 }

 if(!confirm('Сохранить изменения задания?'))return;

 const saved=await sendTaskRequest(
  {action:'update',id,...payload},
  'Задание обновлено.'
 );

 if(saved)await loadTasks();
});

tasksEl.addEventListener('click',async event=>{
 const button=event.target.closest('button[data-task-action]');
 if(!button)return;

 const action=button.dataset.taskAction;
 const id=button.dataset.id;
 const task=allTasks.find(item=>String(item.id)===id);

 if(action==='cancel-edit'){
  const container=document.getElementById('task-edit-container-'+id);
  container?.classList.add('hidden');
  return;
 }

 if(!task){
  showTasksMessage('Задание не найдено. Обнови список.',true);
  return;
 }

 if(action==='edit'){
  const container=document.getElementById('task-edit-container-'+id);
  if(container){
   container.classList.toggle('hidden');
   if(!container.classList.contains('hidden')){
    container.scrollIntoView({behavior:'smooth',block:'nearest'});
   }
  }
  return;
 }

 if(action==='set-status'){
  const nextStatus=button.dataset.status;
  const labels={
   draft:'снять задание с публикации и сохранить как черновик',
   published:'опубликовать задание',
   completed:'завершить задание',
   archived:'переместить задание в архив'
  };

  if(!confirm(`Подтвердить действие: ${labels[nextStatus]||'изменить статус'} «${task.title}»?`))return;

  await sendTaskRequest(
   {action:'set_status',id,status:nextStatus},
   'Статус задания изменён.'
  );
 }
});

taskFilterEl.addEventListener('change',renderTasks);
tasksRefreshEl.addEventListener('click',()=>loadTasks(true));

/* Обработчики существующих разделов */
reportsEl.addEventListener('click',event=>{
 const button=event.target.closest('button[data-report-action]');
 if(button)sendReportAction(button.dataset.id,button.dataset.reportAction);
});

filterEl.addEventListener('change',renderTrees);
reportFilterEl.addEventListener('change',renderReports);
refreshEl.addEventListener('click',()=>loadTrees(true));
refreshReportsEl.addEventListener('click',()=>loadReports(true));
maintenanceToggleEl.addEventListener('click',toggleMaintenance);
maintenanceRefreshEl.addEventListener('click',()=>loadMaintenance(true));

loadMaintenance();
loadTrees();
loadReports();
loadTasks();
</script>
</body>
</html>
