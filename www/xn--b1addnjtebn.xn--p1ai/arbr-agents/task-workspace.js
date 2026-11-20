
/* ARBR Task Workspace v1 — task-scoped chat with the assigned AI agent. */
(function(){
  "use strict";
  let workspace = {taskId:null,threadId:null,canSend:false,busy:false,task:null};

  function wsEscape(value){
    return String(value??"").replace(/[&<>"']/g,ch=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[ch]));
  }
  function wsTime(value){
    if(!value)return "";
    const date=new Date(String(value).replace(" ","T"));
    return Number.isNaN(date.getTime())?String(value):date.toLocaleString("ru-RU",{day:"2-digit",month:"2-digit",hour:"2-digit",minute:"2-digit"});
  }
  function wsStatus(value){
    return ({work:"В работе",review:"На проверке",done:"Завершена",new:"Новая"})[value]||value||"";
  }
  function wsOverlay(){return document.getElementById("taskWorkspaceOverlay")}
  function wsMessages(rows){
    if(!Array.isArray(rows)||!rows.length){
      return '<div class="task-workspace-empty">Это начало совместной работы.<br>Опиши агенту, с чего начнём выполнение задачи.</div>';
    }
    return rows.map(message=>{
      const type=message.sender_type==="agent"?"agent":message.sender_type==="system"?"system":"user";
      const author=type==="agent"?(message.agent_name||workspace.task?.agent_name||"ИИ-агент"):(type==="system"?"Система":(message.display_name||message.username||"Сотрудник"));
      return '<article class="task-workspace-message '+type+'"><div class="task-workspace-message-author">'+wsEscape(author)+'</div><div class="task-workspace-message-body">'+wsEscape(message.body)+'</div><div class="task-workspace-message-time">'+wsEscape(wsTime(message.created_at))+'</div></article>';
    }).join("");
  }
  function wsRender(data){
    workspace.threadId=Number(data.thread_id);
    workspace.task=data.task||workspace.task;
    workspace.canSend=!!data.can_send;
    const task=workspace.task||{};
    const overlay=wsOverlay();
    overlay.innerHTML='<section class="task-workspace-card" role="document">'+
      '<header class="task-workspace-head"><div class="task-workspace-heading"><div class="task-workspace-kicker">ARBR · рабочая среда задачи</div><div class="task-workspace-title">'+wsEscape(task.title||"Задача")+'</div><div class="task-workspace-subtitle">Совместная работа с '+wsEscape(task.agent_name||"ИИ-агент")+'</div></div><button class="task-workspace-close" type="button" onclick="closeTaskWorkspace()">Закрыть ✕</button></header>'+
      '<section class="task-workspace-context"><div class="task-workspace-context-label">Контекст задачи</div><div class="task-workspace-description">'+wsEscape(task.description||"Описание не добавлено.")+'</div><div class="task-workspace-meta"><span>'+wsEscape(wsStatus(task.status))+'</span><span>Приоритет: '+wsEscape(task.priority||"—")+'</span><span>Срок: '+wsEscape(task.due_at?wsTime(task.due_at).split(",")[0]:"не указан")+'</span></div></section>'+
      '<div class="task-workspace-messages" id="taskWorkspaceMessages">'+wsMessages(data.messages)+'</div>'+
      (workspace.canSend?'<form class="task-workspace-compose" id="taskWorkspaceForm"><textarea id="taskWorkspaceInput" maxlength="12000" placeholder="Напиши сообщение сопровождающему ИИ-агенту…" required></textarea><div class="task-workspace-compose-actions"><div class="task-workspace-hint">Сообщения сохраняются в истории этой задачи.</div><button class="btn" id="taskWorkspaceSend" type="submit">Отправить</button></div></form>':'<div class="task-workspace-readonly">Чат доступен только для чтения. Задача завершена или ожидает проверки.</div>')+
      '</section>';
    overlay.classList.remove("hidden");
    overlay.setAttribute("aria-hidden","false");
    const messages=document.getElementById("taskWorkspaceMessages");
    messages.scrollTop=messages.scrollHeight;
    const form=document.getElementById("taskWorkspaceForm");
    if(form)form.addEventListener("submit",wsSend);
  }
  async function wsLoad(taskId){
    const overlay=wsOverlay();
    overlay.classList.remove("hidden");
    overlay.setAttribute("aria-hidden","false");
    overlay.innerHTML='<section class="task-workspace-card"><div class="task-workspace-loading">Открываем рабочую среду…</div></section>';
    try{
      const data=await apiRequest("workspace_open",{task_id:Number(taskId)});
      if(!data||data.ok!==true)throw new Error("Не удалось открыть рабочую среду.");
      workspace.taskId=Number(taskId);
      wsRender(data);
    }catch(error){
      overlay.innerHTML='<section class="task-workspace-card"><header class="task-workspace-head"><strong>Рабочая среда</strong><button class="task-workspace-close" onclick="closeTaskWorkspace()">Закрыть ✕</button></header><div class="task-workspace-empty">'+wsEscape(error.message||"Не удалось открыть рабочую среду.")+'</div></section>';
      if(typeof showToast==="function")showToast(error.message||"Не удалось открыть рабочую среду.");
    }
  }
  async function wsSend(event){
    event.preventDefault();
    if(workspace.busy||!workspace.taskId||!workspace.threadId)return;
    const field=document.getElementById("taskWorkspaceInput");
    const button=document.getElementById("taskWorkspaceSend");
    const body=String(field?.value||"").trim();
    if(!body){field?.focus();return;}
    workspace.busy=true;
    if(button){button.disabled=true;button.textContent="Агент отвечает…";}
    if(field)field.disabled=true;
    try{
      await apiRequest("workspace_send_message",{task_id:workspace.taskId,thread_id:workspace.threadId,body});
      await wsLoad(workspace.taskId);
    }catch(error){
      // The user message may already be stored if the provider is temporarily unavailable.
      const saved=error?.message||"Не удалось отправить сообщение.";
      if(typeof showToast==="function")showToast(saved);
      try{await wsLoad(workspace.taskId)}catch(e){}
    }finally{
      workspace.busy=false;
    }
  }
  window.openTaskWorkspace=function(taskId){wsLoad(taskId)};
  window.closeTaskWorkspace=function(){
    const overlay=wsOverlay();
    if(!overlay)return;
    overlay.classList.add("hidden");
    overlay.setAttribute("aria-hidden","true");
    overlay.innerHTML="";
    workspace={taskId:null,threadId:null,canSend:false,busy:false,task:null};
  };
  document.addEventListener("keydown",event=>{
    if(event.key==="Escape"&&wsOverlay()&&!wsOverlay().classList.contains("hidden"))window.closeTaskWorkspace();
  });
})();
