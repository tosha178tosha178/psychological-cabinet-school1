
  // Дополнительная защита от масштабирования жестами в iOS Safari.
  document.addEventListener("gesturestart", event => event.preventDefault(), {passive:false});
  document.addEventListener("gesturechange", event => event.preventDefault(), {passive:false});
  document.addEventListener("gestureend", event => event.preventDefault(), {passive:false});
  document.addEventListener("touchmove", event => {
    if (event.touches && event.touches.length > 1) event.preventDefault();
  }, {passive:false});

  const pageNames = {
    home:"Главная", profile:"Профиль пользователя", students:"Учащиеся и сопровождение",
    "class-list":"Списки учеников", "class-workspace":"Рабочее пространство класса", "class-catalog":"Список учеников", "student-cards":"Карточки учащихся",
    "student-support":"Индивидуальное сопровождение", "student-support-add":"Добавление на сопровождение", "student-support-class":"Сопровождение класса", "student-archive":"Архив учащихся",
    diagnostics:"Психодиагностика", consultations:"Консультирование",
    development:"Коррекционная работа", prevention:"Профилактика", "trust-box":"Ящик доверия", events:"Занятия и мероприятия", "autumn-week":"Неделя психологии",
    calendar:"Планирование и календарь", documents:"Документы и журналы", reports:"Отчётность и аналитика",
    library:"Методическая библиотека", assistant:"ИИ-помощник", audit:"Журнал действий", security:"Защита информации", settings:"Настройки кабинета"
  };

  let psyspaceCsrfToken = "";
  let psyspaceCurrentUser = null;
  let psyspaceAccess = {role:"",permissions:[], class_ids:[]};
  const isClassTeacher = () => psyspaceCurrentUser?.role === "class_teacher" || psyspaceAccess.role === "class_teacher" || (!!psyspaceCurrentUser && !["admin","psychologist"].includes(psyspaceCurrentUser.role) && psyspaceAccess.class_ids.length === 1 && psyspaceAccess.permissions.includes("classes.view") && psyspaceAccess.permissions.includes("students.view"));
  let psyspaceClasses = [];
  let psyspaceSelectedClass = null;
  let psyspaceActiveStudent = null;
  let psyspaceAdminData = null;
  const psyspaceMenuPageCodes = ["home","students","diagnostics","consultations","development","prevention","trust-box","events","autumn-week","calendar","documents","reports","audit","library","assistant"];
  function renderSidebarMenuChecks(containerId, selectedPages = psyspaceMenuPageCodes) {
    const wrap = byId(containerId);
    if (!wrap) return;
    const selected = new Set(selectedPages || []);
    wrap.replaceChildren();
    document.querySelectorAll(".sidebar .nav button[data-page]").forEach(button => {
      const code = button.dataset.page;
      if (!psyspaceMenuPageCodes.includes(code)) return;
      const label = document.createElement("label");
      label.className = "check-item";
      const input = document.createElement("input");
      input.type = "checkbox";
      input.value = code;
      input.checked = selected.has(code);
      const text = document.createElement("span");
      text.textContent = button.textContent.trim();
      label.append(input, text);
      wrap.append(label);
    });
    const home = wrap.querySelector('input[value="home"]');
    if (home) { home.checked = true; home.disabled = true; }
    const calendar = wrap.querySelector('input[value="calendar"]');
    if (calendar) { calendar.checked = true; calendar.disabled = true; }
  }
  function getRoleSidebarMenuPages() {
    if (!psyspaceCurrentUser || psyspaceCurrentUser.role === "admin") return new Set(psyspaceMenuPageCodes);
    const pages = psyspaceCurrentUser.sidebar_pages;
    // null означает, что для роли ещё не сохранена отдельная конфигурация:
    // в этом случае сохраняем прежнее стандартное меню.
    const allowed = new Set(Array.isArray(pages) ? pages : psyspaceMenuPageCodes);
    allowed.add("calendar");
    if (psyspaceCurrentUser.role === "psychologist") { allowed.add("trust-box"); allowed.add("autumn-week"); }
    return allowed;
  }
  function hasSidebarMenuPage(name) {
    let root = name;
    while (breadcrumbParents[root]) root = breadcrumbParents[root];
    return !psyspaceMenuPageCodes.includes(root) || getRoleSidebarMenuPages().has(root);
  }
  function applyRoleSidebarMenu() {
    const allowed = getRoleSidebarMenuPages();
    const isAdmin = psyspaceCurrentUser?.role === "admin";
    const profileSettingsAction=byId("profileSettingsAction");
    if(profileSettingsAction)profileSettingsAction.hidden=!(isAdmin||hasPermission("settings.manage")||hasPermission("settings.view"));
    document.querySelectorAll(".sidebar .nav button[data-page], .orbit-nav button[data-page], .orbit-more-menu button[data-page], .module[data-page], .orbit-tile[data-page]").forEach(el => {
      const code = el.dataset.page;
      if (!psyspaceMenuPageCodes.includes(code)) return;
      let permissionAllowed = true;
      if (code === "students") permissionAllowed = hasPermission("classes.view") && hasPermission("students.view");
      else if (code === "diagnostics") permissionAllowed = hasPermission("diagnostics.view") || hasPermission("diagnostics.manage");
      else if (code === "audit") permissionAllowed = hasPermission("audit.view");
      else if (code === "trust-box") permissionAllowed = ["admin","psychologist"].includes(psyspaceCurrentUser?.role);
      else if (code === "autumn-week") permissionAllowed = ["admin","psychologist"].includes(psyspaceCurrentUser?.role);
      else if (code === "settings") permissionAllowed = isAdmin;
      el.hidden = !allowed.has(code) || !permissionAllowed;
    });
  }

  const byId = id => document.getElementById(id);

  const breadcrumbParents={"security":"home","class-list":"students","class-workspace":"class-list","class-catalog":"class-workspace","student-cards":"class-workspace","student-support":"students","student-support-add":"student-support","student-support-class":"student-support","student-archive":"class-workspace"};
  let psyspaceSupportReturnPage="student-support";
  let psyspaceRouteKey="psyspace_route";
  // Не запускаем тяжёлые запросы раздела во время восстановления маршрута.
  let psyspaceAuthReady=false;
  function savePsyspaceRoute(patch={}){
    try{
      const previous=JSON.parse(sessionStorage.getItem(psyspaceRouteKey)||"{}");
      sessionStorage.setItem(psyspaceRouteKey,JSON.stringify(Object.assign({},previous,patch)));
    }catch(e){}
  }
  function readPsyspaceRoute(){
    try{
      const route=JSON.parse(sessionStorage.getItem(psyspaceRouteKey)||"null");
      return route&&typeof route==="object"?route:null;
    }catch(e){return null;}
  }
  async function restorePsyspaceRoute(){
    const route=readPsyspaceRoute();
    if(!route||!pageNames[route.page])return;
    const allowed=route.page;
    if(allowed==="student-support-add"){showPage("student-support");return;}
    if(["class-workspace","class-catalog","student-cards","student-archive","student-support-class"].includes(allowed)){
      showPage("students");
      await loadClasses();
      const selected=psyspaceClasses.find(item=>Number(item.id)===Number(route.classId));
      if(selected){
        psyspaceSelectedClass=selected;
        if(allowed==="class-workspace")openClassWorkspace(selected);
        else if(allowed==="class-catalog")openClassCatalog(selected);
        else if(allowed==="student-cards"){openClassWorkspace(selected);showPage("student-cards");savePsyspaceRoute({page:"student-cards",view:"class",classId:Number(selected.id)});}
        else if(allowed==="student-archive"){openClassWorkspace(selected);showPage("student-archive");savePsyspaceRoute({page:"student-archive",view:"class",classId:Number(selected.id)});}
        else openStudentSupportClass(selected,route.returnPage==="class-workspace"?"class-workspace":"student-support");
      }
      return;
    }
    showPage(allowed);
    if(allowed==="settings"&&route.view==="settings-section"&&["employees","permissions","classes","audit"].includes(route.section)){openSettingsSection(route.section,false);return;}
    if(allowed==="diagnostics"){
      if(route.view==="methods"){openDiagnosticsCatalog();return;}
      if(route.view==="sociometry"){openDiagnosticsCatalog();openDiagnosticsSociometry();return;}
      if(route.view==="method-category"){openDiagnosticsCatalog();const restoredGroup=psyspaceExtraMethodGroups.find(g=>g.key===route.category)||psyspaceExtraMethodGroups[0];openExtraMethodGroup(restoredGroup?.key);return;}
      if(route.view==="method-subcategory"){openDiagnosticsCatalog();openExtraMethodSubcategory(route.category,route.subcategory);return;}
      if(route.view==="method-detail"){openDiagnosticsCatalog();const restoredGroup=psyspaceExtraMethodGroups.find(g=>g.key===route.category)||psyspaceExtraMethodGroups.find(g=>g.items.some(item=>item[0]===route.method))||psyspaceExtraMethodGroups[0];if(route.subcategory)openExtraMethodSubcategory(restoredGroup?.key,route.subcategory);else openExtraMethodGroup(restoredGroup?.key);openExtraMethodDetail(route.method);return;}
      if(route.view==="front-test-create"){await openFrontTestCreateScreen();return;}
      if(route.view==="classes"||route.view==="class-level"||route.view==="diagnostics-folder"||route.view==="diagnostics-method-folder"||route.view==="front-test-folder"||route.view==="method-test-folder"||route.view==="diagnostics-active-tests"||route.view==="diagnostics-completed-tests"){
        openDiagnosticsClassCatalog();
        // Сначала загружаем доступные классы и создаём option в select,
        // только затем восстанавливаем сохранённый classId.
        await loadSociometryClasses();
        if(route.view==="class-level"&&route.level){
          renderWorkClassButtons("diagnosticsClassFolders","sociometryClass",async()=>{
            await loadSociometryFolder();
            setDiagnosticsFolderView(true);
          },diagnosticsClassPickerOptions(route.level));
          savePsyspaceRoute({page:"diagnostics",view:"class-level",level:route.level,classId:null});
          return;
        }
        if((route.view==="diagnostics-folder"||route.view==="diagnostics-method-folder"||route.view==="front-test-folder"||route.view==="method-test-folder"||route.view==="diagnostics-active-tests"||route.view==="diagnostics-completed-tests")&&route.classId){
          const restoredClassId=String(route.classId);
          const classIsAvailable=psyspaceClasses.some(item=>String(item.id)===restoredClassId);
          const classSelect=byId("sociometryClass");
          if(classIsAvailable&&classSelect&&Array.from(classSelect.options).some(option=>option.value===restoredClassId)){
            classSelect.value=restoredClassId;
            await loadSociometryFolder();
            setDiagnosticsFolderView(true);
            if(route.view==="diagnostics-method-folder")setDiagnosticsMethodFolderView(true);
            if(route.view==="diagnostics-active-tests"||route.view==="diagnostics-completed-tests")await loadDiagnosticsAggregate(route.view==="diagnostics-completed-tests"?"completed":"active");
            if(route.view==="front-test-folder"){byId("diagnosticsClassFolder").hidden=true;byId("frontTestFolder").hidden=false;await loadFrontTestFolder();}
            if(route.view==="method-test-folder"){
              byId("diagnosticsClassFolder").hidden=true;byId("sociometryFolder").hidden=true;byId("frontTestFolder").hidden=true;byId("methodTestFolder").hidden=false;
              psyspaceResultsGroupKey=route.resultsGroup||null;psyspaceResultsCategoryKey=route.resultsCategory||null;psyspaceResultsMethodKey=route.resultsMethod||null;
              await loadExtraMethodResults();
            }
          }else{
            // Класс больше недоступен текущей учётной записи — оставляем безопасный список классов.
            savePsyspaceRoute({page:"diagnostics",view:"classes",classId:null});
          }
        }
        return;
      }
    }
    if(["consultations","development","prevention"].includes(allowed)){
      if(route.view==="folders"||route.view==="work-folder"){
        openWorkClassCatalog(allowed);
        await loadWorkClassFolders();
        if(route.view==="work-folder"&&route.classId){
          const select=byId(allowed+"Class");
          if(select)select.value=String(route.classId);
          await loadWorkClassFolders();
        }
        return;
      }
    }
  }
  function renderBreadcrumb(parts){
    const wrap=byId("breadcrumb");if(!wrap)return;wrap.replaceChildren();
    parts.forEach((part,index)=>{if(index){const sep=document.createElement("span");sep.className="crumb-separator";sep.textContent="›";wrap.append(sep);}
      if(part.page&&index<parts.length-1){const b=document.createElement("button");b.type="button";b.className="crumb-item";b.textContent=part.label;b.addEventListener("click",()=>{if(typeof part.onClick==="function")part.onClick();else showPage(part.page);});wrap.append(b);}
      else{const span=document.createElement("span");span.className="crumb-current";span.textContent=part.label;wrap.append(span);}});
  }
  function renderPageBreadcrumb(name){
    const parent=name==="student-support-class"?psyspaceSupportReturnPage:(name==="class-workspace"&&isClassTeacher()?"students":breadcrumbParents[name]);
    const parts=[{label:"Рабочее пространство",page:"home"}];
    if(parent)parts.push({label:pageNames[parent],page:parent});
    if(name==="class-workspace"&&psyspaceSelectedClass)parts.push({label:psyspaceSelectedClass.name});
    else if(["class-catalog","student-cards","student-archive"].includes(name)&&psyspaceSelectedClass){parts.push({label:psyspaceSelectedClass.name,page:"class-workspace"});parts.push({label:pageNames[name]});}
    else if(name==="student-support-class"&&psyspaceSelectedClass){
      if(psyspaceSupportReturnPage==="class-workspace")parts.push({label:psyspaceSelectedClass.name,page:"class-workspace"});
      parts.push({label:"Сопровождение · "+psyspaceSelectedClass.name});
    }
    else parts.push({label:pageNames[name]});
    renderBreadcrumb(parts);
  }
  const hasPermission = code => psyspaceCurrentUser && psyspaceCurrentUser.role === "admin"
    ? true : psyspaceAccess.permissions.includes(code);

  async function apiRequest(url, options = {}) {
    const headers = Object.assign({"Accept":"application/json"}, options.headers || {});
    const method = (options.method || "GET").toUpperCase();
    if (["POST","PUT","PATCH","DELETE"].includes(method)) {
      headers["Content-Type"] = "application/json";
      headers["X-CSRF-TOKEN"] = psyspaceCsrfToken;
    }
    const response = await fetch(url, Object.assign({
      credentials:"same-origin", cache:"no-store", headers
    }, options));
    let data = {};
    try {
      data = await response.json();
    } catch (parseError) {
      const error = new Error("invalid_json_response");
      error.status = response.status;
      error.apiEndpoint = String(url).split("?")[0];
      throw error;
    }
    if (!response.ok || !data.ok) {
      const error = new Error(data.error || "request_failed");
      error.status = response.status;
      error.apiEndpoint = String(url).split("?")[0];
      throw error;
    }
    return data;
  }

  let autumnWeekReportCache=null;
  let autumnWeekReportLoading=null;
  const autumnWeekEscape=value=>String(value??"").replace(/[&<>"']/g,ch=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[ch]));
  function resetAutumnWeekView(){
    byId("autumnWeekPageIntro").hidden=false;
    byId("autumnWeekFolderView").hidden=false;
    byId("autumnWeekParticipantsView").hidden=true;
    byId("autumnWeekParticipantDetail").hidden=true;
  }
  async function loadAutumnWeekReport(force=false){
    if(autumnWeekReportLoading)return autumnWeekReportLoading;
    if(autumnWeekReportCache&&!force)return autumnWeekReportCache;
    byId("autumnWeekFolderMeta").textContent="Загружаем сведения об участниках…";
    autumnWeekReportLoading=(async()=>{
      try{
        const data=await apiRequest("api/autumn-week-report-data.php");
        autumnWeekReportCache=data;
        const count=Number(data.stats?.participants||0),submissions=Number(data.stats?.submissions||0);
        byId("autumnWeekFolderMeta").textContent=count?count+" участников · "+submissions+" сохранённых выполнений":"Пока нет сохранённых выполнений";
        return data;
      }catch(error){
        console.error("[Autumn Week] Не удалось загрузить результаты:",error);
        byId("autumnWeekFolderMeta").textContent="Не удалось загрузить результаты. Нажмите, чтобы повторить.";
        throw error;
      }finally{autumnWeekReportLoading=null;}
    })();
    return autumnWeekReportLoading;
  }
  function renderAutumnWeekStats(stats){
    const root=byId("autumnWeekStats");root.replaceChildren();
    [[stats?.submissions||0,"Сохранённых выполнений"],[stats?.participants||0,"Участников"],[(stats?.active_days||0)+" / 5","Дней с активностью"]].forEach(([value,label])=>{
      const card=document.createElement("div");card.className="aw-stat";
      const number=document.createElement("strong");number.textContent=String(value);
      const caption=document.createElement("span");caption.textContent=label;
      card.append(number,caption);root.append(card);
    });
  }
  function renderAutumnWeekParticipants(data){
    const root=byId("autumnWeekClassGroups");root.replaceChildren();
    renderAutumnWeekStats(data.stats||{});
    const status=byId("autumnWeekParticipantsStatus");
    const groups=Array.isArray(data.classes)?data.classes:[];
    if(!groups.length){
      status.hidden=true;
      const empty=document.createElement("div");empty.className="aw-empty";
      empty.textContent="Пока нет сохранённых выполнений. Карточки участников появятся после заполнения заданий через форму Недели психологии.";
      root.append(empty);return;
    }
    status.hidden=true;
    groups.forEach((group,classIndex)=>{
      const section=document.createElement("section");section.className="aw-class-section";
      const heading=document.createElement("div");heading.className="aw-class-heading";
      const title=document.createElement("h3");title.textContent="🏫 "+(group.class_name||"Класс не указан");
      const count=document.createElement("span");count.textContent=(group.participants?.length||0)+" участников";
      heading.append(title,count);
      const grid=document.createElement("div");grid.className="aw-users-grid";
      (group.participants||[]).forEach((participant,participantIndex)=>{
        const button=document.createElement("button");button.type="button";button.className="class-card aw-user-card";
        button.dataset.awClassIndex=String(classIndex);button.dataset.awParticipantIndex=String(participantIndex);
        const icon=document.createElement("span");icon.className="class-card-icon";icon.textContent="👤";
        const name=document.createElement("strong");name.textContent=participant.label||("Участник "+(participantIndex+1));
        const meta=document.createElement("span");meta.className="aw-user-meta";meta.textContent=(participant.participant_type_label||"Участник")+" · "+(group.class_name||"Класс не указан");
        const progress=document.createElement("span");progress.className="aw-progress";
        progress.setAttribute("aria-label","Выполнено заданий: "+participant.completed_days+" из 5");
        (participant.days||[]).forEach(day=>{const dot=document.createElement("span");if(day.completed)dot.classList.add("done");dot.title=day.title+(day.completed?" — выполнено":" — не выполнено");progress.append(dot);});
        const footer=document.createElement("span");footer.className="aw-user-footer";
        const result=document.createElement("span");result.textContent=(participant.completed_days||0)+" / 5 дней";
        const open=document.createElement("span");open.textContent="Открыть результаты ↗";
        footer.append(result,open);button.append(icon,name,meta,progress,footer);grid.append(button);
      });
      section.append(heading,grid);root.append(section);
    });
  }
  function openAutumnWeekParticipant(classIndex,participantIndex){
    const group=autumnWeekReportCache?.classes?.[classIndex],participant=group?.participants?.[participantIndex];
    if(!group||!participant)return;
    byId("autumnWeekParticipantsView").hidden=true;
    byId("autumnWeekParticipantDetail").hidden=false;
    byId("autumnWeekDetailHeading").innerHTML='<span class="muted-tag">НЕДЕЛЯ ПСИХОЛОГИИ · '+autumnWeekEscape(group.class_name||"Класс не указан")+'</span><h3>'+autumnWeekEscape(participant.label||"Участник")+'</h3><p>'+autumnWeekEscape(participant.participant_type_label||"Участник")+' · выполнено '+Number(participant.completed_days||0)+' из 5 заданий</p>';
    const root=byId("autumnWeekDetailDays");root.replaceChildren();
    (participant.days||[]).forEach(day=>{
      const card=document.createElement("section");card.className="aw-day-card";
      const head=document.createElement("div");head.className="aw-day-head";
      const title=document.createElement("div");title.className="aw-day-title";title.textContent="ДЕНЬ "+day.number+" · "+day.date_label+" — "+day.title;
      const state=document.createElement("span");state.className="aw-day-state"+(day.completed?"":" pending");state.textContent=day.completed?"✓ Выполнено":"Не выполнено";
      head.append(title,state);card.append(head);
      if(day.completed&&Array.isArray(day.answers)&&day.answers.length){
        day.answers.forEach(answer=>{
          const row=document.createElement("div");row.className="aw-answer";
          const label=document.createElement("div");label.className="aw-answer-label";label.textContent=answer.label||"Ответ";
          const value=document.createElement("div");value.className="aw-answer-value";value.textContent=String(answer.value??"");
          row.append(label,value);card.append(row);
        });
      }else{
        const empty=document.createElement("div");empty.className="aw-empty";
        empty.textContent=day.completed?"Для этого дня сохранён статус выполнения, но ответов нет.":"Задание в этот день пока не выполнено.";
        card.append(empty);
      }
      root.append(card);
    });
  }
  byId("autumnWeekOpenFolder").addEventListener("click",async()=>{
    byId("autumnWeekPageIntro").hidden=true;
    byId("autumnWeekFolderView").hidden=true;
    byId("autumnWeekParticipantDetail").hidden=true;
    byId("autumnWeekParticipantsView").hidden=false;
    byId("autumnWeekParticipantsStatus").hidden=false;
    byId("autumnWeekParticipantsStatus").textContent="Загружаем результаты участников…";
    byId("autumnWeekClassGroups").replaceChildren();
    try{renderAutumnWeekParticipants(await loadAutumnWeekReport());}
    catch(error){byId("autumnWeekParticipantsStatus").hidden=false;byId("autumnWeekParticipantsStatus").textContent="Не удалось загрузить результаты. Нажмите «Обновить» и попробуйте ещё раз.";}
    scrollToPageTop();
  });
  byId("autumnWeekBackToFolders").addEventListener("click",resetAutumnWeekView);
  byId("autumnWeekBackToParticipants").addEventListener("click",()=>{byId("autumnWeekParticipantDetail").hidden=true;byId("autumnWeekParticipantsView").hidden=false;});
  byId("autumnWeekRefresh").addEventListener("click",async()=>{
    const button=byId("autumnWeekRefresh");button.disabled=true;
    byId("autumnWeekParticipantsStatus").hidden=false;byId("autumnWeekParticipantsStatus").textContent="Обновляем результаты…";
    try{renderAutumnWeekParticipants(await loadAutumnWeekReport(true));}
    catch(error){byId("autumnWeekParticipantsStatus").textContent="Не удалось обновить данные. Попробуйте ещё раз.";}
    finally{button.disabled=false;}
  });
  byId("autumnWeekClassGroups").addEventListener("click",event=>{
    const card=event.target.closest("[data-aw-class-index][data-aw-participant-index]");if(!card)return;
    openAutumnWeekParticipant(Number(card.dataset.awClassIndex),Number(card.dataset.awParticipantIndex));scrollToPageTop();
  });

  let psyspaceScrollFrame=0;
  const pageScrollToggle=byId("pageScrollToggle");

  // Когда следующая вложенная кнопка «Назад» доходит до липкой позиции,
  // предыдущая панель скрывается, сохраняя место в потоке. При прокрутке вверх
  // она автоматически появляется снова. Правило едино для всех разделов.
  function updateFolderBackbarHandoff(){
    const stickyTop=window.matchMedia("(max-width:760px)").matches?82:104;
    document.querySelectorAll(".page-view.active").forEach(page=>{
      const bars=Array.from(page.querySelectorAll(".folder-backbar")).filter(bar=>{
        if(bar.closest("[hidden]"))return false;
        if(!bar.getClientRects().length)return false;
        const style=window.getComputedStyle(bar);
        return style.display!=="none"&&style.position==="sticky";
      });
      let currentIndex=0;
      for(let i=1;i<bars.length;i++){
        const rect=bars[i].getBoundingClientRect();
        if(rect.top<=stickyTop+1&&rect.bottom>stickyTop)currentIndex=i;
      }
      bars.forEach((bar,index)=>bar.classList.toggle("folder-backbar--covered",index<currentIndex));
    });
  }

  function updatePageScrollToggle() {
    updateFolderBackbarHandoff();
    if(!pageScrollToggle)return;
    const maxScroll=Math.max(0,document.documentElement.scrollHeight-window.innerHeight);
    const canScroll=maxScroll>24;
    const atBottom=window.scrollY>=maxScroll-70;
    pageScrollToggle.hidden=!canScroll;
    pageScrollToggle.dataset.direction=atBottom?"up":"down";
    pageScrollToggle.textContent=atBottom?"↑":"↓";
    pageScrollToggle.setAttribute("aria-label",atBottom?"Вернуться к началу страницы":"Прокрутить страницу вниз");
    pageScrollToggle.title=atBottom?"К началу страницы":"Вниз страницы";
  }
  function schedulePageScrollToggleUpdate() {
    if(psyspaceScrollFrame)return;
    psyspaceScrollFrame=window.requestAnimationFrame(()=>{psyspaceScrollFrame=0;updatePageScrollToggle();});
  }
  if(pageScrollToggle){
    pageScrollToggle.addEventListener("click",()=>{
      const maxScroll=Math.max(0,document.documentElement.scrollHeight-window.innerHeight);
      if(pageScrollToggle.dataset.direction==="up"){
        window.scrollTo({top:0,left:0,behavior:"smooth"});
      }else{
        window.scrollTo({top:maxScroll,left:0,behavior:"smooth"});
      }
    });
    window.addEventListener("scroll",schedulePageScrollToggleUpdate,{passive:true});
    window.addEventListener("resize",schedulePageScrollToggleUpdate);
    const scrollContentObserver=new MutationObserver(schedulePageScrollToggleUpdate);
    scrollContentObserver.observe(document.querySelector(".main"),{childList:true,subtree:true,attributes:true,attributeFilter:["hidden"]});
    schedulePageScrollToggleUpdate();
  }

  function scrollToPageTop() {
    // Единое правило для всех вложенных экранов: после смены содержимого
    // возвращаем документ к самому верху, не вычисляя положение кнопок.
    window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
      window.scrollTo({top:0,left:0,behavior:"smooth"});
      schedulePageScrollToggleUpdate();
    }));
  }

  // Любая кнопка возврата во всех разделах возвращает страницу к самому верху.
  document.addEventListener("click",event=>{
    if(!event.target.closest?.(".folder-backbar .secondary-btn"))return;
    scrollToPageTop();
  });

  function showPage(name) {
    if (!pageNames[name]) return;
    if (!hasSidebarMenuPage(name)) { showPage("home"); return; }
    if (name === "audit" && !hasPermission("audit.view")) return;
    if (name === "trust-box" && !["admin","psychologist"].includes(psyspaceCurrentUser?.role)) return;
    if (name === "autumn-week" && !["admin","psychologist"].includes(psyspaceCurrentUser?.role)) return;
    if (name === "settings" && (!psyspaceCurrentUser || psyspaceCurrentUser.role !== "admin")) return;
    if (["students","class-list","class-workspace","class-catalog","student-cards","student-support","student-support-add","student-support-class","student-archive"].includes(name) && !hasPermission("students.view")) return;
    if (["students","class-list","class-workspace","class-catalog","student-cards"].includes(name) && !hasPermission("classes.view")) return;
    if (["student-support","student-support-add","student-support-class"].includes(name) && !hasPermission("support.view")) return;
    if (name === "student-support-add" && !hasPermission("support.manage")) return;
    if (name === "student-archive" && !hasPermission("students.archive")) return;
    if (name === "diagnostics" && !(hasPermission("diagnostics.view") || hasPermission("diagnostics.manage"))) return;
    document.querySelectorAll(".page-view").forEach(el => el.classList.toggle("active", el.id === "page-" + name));
    const activePageView=byId("page-"+name);
    if(name!=="home"&&activePageView){
      let closeControl=activePageView.querySelector(".orbit-page-close");
      if(!closeControl){
        closeControl=document.createElement("button");closeControl.type="button";closeControl.className="orbit-page-close";closeControl.setAttribute("aria-label","Закрыть раздел и вернуться на главную");closeControl.innerHTML="<span aria-hidden='true'>×</span> Закрыть раздел";
        closeControl.addEventListener("click",()=>showPage("home"));
        activePageView.prepend(closeControl);
      }
    }
    let activeNavPage=breadcrumbParents[name]||name;while(breadcrumbParents[activeNavPage])activeNavPage=breadcrumbParents[activeNavPage];
    document.querySelectorAll(".nav button, .orbit-nav button[data-page]").forEach(el => el.classList.toggle("active", el.dataset.page === activeNavPage));
    byId("orbitMoreMenu")?.setAttribute("hidden","");
    renderPageBreadcrumb(name);
    savePsyspaceRoute({page:name,view:"main",classId:null});
    byId("sidebar").classList.remove("open");
    byId("sidebarBackdrop").classList.remove("visible");
    byId("mobileMenu").setAttribute("aria-expanded","false");
    // На iOS CSS scroll-behavior:smooth может игнорировать instant при SPA-переходах.
    // Временно отключаем плавную прокрутку и сбрасываем все возможные scroll-root.
    const htmlScrollBehavior = document.documentElement.style.scrollBehavior;
    document.documentElement.style.scrollBehavior = "auto";
    const scrollRoot = document.scrollingElement || document.documentElement;
    scrollRoot.scrollTop = 0;
    document.documentElement.scrollTop = 0;
    document.body.scrollTop = 0;
    window.scrollTo(0, 0);
    requestAnimationFrame(() => {
      scrollRoot.scrollTop = 0;
      document.documentElement.scrollTop = 0;
      document.body.scrollTop = 0;
      window.scrollTo(0, 0);
      document.documentElement.style.scrollBehavior = htmlScrollBehavior;
      schedulePageScrollToggleUpdate();
    });
    if (name === "class-list" || (name === "students" && isClassTeacher())) loadClasses();
    if (name === "student-support") loadStudentSupportFolders();
    if (name === "student-cards") loadStudentCards();
    if (name === "student-support-class") loadStudentSupportCatalog();
    if (name === "student-archive") loadStudentArchiveCatalog();
    if (name === "settings") { closeSettingsSection(false); loadAdminPanel(); }
    if (name === "audit") loadAudit("auditPageList");
    if (name === "home" && psyspaceAuthReady) { initHomeCalendarControls(); loadHomeUpcomingEvents(); loadHomeActiveTestings(); loadHomeMiniCalendar(); loadHomeConsultationCount(); }
    if (name === "calendar" && psyspaceAuthReady) loadPsyspaceCalendar();
    if (name === "class-catalog") loadStudents();
    if (name === "diagnostics") {
      closeDiagnosticsCatalog();
      loadSociometryClasses();
    }
    if (["consultations","development","prevention"].includes(name)) {
      closeWorkClassCatalog(name);
      loadWorkClassFolders();
    }
    if (name === "autumn-week") {
      resetAutumnWeekView();
      loadAutumnWeekReport().catch(()=>{});
    }
  }

  document.addEventListener("keydown",event=>{if(event.key==="Escape"){const active=document.querySelector(".page-view.active:not(#page-home)");if(active)showPage("home");}});
  byId("homeActiveTestingAll")?.addEventListener("click",async()=>{
    if(!hasPermission("diagnostics.view")&&!hasPermission("diagnostics.manage"))return;
    try{
      showPage("diagnostics");
      await loadSociometryClasses();
      // Открываем именно раздел «Результаты тестирований», затем общий архив
      // через тот же интерфейс, что и кнопка «Показать все тестирования».
      openDiagnosticsClassCatalog();
      byId("showAllDiagnosticsTests")?.click();
    }catch(error){console.warn("Не удалось открыть общий архив тестирований:",error);}
  });
  byId("openDiagnosticsCatalog").addEventListener("click", openDiagnosticsCatalog);
  byId("openTestingRequest").addEventListener("click",openTestingRequestPanel);
  byId("closeTestingRequest").addEventListener("click",closeTestingRequestPanel);
  byId("testingRequestForm").addEventListener("submit",async event=>{
    event.preventDefault();
    const classId=Number(byId("testingRequestClass").value),methodKey=byId("testingRequestMethod").value;
    const date=byId("testingRequestDate").value,time=byId("testingRequestTime").value;
    const status=byId("testingRequestStatus"),button=byId("submitTestingRequest");
    status.classList.remove("is-error");
    if(!classId||!methodKey||!date||!time){status.textContent="Заполните класс, методику, дату и время.";status.classList.add("is-error");return;}
    if(!psyspaceMethodIsVisible(methodKey)){status.textContent="Эта методика сейчас недоступна в каталоге.";status.classList.add("is-error");return;}
    button.disabled=true;status.textContent="Отправляем запрос психологам…";
    try{
      const result=await apiRequest("api/testing-request.php",{method:"POST",body:JSON.stringify({class_id:classId,method_key:methodKey,start_at:date+"T"+time})});
      status.textContent="Запрос отправлен психологам. Событие «Тестирование для "+result.class_name+"» добавлено в их календарь на "+result.date_label+".";
      byId("testingRequestForm").reset();
      byId("testingRequestTime").value="10:00";
      const d=new Date();d.setDate(d.getDate()+1);byId("testingRequestDate").value=d.getFullYear()+"-"+String(d.getMonth()+1).padStart(2,"0")+"-"+String(d.getDate()).padStart(2,"0");
    }catch(error){
      const messages={forbidden:"У вашей учётной записи нет доступа к выбранному классу.",method_unavailable:"Выбранная методика скрыта или недоступна.",invalid_datetime:"Проверьте дату и время.",datetime_in_past:"Нельзя запросить тестирование на прошедшее время.",invalid_class:"Выбранный класс недоступен."};
      status.textContent=messages[error.message]||"Не удалось отправить запрос. Попробуйте ещё раз.";
      status.classList.add("is-error");
    }finally{button.disabled=false;}
  });
  byId("backFromDiagnosticsCatalog").addEventListener("click", closeDiagnosticsCatalog);
  byId("openDiagnosticsClassCatalog").addEventListener("click", openDiagnosticsClassCatalog);
  byId("backFromDiagnosticsClasses").addEventListener("click", closeDiagnosticsCatalog);
  // Создание обычного социометрического тестирования: обязательно отменяем
  // нативную отправку формы, иначе браузер перезагружает кабинет и теряет ответ API.
  byId("sociometryCreateForm").addEventListener("submit",async event=>{
    event.preventDefault();
    if(!hasPermission("diagnostics.manage")||psyspaceCurrentUser?.role==="class_teacher")return;
    if(!psyspaceMethodIsVisible("sociometry")){
      alert("Социометрия скрыта администратором каталога. Верните её в каталог, чтобы создать новое тестирование.");
      return;
    }
    const classId=Number(byId("sociometryCreateClass").value);
    const title=byId("sociometryTitle").value.trim()||"Социометрия";
    if(!classId){alert("Выберите класс для тестирования.");byId("sociometryCreateClass").focus();return;}
    const button=event.submitter||byId("sociometryCreateForm").querySelector('button[type="submit"]');
    if(button)button.disabled=true;
    try{
      const data=await apiRequest("api/sociometry-admin.php",{
        method:"POST",
        body:JSON.stringify({class_id:classId,title})
      });
      const url=new URL(data.url,location.href).href;
      const box=byId("sociometryCreatedLink");
      box.replaceChildren();
      const note=document.createElement("p");
      note.className="data-status";
      note.textContent="Тестирование создано. Покажите ученикам QR-код и подготовьте индивидуальные PIN-коды.";
      const link=document.createElement("a");
      link.href=url;link.target="_blank";link.rel="noopener";
      link.textContent="Открыть ученическую ссылку";
      link.style.overflowWrap="anywhere";
      box.append(note,link);
      openSociometryQr(url,title,Number(data.session_id),classId);
    }catch(error){
      if(error.message==="class_needs_two_students"){
        alert("Для проведения социометрии в классе должно быть не менее двух активных учащихся.");
      }else if(error.message==="method_unavailable"){
        alert("Социометрия скрыта администратором каталога. Верните её в каталог, чтобы создать новое тестирование.");
      }else if(error.message==="forbidden"){
        alert("У вашей учётной записи нет права создавать тестирования для выбранного класса.");
      }else{
        alert("Не удалось создать тестирование. Проверьте, что SQL-миграция каталога методик применена, и повторите попытку.");
      }
    }finally{
      if(button)button.disabled=false;
    }
  });
  byId("methodCatalogAdminSelect").addEventListener("change",()=>{byId("hideMethodCatalogButton").disabled=!byId("methodCatalogAdminSelect").value;});
  byId("hideMethodCatalogButton").addEventListener("click",()=>{const key=byId("methodCatalogAdminSelect").value;if(key)changeMethodCatalogVisibility(key,"hide");});
  byId("backFromDiagnosticsMethod").addEventListener("click", goToMethodCatalogRoot);
  byId("backOneFromDiagnosticsMethod").addEventListener("click", goBackOneMethodLevel);
  byId("openConsultationsFolders").addEventListener("click",()=>openWorkClassCatalog("consultations"));
  byId("openConsultationBooking")?.addEventListener("click",openConsultationBookingModal);
  byId("backFromConsultationsFolders").addEventListener("click",()=>closeWorkClassCatalog("consultations"));
  byId("openDevelopmentFolders").addEventListener("click",()=>openWorkClassCatalog("development"));
  byId("backFromDevelopmentFolders").addEventListener("click",()=>closeWorkClassCatalog("development"));
  byId("openPreventionFolders").addEventListener("click",()=>openWorkClassCatalog("prevention"));
  byId("backFromPreventionFolders").addEventListener("click",()=>closeWorkClassCatalog("prevention"));

  byId("backFromDiagnosticsFolder").addEventListener("click", () => {
    byId("sociometryFolder").hidden=true;
    byId("methodTestFolder").hidden=true;
    const aggregate=byId("diagnosticsAggregateFolder");if(aggregate)aggregate.hidden=true;
    byId("sociometryResults").hidden=true;
    setDiagnosticsFolderView(false);
  });

  let frontTestSessionCache=[];
  let frontTestDetailCache=null;
  let psyspaceFrontTestMethodReturnContext=null;
  let psyspaceSociometryInsightReturnContext=null;
  async function renderFrontTestCreateChoices(){
    await psyspaceFrontMethodSetupRead();
    const options=psyspaceFrontMethodSetupOptions();
    const configured=psyspaceFrontMethodSetupKeys.filter(key=>options.some(item=>item[0]===key));
    const configuredRadio=byId("frontTestSourceConfigured");
    const customRadio=byId("frontTestSourceCustom");
    const summary=byId("frontTestConfiguredSummary"),custom=byId("frontTestCustomMethods");
    const configuredCard=configuredRadio.closest(".front-test-source-card");
    const customCard=customRadio.closest(".front-test-source-card");
    configuredCard.classList.toggle("is-selected",configuredRadio.checked);
    customCard.classList.toggle("is-selected",customRadio.checked);
    customCard.classList.toggle("is-disabled",customRadio.disabled);
    configuredRadio.disabled=!configured.length;
    configuredRadio.checked=!!configured.length;
    customRadio.checked=!configured.length;
    summary.replaceChildren();
    if(configured.length){
      const heading=document.createElement("div");heading.className="front-test-selected-heading";
      const title=document.createElement("strong");title.textContent="В комплекс войдут";
      const count=document.createElement("span");count.textContent=configured.length+" "+(configured.length===1?"методика":configured.length<5?"методики":"методик");
      heading.append(title,count);
      const list=document.createElement("ol");list.className="front-test-selected-list";
      configured.forEach((key,index)=>{const li=document.createElement("li");const number=document.createElement("span");number.className="front-test-selected-number";number.textContent=String(index+1);const name=document.createElement("span");name.textContent=psyspaceMethodTitle(key);li.append(number,name);list.append(li);});
      summary.append(heading,list);
    }else{
      const note=document.createElement("p");note.className="data-status";note.textContent="Сохранённая настройка пока не содержит доступных методик. Выберите самостоятельный набор или сначала заполните настройку в каталоге.";summary.append(note);
    }
    custom.replaceChildren();
    options.forEach(([key,title])=>{
      const label=document.createElement("label");label.className="front-test-method-option";
      const input=document.createElement("input");input.type="checkbox";input.name="frontTestMethod";input.value=key;
      input.checked=configured.length?configured.includes(key):key==="sociometry";
      const caption=document.createElement("span");caption.className="front-test-method-option-title";caption.textContent=title;
      const check=document.createElement("span");check.className="front-test-method-option-check";check.setAttribute("aria-hidden","true");check.textContent="✓";
      label.append(input,caption,check);custom.append(label);
    });
    custom.hidden=!customRadio.checked;
    summary.hidden=customRadio.checked;
  }
  function populateFrontTestCreateClasses(){
    const select=byId("frontTestCreateClass");
    if(!select)return;
    const selectedValue=select.value;
    select.replaceChildren(new Option("Выберите класс",""));
    psyspaceClasses.forEach(item=>select.append(new Option(item.name+(item.academic_year?" · "+item.academic_year:""),String(item.id))));
    if(selectedValue&&Array.from(select.options).some(option=>option.value===selectedValue))select.value=selectedValue;
  }
  async function openFrontTestCreateScreen(){
    if(!hasPermission("diagnostics.manage"))return;
    await psyspaceFrontMethodSetupRead();
    // Показываем форму сразу: сетевой запрос за классами не должен блокировать навигацию.
    byId("diagnosticsLanding").hidden=true;
    byId("diagnosticsPageIntro").hidden=true;
    byId("diagnosticsMethodsDropdown").hidden=true;
    byId("diagnosticsClassesDropdown").hidden=true;
    byId("diagnosticsMethodScreen").hidden=true;
    byId("frontTestCreateScreen").hidden=false;
    populateFrontTestCreateClasses();
    await renderFrontTestCreateChoices();
    savePsyspaceRoute({page:"diagnostics",view:"front-test-create"});
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics"},{label:"Фронтальное тестирование"}]);
    scrollToPageTop();
    if(!psyspaceClasses.length){
      loadSociometryClasses().then(populateFrontTestCreateClasses).catch(()=>{});
    }
  }
  async function loadFrontTestFolder(){
    const classId=Number(byId("sociometryClass").value);
    const selected=psyspaceClasses.find(x=>Number(x.id)===classId);
    if(!classId||!selected)return;
    byId("frontTestFolderTitle").textContent="Фронтальное тестирование · "+selected.name;
    byId("frontTestDetail").hidden=true;
    byId("frontTestSessions").hidden=false;
    const wrap=byId("frontTestSessions");wrap.replaceChildren();
    try{
      const data=await apiRequest("api/front-test-admin.php?class_id="+encodeURIComponent(classId));
      frontTestSessionCache=data.sessions||[];
      const sortByDate=(x,y)=>new Date(y.created_at)-new Date(x.created_at);
      const active=frontTestSessionCache.filter(item=>item.status==="open").sort(sortByDate);
      const completed=frontTestSessionCache.filter(item=>item.status!=="open").sort(sortByDate);
      const makeSection=(title,items,isActive)=>{
        const section=document.createElement("section");section.className="sociometry-session-group"+(isActive?" active":" completed");
        const heading=document.createElement("h4");heading.className="sociometry-session-group-title";heading.textContent=title+" · "+items.length;section.append(heading);
        if(!items.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent=isActive?"Сейчас нет фронтальных тестирований в работе.":"Завершённых фронтальных тестирований пока нет.";section.append(empty);}
        items.forEach(item=>{
          const cardWrap=document.createElement("div");cardWrap.className="sociometry-session-card-wrap";
          const card=document.createElement("button");card.type="button";card.className="sociometry-session-card"+(isActive?" is-active":" is-completed");
          card.addEventListener("click",()=>openFrontTestDetail(classId,item));
          const top=document.createElement("span");top.className="sociometry-session-card-top";
          const kind=document.createElement("small");kind.className="sociometry-method-label";kind.textContent="▣ Фронтальный комплекс";
          const state=document.createElement("small");state.className="sociometry-session-state";state.textContent=isActive?"● В РАБОТЕ":"✓ ЗАВЕРШЕНО";top.append(kind,state);
          const name=document.createElement("strong");name.className="sociometry-session-name";name.textContent=item.title||"Фронтальное тестирование";
          const meta=document.createElement("span");meta.className="sociometry-session-card-meta";
          const dates=document.createElement("span");dates.className="sociometry-session-dates";
          const date=document.createElement("span");date.className="sociometry-session-date";date.textContent=formatSociometryStartDate(item.created_at);dates.append(date);
          if(!isActive){const closed=document.createElement("span");closed.className="sociometry-session-completed-date";closed.textContent=formatSociometryCompletionDate(item.closed_at);dates.append(closed);}
          const done=Math.max(0,Number(item.completed_students)||0),total=Math.max(0,Number(item.students_total)||0);
          const progress=document.createElement("span");progress.className="sociometry-session-progress-badge";
          const percent=total?Math.min(100,done/total*100):0;progress.style.setProperty("--progress",percent+"%");
          progress.setAttribute("role","img");progress.setAttribute("aria-label","Завершили комплекс: "+done+" из "+total+" учащихся");
          const inner=document.createElement("span");inner.className="sociometry-session-progress-badge-inner";inner.textContent=done+"/"+total;progress.append(inner);
          meta.append(dates,progress);
          const arrow=document.createElement("span");arrow.className="sociometry-session-arrow";arrow.textContent="Открыть тестирование →";
          card.append(top,name,meta,arrow);cardWrap.append(card);section.append(cardWrap);
        });
        wrap.append(section);
      };
      makeSection("Активные тестирования",active,true);
      makeSection("Завершённые тестирования",completed,false);
    }catch(e){const p=document.createElement("p");p.className="data-status";p.textContent="Не удалось загрузить фронтальные тестирования. Проверьте разрешения и наличие миграции БД.";wrap.append(p);}
  }
  async function refreshFrontTestFolder(){
    await loadFrontTestFolder();
    byId("diagnosticsClassFolder").hidden=true;
    byId("sociometryFolder").hidden=true;
    byId("frontTestFolder").hidden=false;
    savePsyspaceRoute({page:"diagnostics",view:"front-test-folder",classId:Number(byId("sociometryClass").value)||null});
    scrollToPageTop();
  }

  async function openFrontTestDetail(classId,item){
    psyspaceSociometryInsightReturnContext=null;
    const folder=byId("frontTestFolder"),detail=byId("frontTestDetail"),list=byId("frontTestSessions"),actions=byId("frontTestDetailActions");
    // Keep the detail inside a visible parent regardless of the entry point
    // (aggregate list or the dedicated front-testing folder).
    folder.hidden=false;list.hidden=true;detail.hidden=false;
    detail.setAttribute("aria-busy","true");
    try{
      const data=await apiRequest("api/front-test-admin.php?class_id="+encodeURIComponent(classId)+"&session_id="+encodeURIComponent(item.id));
      frontTestDetailCache=data;
      const isOpen=data.session.status==="open";
      const canManage=hasPermission("diagnostics.manage")&&psyspaceCurrentUser?.role!=="class_teacher";
      list.hidden=true;detail.hidden=false;
      psyspaceSetFolderBackLabel("backFromFrontTestFolder","← Все тестирования");
      psyspaceSetDetailBackbarHidden("frontTestDetail",true);
      const selectedClass=psyspaceClasses.find(entry=>Number(entry.id)===Number(classId));
      byId("frontTestDetailTitle").textContent=(data.session.title||"Фронтальное тестирование")+" · "+(selectedClass?.name||"Класс");
      const status=byId("frontTestDetailStatus");
      status.textContent=isOpen?"● Тестирование в работе":"✓ Тестирование завершено";
      status.className="muted-tag "+(isOpen?"sociometry-status-active":"sociometry-status-complete");
      const total=Math.max(0,Number(data.students_total)||0);
      const done=Math.max(0,Number(data.completed_students)||0);
      renderSociometrySessionOverview({created_at:data.session.created_at,closed_at:data.session.closed_at,response_count:done,students_total:total},isOpen,"frontTestDetailMeta");

      const methodBox=byId("frontTestDetailMethods");methodBox.replaceChildren();methodBox.className="front-test-method-results";
      const heading=document.createElement("div");heading.className="front-test-method-results-heading";
      const headingTitle=document.createElement("strong");headingTitle.textContent="Методики этого комплекса";
      const headingCount=document.createElement("span");const methodCount=(data.methods||[]).length;
      headingCount.textContent=methodCount+" "+(methodCount===1?"папка":methodCount<5?"папки":"папок");
      heading.append(headingTitle,headingCount);
      const cokExportButton=document.createElement("button");
      cokExportButton.type="button";
      cokExportButton.className="front-test-cok-export-btn";
      cokExportButton.textContent="Файл КОК";
      cokExportButton.title="Скачать Excel-файл результатов этого класса";
      cokExportButton.addEventListener("click",async()=>{
        if(cokExportButton.disabled)return;
        cokExportButton.disabled=true;
        cokExportButton.textContent="Формируем…";
        try{
          const exportUrl=new URL("api/cok-export.php",location.href);
          exportUrl.searchParams.set("class_id",String(classId));
          exportUrl.searchParams.set("session_id",String(item.id));
          const response=await fetch(exportUrl.toString(),{method:"GET",credentials:"same-origin",headers:{"Accept":"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"}});
          if(!response.ok){
            let reason="Не удалось сформировать файл КОК.";
            try{const payload=await response.json();if(payload?.error==="export_failed")reason="Не удалось сформировать Excel. Проверьте доступность PHP ZIP/XML на сервере.";else if(payload?.error==="forbidden")reason="Недостаточно прав для экспорта результатов.";}catch(_){}
            throw new Error(reason);
          }
          const blob=await response.blob();
          const objectUrl=URL.createObjectURL(blob);
          const link=document.createElement("a");
          link.href=objectUrl;
          link.download="Файл КОК — "+String(selectedClass?.name||"класс")+".xlsx";
          document.body.append(link);
          link.click();
          link.remove();
          window.setTimeout(()=>URL.revokeObjectURL(objectUrl),1500);
        }catch(error){
          console.error("KOK export failed:",error);
          alert(error?.message||"Не удалось скачать файл КОК. Попробуйте ещё раз.");
        }finally{
          cokExportButton.disabled=false;
          cokExportButton.textContent="Файл КОК";
        }
      });
      heading.append(cokExportButton);
      const grid=document.createElement("div");grid.className="sociometry-results-folder-grid front-test-method-results-grid";
      (data.methods||[]).forEach(m=>{
        const methodTitle=m.method_key==="sociometry"?"Социометрия":psyspaceMethodTitle(String(m.method_key||""));
        if(Number(m.method_session_id)>0){
          const isSocio=m.method_key==="sociometry";
          const card=document.createElement("button");card.type="button";card.className="sociometry-results-folder-card front-test-method-result-card";
          card.setAttribute("aria-label","Открыть результаты методики: "+methodTitle);
          const top=document.createElement("span");top.className="sociometry-results-folder-top";
          const icon=document.createElement("span");icon.className="sociometry-results-folder-icon";icon.textContent=isSocio?"📊":"📝";
          const arrow=document.createElement("span");arrow.className="sociometry-results-folder-arrow";arrow.textContent="↗";top.append(icon,arrow);
          const name=document.createElement("strong");name.textContent=methodTitle;
          const note=document.createElement("span");note.className="sociometry-results-folder-description";
          note.textContent=isSocio?"Участие класса, социометрическая сводка и индивидуальные ответы":"Ответы учащихся и аналитические разделы методики";
          const responseCount=Math.max(0,Number(m.response_count)||0);
          const count=document.createElement("span");count.className="sociometry-results-folder-count";
          count.textContent=responseCount+" "+(responseCount===1?"ответ":responseCount<5?"ответа":"ответов");
          card.append(top,name,note,count);
          if(isSocio){
            card.addEventListener("click",()=>{
              psyspaceSociometryInsightStack=[];psyspaceCurrentSociometryInsight=null;
              psyspaceSociometryInsightReturnContext={classId:Number(classId),frontSessionId:Number(item.id),frontTitle:String(data.session.title||"Фронтальное тестирование"),methodTitle};
              loadSociometryResults(Number(classId),Number(m.method_session_id),true);
            });
          }else{
            card.addEventListener("click",async()=>{
              psyspaceFrontTestMethodReturnContext={classId:Number(classId),frontSessionId:Number(item.id)};
              byId("frontTestFolder").hidden=true;byId("methodTestFolder").hidden=false;
              const childItem={id:Number(m.method_session_id),method_key:String(m.method_key),title:String(m.title||methodTitle),status:String(m.method_status||"open"),created_at:m.created_at,closed_at:m.closed_at,response_count:responseCount,students_total:total,front_test_parent:true};
              await openExtraMethodResult(Number(classId),childItem);
              psyspaceSetFolderBackLabel("backFromMethodTestFolder","← Фронтальное тестирование");
            });
          }
          grid.append(card);
        }else{
          const empty=document.createElement("p");empty.className="data-status";empty.textContent=methodTitle+" · результаты пока недоступны";grid.append(empty);
        }
      });
      if(!methodCount){const empty=document.createElement("p");empty.className="data-status";empty.textContent="В этом комплексе пока нет подключённых методик.";grid.append(empty);}
      methodBox.append(heading,grid);

      actions.replaceChildren();actions.className="sociometry-actions-layout";
      const groups={};
      const getGroup=(key,title,subtitle)=>{
        if(groups[key])return groups[key];
        const section=document.createElement("section");section.className="sociometry-action-group";
        const head=document.createElement("div");head.className="sociometry-action-group-head";
        const h=document.createElement("h4");h.textContent=title;
        const p=document.createElement("p");p.textContent=subtitle;head.append(h,p);
        const buttons=document.createElement("div");buttons.className="sociometry-action-grid";
        section.append(head,buttons);actions.append(section);groups[key]=buttons;return buttons;
      };
      const addAction=(key,title,subtitle,icon,label,description,handler,kind="")=>{
        const buttons=getGroup(key,title,subtitle);
        const button=document.createElement("button");button.type="button";
        button.className="sociometry-action-card"+(kind==="danger"?" is-danger":"");
        const symbol=document.createElement("span");symbol.className="sociometry-action-icon";symbol.textContent=icon;
        const copy=document.createElement("span");copy.className="sociometry-action-copy";
        const caption=document.createElement("strong");caption.textContent=label;
        const note=document.createElement("small");note.textContent=description;copy.append(caption,note);
        const arrow=document.createElement("span");arrow.className="sociometry-action-arrow";arrow.textContent="›";
        button.append(symbol,copy,arrow);button.addEventListener("click",handler);buttons.append(button);return button;
      };
      if(isOpen&&canManage){
        addAction("control","Управление тестированием","Инструменты для организации и завершения общего комплекса","🔢","PIN-коды учеников","Показать основные PIN-коды учащихся",()=>openSociometryPins(Number(classId),Number(item.id),String(data.session.title||"Фронтальное тестирование"),"front"));
        if(data.session.public_token){
          addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","🛟","Резервные PIN-коды","Отдельный служебный список для восстановления незавершённых попыток",()=>openSociometryRecoveryPins(Number(classId),Number(item.id),String(data.session.title||"Фронтальное тестирование"),"front"));
          addAction("control","Управление тестированием","Инструменты для организации и завершения общего комплекса","▦","Ссылка и QR-код","Открыть QR-код и счётчик подключений в фирменном окне PsySpace",()=>{
          const url=new URL("front-test.html",location.href);url.searchParams.set("token",data.session.public_token);
          openSociometryQr(url.href,String(data.session.title||"Фронтальное тестирование"),Number(item.id),Number(classId),"front");
          });
        }
        addAction("control","Управление тестированием","Инструменты для организации и завершения общего комплекса","✓","Завершить тестирование","Закрыть комплекс и зафиксировать полученные результаты",async()=>{
          if(!confirm("Завершить фронтальное тестирование? После этого ученики не смогут отправлять ответы."))return;
          try{await apiRequest("api/front-test-admin.php",{method:"PATCH",body:JSON.stringify({session_id:Number(item.id),action:"close"})});await loadFrontTestFolder();}
          catch(e){alert("Не удалось завершить комплекс.");}
        },"danger");
      }
      if(psyspaceCurrentUser?.role==="admin"){
        addAction("delete","Безвозвратное удаление","Удаление карточки комплекса и всех связанных результатов","🗑","Удалить тестирование безвозвратно","Удалить этот комплекс из истории без возможности восстановления",()=>deleteDiagnosticSession("front_test",Number(item.id),data.session.title,refreshFrontTestFolder),"danger");
      }
      scrollToPageTop();
    }catch(e){
      detail.hidden=false;list.hidden=true;
      const message=document.createElement("p");message.className="data-status";
      message.textContent="Не удалось загрузить содержимое фронтального тестирования. Обновите экран и попробуйте ещё раз.";
      const methods=byId("frontTestDetailMethods");methods.replaceChildren(message);
      console.error("openFrontTestDetail failed:",e);
    }finally{detail.removeAttribute("aria-busy");}
  }
  function collapseFrontMethodSetup(){
    const button=byId("frontMethodSetupToggle"),body=byId("frontMethodSetupBody");
    if(!button||!body)return;
    button.setAttribute("aria-expanded","false");body.hidden=true;
    const picker=byId("frontMethodPicker");if(picker)picker.hidden=true;
  }
  byId("frontMethodSetupToggle").addEventListener("click",()=>{
    const button=byId("frontMethodSetupToggle"),body=byId("frontMethodSetupBody");
    const expanded=button.getAttribute("aria-expanded")==="true";
    button.setAttribute("aria-expanded",String(!expanded));body.hidden=expanded;
  });
  byId("frontMethodAddButton").addEventListener("click",openFrontMethodPicker);
  byId("frontMethodPickerSelect").addEventListener("change",()=>{byId("frontMethodPickerConfirm").disabled=!byId("frontMethodPickerSelect").value;});
  byId("frontMethodPickerConfirm").addEventListener("click",addFrontMethodFromPicker);
  byId("frontMethodPickerCancel").addEventListener("click",closeFrontMethodPicker);
  byId("openFrontTestCreate").addEventListener("click",()=>openFrontTestCreateScreen());
  byId("backFromFrontTestCreate").addEventListener("click",()=>{byId("frontTestCreateScreen").hidden=true;byId("diagnosticsLanding").hidden=false;byId("diagnosticsPageIntro").hidden=psyspaceCurrentUser?.role==="class_teacher";savePsyspaceRoute({page:"diagnostics",view:"main"});});
  document.querySelectorAll('input[name="frontTestMethodSource"]').forEach(input=>input.addEventListener("change",()=>{
    byId("frontTestCustomMethods").hidden=input.value!=="custom";
    byId("frontTestConfiguredSummary").hidden=input.value!=="configured";
    document.querySelectorAll(".front-test-source-card").forEach(card=>{
      const radio=card.querySelector('input[name="frontTestMethodSource"]');
      card.classList.toggle("is-selected",!!radio?.checked);
    });
  }));
  byId("frontTestCreateForm").addEventListener("submit",async event=>{
    event.preventDefault();const classId=Number(byId("frontTestCreateClass").value);
    const source=document.querySelector('input[name="frontTestMethodSource"]:checked')?.value||"configured";
    const methods=source==="configured"
      ?psyspaceFrontMethodSetupKeys.filter(key=>psyspaceFrontMethodSetupOptions().some(item=>item[0]===key))
      :Array.from(document.querySelectorAll('input[name="frontTestMethod"]:checked')).map(x=>x.value);
    if(!classId||!methods.length){alert("Выберите класс и хотя бы одну методику.");return;}
    const button=event.submitter;if(button)button.disabled=true;
    try{
      const data=await apiRequest("api/front-test-admin.php",{method:"POST",body:JSON.stringify({class_id:classId,title:byId("frontTestTitle").value.trim()||"Фронтальное тестирование",source,methods})});
      const box=byId("frontTestCreated");box.replaceChildren();
      const p=document.createElement("p");p.className="data-status";p.textContent="Фронтальное тестирование создано. Покажите ученикам QR-код, дождитесь подключений и затем перейдите к индивидуальным PIN-кодам.";box.append(p);
      const url=new URL(data.url,location.href).href;
      openSociometryQr(url,byId("frontTestTitle").value.trim()||"Фронтальное тестирование",Number(data.session_id),classId,"front");
    }catch(e){alert("Не удалось создать фронтальное тестирование. Проверьте, выполнена ли миграция БД.");}
    finally{if(button)button.disabled=false;}
  });
  byId("backFromFrontTestFolder").addEventListener("click",async()=>{
 if(!byId("frontTestDetail").hidden){
  if(await returnToDiagnosticsAggregateFromDetail())return;
  byId("frontTestDetail").hidden=true;psyspaceSetDetailBackbarHidden("frontTestDetail",false);byId("frontTestSessions").hidden=false;
  psyspaceSetFolderBackLabel("backFromFrontTestFolder","← Папка класса");scrollToPageTop();return;
 }
 byId("frontTestFolder").hidden=true;setDiagnosticsFolderView(true);
});
  byId("backFromFrontTestDetail").addEventListener("click",async()=>{if(await returnToDiagnosticsAggregateFromDetail())return;byId("frontTestDetail").hidden=true;psyspaceSetDetailBackbarHidden("frontTestDetail",false);byId("frontTestSessions").hidden=false;psyspaceSetFolderBackLabel("backFromFrontTestFolder","← Папка класса");});

  byId("backFromDiagnosticsSociometry").addEventListener("click",async() => {
    if(!byId("sociometrySessionDetail").hidden){
      if(await returnToDiagnosticsAggregateFromDetail())return;
      byId("sociometrySessionDetail").hidden=true;psyspaceSetDetailBackbarHidden("sociometrySessionDetail",false);
      byId("sociometrySessions").hidden=false;psyspaceSetFolderBackLabel("backFromDiagnosticsSociometry","← Назад к категории");scrollToPageTop();return;
    }
    if(psyspaceResultsSociometryReturn){
      psyspaceResultsSociometryReturn=false;
      byId("sociometryFolder").hidden=true;
      byId("methodTestFolder").hidden=false;
      if(psyspaceResultsGroupKey&&psyspaceResultsCategoryKey)openExtraMethodResultsCategory(psyspaceResultsGroupKey,psyspaceResultsCategoryKey);
      else renderExtraMethodResultsRoot();
      return;
    }
    setDiagnosticsMethodFolderView(false);
  });
  byId("backFromSociometrySession").addEventListener("click",async()=>{
    if(await returnToDiagnosticsAggregateFromDetail())return;
    byId("sociometrySessionDetail").hidden=true;psyspaceSetDetailBackbarHidden("sociometrySessionDetail",false);psyspaceSetFolderBackLabel("backFromDiagnosticsSociometry","← Назад к категории");
    byId("sociometryResults").hidden=true;
    byId("sociometryResults").replaceChildren();
    byId("sociometrySessions").hidden=false;
  });


  byId("orbitMoreTrigger")?.addEventListener("click",event=>{event.stopPropagation();const menu=byId("orbitMoreMenu");if(menu)menu.hidden=!menu.hidden;});
  byId("orbitEmergencyTile")?.addEventListener("click",()=>byId("emergencyAssistHome")?.querySelector(".ea-arrow")?.click());

  // Dashboard quick actions call the cabinet's existing workflows, not prototype placeholders.
  byId("homeQuickConsult")?.addEventListener("click",()=>{
    if(typeof window.openOrbitSection==="function")window.openOrbitSection("consultations");
    else showPage("consultations");
    const booking=byId("openConsultationBooking");
    if(booking&&!booking.hidden){booking.click();return;}
    byId("openConsultationsFolders")?.click();
  });
  byId("homeQuickCreateEvent")?.addEventListener("click",()=>{
    showPage("calendar");
    byId("psyCalendarAdd")?.click();
  });
  byId("homeQuickSupport")?.addEventListener("click",()=>{
    if(hasPermission("support.manage"))openStudentSupportAddScreen();
    else showPage("student-support");
  });


  // Search control belongs to the finished ORBIT dashboard and filters real module tiles.
  const orbitSearchTrigger=byId("orbitSearchTrigger");
  const orbitSearchPanel=byId("orbitSearchPanel");
  const orbitGlobalSearch=byId("orbitGlobalSearch");
  const orbitSearchClear=byId("orbitSearchClear");
  const orbitSearchStatus=byId("orbitSearchStatus");
  function closeOrbitSearch(clear=true){
    if(orbitSearchPanel)orbitSearchPanel.hidden=true;
    if(orbitSearchTrigger)orbitSearchTrigger.setAttribute("aria-expanded","false");
    if(clear&&orbitGlobalSearch){
      orbitGlobalSearch.value="";
      document.querySelectorAll("#page-home .tile.module-tile").forEach(tile=>tile.hidden=false);
      if(orbitSearchStatus)orbitSearchStatus.textContent="";
    }
  }
  if(orbitSearchTrigger&&orbitSearchPanel&&!orbitSearchTrigger.dataset.bound){
    orbitSearchTrigger.dataset.bound="1";
    orbitSearchTrigger.addEventListener("click",event=>{
      event.stopPropagation();
      const open=orbitSearchPanel.hidden;
      orbitSearchPanel.hidden=!open;
      orbitSearchTrigger.setAttribute("aria-expanded",String(open));
      if(open)orbitGlobalSearch?.focus();
      else closeOrbitSearch();
    });
    orbitSearchPanel.addEventListener("click",event=>event.stopPropagation());
    orbitGlobalSearch?.addEventListener("input",()=>{
      const query=String(orbitGlobalSearch.value||"").trim().toLocaleLowerCase("ru-RU");
      const tiles=[...document.querySelectorAll("#page-home .tile.module-tile")];
      let shown=0;
      tiles.forEach(tile=>{
        const match=!query||(tile.innerText||tile.textContent||"").toLocaleLowerCase("ru-RU").includes(query);
        tile.hidden=!match;
        if(match&&!tile.hidden)shown++;
      });
      if(orbitSearchStatus)orbitSearchStatus.textContent=query?(shown?"Найдено разделов: "+shown:"Подходящих разделов не найдено"):"Поиск по направлениям работы";
    });
    orbitGlobalSearch?.addEventListener("keydown",event=>{
      if(event.key==="Escape"){closeOrbitSearch();orbitSearchTrigger.focus();return;}
      if(event.key!=="Enter")return;
      const first=[...document.querySelectorAll("#page-home .tile.module-tile")].find(tile=>!tile.hidden&&!tile.disabled);
      if(first){const page=first.dataset.page;closeOrbitSearch();showPage(page);}
    });
    orbitSearchClear?.addEventListener("click",()=>{closeOrbitSearch(false);if(orbitGlobalSearch){orbitGlobalSearch.value="";orbitGlobalSearch.focus();}document.querySelectorAll("#page-home .tile.module-tile").forEach(tile=>tile.hidden=false);if(orbitSearchStatus)orbitSearchStatus.textContent="Поиск по направлениям работы";});
    document.addEventListener("click",event=>{
      if(orbitSearchPanel&&!orbitSearchPanel.hidden&&!event.target.closest(".orbit-search-wrap"))closeOrbitSearch();
    });
  }

  document.addEventListener("click",event=>{const menu=byId("orbitMoreMenu");if(menu&&!event.target.closest(".orbit-nav"))menu.hidden=true;});
  byId("orbitMoreTrigger")?.addEventListener("click",event=>{event.stopPropagation();const menu=byId("orbitMoreMenu");if(menu)menu.hidden=!menu.hidden;});
  document.addEventListener("click",event=>{const menu=byId("orbitMoreMenu");if(menu&&!event.target.closest(".orbit-nav"))menu.hidden=true;});
  // Delegated routing for legacy controls only. Home direction tiles are handled by section-workspace.js.
  document.addEventListener("click", event => {
    const control = event.target.closest("[data-page]");
    if (!control || control.closest("#orbitSectionWorkspace") || control.closest("#page-home .module-tile")) return;
    if (control.matches(".orbit-nav button[data-page], .sidebar .nav button[data-page], .orbit-more-menu button[data-page], .module[data-page], .orbit-tile[data-page], .page-view [data-page]")) {
      showPage(control.dataset.page);
    }
  });
  const sidebar = byId("sidebar");
  const sidebarBackdrop = byId("sidebarBackdrop");
  function closeSidebar() {
    sidebar.classList.remove("open");
    sidebarBackdrop.classList.remove("visible");
    byId("mobileMenu").setAttribute("aria-expanded","false");
  }
  function openSidebar() {
    // Каждый раз показываем боковое меню с самого верха, а не с прежней позиции прокрутки.
    sidebar.scrollTop = 0;
    sidebar.classList.add("open");
    sidebarBackdrop.classList.add("visible");
    byId("mobileMenu").setAttribute("aria-expanded","true");
  }
  function toggleSidebar() {
    if (sidebar.classList.contains("open")) {
      closeSidebar();
    } else {
      openSidebar();
    }
  }
  byId("mobileMenu").addEventListener("click",toggleSidebar);
  sidebarBackdrop.addEventListener("click",closeSidebar);
  function returnToPsyspaceHome() {
    // Единый безопасный SPA-переход для логотипа и верхней кнопки.
    // Не перезагружаем документ: активная сессия остаётся в памяти,
    // а работа кнопки не зависит от количества часов открытой вкладки.
    try {
      savePsyspaceRoute({page:"home",view:"main",classId:null});
      closeSidebar();
      showPage("home");
      window.scrollTo(0, 0);
      const mainContent = document.querySelector(".main");
      if (mainContent) mainContent.scrollTop = 0;
    } catch (error) {
      console.error("[PsySpace] Не удалось перейти на главную:", error);
      window.location.assign("/psyspace/index.html");
    }
  }
  byId("brandHome").addEventListener("click", returnToPsyspaceHome);
  byId("topbarHome").addEventListener("click", returnToPsyspaceHome);
  byId("today").textContent = new Intl.DateTimeFormat("ru-RU", {weekday:"long",day:"numeric",month:"long",year:"numeric"}).format(new Date());

  const profileAction = byId("profileAction");
  const profileDropdown = byId("profileDropdown");
  const profileMenuWrap = byId("profileMenuWrap");
  const logoutAction = byId("logoutAction");
  function closeProfileMenu() {
    profileDropdown.hidden = true;
    profileAction.setAttribute("aria-expanded","false");
  }
  byId("profileConnectPsychologist")?.addEventListener("click",()=>{closeProfileMenu();openPsychologistConnectionRequest();});
  profileAction.addEventListener("click", () => {
    const willOpen = profileDropdown.hidden;
    profileDropdown.hidden = !willOpen;
    profileAction.setAttribute("aria-expanded",String(willOpen));
  });
  byId("profileLoginForm").addEventListener("submit",async event=>{
    event.preventDefault();
    const button=byId("profileLoginSubmit"),errorBox=byId("profileLoginError");
    errorBox.hidden=true;button.disabled=true;button.textContent="Проверяем данные…";
    try{
      const response=await fetch("api/auth/login.php",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","Accept":"application/json"},body:JSON.stringify({login:byId("profileLoginInput").value.trim(),password:byId("profilePasswordInput").value})});
      const data=await response.json().catch(()=>null);
      if(!response.ok||!data?.ok){
        errorBox.textContent=response.status===401?"Неверный логин или пароль. Проверьте данные.":response.status===403?"Запрос отклонён проверкой безопасности. Обновите страницу.":"Не удалось выполнить вход. Попробуйте позже.";
        errorBox.hidden=false;return;
      }
      window.location.reload();
    }catch(error){
      errorBox.textContent="Не удалось связаться с сервером. Проверьте подключение.";errorBox.hidden=false;
    }finally{
      button.disabled=false;button.textContent="Войти";
    }
  });
  // Выбор пункта внутри выпадающего меню должен закрывать его сразу после перехода.
  profileDropdown.querySelectorAll("[data-page]").forEach(item => {
    item.addEventListener("click", closeProfileMenu);
  });
  document.addEventListener("click", event => {
    if (!profileMenuWrap.contains(event.target)) closeProfileMenu();
  });
  document.addEventListener("keydown", event => {
    if (event.key === "Escape") {
      closeProfileMenu();
      if(!byId("profileEditOverlay").hidden)closeProfileEditor();
      closeStudentDialog();
    }
  });

  function applyAccessUI() {
    const diagnosticsNav = document.querySelector('.nav button[data-page="diagnostics"]');
    if (diagnosticsNav) diagnosticsNav.hidden = !(hasPermission("diagnostics.view") || hasPermission("diagnostics.manage"));
    const isTeacher = isClassTeacher();
    const isAdmin = psyspaceCurrentUser?.role === "admin";
    const testingRequestLaunch=byId("openTestingRequest");
    if(testingRequestLaunch)testingRequestLaunch.hidden=!(isTeacher||isAdmin);
    const testingRequestPanel=byId("testingRequestPanel");
    if(testingRequestPanel&&!isTeacher&&!isAdmin)testingRequestPanel.hidden=true;
    const canManageSociometry = hasPermission("diagnostics.manage");
    const sociometryCreateForm = byId("sociometryCreateForm");
    const clearDiagnosticsWork = byId("clearDiagnosticsWork");
    if (sociometryCreateForm) sociometryCreateForm.hidden = !canManageSociometry;
    const diagnosticsCatalogButton = byId("openDiagnosticsCatalog");
    if (diagnosticsCatalogButton) diagnosticsCatalogButton.hidden = isTeacher;
    if (clearDiagnosticsWork) clearDiagnosticsWork.hidden = !isAdmin;
    const clearFrontTestWork = byId("clearFrontTestWork");
    if (clearFrontTestWork) clearFrontTestWork.hidden = !isAdmin;
    const studentNav = document.querySelector('.nav button[data-page="students"]');
    const settingsNav = document.querySelector('.nav button[data-page="settings"]');
    if (studentNav) {
      studentNav.hidden = !(hasPermission("classes.view") && hasPermission("students.view"));
      if (isTeacher && studentNav.lastChild) studentNav.lastChild.textContent = "Мой класс";
    }
    if (settingsNav) settingsNav.hidden = !psyspaceCurrentUser || psyspaceCurrentUser.role !== "admin";
    const auditNav = document.querySelector('.nav button[data-page="audit"]');
    if (auditNav) auditNav.hidden = !hasPermission("audit.view");
    byId("openClassStudentCards").hidden = isTeacher || !(hasPermission("classes.view") && hasPermission("students.view"));
    byId("openClassStudentSupport").hidden = !(hasPermission("students.view") && hasPermission("support.view"));
    byId("openClassStudentArchive").hidden = !(hasPermission("students.view") && hasPermission("students.archive"));
    byId("studentSupportSearch").placeholder=isTeacher?"Поиск по ФИО…":"Поиск по ФИО или запросу…";
    const chooseClassShortcut=byId("page-students").querySelector('[data-page="class-list"]');
    const supportShortcut=byId("page-students").querySelector('[data-page="student-support"]');
    if(chooseClassShortcut)chooseClassShortcut.hidden=isTeacher||!(hasPermission("classes.view")&&hasPermission("students.view"));
    const teacherNotice=byId("teacherClassAccessNotice"),teacherGrid=byId("teacherClassesGrid");
    if(teacherNotice)teacherNotice.hidden=!isTeacher;
    if(teacherGrid)teacherGrid.hidden=!isTeacher;
    if(supportShortcut)supportShortcut.hidden=!(hasPermission("students.view")&&hasPermission("support.view"));
    // Один и тот же источник меню для всех ролей: настройка администратора
    // пересекается с индивидуальными разрешениями, не подменяя их.
    applyRoleSidebarMenu();
    const privacy = document.querySelector(".privacy-mini span");
    if (privacy) privacy.textContent = "Доступ к данным учащихся проверяется сервером по разрешениям сотрудника и назначенным классам.";
  }

  let psyspaceHistoryGuardActive = false;
  let psyspaceHistoryGuardReturning = false;
  const PSYSPACE_HISTORY_GUARD_DEPTH = 2;

  function activatePsyspaceHistoryGuard() {
    if (psyspaceHistoryGuardActive) return;
    psyspaceHistoryGuardActive = true;

    const pushHistoryGuardEntry = () => {
      try {
        const currentState = history.state && typeof history.state === "object"
          ? history.state
          : {};
        history.pushState(
          Object.assign({}, currentState, { psyspaceStayInCabinet: true }),
          "",
          location.href
        );
        return true;
      } catch (error) {
        return false;
      }
    };

    // Создаём несколько внутренних записей, чтобы у браузера всегда
    // оставалась запись PsySpace, на которую можно вернуться.
    for (let i = 0; i < PSYSPACE_HISTORY_GUARD_DEPTH; i++) {
      if (!pushHistoryGuardEntry()) break;
    }

    // Если пользователь нажал «Назад» или сделал системный жест,
    // немедленно возвращаемся на следующую запись PsySpace.
    window.addEventListener("popstate", () => {
      if (psyspaceHistoryGuardReturning) {
        psyspaceHistoryGuardReturning = false;
        return;
      }

      psyspaceHistoryGuardReturning = true;
      try {
        history.forward();
      } catch (error) {
        psyspaceHistoryGuardReturning = false;
        pushHistoryGuardEntry();
      }
    });

    // После восстановления вкладки снова создаём защитный запас.
    window.addEventListener("pageshow", event => {
      if (!event.persisted) return;
      psyspaceHistoryGuardReturning = false;
      for (let i = 0; i < PSYSPACE_HISTORY_GUARD_DEPTH; i++) {
        if (!pushHistoryGuardEntry()) break;
      }
    });
  }

  let psyspaceProfileImage=null,psyspaceProfileImageUrl="",psyspaceProfileClearAvatar=false;
  const profileCropCanvas=byId("profileCropCanvas"),profileCropContext=profileCropCanvas.getContext("2d");
  function setProfileAvatar(element,url,fallback){
    if(!element)return;element.replaceChildren();
    if(url){const img=document.createElement("img");img.src=url;img.alt="";img.draggable=false;img.onerror=()=>element.replaceChildren(document.createTextNode(fallback||"П"));element.append(img);}
    else element.textContent=fallback||"П";
  }
  function psyspaceRoleLabel(role){
    const labels={admin:"Администратор",psychologist:"Педагог-психолог",class_teacher:"Классный руководитель",teacher:"Педагог",student:"Учащийся",parent:"Родитель"};
    return labels[role]||role||"Пользователь";
  }
  async function openPsychologistConnectionRequest(){
    if(!isClassTeacher())return;
    if(!Array.isArray(psyspaceClasses)||!psyspaceClasses.length){
      try{const data=await apiRequest("api/classes-list.php");psyspaceClasses=data.classes||[];}
      catch(error){window.alert("Не удалось загрузить список классов. Попробуйте ещё раз.");return;}
    }
    if(!psyspaceClasses.length){window.alert("Администратор ещё не назначил вашей учётной записи доступ к классам.");return;}
    if(!document.getElementById("psychologistConnectionRequestStyles")){
      const style=document.createElement("style");style.id="psychologistConnectionRequestStyles";
      style.textContent=".psychologist-connection-overlay{position:fixed;inset:0;z-index:10080;background:rgba(12,28,25,.58);backdrop-filter:blur(6px);display:grid;place-items:center;padding:16px}.psychologist-connection-dialog{width:min(540px,100%);max-height:min(86vh,760px);overflow:auto;background:#fff;border:1px solid #dce9e2;border-radius:20px;padding:24px;box-shadow:0 24px 80px rgba(0,0,0,.24);color:#18362b}.psychologist-connection-dialog h2{margin:0 0 8px;font-size:clamp(21px,4vw,27px)}.psychologist-connection-dialog p{color:#64766d;line-height:1.55;margin:0 0 18px}.psychologist-connection-form{display:grid;gap:12px}.psychologist-connection-form label{display:grid;gap:6px;font-weight:650;font-size:13px}.psychologist-connection-form select,.psychologist-connection-form textarea{width:100%;border:1px solid #d5e2db;border-radius:12px;padding:12px;background:#fff;color:#203a30;font:inherit}.psychologist-connection-form textarea{min-height:120px;resize:vertical}.psychologist-connection-actions{display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;margin-top:8px}.psychologist-connection-actions button{border:0;border-radius:12px;padding:11px 16px;font-weight:700;cursor:pointer}.psychologist-connection-cancel{background:#edf3ef;color:#345448}.psychologist-connection-submit{background:#246b4d;color:#fff}.psychologist-connection-status{font-size:13px;color:#496358;min-height:18px}.psychologist-connection-status.is-error{color:#a34838}";
      document.head.append(style);
    }
    const overlay=document.createElement("div");overlay.className="psychologist-connection-overlay";
    const dialog=document.createElement("section");dialog.className="psychologist-connection-dialog";dialog.setAttribute("role","dialog");dialog.setAttribute("aria-modal","true");dialog.setAttribute("aria-labelledby","psychologistConnectionTitle");
    const title=document.createElement("h2");title.id="psychologistConnectionTitle";title.textContent="Подключить психолога";
    const intro=document.createElement("p");intro.textContent="Оставьте запрос на психологическое сопровождение класса. Педагог-психолог получит уведомление и свяжется с вами.";
    const form=document.createElement("form");form.className="psychologist-connection-form";
    const classLabel=document.createElement("label");classLabel.textContent="Класс";
    const classSelect=document.createElement("select");classSelect.required=true;classSelect.name="class_id";
    const placeholder=document.createElement("option");placeholder.value="";placeholder.textContent="Выберите класс";placeholder.disabled=true;placeholder.selected=true;classSelect.append(placeholder);
    psyspaceClasses.forEach(item=>{const option=document.createElement("option");option.value=String(item.id);option.textContent=item.name+(item.academic_year?" · "+item.academic_year:"");classSelect.append(option);});
    classLabel.append(classSelect);
    const reasonLabel=document.createElement("label");reasonLabel.textContent="Описание запроса";
    const reason=document.createElement("textarea");reason.name="request_text";reason.required=true;reason.maxLength=250;reason.placeholder="Опишите, в чем нужна помощь психолога, цель обращения или особенности ситуации (без лишних персональных данных)…";reasonLabel.append(reason);
    const status=document.createElement("div");status.className="psychologist-connection-status";status.setAttribute("role","status");status.setAttribute("aria-live","polite");
    const actions=document.createElement("div");actions.className="psychologist-connection-actions";
    const cancel=document.createElement("button");cancel.type="button";cancel.className="psychologist-connection-cancel";cancel.textContent="Отмена";
    const submit=document.createElement("button");submit.type="submit";submit.className="psychologist-connection-submit";submit.textContent="Отправить запрос";
    actions.append(cancel,submit);form.append(classLabel,reasonLabel,status,actions);dialog.append(title,intro,form);overlay.append(dialog);document.body.append(overlay);
    const close=()=>{overlay.remove();document.removeEventListener("keydown",escapeHandler);};
    const escapeHandler=e=>{if(e.key==="Escape")close();};document.addEventListener("keydown",escapeHandler);
    cancel.addEventListener("click",close);overlay.addEventListener("click",e=>{if(e.target===overlay)close();});
    form.addEventListener("submit",async e=>{
      e.preventDefault();if(!classSelect.value||!reason.value.trim())return;
      submit.disabled=true;cancel.disabled=true;status.classList.remove("is-error");status.textContent="Отправляем запрос…";
      try{
        await apiRequest("api/psychologist-connection-request.php",{method:"POST",body:JSON.stringify({class_id:Number(classSelect.value),request_text:reason.value.trim()})});
        status.textContent="Запрос отправлен. Психолог получил уведомление.";
        form.querySelectorAll("input,select,textarea").forEach(control=>control.disabled=true);submit.hidden=true;cancel.textContent="Закрыть";
      }catch(error){status.classList.add("is-error");status.textContent=error.message==="request_too_long"?"Слишком длинное описание. Сократите текст.":"Не удалось отправить запрос. Попробуйте ещё раз.";submit.disabled=false;cancel.disabled=false;}
    });
    classSelect.focus();
  }

  function renderPsyspaceProfile(){
    const user=psyspaceCurrentUser||{},name=user.full_name||user.login||"Профиль",initial=Array.from(name.trim())[0]||"П";
    setProfileAvatar(byId("profileAvatar"),user.avatar_url,initial);setProfileAvatar(byId("profilePageAvatar"),user.avatar_url,initial);
    byId("profileLabel").textContent=psyspaceCurrentUser?name:"Войти";
    byId("dropdownUserName").textContent=name;byId("dropdownUserLogin").textContent=user.login||"";
    byId("dropdownUserRole").textContent=psyspaceCurrentUser?psyspaceRoleLabel(user.role):"";
    byId("profileDropdownUser").hidden=!psyspaceCurrentUser;
    const connectPsychologistAction=byId("profileConnectPsychologist");
    if(connectPsychologistAction)connectPsychologistAction.hidden=!isClassTeacher();
    byId("profileLoginForm").hidden=!!psyspaceCurrentUser;
    byId("profileMenuProfile").hidden=!psyspaceCurrentUser;
    byId("logoutAction").hidden=!psyspaceCurrentUser;
    byId("profileDropdownDivider").hidden=!psyspaceCurrentUser;
    byId("profilePageName").textContent=name;byId("profilePageLogin").textContent="Логин: "+(user.login||"");
    byId("profilePageRole").textContent="Роль: "+psyspaceRoleLabel(user.role);
    byId("profilePageBio").textContent=String(user.bio||"").trim();byId("profilePageBio").hidden=!String(user.bio||"").trim();
  }
  function updateProfileCropPreview(){
    if(!psyspaceProfileImage)return;
    const image=psyspaceProfileImage,w=image.naturalWidth,h=image.naturalHeight,zoom=Number(byId("profileCropZoom").value)/100;
    const side=Math.min(w,h)/zoom,maxX=Math.max(0,w-side),maxY=Math.max(0,h-side);
    const sx=maxX*Number(byId("profileCropX").value)/100,sy=maxY*Number(byId("profileCropY").value)/100;
    profileCropContext.clearRect(0,0,512,512);profileCropContext.drawImage(image,sx,sy,side,side,0,0,512,512);
  }
  function closeProfileEditor(){
    byId("profileEditOverlay").hidden=true;psyspaceProfileImage=null;
    if(psyspaceProfileImageUrl){URL.revokeObjectURL(psyspaceProfileImageUrl);psyspaceProfileImageUrl="";}
  }
  function openProfileEditor(){
    const user=psyspaceCurrentUser||{};byId("profileEditName").value=user.full_name||"";byId("profileEditBio").value=user.bio||"";
    byId("profileEditStatus").textContent="";byId("profilePhotoFile").value="";byId("profileCropControls").hidden=true;
    profileCropContext.clearRect(0,0,512,512);psyspaceProfileImage=null;psyspaceProfileClearAvatar=false;
    byId("profileEditOverlay").hidden=false;closeProfileMenu();
  }
  byId("profileEditOpen").addEventListener("click",openProfileEditor);
  byId("profileEditClose").addEventListener("click",closeProfileEditor);byId("profileEditCancel").addEventListener("click",closeProfileEditor);
  byId("profileEditOverlay").addEventListener("click",event=>{if(event.target===byId("profileEditOverlay"))closeProfileEditor();});
  byId("profilePhotoChoose").addEventListener("click",()=>byId("profilePhotoFile").click());
  byId("profilePhotoRemove").addEventListener("click",()=>{
    psyspaceProfileImage=null;psyspaceProfileClearAvatar=true;byId("profilePhotoFile").value="";byId("profileCropControls").hidden=true;
    profileCropContext.clearRect(0,0,512,512);byId("profileEditStatus").textContent="Фотография будет удалена после сохранения.";
  });
  byId("profilePhotoFile").addEventListener("change",()=>{
    const file=byId("profilePhotoFile").files?.[0];if(!file)return;
    if(!file.type.startsWith("image/")||file.size>12*1024*1024){byId("profileEditStatus").textContent="Выберите изображение размером не более 12 МБ.";return;}
    if(psyspaceProfileImageUrl)URL.revokeObjectURL(psyspaceProfileImageUrl);
    psyspaceProfileImageUrl=URL.createObjectURL(file);const image=new Image();
    image.onload=()=>{
      if(image.naturalWidth*image.naturalHeight>40000000){byId("profileEditStatus").textContent="Слишком большое изображение. Выберите фото меньшего размера.";return;}
      psyspaceProfileImage=image;psyspaceProfileClearAvatar=false;
      byId("profileCropZoom").value="100";byId("profileCropX").value="50";byId("profileCropY").value="50";
      byId("profileCropControls").hidden=false;updateProfileCropPreview();byId("profileEditStatus").textContent="Настройте кадрирование для круглого аватара.";
    };
    image.onerror=()=>byId("profileEditStatus").textContent="Не удалось открыть этот файл как изображение.";image.src=psyspaceProfileImageUrl;
  });
  ["profileCropZoom","profileCropX","profileCropY"].forEach(id=>byId(id).addEventListener("input",updateProfileCropPreview));
  byId("profileEditSave").addEventListener("click",async()=>{
    const fullName=byId("profileEditName").value.trim(),bio=byId("profileEditBio").value.trim(),status=byId("profileEditStatus"),save=byId("profileEditSave");
    if(!fullName){status.textContent="Укажите отображаемое имя.";byId("profileEditName").focus();return;}
    if(Array.from(fullName).length>200||Array.from(bio).length>1200){status.textContent="Проверьте длину имени и информации о себе.";return;}
    const payload={full_name:fullName,bio,clear_avatar:psyspaceProfileClearAvatar};
    if(psyspaceProfileImage){updateProfileCropPreview();payload.avatar_data=profileCropCanvas.toDataURL("image/jpeg",0.88);}
    save.disabled=true;status.textContent="Сохраняем профиль…";
    try{
      const data=await apiRequest("api/profile-save.php",{method:"POST",body:JSON.stringify(payload)});
      psyspaceCurrentUser=Object.assign({},psyspaceCurrentUser,data.user||{});renderPsyspaceProfile();closeProfileEditor();
    }catch(error){status.textContent=error.message==="invalid_avatar"?"Не удалось обработать фото. Выберите другое изображение.":"Не удалось сохранить профиль. Попробуйте ещё раз.";}
    finally{save.disabled=false;}
  });

  function showPsyspaceStartupFailure(error, stage) {
    console.error("[PsySpace] Ошибка первоначальной загрузки кабинета:", error);
    document.body.classList.add("auth-pending");

    const screen = document.querySelector(".auth-loading-screen");
    if (!screen) return;

    const spinner = screen.querySelector(".auth-loading-spinner");
    const kicker = screen.querySelector(".auth-loading-kicker");
    const title = screen.querySelector(".auth-loading-title");
    const school = screen.querySelector(".auth-loading-school");

    if (spinner) spinner.hidden = true;
    if (kicker) kicker.textContent = "ВРЕМЕННАЯ ОШИБКА";
    if (title) title.textContent = "Не удалось открыть кабинет";
    const detail = [
      "Этап: " + (stage || "не определён"),
      "Ошибка: " + String(error?.message || error || "unknown_error"),
      error?.status ? "HTTP: " + error.status : ""
    ].filter(Boolean).join(" · ");
    if (school) school.textContent = "Сеанс не сброшен. " + detail;

    let retry = screen.querySelector("#psyspaceStartupRetry");
    if (!retry) {
      retry = document.createElement("button");
      retry.id = "psyspaceStartupRetry";
      retry.type = "button";
      retry.className = "primary-btn";
      retry.textContent = "Повторить загрузку";
      retry.style.marginTop = "8px";
      retry.style.padding = "12px 22px";
      retry.addEventListener("click", () => window.location.reload());
      screen.append(retry);
    }
  }

  async function initializePsyspaceAuth() {
    let startupStage = "проверка сессии";
    try {
      // Сначала отдельно проверяем именно авторизацию. Только подтверждённый
      // ответ о недействительной сессии должен отправлять пользователя на вход.
      const response = await fetch("api/auth/me.php", {
        method: "GET",
        credentials: "same-origin",
        cache: "no-store",
        headers: { "Accept": "application/json" }
      });
      const data = await response.json().catch(() => null);

      if (
        response.status === 401 ||
        data?.error === "unauthorized" ||
        data?.error === "account_unavailable"
      ) {
        psyspaceCurrentUser = null;
        psyspaceAccess = {role:"",permissions:[],class_ids:[]};
        renderPsyspaceProfile();
        document.body.classList.remove("auth-pending");
        showPage("home");
        return;
      }

      startupStage = "проверка ответа авторизации";
      if (!response.ok || !data?.ok || !data.user) {
        throw new Error("session_check_failed");
      }

      psyspaceCsrfToken = data.csrf_token || "";
      psyspaceCurrentUser = data.user;
      psyspaceRouteKey = "psyspace_route_" + String(data.user.id || data.user.login || "user").replace(/[^a-zA-Z0-9_-]/g, "_");

      window.PsySpaceExtensions?.start({
        byId,
        apiRequest,
        hasPermission,
        showPage,
        getCurrentUser: () => psyspaceCurrentUser,
        getCsrfToken: () => psyspaceCsrfToken,
        getAccess: () => psyspaceAccess,
        loadCalendar: window.loadPsyspaceCalendar
      });
      // Права запрашиваем только после проверки сессии. Ошибка этого запроса
      // больше не маскируется под завершение авторизации.
      startupStage = "загрузка прав доступа";
      const accessResponse = await fetch("api/my-access.php", {
        method: "GET",
        credentials: "same-origin",
        cache: "no-store",
        headers: { "Accept": "application/json" }
      });
      const access = await accessResponse.json().catch(() => null);
      if (!accessResponse.ok || !access?.ok) {
        throw new Error("access_load_failed");
      }

      psyspaceAccess = {
        role: access.role || "",
        permissions: access.permissions || [],
        class_ids: access.class_ids || []
      };

      startupStage = "загрузка каталога методик";
      await loadMethodCatalog();
      startupStage = "подготовка профиля и интерфейса";
      renderPsyspaceProfile();
      applyAccessUI();
      const consultationBookingEntry=byId("openConsultationBooking");
      if(consultationBookingEntry)consultationBookingEntry.hidden=psyspaceCurrentUser?.role!=="class_teacher";
      renderBreadcrumb([{ label: "Рабочее пространство", page: "home" }, { label: "Главная" }]);

      // После входа всегда открываем ORBIT главную панель.
      // Старый маршрут из sessionStorage не должен автоматически уводить
      // пользователя в отдельный раздел или модальное окно.
      startupStage = "открытие главной панели ORBIT";
      try { sessionStorage.removeItem(psyspaceRouteKey); } catch (e) {}
      showPage("home");
      psyspaceAuthReady = true;
      // Восстановление маршрута выполняется до готовности авторизации,
      // поэтому главная могла открыться без привязки её интерактивных элементов.
      // Инициализируем виджеты здесь гарантированно после проверки сессии.
      initHomeCalendarControls();
      loadHomeUpcomingEvents();
      loadHomeActiveTestings();
      loadHomeMiniCalendar();
      loadHomeConsultationCount();
      renderExtraMethodCategories();
      document.body.classList.remove("auth-pending");

      // Главная панель уже готова: загружаем данные, необходимые для рабочих виджетов.
      startupStage = "загрузка данных главной панели";

      if (hasPermission("classes.view") && hasPermission("students.view")) loadClasses();
      if (hasPermission("diagnostics.view") || hasPermission("diagnostics.manage")) loadSociometryClasses();
    } catch (error) {
      // Ошибка API или инициализации не означает, что пользователь разлогинен.
      // Оставляем его на текущей странице с понятной возможностью повторить загрузку.
      showPsyspaceStartupFailure(error, startupStage);
    }
  }

  logoutAction.addEventListener("click", async () => {
    closeProfileMenu();
    if (!psyspaceCsrfToken) {
      window.location.replace("login.html?reason=session");
      return;
    }
    logoutAction.disabled = true;
    try {
      const response = await fetch("api/auth/logout.php",{
        method:"POST",credentials:"same-origin",
        headers:{"Content-Type":"application/json","Accept":"application/json"},
        body:JSON.stringify({csrf_token:psyspaceCsrfToken})
      });
      const data = await response.json();
      if (!response.ok || !data.ok) throw new Error("logout_failed");
      window.location.replace("login.html");
    } catch (error) {
      logoutAction.disabled = false;
      alert("Не удалось завершить сеанс. Обновите страницу и повторите попытку.");
    }
  });

  function setStatus(id, message) {
    const node = byId(id);
    if (node) {
      node.textContent = message;
      if (id === "classAccessNotice") {
        node.hidden = !message;
        node.style.display = message ? "" : "none";
      }
    }
  }

  async function loadSchoolStudentsCount() {
    const value=byId("schoolStudentsTotalValue");
    const label=byId("schoolStudentsTotalLabel");
    if(!value||!label)return;
    try{
      const data=await apiRequest("api/students-count.php");
      value.textContent=Number(data.total||0).toLocaleString("ru-RU");
      label.textContent=data.scope==="school"?"Всего учащихся в школе":"Учащихся в доступных классах";
    }catch(error){
      value.textContent="—";
      label.textContent="Количество временно недоступно";
    }
  }

  async function loadHomeSupportCount() {
    const value = byId("homeSupportCountValue");
    const label = byId("homeSupportCountLabel");
    if (!value || !label) return;
    try {
      const data = await apiRequest("api/student-support-count.php");
      value.textContent = Number(data.total || 0).toLocaleString("ru-RU");
      label.textContent = data.scope === "school"
        ? "Всего учащихся с активным сопровождением"
        : "В доступных вам классах";
    } catch (error) {
      value.textContent = "—";
      label.textContent = "Количество временно недоступно";
      console.warn("Не удалось загрузить количество учащихся на сопровождении:", error);
    }
  }
  async function loadHomeConsultationCount() {
    const value = byId("homeConsultationCountValue");
    const label = byId("homeConsultationCountLabel");
    if (!value || !label || !psyspaceAuthReady) return;
    value.textContent = "…";
    label.textContent = "Загружаем количество…";
    try {
      const data = await apiRequest("api/consultations.php?summary=1");
      value.textContent = Number(data.total || 0).toLocaleString("ru-RU");
      label.textContent = data.scope === "school"
        ? "Завершённых консультаций в психологической службе"
        : "Завершённых консультаций в доступных классах";
    } catch (error) {
      value.textContent = "—";
      label.textContent = "Количество временно недоступно";
      console.warn("Не удалось загрузить количество проведённых консультаций:", error);
    }
  }
  window.loadHomeConsultationCount = loadHomeConsultationCount;
  let homeUpcomingRequestSequence = 0;
  let homeMiniCalendarMonth=new Date(new Date().getFullYear(),new Date().getMonth(),1);
  let homeMiniCalendarSelectedDay=new Date().getFullYear()+"-"+String(new Date().getMonth()+1).padStart(2,"0")+"-"+String(new Date().getDate()).padStart(2,"0");
  let homeMiniCalendarPayload=null,homeMiniCalendarRequestSequence=0;
  function homeMiniDateKey(value){return value?String(value).replace("T"," ").slice(0,10):"";}
  function homeMiniDateLabel(value){const d=new Date(String(value||"")+"T12:00:00");return Number.isNaN(d.getTime())?String(value||""):d.toLocaleDateString("ru-RU",{weekday:"long",day:"numeric",month:"long"});}
  function renderHomeMiniCalendar(){
    const grid=byId("homeMiniCalendarGrid"),label=byId("homeMiniCalendarMonth");if(!grid||!label||!homeMiniCalendarPayload)return;
    grid.replaceChildren();label.textContent=homeMiniCalendarMonth.toLocaleDateString("ru-RU",{month:"long",year:"numeric"});
    const first=new Date(homeMiniCalendarMonth.getFullYear(),homeMiniCalendarMonth.getMonth(),1),offset=(first.getDay()+6)%7,days=new Date(homeMiniCalendarMonth.getFullYear(),homeMiniCalendarMonth.getMonth()+1,0).getDate();
    const now=new Date(),month=homeMiniCalendarMonth.getFullYear()+"-"+String(homeMiniCalendarMonth.getMonth()+1).padStart(2,"0"),today=now.getFullYear()+"-"+String(now.getMonth()+1).padStart(2,"0")+"-"+String(now.getDate()).padStart(2,"0"),events=homeMiniCalendarPayload.events||[],consultations=homeMiniCalendarPayload.consultations||[];
    const eventCount=byId("homeMiniCalendarEventCount"),consultCount=byId("homeMiniCalendarConsultCount"),summaryMonth=byId("homeMiniCalendarSummaryMonth");
    if(eventCount)eventCount.textContent=String(events.length);
    if(consultCount)consultCount.textContent=String(consultations.length);
    if(summaryMonth)summaryMonth.textContent=homeMiniCalendarMonth.toLocaleDateString("ru-RU",{month:"long",year:"numeric"});
    const selectedDate=new Date(homeMiniCalendarSelectedDay+"T12:00:00");
    const anchor=homeMiniCalendarSelectedDay.slice(0,7)===month?selectedDate:(today.slice(0,7)===month?now:first);
    const weekStart=new Date(anchor);weekStart.setDate(anchor.getDate()-((anchor.getDay()+6)%7));
    for(let i=0;i<7;i++){
      const date=new Date(weekStart);date.setDate(weekStart.getDate()+i);
      const key=date.getFullYear()+"-"+String(date.getMonth()+1).padStart(2,"0")+"-"+String(date.getDate()).padStart(2,"0"),dayEvents=events.filter(x=>homeMiniDateKey(x.start_at)===key),dayConsultations=consultations.filter(x=>homeMiniDateKey(x.consultation_date||x.desired_datetime)===key);
      const button=document.createElement("button");button.type="button";button.className="home-mini-calendar-day";if(key.slice(0,7)!==month)button.classList.add("is-outside");if(key<today)button.classList.add("is-past");if(dayEvents.length+dayConsultations.length)button.classList.add("has-events");if(key===today)button.classList.add("is-today");if(key===homeMiniCalendarSelectedDay)button.classList.add("is-selected");
      button.setAttribute("aria-label",homeMiniDateLabel(key)+(key<today?", прошедший день":"")+", записей: "+(dayEvents.length+dayConsultations.length));
      const number=document.createElement("span");number.className="home-mini-calendar-day-number";number.textContent=String(date.getDate());
      const dots=document.createElement("span");dots.className="home-mini-calendar-day-dots";
      dayEvents.slice(0,3).forEach(event=>{const dot=document.createElement("i");if(Number(event.is_completed)===1)dot.className="completed";else if(event.visibility==="private")dot.className="private";dots.append(dot);});
      dayConsultations.slice(0,3).forEach(item=>{const dot=document.createElement("i");dot.className=item.status==="completed"?"completed":"consult";dots.append(dot);});
      button.append(number,dots);button.addEventListener("click",()=>{homeMiniCalendarSelectedDay=key;renderHomeMiniCalendar();openHomeMiniCalendarDayModal(key);});grid.append(button);
    }
    renderHomeMiniCalendarAgenda();
  }
  function openHomeMiniCalendarDayModal(dayKey){
 const events=(homeMiniCalendarPayload?.events||[]).filter(x=>homeMiniDateKey(x.start_at)===dayKey),consultations=(homeMiniCalendarPayload?.consultations||[]).filter(x=>homeMiniDateKey(x.consultation_date||x.desired_datetime)===dayKey);
 const overlay=document.createElement("div");overlay.className="home-mini-day-modal-overlay";const dialog=document.createElement("section");dialog.className="home-mini-day-modal";dialog.setAttribute("role","dialog");dialog.setAttribute("aria-modal","true");
 const header=document.createElement("header");header.className="home-mini-day-modal-header";const title=document.createElement("h3");title.textContent=homeMiniDateLabel(dayKey);const closeBtn=document.createElement("button");closeBtn.type="button";closeBtn.className="home-mini-day-modal-close";closeBtn.textContent="×";header.append(title,closeBtn);dialog.append(header);
 const list=document.createElement("div");list.className="home-mini-day-modal-list";
 const items=[...events.map(e=>({type:"event",data:e,title:e.title||"Мероприятие",time:Number(e.all_day)===1?"Весь день":String(e.start_at||"").slice(11,16),sub:e.owner_name||e.details||"Запланировано"})),...consultations.map(c=>({type:"consultation",data:c,title:"Консультация · "+(c.participant_label||"Участник"),time:String(c.consultation_date||c.desired_datetime||"").slice(11,16),sub:c.status==="pending"?"Ожидает подтверждения":c.status==="completed"?"Завершена":c.provider_name||"Запланирована"}))];
 if(!items.length){const empty=document.createElement("p");empty.className="home-mini-day-modal-empty";empty.textContent="На этот день мероприятий не запланировано.";list.append(empty);}
 items.forEach(item=>{const card=document.createElement("article");card.className="home-mini-day-modal-item";const info=document.createElement("div");info.className="home-mini-day-modal-info";const time=document.createElement("span");time.className="home-mini-day-modal-time";time.textContent=item.time||"—";const name=document.createElement("strong");name.textContent=item.title;const sub=document.createElement("small");sub.textContent=item.sub;info.append(time,name,sub);const action=document.createElement("button");action.type="button";action.className="home-mini-day-modal-action";action.textContent="Подробнее";action.addEventListener("click",()=>{close();openPsyspaceCalendarEventCard(item.data,{type:item.type});});card.append(info,action);list.append(card);});
 dialog.append(list);const footer=document.createElement("footer");footer.className="home-mini-day-modal-footer";const go=document.createElement("button");go.type="button";go.className="home-mini-day-modal-calendar-btn";go.textContent="Полный календарь";go.addEventListener("click",()=>{close();showPage("calendar");});footer.append(go);dialog.append(footer);overlay.append(dialog);
 const close=()=>{document.removeEventListener("keydown",esc);overlay.remove();document.body.style.overflow=overlay._prev||"";};const esc=e=>{if(e.key==="Escape")close();};overlay._prev=document.body.style.overflow;document.body.style.overflow="hidden";overlay.addEventListener("click",e=>{if(e.target===overlay)close();});closeBtn.addEventListener("click",close);document.addEventListener("keydown",esc);document.body.append(overlay);closeBtn.focus();
}
(function installHomeMiniDayModalStyles(){if(document.getElementById("homeMiniDayModalStyles"))return;const style=document.createElement("style");style.id="homeMiniDayModalStyles";style.textContent=`
.home-mini-day-modal-overlay{position:fixed;inset:0;z-index:10060;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(14,32,25,.45);backdrop-filter:blur(6px)}
.home-mini-day-modal{width:min(100%,460px);max-height:min(80vh,600px);overflow:auto;border:1px solid #d7e9dd;border-radius:20px;background:#fff;box-shadow:0 24px 70px rgba(20,54,34,.24);padding:18px}
.home-mini-day-modal-header{display:flex;justify-content:space-between;align-items:center;gap:12px;padding-bottom:12px;border-bottom:1px solid #e6efe8}
.home-mini-day-modal-header h3{margin:0;color:#1c3928;font-size:19px;text-transform:capitalize}
.home-mini-day-modal-close{border:0;background:#f0f7f2;border-radius:50%;width:34px;height:34px;font-size:22px;cursor:pointer;color:#285d3c}
.home-mini-day-modal-list{display:grid;gap:10px;padding:14px 0}
.home-mini-day-modal-item{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px;border:1px solid #e1ece4;border-radius:13px;background:linear-gradient(135deg,#fbfefc,#f1f8f3)}
.home-mini-day-modal-info{display:grid;gap:3px;min-width:0}.home-mini-day-modal-time{color:#2d8051;font-size:12px;font-weight:800}
.home-mini-day-modal-info strong{font-size:14px;color:#213b2c}.home-mini-day-modal-info small{font-size:11px;color:#718378}
.home-mini-day-modal-action,.home-mini-day-modal-calendar-btn{border:1px solid #cfe2d4;border-radius:10px;padding:9px 12px;background:#fff;color:#267346;font-weight:700;cursor:pointer;white-space:nowrap}
.home-mini-day-modal-empty{padding:18px;text-align:center;color:#718378;background:#f6faf7;border-radius:12px}
.home-mini-day-modal-footer{display:flex;justify-content:flex-end;padding-top:10px;border-top:1px solid #e6efe8}
#page-home .home-mini-calendar-day.is-today{background:#2f8d58!important;color:white!important;border:2px solid #267446!important;border-radius:50%!important;box-shadow:0 0 0 4px rgba(47,141,88,.13)!important}
#page-home .home-mini-calendar-day.has-events:not(.is-today){background:#e8f5eb!important;border:1px solid #82c393!important;box-shadow:inset 0 0 0 1px #b8dfc3!important;border-radius:10px!important}
#page-home .home-mini-calendar-day-dots{display:flex!important;justify-content:center!important;gap:2px!important;min-height:4px!important}
#page-home .home-mini-calendar-day-dots i{width:4px!important;height:4px!important;border-radius:50%!important;background:#27934f!important;display:inline-block!important}
#page-home .home-mini-calendar-day-dots i.completed{background:#647b6c!important}#page-home .home-mini-calendar-day-dots i.consult{background:#e8a52a!important}#page-home .home-mini-calendar-day-dots i.private{background:#7b62c4!important}
`;document.head.append(style);})();
function renderHomeMiniCalendarAgenda(){
    const target=byId("homeMiniCalendarDayItems"),title=byId("homeMiniCalendarSelectedTitle");if(!target||!title)return;
    title.textContent=homeMiniDateLabel(homeMiniCalendarSelectedDay);target.replaceChildren();
    const events=(homeMiniCalendarPayload?.events||[]).filter(x=>homeMiniDateKey(x.start_at)===homeMiniCalendarSelectedDay),consultations=(homeMiniCalendarPayload?.consultations||[]).filter(x=>homeMiniDateKey(x.consultation_date||x.desired_datetime)===homeMiniCalendarSelectedDay);
    if(!events.length&&!consultations.length){const empty=document.createElement("div");empty.className="home-mini-calendar-agenda-empty";empty.textContent="На выбранную дату записей нет.";target.append(empty);return;}
    const list=document.createElement("div");list.className="home-mini-calendar-agenda-list";
    const add=(name,meta,kind,completed=false)=>{const card=document.createElement("article");card.className="home-mini-calendar-agenda-item"+(kind==="private"?" is-private":kind==="consult"?" is-consult":"")+(completed?" is-completed":"");const strong=document.createElement("strong"),small=document.createElement("small");strong.textContent=name;small.textContent=meta;card.append(strong,small);if(completed){const status=document.createElement("span");status.className="home-mini-calendar-completed-badge";status.textContent="✓ Завершено";card.append(status);}list.append(card);};
    events.forEach(event=>{const raw=String(event.start_at||""),time=Number(event.all_day)===1?"весь день":raw.slice(11,16)||"время не указано",completed=Number(event.is_completed)===1;add(event.title||"Запись календаря",time+(event.owner_name?" · "+event.owner_name:""),event.visibility==="private"?"private":"event",completed);});
    consultations.forEach(item=>{const raw=String(item.consultation_date||item.desired_datetime||""),completed=item.status==="completed";add("Консультация: "+(item.participant_label||"участник"),raw.slice(11,16)+(item.status==="pending"?" · Ожидает подтверждения":completed?"":" · Назначена")+(item.provider_name?" · "+item.provider_name:""),"consult",completed);});
    target.append(list);
  }
  async function loadHomeMiniCalendar(){
    const grid=byId("homeMiniCalendarGrid"),monthLabel=byId("homeMiniCalendarMonth");
    if(!grid||!monthLabel||!psyspaceAuthReady)return;
    const requestId=++homeMiniCalendarRequestSequence;
    const month=homeMiniCalendarMonth.getFullYear()+"-"+String(homeMiniCalendarMonth.getMonth()+1).padStart(2,"0");
    monthLabel.textContent=homeMiniCalendarMonth.toLocaleDateString("ru-RU",{month:"long",year:"numeric"});
    grid.replaceChildren();
    const loading=document.createElement("p");
    loading.className="data-status";
    loading.textContent="Загружаем календарь…";
    grid.append(loading);
    for(let attempt=0;attempt<2;attempt++){
      const controller=new AbortController();
      const timeout=setTimeout(()=>controller.abort(),12000);
      try{
        const payload=await apiRequest("api/calendar.php?month="+encodeURIComponent(month),{signal:controller.signal});
        clearTimeout(timeout);
        if(requestId!==homeMiniCalendarRequestSequence)return;
        homeMiniCalendarPayload=payload;
        const today=new Date();
        const todayKey=today.getFullYear()+"-"+String(today.getMonth()+1).padStart(2,"0")+"-"+String(today.getDate()).padStart(2,"0");
        if(homeMiniCalendarSelectedDay.slice(0,7)!==month){
          homeMiniCalendarSelectedDay=todayKey.slice(0,7)===month?todayKey:month+"-01";
        }
        renderHomeMiniCalendar();
        return;
      }catch(error){
        clearTimeout(timeout);
        if(requestId!==homeMiniCalendarRequestSequence)return;
        if(attempt===0){
          loading.textContent="Сервер отвечает дольше обычного. Повторяем загрузку…";
          await new Promise(resolve=>setTimeout(resolve,500));
          continue;
        }
        const reason=error?.name==="AbortError"?"сервер не ответил за 12 секунд":(error?.message||"неизвестная ошибка");
        grid.replaceChildren();
        const message=document.createElement("p");
        message.className="data-status";
        message.textContent="Не удалось загрузить мини-календарь: "+reason+". Нажмите «Сегодня» или выберите другой месяц, чтобы повторить загрузку.";
        grid.append(message);
        console.warn("Не удалось загрузить мини-календарь на главной:",error);
        return;
      }
    }
  }
  function initHomeCalendarControls(){
    initHomeDashboardAccordion();
    const panel=document.querySelector("#page-home .home-upcoming-panel");
    const toggle=byId("homeUpcomingToggle"),content=byId("homeUpcomingContent");
    const setUpcomingExpanded=expanded=>{
      if(!toggle||!content)return;
      toggle.setAttribute("aria-expanded",String(expanded));
      toggle.setAttribute("aria-label",expanded?"Свернуть запланированные консультации":"Раскрыть запланированные консультации");
      content.hidden=!expanded;
    };
    if(panel&&toggle&&content&&!panel.dataset.bound){
      panel.dataset.bound="1";
      toggle.addEventListener("click",event=>{
        event.stopPropagation();
        setUpcomingExpanded(toggle.getAttribute("aria-expanded")!=="true");
      });
      panel.addEventListener("click",event=>{
        if(event.target.closest("button,a,input,select,textarea,[role='button']"))return;
        setUpcomingExpanded(toggle.getAttribute("aria-expanded")!=="true");
      });
      panel.addEventListener("keydown",event=>{
        if(event.target!==panel||!(event.key==="Enter"||event.key===" "))return;
        event.preventDefault();
        setUpcomingExpanded(toggle.getAttribute("aria-expanded")!=="true");
      });
    }
    const bind=(id,fn)=>{const button=byId(id);if(button&&!button.dataset.bound){button.dataset.bound="1";button.addEventListener("click",fn);}};
    bind("homeMiniCalendarPrev",()=>{homeMiniCalendarMonth=new Date(homeMiniCalendarMonth.getFullYear(),homeMiniCalendarMonth.getMonth()-1,1);loadHomeMiniCalendar();});
    bind("homeMiniCalendarNext",()=>{homeMiniCalendarMonth=new Date(homeMiniCalendarMonth.getFullYear(),homeMiniCalendarMonth.getMonth()+1,1);loadHomeMiniCalendar();});
    bind("homeMiniCalendarToday",()=>{const now=new Date();homeMiniCalendarMonth=new Date(now.getFullYear(),now.getMonth(),1);homeMiniCalendarSelectedDay=now.getFullYear()+"-"+String(now.getMonth()+1).padStart(2,"0")+"-"+String(now.getDate()).padStart(2,"0");loadHomeMiniCalendar();});
  }
  function initHomeDashboardAccordion(){
    const home=byId("page-home");
    if(!home||home.dataset.singleAccordionBound)return;
    home.dataset.singleAccordionBound="1";
    const upcoming=home.querySelector(".home-upcoming-panel");
    const upcomingToggle=byId("homeUpcomingToggle");
    const upcomingContent=byId("homeUpcomingContent");
    const detailPanels=[...home.querySelectorAll("details.home-active-testing,details.home-mini-calendar")];
    const closeUpcoming=()=>{
      if(!upcomingToggle||!upcomingContent)return;
      upcomingToggle.setAttribute("aria-expanded","false");
      upcomingToggle.setAttribute("aria-label","Раскрыть запланированные консультации");
      upcomingContent.hidden=true;
    };
    const closeDetails=except=>detailPanels.forEach(item=>{if(item!==except)item.open=false;});
    detailPanels.forEach(item=>item.addEventListener("toggle",()=>{
      if(item.open){closeUpcoming();closeDetails(item);}
    }));
    if(upcomingToggle&&upcomingContent){
      upcomingToggle.addEventListener("click",()=>{
        if(upcomingToggle.getAttribute("aria-expanded")==="true")return;
        closeDetails(null);
      });
      upcoming?.addEventListener("toggle",()=>{});
      const originalClick=upcomingToggle.onclick;
    }
    if(upcoming){
      upcoming.addEventListener("click",event=>{
        if(event.target.closest("button,a,input,select,textarea,[role='button']"))return;
        if(upcomingToggle?.getAttribute("aria-expanded")==="true")closeDetails(null);
      });
    }
    const observer=new MutationObserver(()=>{
      if(upcomingToggle?.getAttribute("aria-expanded")==="true")closeDetails(null);
    });
    if(upcomingToggle)observer.observe(upcomingToggle,{attributes:true,attributeFilter:["aria-expanded"]});
  }
  let homeActiveTestingRequestSequence=0;
  async function loadHomeActiveTestings(){
    const panel=byId("homeActiveTesting"),count=byId("homeActiveTestingCount"),caption=byId("homeActiveTestingCaption"),list=byId("homeActiveTestingList");
    if(!panel||!count||!caption||!list||!psyspaceAuthReady)return;
    const canView=hasPermission("diagnostics.view")||hasPermission("diagnostics.manage");
    if(!canView||!hasPermission("classes.view")){panel.hidden=true;return;}
    panel.hidden=false;
    const requestId=++homeActiveTestingRequestSequence;
    count.textContent="…";caption.textContent="Обновляем данные";list.replaceChildren();
    const loading=document.createElement("p");loading.className="data-status";loading.textContent="Загружаем активные тестирования…";list.append(loading);
    try{
      const data=await apiRequest("api/diagnostics-sessions.php");
      if(requestId!==homeActiveTestingRequestSequence)return;
      const sessions=(Array.isArray(data.sessions)?data.sessions:[]).filter(row=>row.item&&row.item.status==="open");
      sessions.sort((a,b)=>new Date(b.item.created_at||0)-new Date(a.item.created_at||0));
      count.textContent=String(sessions.length);
      caption.textContent=sessions.length?"тестирований сейчас в работе":"активных тестирований";
      list.replaceChildren();
      if(!sessions.length){const empty=document.createElement("div");empty.className="home-active-testing-empty";empty.textContent="Сейчас нет тестирований со статусом «В работе». Когда тестирование начнётся, оно появится здесь.";list.append(empty);return;}
      sessions.slice(0,6).forEach(row=>{
        const card=document.createElement("article");card.className="home-active-testing-item";
        const main=document.createElement("div");main.className="home-active-testing-item-main";
        const title=document.createElement("strong");title.textContent=row.item.title||row.label;
        const meta=document.createElement("small");
        const created=row.item.created_at?new Date(row.item.created_at).toLocaleString("ru-RU",{day:"2-digit",month:"long",year:"numeric",hour:"2-digit",minute:"2-digit"}):"Дата начала не указана";
        meta.textContent=[row.label,row.class_name,created].filter(Boolean).join(" · ");
        main.append(title,meta);
        const state=document.createElement("span");state.className="home-active-testing-item-state";state.textContent="В работе";
        card.append(main,state);list.append(card);
      });
      if(sessions.length>6){const more=document.createElement("p");more.className="data-status";more.textContent="И ещё "+(sessions.length-6)+" тестирований — полный список доступен в психодиагностике.";list.append(more);}
    }catch(error){
      if(requestId!==homeActiveTestingRequestSequence)return;
      count.textContent="—";caption.textContent="список временно недоступен";list.replaceChildren();
      const message=document.createElement("div");message.className="home-active-testing-empty";message.textContent="Не удалось загрузить активные тестирования. Обновите страницу и попробуйте снова.";list.append(message);
      console.warn("Не удалось загрузить активные тестирования на главной:",error);
    }
  }
  async function loadHomeUpcomingEvents() {
    const value=byId("homeUpcomingCountValue"),label=byId("homeUpcomingCountLabel"),list=byId("homeUpcomingList");
    if(!value||!label||!list||!psyspaceAuthReady)return;
    const requestId=++homeUpcomingRequestSequence;
    const message=(tag,cls,text)=>{const node=document.createElement(tag);if(cls)node.className=cls;node.textContent=text;return node;};
    value.textContent="…";label.textContent="Загружаем ожидающие консультации…";
    list.replaceChildren(message("p","data-status","Загружаем список консультаций…"));
    try{
      const data=await apiRequest("api/calendar.php?upcoming=1");
      if(requestId!==homeUpcomingRequestSequence)return;
      const consultations=(Array.isArray(data.consultations)?data.consultations:[])
        .filter(item=>["pending","scheduled"].includes(item.status))
        .sort((a,b)=>String(a.consultation_date||a.desired_datetime||"").localeCompare(String(b.consultation_date||b.desired_datetime||"")));
      value.textContent=consultations.length.toLocaleString("ru-RU");
      label.textContent=consultations.length?"Предстоящих консультаций и заявок":"Нет ожидающих консультаций";
      list.replaceChildren();
      if(!consultations.length){list.append(message("div","home-upcoming-empty","На ближайшие 90 дней запланированных консультаций нет."));return;}
      const makeIcon=()=>{const wrap=document.createElement("span");wrap.className="home-upcoming-item-icon";wrap.setAttribute("aria-hidden","true");wrap.innerHTML='<svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.5"></circle><path d="M5 20v-1.5a7 7 0 0 1 14 0V20"></path></svg>';return wrap;};
      consultations.slice(0,8).forEach(entry=>{
        const raw=String(entry.consultation_date||entry.desired_datetime||""),datePart=raw.slice(0,10),date=new Date(datePart+"T12:00:00");
        const card=document.createElement("article");card.className="home-upcoming-item";card.append(makeIcon());
        const main=document.createElement("div");main.className="home-upcoming-item-main";
        const title=document.createElement("strong");title.textContent="Консультация: "+(entry.participant_label||"участник");
        const meta=document.createElement("small");
        const weekday=Number.isNaN(date.getTime())?"":date.toLocaleDateString("ru-RU",{weekday:"long"});
        const time=raw.slice(11,16);
        meta.textContent=[weekday,time,entry.provider_name].filter(Boolean).join(" · ")||"Время уточняется";
        const tags=document.createElement("div");tags.className="home-upcoming-item-tags";
        if(entry.class_name){const cls=document.createElement("span");cls.textContent="▣ "+entry.class_name;tags.append(cls);}
        const status=document.createElement("span");status.className="home-upcoming-item-status"+(entry.status==="scheduled"?" is-scheduled":"");status.textContent=entry.status==="pending"?"Ожидает подтверждения":"Назначена";tags.append(status);
        main.append(title,meta,tags);
        const dateBox=document.createElement("div");dateBox.className="home-upcoming-item-date";
        const day=document.createElement("b");day.textContent=Number.isNaN(date.getTime())?"—":String(date.getDate());
        const month=document.createElement("span");month.textContent=Number.isNaN(date.getTime())?"Дата не указана":date.toLocaleDateString("ru-RU",{month:"long"});
        dateBox.append(day,month);card.append(main,dateBox);list.append(card);
      });
      if(consultations.length>8)list.append(message("p","panel-intro","И ещё "+(consultations.length-8).toLocaleString("ru-RU")+" консультаций. Откройте календарь, чтобы посмотреть полный список."));
    }catch(error){
      if(requestId!==homeUpcomingRequestSequence)return;
      value.textContent="—";label.textContent="Список временно недоступен";
      list.replaceChildren(message("p","data-status","Не удалось загрузить запланированные консультации. Попробуйте обновить главную страницу."));
      console.warn("Не удалось загрузить запланированные консультации:",error);
    }
  }

  let selectedClassLevel = null;
  const classLevelDefinitions = {
    primary:{title:"Начальная школа",description:"1–4 классы",countId:"primaryClassCount",min:1,max:4},
    middle:{title:"Средняя школа",description:"5–9 классы",countId:"middleClassCount",min:5,max:9},
    senior:{title:"Старшая школа",description:"10–11 классы",countId:"seniorClassCount",min:10,max:11}
  };

  function getClassLevel(item){
    const match=String(item.name||"").match(/^\s*(\d{1,2})/);
    if(!match)return null;
    const grade=Number(match[1]);
    return grade>=1&&grade<=4?"primary":grade>=5&&grade<=9?"middle":grade>=10&&grade<=11?"senior":null;
  }

  function renderCategorizedClassFolders(targetId, items, onChoose, options={}){
    const target=byId(targetId);
    if(!target)return;
    const definitions=[
      {key:"primary",title:"Начальная школа",description:"1–4 классы",icon:"🌱"},
      {key:"middle",title:"Средняя школа",description:"5–9 классы",icon:"📚"},
      {key:"senior",title:"Старшая школа",description:"10–11 классы",icon:"🎓"},
      {key:"other",title:"Другие классы",description:"Классы с нестандартным обозначением",icon:"📁"}
    ];
    const groups=new Map(definitions.map(item=>[item.key,[]]));
    (items||[]).forEach(item=>{
      const level=getClassLevel(item)||"other";
      groups.get(level).push(item);
    });
    // Классному руководителю показываем сразу назначенный класс,
    // минуя промежуточные папки ступеней обучения.
    if(options.directClass && (items||[]).length===1){
      target.replaceChildren();
      target.classList.remove("class-level-picker");
      const item=items[0];
      const button=document.createElement("button");
      button.type="button";button.className="class-card";
      const icon=document.createElement("span");icon.className="class-card-icon";icon.textContent="📁";
      const title=document.createElement("strong");title.textContent=item.name;
      const desc=document.createElement("span");desc.textContent=options.itemDescription?options.itemDescription(item):"Открыть папку класса";
      const arrow=document.createElement("span");arrow.className="class-card-arrow";arrow.textContent="↗";
      button.append(icon,title,desc,arrow);
      button.addEventListener("click",()=>onChoose(item));
      target.append(button);
      return;
    }
    const renderLevels=()=>{
      target.replaceChildren();
      target.classList.add("class-level-picker");
      definitions.filter(def=>groups.get(def.key).length).forEach(def=>{
        const button=document.createElement("button");
        button.type="button";button.className="class-card";
        const icon=document.createElement("span");icon.className="class-card-icon";icon.textContent=def.icon;
        const title=document.createElement("strong");title.textContent=def.title;
        const count=document.createElement("span");count.textContent=groups.get(def.key).length+" "+(options.countLabel||"классов");
        const arrow=document.createElement("span");arrow.className="class-card-arrow";arrow.textContent="↗";
        button.append(icon,title,count,arrow);
        button.addEventListener("click",()=>{
          if(typeof options.onLevelOpen==="function")options.onLevelOpen(def.key);
          renderLevel(def);
        });
        target.append(button);
      });
      if(!(items||[]).length){
        const empty=document.createElement("div");empty.className="data-status";
        empty.textContent=options.emptyText||"Нет доступных классов.";
        target.append(empty);
      }
    };
    const renderLevel=definition=>{
      target.replaceChildren();
      target.classList.remove("class-level-picker");
      const panel=document.createElement("div");panel.className="class-level-content";
      const backbar=document.createElement("div");backbar.className="folder-backbar";
      const back=document.createElement("button");back.type="button";back.className="secondary-btn";back.textContent="← Все уровни обучения";
      back.addEventListener("click",()=>{
        if(typeof options.onLevelBack==="function")options.onLevelBack();
        renderLevels();
      });backbar.append(back);
      const intro=document.createElement("div");intro.className="page-intro";
      const heading=document.createElement("h2");heading.textContent=definition.title;
      const description=document.createElement("p");description.textContent=definition.description+" · выберите нужный класс.";
      intro.append(heading,description);
      const grid=document.createElement("div");grid.className="class-level-inner";
      groups.get(definition.key).slice().sort((a,b)=>String(a.name).localeCompare(String(b.name),"ru",{numeric:true})).forEach(item=>{
        const button=document.createElement("button");button.type="button";button.className="class-card";
        const icon=document.createElement("span");icon.className="class-card-icon";icon.textContent="📁";
        const title=document.createElement("strong");title.textContent=item.name;
        const desc=document.createElement("span");desc.textContent=options.itemDescription?options.itemDescription(item):"Открыть папку класса";
        const arrow=document.createElement("span");arrow.className="class-card-arrow";arrow.textContent="↗";
        button.append(icon,title,desc,arrow);button.addEventListener("click",()=>onChoose(item));
        grid.append(button);
      });
      panel.append(backbar,intro,grid);target.append(panel);
      scrollToPageTop();
    };
    if(options.initialLevel&&groups.has(options.initialLevel)&&groups.get(options.initialLevel).length){
      const initialDefinition=definitions.find(item=>item.key===options.initialLevel);
      if(initialDefinition)renderLevel(initialDefinition);
      else renderLevels();
    }else renderLevels();
  }

  function showClassLevel(level){
    const definition=classLevelDefinitions[level];
    if(!definition)return;
    selectedClassLevel=level;
    byId("classLevelFolders").hidden=true;
    byId("classLevelContents").hidden=false;
    byId("classLevelTitle").textContent=definition.title;
    scrollToPageTop();
    const grid=byId("classesGrid");
    grid.replaceChildren();
    const items=psyspaceClasses.filter(item=>getClassLevel(item)===level);
    if(!items.length){
      setStatus("classAccessNotice","В этой категории пока нет доступных классов.");
      return;
    }
    items.forEach(item=>{
      const button=document.createElement("button");
      button.type="button";button.className="class-card";
      const icon=document.createElement("span");icon.className="class-card-icon";icon.textContent="📁";
      const title=document.createElement("strong");title.textContent=item.name;
      const desc=document.createElement("span");desc.textContent="Открыть рабочее пространство класса";
      const arrow=document.createElement("span");arrow.className="class-card-arrow";arrow.textContent="↗";
      button.append(icon,title,desc,arrow);
      button.addEventListener("click",()=>openClassWorkspace(item));
      grid.append(button);
    });
    setStatus("classAccessNotice","");
  }

  function showClassLevels(){
    selectedClassLevel=null;
    byId("classLevelContents").hidden=true;
    byId("classLevelFolders").hidden=false;
    scrollToPageTop();
    setStatus("classAccessNotice","");
  }

  document.querySelectorAll("[data-class-level]").forEach(button=>{
    button.addEventListener("click",()=>showClassLevel(button.dataset.classLevel));
  });
  byId("classLevelBack").addEventListener("click",showClassLevels);

  async function loadClasses() {
    if (!hasPermission("classes.view") || !hasPermission("students.view")) return;
    try {
      const data = await apiRequest("api/classes-list.php");
      psyspaceClasses = data.classes || [];
      loadSchoolStudentsCount();
      loadHomeSupportCount();
      const grid = byId("classesGrid");
      const teacherGrid = byId("teacherClassesGrid");
      grid.replaceChildren();
      if(teacherGrid)teacherGrid.replaceChildren();
      const classCount = byId("classCount");
      if (classCount) classCount.textContent = String(psyspaceClasses.length) + " классов";
      if (!psyspaceClasses.length) {
        setStatus("classAccessNotice","Администратор ещё не назначил вашей учётной записи доступ к классам.");
        setStatus("teacherClassAccessNotice","Администратор ещё не назначил вашей учётной записи доступ к классам.");
        return;
      }
      setStatus("classAccessNotice","");
      setStatus("teacherClassAccessNotice","Выберите один из назначенных вам классов.");
      Object.entries(classLevelDefinitions).forEach(([level,definition])=>{
        const count=psyspaceClasses.filter(item=>getClassLevel(item)===level).length;
        const node=byId(definition.countId);
        if(node)node.textContent=count+" "+(count===1?"класс":count>=2&&count<=4?"класса":"классов");
      });
      showClassLevels();
      psyspaceClasses.forEach(item => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "class-card";
        const icon = document.createElement("span");
        icon.className = "class-card-icon";
        icon.textContent = "📁";
        const title = document.createElement("strong");
        title.textContent = item.name;
        const desc = document.createElement("span");
        desc.textContent = "Открыть рабочее пространство класса";
        const arrow = document.createElement("span");
        arrow.className = "class-card-arrow";
        arrow.textContent = "↗";
        button.append(icon,title,desc,arrow);
        button.addEventListener("click",() => openClassWorkspace(item));
        grid.append(button);
        if(isClassTeacher()&&teacherGrid){
          const directButton=button.cloneNode(true);
          directButton.addEventListener("click",() => openClassWorkspace(item));
          teacherGrid.append(directButton);
        }
      });
    } catch (error) {
      const message=error.status === 403 ? "У вашей учётной записи нет разрешения на просмотр классов." : "Не удалось загрузить список классов. Попробуйте обновить страницу.";
      setStatus("classAccessNotice",message);
      setStatus("teacherClassAccessNotice",message);
    }
  }

  function openClassWorkspace(classItem) {
    psyspaceSelectedClass=classItem;
    const workspaceBack=byId("classWorkspaceBackButton");
    if(workspaceBack){workspaceBack.dataset.page=isClassTeacher()?"students":"class-list";workspaceBack.textContent=isClassTeacher()?"← Мои классы":"← Списки учеников";}
    byId("classWorkspaceTitle").textContent="Класс "+classItem.name;
    byId("backToClassWorkspaceFromCatalog").textContent="← "+classItem.name;
    byId("backToClassWorkspaceFromCards").textContent="← "+classItem.name;
    byId("backToClassWorkspaceFromArchive").textContent="← "+classItem.name;
    byId("currentClassTitle").textContent="Класс "+classItem.name+" · список учеников";
    byId("studentCardsTitle").textContent="Карточки учащихся · "+classItem.name;
    byId("studentArchiveTitle").textContent="Архив учащихся · "+classItem.name;
    byId("studentSearch").value="";
    byId("studentCardsSearch").value="";
    byId("studentArchiveSearch").value="";
    applyAccessUI();
    showPage("class-workspace");
    savePsyspaceRoute({page:"class-workspace",view:"class",classId:Number(classItem.id)});
  }
  function openClassCatalog(classItem) {
    psyspaceSelectedClass=classItem;
    byId("currentClassTitle").textContent="Класс "+classItem.name+" · список учеников";
    byId("backToClassWorkspaceFromCatalog").textContent="← "+classItem.name;
    byId("studentSearch").value="";
    showPage("class-catalog");
    savePsyspaceRoute({page:"class-catalog",view:"class",classId:Number(classItem.id)});
  }

  function makeCell(row, value) {
    const cell = document.createElement("td");
    cell.textContent = value === null || value === undefined || value === "" ? "—" : String(value);
    row.append(cell);
    return cell;
  }

  function studentGenderKind(value) {
    const gender=String(value??"").trim().toUpperCase().replace(/Ё/g,"Е");
    if(["Ж","ЖЕН","ЖЕНСКИЙ","F","FEMALE","GIRL"].includes(gender)||gender.startsWith("ЖЕН"))return "girl";
    if(["М","МУЖ","МУЖСКИЙ","M","MALE","BOY"].includes(gender)||gender.startsWith("МУЖ"))return "boy";
    return "unknown";
  }

  function createStudentGenderIcon(gender,className="student-gender-inline-icon") {
    const kind=studentGenderKind(gender);
    const icon=document.createElement("span");
    icon.className=className+(kind==="boy"?" is-boy":kind==="girl"?" is-girl":"");
    icon.textContent=kind==="boy"?"💁‍♂️":kind==="girl"?"💁‍♀️":"";
    icon.hidden=kind==="unknown";
    icon.setAttribute("aria-hidden","true");
    return icon;
  }

  function studentGenderSymbol(gender){const kind=studentGenderKind(gender);return kind==="boy"?"💁‍♂️":kind==="girl"?"💁‍♀️":"";}

  async function loadStudents() {
    if (!psyspaceSelectedClass) {
      setStatus("studentsListStatus","Выберите класс.");
      return;
    }
    const wrap = byId("studentsTableWrap");
    wrap.replaceChildren();
    const loading = document.createElement("div");
    loading.className = "data-status";
    loading.textContent = "Загружаем список учеников…";
    wrap.append(loading);
    byId("addStudentButton").hidden = !hasPermission("students.create");
    byId("studentImportForm").hidden = !(hasPermission("imports.run") && hasPermission("students.create"));
    try {
      const params = new URLSearchParams({class_id:String(psyspaceSelectedClass.id)});
      const query = byId("studentSearch").value.trim();
      if (query) params.set("q",query);
      const data = await apiRequest("api/students-list.php?" + params.toString());
      const students = data.students || [];
      if (!students.length) {
        const empty = document.createElement("div");
        empty.className = "data-status";
        empty.textContent = query ? "По запросу ничего не найдено." : "В этом классе пока нет активных записей учащихся.";
        wrap.replaceChildren(empty);
        return;
      }

      const roster = document.createElement("div");
      roster.className = "student-roster-list";
      const heading = document.createElement("div");
      heading.className = "student-roster-heading";
      heading.textContent = "СПИСОК УЧАЩИХСЯ";
      roster.append(heading);

      students.forEach((student,index) => {
        const genderKind = studentGenderKind(student.gender);
        const row = document.createElement("div");
        row.className = "student-roster-row";
        if (genderKind === "boy") row.classList.add("is-boy");
        else if (genderKind === "girl") row.classList.add("is-girl");

        const line = document.createElement("div");
        line.className = "student-row-line";

        const number = document.createElement("span");
        number.className = "student-row-number";
        number.textContent = String(index + 1);

        const icon = createStudentGenderIcon(student.gender);
        const name = document.createElement("span");
        name.className = "student-row-name";
        name.textContent = String(student.display_name || "—");
        name.title = String(student.display_name || "—");

        const gender = document.createElement("span");
        gender.className = "student-row-gender";
        gender.textContent = String(student.gender || "—");

        line.append(number,icon,name,gender);
        row.append(line);

        /* Строка намеренно не кликабельна: карточка учащегося открывается
           только из отдельной папки «Карточки учащихся». */
        roster.append(row);
      });

      wrap.replaceChildren(roster);
    } catch (error) {
      const message = document.createElement("div");
      message.className = "data-status";
      message.textContent = error.status === 403
        ? "Доступ к этому классу или списку учащихся запрещён."
        : "Не удалось загрузить список учащихся.";
      wrap.replaceChildren(message);
    }
  }

  function catalogTable(wrapId, headers, rows, onRowClick) {
    const wrap = byId(wrapId);
    wrap.replaceChildren();
    if (!rows.length) {
      const empty = document.createElement("div");
      empty.className = "data-status";
      empty.textContent = "По заданным условиям записей не найдено.";
      wrap.append(empty);
      return;
    }
    const table = document.createElement("table");
    table.className = "data-table student-records-table";
    const thead = document.createElement("thead");
    const headRow = document.createElement("tr");
    headers.forEach(header => { const th = document.createElement("th"); th.textContent = header.label; headRow.append(th); });
    thead.append(headRow);
    const tbody = document.createElement("tbody");
    rows.forEach(item => {
      const row = document.createElement("tr");
      const genderKind = studentGenderKind(item.gender);
      if (genderKind === "boy") row.classList.add("is-boy");
      else if (genderKind === "girl") row.classList.add("is-girl");
      headers.forEach(header => {
        const key = header.key;
        let cell;
        if(key==="display_name"){
          cell=document.createElement("td");const name=document.createElement("span");name.className="student-name-with-gender";name.append(createStudentGenderIcon(item.gender),document.createTextNode(String(item[key]??"—")));cell.append(name);row.append(cell);
        }else {
          cell=makeCell(row, item[key]);
        }
        cell.dataset.label=header.label;
      });
      row.classList.add("student-record-row");
      if (onRowClick) {
        row.tabIndex = 0;
        row.addEventListener("click", () => onRowClick(item));
        row.addEventListener("keydown", event => { if (event.key === "Enter" || event.key === " ") { event.preventDefault(); onRowClick(item); } });
      }
      tbody.append(row);
    });
    table.append(thead,tbody);
    wrap.append(table);
  }

  byId("openClassStudentList").addEventListener("click",()=>{if(psyspaceSelectedClass)openClassCatalog(psyspaceSelectedClass);});
  byId("openClassStudentCards").addEventListener("click",()=>{if(!psyspaceSelectedClass)return;byId("studentCardsSearch").value="";showPage("student-cards");savePsyspaceRoute({page:"student-cards",view:"class",classId:Number(psyspaceSelectedClass.id)});});
  byId("openClassStudentSupport").addEventListener("click",()=>{if(psyspaceSelectedClass)openStudentSupportClass(psyspaceSelectedClass,"class-workspace");});
  byId("openClassStudentArchive").addEventListener("click",()=>{if(!psyspaceSelectedClass)return;byId("studentArchiveSearch").value="";showPage("student-archive");savePsyspaceRoute({page:"student-archive",view:"class",classId:Number(psyspaceSelectedClass.id)});});
  function openStudentSupportClass(classItem,returnPage){
    psyspaceSelectedClass=classItem;
    psyspaceSupportReturnPage=returnPage==="class-workspace"?"class-workspace":"student-support";
    byId("studentSupportClassTitle").textContent="Индивидуальное сопровождение · "+classItem.name;
    byId("backFromStudentSupportClass").textContent=psyspaceSupportReturnPage==="class-workspace"?"← "+classItem.name:"← Индивидуальное сопровождение";
    byId("studentSupportSearch").value="";
    showPage("student-support-class");
    savePsyspaceRoute({page:"student-support-class",view:"class",classId:Number(classItem.id),returnPage:psyspaceSupportReturnPage});
  }
  byId("backFromStudentSupportClass").addEventListener("click",()=>{
    if(psyspaceSupportReturnPage==="class-workspace"&&psyspaceSelectedClass){      showPage("class-workspace");
      savePsyspaceRoute({page:"class-workspace",view:"class",classId:Number(psyspaceSelectedClass.id)});
    }else showPage("student-support");
  });
  function openStudentFromCatalog(student) {
    const classItem = psyspaceClasses.find(item => Number(item.id) === Number(student.class_id));
    psyspaceSelectedClass = classItem || {id:Number(student.class_id),name:student.class_name || "Класс"};
    openStudentDialog(Number(student.id));
  }

  async function loadStudentCards() {
    const wrap = byId("studentCardsWrap");
    try {
      if(!psyspaceSelectedClass){setStatus("studentCardsWrap","Сначала выберите класс.");return;}
      const q = byId("studentCardsSearch").value.trim();
      const params = new URLSearchParams({class_id:String(psyspaceSelectedClass.id)});
      if (q) params.set("q",q);
      const data = await apiRequest("api/students-list.php?" + params.toString());
      const rows = (data.students || []).map(item => ({
        ...item, class_label:item.class_name || "—"
      }));
      catalogTable("studentCardsWrap",[
        {label:"ФИО учащегося",key:"display_name"},
        {label:"Дата рождения",key:"birth_date"},
        {label:"Класс",key:"class_label"}
      ],rows,openStudentFromCatalog);
    } catch (error) {
      setStatus("studentCardsWrap",error.status === 403 ? "Доступ к карточкам выбранного класса запрещён." : "Не удалось загрузить карточки учащихся.");
    }
  }

  function localDateInputValue(){
    const now=new Date();
    return new Date(now.getTime()-now.getTimezoneOffset()*60000).toISOString().slice(0,10);
  }
  async function openStudentSupportAddScreen(){
    if(!hasPermission("support.manage"))return;
    showPage("student-support-add");
    const classSelect=byId("studentSupportAddClass"),studentSelect=byId("studentSupportAddStudent");
    classSelect.replaceChildren(new Option("Загружаем классы…",""));
    studentSelect.replaceChildren(new Option("Сначала выберите класс",""));
    studentSelect.disabled=true;
    byId("studentSupportAddForm").reset();
    byId("studentSupportAddStart").value=localDateInputValue();
    try{
      const data=await apiRequest("api/classes-list.php");
      const classes=data.classes||[];
      classSelect.replaceChildren(new Option("Выберите класс",""));
      classes.forEach(item=>classSelect.add(new Option(item.name,String(item.id))));
      if(!classes.length)classSelect.replaceChildren(new Option("Нет доступных классов",""));
    }catch(error){
      classSelect.replaceChildren(new Option("Не удалось загрузить классы",""));
      alert("Не удалось загрузить доступные классы. Проверьте права доступа.");
    }
  }
  async function loadStudentSupportAddStudents(){
    const classId=byId("studentSupportAddClass").value,studentSelect=byId("studentSupportAddStudent");
    studentSelect.disabled=true;
    studentSelect.replaceChildren(new Option(classId?"Загружаем учеников…":"Сначала выберите класс",""));
    if(!classId)return;
    try{
      const data=await apiRequest("api/students-list.php?"+new URLSearchParams({class_id:classId}).toString());
      const students=data.students||[];
      studentSelect.replaceChildren(new Option("Выберите ученика",""));
      students.forEach(item=>studentSelect.add(new Option((studentGenderSymbol(item.gender)?studentGenderSymbol(item.gender)+" ":"")+item.display_name,String(item.id))));
      studentSelect.disabled=!students.length;
      if(!students.length)studentSelect.replaceChildren(new Option("В этом классе нет активных учеников",""));
    }catch(error){
      studentSelect.replaceChildren(new Option("Не удалось загрузить учеников",""));
      alert("Не удалось загрузить список учеников выбранного класса.");
    }
  }
  byId("addStudentSupportButton").addEventListener("click",openStudentSupportAddScreen);
  byId("backFromStudentSupportAdd").addEventListener("click",()=>showPage("student-support"));
  byId("cancelStudentSupportAdd").addEventListener("click",()=>showPage("student-support"));
  byId("studentSupportAddClass").addEventListener("change",loadStudentSupportAddStudents);
  byId("studentSupportAddForm").addEventListener("submit",async event=>{
    event.preventDefault();
    const classId=Number(byId("studentSupportAddClass").value);
    const classItem=psyspaceClasses.find(item=>Number(item.id)===classId)||{id:classId,name:byId("studentSupportAddClass").selectedOptions[0]?.textContent||"Класс"};
    const studentId=Number(byId("studentSupportAddStudent").value);
    const startDate=byId("studentSupportAddStart").value,endDate=byId("studentSupportAddEnd").value;
    if(!classId||!studentId){alert("Выберите класс и ученика.");return;}
    if(!startDate||!endDate||endDate<startDate){alert("Укажите корректный период сопровождения: дата окончания не может быть раньше даты начала.");return;}
    const profile={
      peer_relations:byId("supportProfilePeers").value,
      group_position:byId("supportProfilePosition").value,
      communication:byId("supportProfileCommunication").value,
      emotional_state:byId("supportProfileEmotion").value,
      behavior:byId("supportProfileBehavior").value,
      motivation:byId("supportProfileMotivation").value,
      adaptation:byId("supportProfileAdaptation").value,
      resources:byId("supportProfileResources").value.trim(),
      notes:byId("supportProfileNotes").value.trim()
    };
    const submit=byId("studentSupportAddForm").querySelector('button[type="submit"]');
    submit.disabled=true;submit.textContent="Сохраняем…";
    try{
      await apiRequest("api/student-support.php",{method:"POST",body:JSON.stringify({
        student_id:studentId,status:"new",
        request_type:byId("studentSupportAddRequestType").value.trim(),
        request_description:byId("studentSupportAddRequestDescription").value.trim(),
        start_date:startDate,end_date:endDate,psychological_profile:profile
      })});
      byId("studentSupportAddForm").reset();
      openStudentSupportClass(classItem,"student-support");
    }catch(error){
      const code=String(error?.message||"unknown_error");
      const status=Number(error?.status||0);
      const messages={
        forbidden:"У учётной записи нет необходимых прав или отсутствует доступ к выбранному ученику.",
        csrf_failed:"Сеанс защиты формы устарел. Обновите страницу и повторите сохранение.",
        invalid_input:"Проверьте обязательные поля и длину текста запроса.",
        invalid_profile:"Не удалось проверить значения первичного психологического портрета.",
        missing_support_details:"Не заполнены обязательные сведения о запросе или периоде сопровождения.",
        invalid_date:"Некорректная дата начала или окончания сопровождения.",
        invalid_date_range:"Дата окончания сопровождения раньше даты начала.",
        invalid_student:"Не удалось определить выбранного ученика.",
        server_error:"Сервер не смог записать данные. Возможна проблема со структурой таблицы или базой данных."
      };
      const detail=messages[code]||"Не удалось сохранить сопровождение.";
      alert(detail+"\\n\\nДиагностический код: "+code+(status?" (HTTP "+status+")":"")+". Если ошибка повторится, сообщите этот код администратору PsySpace.");
    }finally{
      submit.disabled=false;submit.textContent="Сохранить и начать сопровождение";
    }
  });

  async function loadStudentSupportFolders() {
    const wrap=byId("studentSupportClassFolders");if(!wrap)return;wrap.replaceChildren();
    const addButton=byId("addStudentSupportButton");if(addButton)addButton.hidden=!hasPermission("support.manage");
    try{
      const data=await apiRequest("api/student-support-list.php");
      const grouped=new Map();
      (data.students||[]).forEach(item=>{
        const id=Number(item.class_id);if(!id)return;
        const entry=grouped.get(id)||{id,name:item.class_name||"Класс",count:0};entry.count++;grouped.set(id,entry);
      });
      if(!grouped.size){const empty=document.createElement("div");empty.className="data-status";empty.textContent="Сейчас нет учащихся с действующими записями индивидуального сопровождения в доступных классах.";wrap.append(empty);return;}
      renderCategorizedClassFolders("studentSupportClassFolders",[...grouped.values()],item=>openStudentSupportClass(item,"student-support"),{
        classIcon:"🤝",
        itemDescription:item=>item.count+" учащ. на сопровождении",
        emptyText:"Сейчас нет учащихся с действующими записями индивидуального сопровождения в доступных классах."
      });
    }catch(error){setStatus("studentSupportClassFolders",error.status===403?"Нет разрешения на просмотр сопровождения.":"Не удалось загрузить папки сопровождения.");}
  }
  async function loadStudentSupportCatalog() {
    try {
      if(!psyspaceSelectedClass){setStatus("studentSupportWrap","Сначала выберите класс.");return;}
      const q = byId("studentSupportSearch").value.trim();
      const params = new URLSearchParams({class_id:String(psyspaceSelectedClass.id)});
      if (q) params.set("q",q);
      const data = await apiRequest("api/student-support-list.php?" + params.toString());
      const rows = (data.students || []).map(item => ({
        ...item,
        class_label:item.class_name || "—",
        status_label:item.status === "new" ? "Новый" : "В работе",
        dates:[item.start_date,item.end_date].filter(Boolean).join(" — ") || "—",
        request_label:item.request_type || "Не указан"
      }));
      const supportHeaders=psyspaceCurrentUser?.role==="class_teacher"
        ? [{label:"ФИО учащегося",key:"display_name"}]
        : [
          {label:"ФИО учащегося",key:"display_name"},
          {label:"Запрос",key:"request_label"},
          {label:"Статус",key:"status_label"},
          {label:"Период",key:"dates"}
        ];
      const wrap=byId("studentSupportWrap");
      wrap.replaceChildren();
      if(!rows.length){setStatus("studentSupportWrap","По выбранному классу нет учащихся с действующими записями сопровождения.");return;}
      const list=document.createElement("div");list.className="support-student-cards";
      rows.forEach(item=>{
        const card=document.createElement("article");card.className="support-student-card";
        const head=document.createElement("div");head.className="support-student-card-head";
        const identity=document.createElement("div");identity.className="support-student-identity";
        const avatar=document.createElement("span");avatar.className="support-student-avatar";avatar.textContent=studentGenderSymbol(item.gender)||"👤";
        const name=document.createElement("strong");name.textContent=item.display_name||"Учащийся";
        identity.append(avatar,name);head.append(identity);
        const status=document.createElement("span");status.className="support-student-status "+(item.status==="new"?"is-new":"is-progress");status.textContent=item.status_label;head.append(status);
        card.append(head);
        const details=document.createElement("div");details.className="support-student-card-details";
        const request=document.createElement("div");request.className="support-student-detail";
        const requestLabel=document.createElement("small");requestLabel.textContent="ЗАПРОС";
        const requestValue=document.createElement("span");requestValue.textContent=item.request_label;
        request.append(requestLabel,requestValue);details.append(request);
        const period=document.createElement("div");period.className="support-student-detail";
        const periodLabel=document.createElement("small");periodLabel.textContent="ПЕРИОД СОПРОВОЖДЕНИЯ";
        const periodValue=document.createElement("span");periodValue.textContent=item.dates;
        period.append(periodLabel,periodValue);details.append(period);
        card.append(details);
        if(psyspaceCurrentUser?.role!=="class_teacher"){
          card.tabIndex=0;card.setAttribute("role","button");card.setAttribute("aria-label","Открыть карточку учащегося: "+(item.display_name||""));
          card.addEventListener("click",()=>openStudentFromCatalog(item));
          card.addEventListener("keydown",event=>{if(event.key==="Enter"||event.key===" "){event.preventDefault();openStudentFromCatalog(item);}});
        }else{card.classList.add("is-readonly");}
        list.append(card);
      });
      wrap.append(list);
    } catch (error) {
      setStatus("studentSupportWrap",error.status === 403 ? "Нет разрешения на просмотр сопровождения." : "Не удалось загрузить список сопровождения.");
    }
  }

  async function loadStudentArchiveCatalog() {
    try {
      if(!psyspaceSelectedClass){setStatus("studentArchiveWrap","Сначала выберите класс.");return;}
      const q = byId("studentArchiveSearch").value.trim();
      const params = new URLSearchParams({class_id:String(psyspaceSelectedClass.id)});
      if (q) params.set("q",q);
      const data = await apiRequest("api/student-archive.php?" + params.toString());
      const rows = (data.students || []).map(item => ({
        ...item,
        class_label:item.class_name || "—",
        archived_label:item.archived_on || "—"
      }));
      catalogTable("studentArchiveWrap",[
        {label:"ФИО учащегося",key:"display_name"},
        {label:"Дата рождения",key:"birth_date"},
        {label:"Последний класс",key:"class_label"},
        {label:"Дата архивирования",key:"archived_label"}
      ],rows,null);
    } catch (error) {
      setStatus("studentArchiveWrap",error.status === 403 ? "Нет разрешения на просмотр архива." : "Не удалось загрузить архив учащихся.");
    }
  }

  byId("studentCardsSearchForm").addEventListener("submit",event => { event.preventDefault(); loadStudentCards(); });
  byId("studentSupportSearchForm").addEventListener("submit",event => { event.preventDefault(); loadStudentSupportCatalog(); });
  byId("studentArchiveSearchForm").addEventListener("submit",event => { event.preventDefault(); loadStudentArchiveCatalog(); });
  byId("studentImportForm").addEventListener("submit",async event => {
    event.preventDefault();
    if (!psyspaceSelectedClass) return;
    const file = byId("studentCsvFile").files[0];
    if (!file) return;
    const formData = new FormData();
    formData.append("class_id",String(psyspaceSelectedClass.id));
    formData.append("csv_file",file);
    const importButton = byId("studentImportForm").querySelector('button[type="submit"]');
    const resultBox = byId("studentImportResult");
    importButton.disabled = true;
    importButton.textContent = "Обновляем…";
    resultBox.hidden = true;
    resultBox.textContent = "";
    try {
      const response = await fetch("api/student-import.php",{
        method:"POST",credentials:"same-origin",cache:"no-store",
        headers:{"Accept":"application/json","X-CSRF-TOKEN":psyspaceCsrfToken},
        body:formData
      });
      const data = await response.json();
      if (!response.ok || !data.ok) throw new Error(data.error || "import_failed");
      byId("studentImportForm").reset();
      const addedNames = Array.isArray(data.added_students) ? data.added_students : [];
      const archivedNames = Array.isArray(data.archived_students) ? data.archived_students : [];
      const formatNames = (names) => names.length
        ? names.slice(0,30).join(", ") + (names.length > 30 ? " … и ещё " + (names.length - 30) : "")
        : "нет";
      resultBox.hidden = false;
      resultBox.textContent =
        "Список обновлён.\n" +
        "Добавлено новых учащихся: " + data.added_rows + ".\n" +
        "Уже были в классе: " + data.matched_rows + ".\n" +
        "Архивировано (отсутствовали в CSV): " + (data.archived_rows ?? data.removed_rows ?? 0) + ".\n" +
        "Ошибок строк: " + data.error_rows + ".\n\n" +
        "Новые: " + formatNames(addedNames) + ".\n" +
        "Архивированы: " + formatNames(archivedNames) + ".\n\n" +
        "Текущие тестирования не изменены. Для добавления PIN новым учащимся заново откройте список PIN-кодов нужного активного тестирования.";
      resultBox.style.whiteSpace = "pre-line";
      loadStudents();
    } catch (error) {
      const messages = {
        file_required:"Выберите файл Excel (.xlsx) или CSV.",
        invalid_file:"Файл должен быть Excel (.xlsx) или CSV не более 5 МБ.",
        invalid_xlsx:"Не удалось прочитать Excel-файл. Сохраните его в формате .xlsx и повторите попытку.",
        xlsx_not_supported:"На сервере пока не включена поддержка чтения Excel (.xlsx). Обратитесь к администратору хостинга.",
        name_column_required:"В таблице не найден обязательный столбец ФИО.",
        too_many_rows:"В одном файле допускается не более 2000 строк.",
        invalid_encoding:"Не удалось распознать кодировку CSV.",
        invalid_csv:"Не удалось прочитать CSV-файл.",
        empty_roster:"В файле нет ни одной строки с учащимся. Состав класса не изменён.",
        invalid_roster:"В файле есть ошибки или неоднозначные ФИО. Состав класса не изменён; исправьте файл и повторите импорт.",
        forbidden:"У вас нет доступа к выбранному классу."
      };
      alert(messages[error.message] || "Не удалось обновить список. Проверьте CSV-файл и разрешения сотрудника.");
    } finally {
      importButton.disabled = false;
      importButton.textContent = "Обновить список";
    }
  });

  byId("studentSearch").addEventListener("keydown",event => {
    if (event.key === "Enter") loadStudents();
  });
  byId("addStudentButton").addEventListener("click",() => openStudentDialog(null));
  byId("closeStudentDialog").addEventListener("click",closeStudentDialog);
  byId("studentDialog").addEventListener("click",event => {
    if (event.target === byId("studentDialog")) closeStudentDialog();
  });

  function closeStudentDialog() {
    const dialog = byId("studentDialog");
    if (dialog) dialog.hidden = true;
    psyspaceActiveStudent = null;
  }

  async function openStudentDialog(studentId) {
    if (!psyspaceSelectedClass || psyspaceCurrentUser?.role === "class_teacher") return;
    psyspaceActiveStudent = null;
    byId("studentForm").reset();
    byId("contactForm").reset();
    byId("supportForm").reset();
    byId("supportIdField").value = "";
    byId("studentIdField").value = "";
    byId("studentClassField").value = String(psyspaceSelectedClass.id);
    byId("studentDialogTitle").textContent = studentId ? "Карточка учащегося" : "Новый учащийся";
    byId("archiveStudentButton").hidden = !studentId || !hasPermission("students.archive");
    byId("saveStudentButton").hidden = studentId ? !hasPermission("students.update") : !hasPermission("students.create");
    byId("contactsSection").hidden = !(hasPermission("contacts.view") || hasPermission("contacts.manage"));
    byId("contactForm").hidden = !hasPermission("contacts.manage");
    byId("supportSection").hidden = !(hasPermission("support.view") || hasPermission("support.manage"));
    byId("supportForm").hidden = !hasPermission("support.manage");
    byId("contactsList").replaceChildren();
    byId("supportList").replaceChildren();
    byId("studentDialog").hidden = false;
    byId("transferControls").hidden = true;
    byId("transferClassSelect").replaceChildren();

    if (studentId) {
      try {
        const data = await apiRequest("api/student-item.php?id=" + encodeURIComponent(studentId));
        const student = data.student;
        psyspaceActiveStudent = student;
        byId("studentIdField").value = String(student.id);
        byId("studentClassField").value = String(student.class_id);
        byId("studentNameField").value = student.display_name || "";
        byId("studentBirthField").value = student.birth_date || "";
        byId("studentGenderField").value = student.gender || "Не указан";
        byId("studentNotesField").value = student.notes || "";
        if (hasPermission("students.update")) {
          psyspaceClasses.filter(item => Number(item.id) !== Number(student.class_id)).forEach(item => {
            const option = document.createElement("option");
            option.value = String(item.id);
            option.textContent = item.name;
            byId("transferClassSelect").append(option);
          });
          byId("transferControls").hidden = !byId("transferClassSelect").options.length;
        }
        if (hasPermission("contacts.view")) loadContacts(student.id);
        if (hasPermission("support.view")) loadSupport(student.id);
      } catch (error) {
        alert("Не удалось открыть карточку. Возможно, доступ к классу был отозван.");
        closeStudentDialog();
      }
    } else {
      byId("contactsSection").hidden = true;
      byId("supportSection").hidden = true;
    }
  }

  byId("studentForm").addEventListener("submit",async event => {
    event.preventDefault();
    const id = byId("studentIdField").value;
    const payload = {
      action:id ? "update" : "create",
      student_id:id ? Number(id) : null,
      class_id:Number(byId("studentClassField").value),
      display_name:byId("studentNameField").value.trim(),
      birth_date:byId("studentBirthField").value || null,
      gender:byId("studentGenderField").value,
      notes:byId("studentNotesField").value.trim()
    };
    byId("saveStudentButton").disabled = true;
    try {
      await apiRequest("api/student-save.php",{method:"POST",body:JSON.stringify(payload)});
      closeStudentDialog();
      await loadStudents();
    } catch (error) {
      alert(error.status === 403 ? "Недостаточно прав для сохранения." : "Не удалось сохранить карточку. Проверьте заполнение полей.");
    } finally {
      byId("saveStudentButton").disabled = false;
    }
  });

  byId("transferStudentButton").addEventListener("click",async () => {
    if (!psyspaceActiveStudent) return;
    const targetClassId = Number(byId("transferClassSelect").value);
    if (!targetClassId || !confirm("Перевести учащегося в выбранный класс? История классов сохранится.")) return;
    try {
      await apiRequest("api/student-transfer.php",{method:"POST",body:JSON.stringify({
        student_id:Number(psyspaceActiveStudent.id),class_id:targetClassId
      })});
      closeStudentDialog();
      await loadStudents();
      alert("Учащийся переведён. История классов сохранена.");
    } catch (error) {
      alert("Не удалось выполнить перевод. Проверьте доступ к обоим классам.");
    }
  });

  byId("archiveStudentButton").addEventListener("click",async () => {
    const id = Number(byId("studentIdField").value);
    if (!id || !confirm("Переместить запись учащегося в архив? История и связанные данные сохранятся.")) return;
    try {
      await apiRequest("api/student-archive.php",{method:"POST",body:JSON.stringify({student_id:id})});
      closeStudentDialog();
      await loadStudents();
    } catch (error) {
      alert("Не удалось архивировать запись. Возможно, права доступа изменились.");
    }
  });

  const contactLabels = {home_phone:"Домашний телефон",parent_phone:"Телефон родителя",other:"Другое"};
  async function loadContacts(studentId) {
    try {
      const data = await apiRequest("api/student-contacts.php?student_id=" + encodeURIComponent(studentId));
      const list = byId("contactsList");
      list.replaceChildren();
      (data.contacts || []).forEach(contact => {
        const row = document.createElement("div");
        row.className = "mini-row";
        const label = document.createElement("strong");
        label.textContent = (contactLabels[contact.contact_type] || "Контакт") + ": " + contact.contact_value;
        row.append(label);
        if (hasPermission("contacts.manage")) {
          const remove = document.createElement("button");
          remove.className = "danger-btn";
          remove.type = "button";
          remove.textContent = "Удалить";
          remove.addEventListener("click",async () => {
            if (!confirm("Удалить этот контакт?")) return;
            await apiRequest("api/student-contacts.php",{method:"POST",body:JSON.stringify({action:"delete",student_id:studentId,contact_id:Number(contact.id)})});
            loadContacts(studentId);
          });
          row.append(remove);
        }
        list.append(row);
      });
      if (!data.contacts.length) {
        const empty = document.createElement("div");
        empty.className = "data-status";
        empty.textContent = "Контактные данные не добавлены.";
        list.append(empty);
      }
      byId("contactForm").hidden = !hasPermission("contacts.manage");
    } catch (error) {
      setStatus("contactsList","Контактные данные недоступны.");
    }
  }

  byId("contactForm").addEventListener("submit",async event => {
    event.preventDefault();
    if (!psyspaceActiveStudent) return;
    try {
      await apiRequest("api/student-contacts.php",{method:"POST",body:JSON.stringify({
        student_id:Number(psyspaceActiveStudent.id),
        contact_type:byId("contactTypeField").value,
        contact_value:byId("contactValueField").value.trim()
      })});
      byId("contactValueField").value = "";
      loadContacts(psyspaceActiveStudent.id);
    } catch (error) {
      alert("Не удалось сохранить контакт. Проверьте разрешения.");
    }
  });

  const supportLabels = {new:"Новый",in_progress:"В работе",completed:"Завершён",archived:"Архивирован"};
  const supportProfileLabels={peer_relations:"Отношения со сверстниками",group_position:"Положение в коллективе",communication:"Общение со взрослыми",emotional_state:"Эмоциональное состояние",behavior:"Поведение и саморегуляция",motivation:"Учебная мотивация",adaptation:"Школьная адаптация",resources:"Сильные стороны и ресурсы",notes:"Дополнительные наблюдения"};
  const supportProfileValues={good:"Благополучно",some_difficulties:"Есть отдельные трудности",significant_difficulties:"Выраженные трудности",unknown:"Недостаточно данных"};
  async function loadSupport(studentId) {
    try {
      const data = await apiRequest("api/student-support.php?student_id=" + encodeURIComponent(studentId));
      const list = byId("supportList");
      list.replaceChildren();
      (data.support || []).forEach(item => {
        const row = document.createElement("div");
        row.className = "mini-row";
        const label = document.createElement("strong");
        label.textContent = (item.request_type || "Сопровождение") + " · " + (supportLabels[item.status] || item.status);
        const date = document.createElement("span");
        date.textContent = [item.start_date,item.end_date].filter(Boolean).join(" — ") || "Без дат";
        row.append(label,date);
        if(item.request_description){const request=document.createElement("small");request.textContent=item.request_description;request.style.cssText="display:block;flex-basis:100%;color:var(--muted);line-height:1.5;white-space:pre-wrap";row.append(request);}
        if(item.psychological_profile){let profile=item.psychological_profile;try{if(typeof profile==="string")profile=JSON.parse(profile);}catch(e){profile=null;}if(profile&&typeof profile==="object"){const summary=document.createElement("small");summary.style.cssText="display:block;flex-basis:100%;color:var(--muted);line-height:1.5";summary.textContent=Object.entries(profile).filter(([key,value])=>value&&supportProfileLabels[key]).map(([key,value])=>supportProfileLabels[key]+": "+(supportProfileValues[value]||value)).join(" · ");if(summary.textContent)row.append(summary);}}
        if (hasPermission("support.manage")) {
          const edit = document.createElement("button");
          edit.type = "button";
          edit.className = "secondary-btn";
          edit.textContent = "Изменить";
          edit.addEventListener("click",() => {
            byId("supportIdField").value = String(item.id);
            byId("supportTypeField").value = item.request_type || "";
            byId("supportStatusField").value = item.status;
            byId("supportStartField").value = item.start_date || "";
            byId("supportEndField").value = item.end_date || "";
          });
          row.append(edit);
        }
        list.append(row);
      });
      if (!data.support.length) {
        const empty = document.createElement("div");
        empty.className = "data-status";
        empty.textContent = "Записи сопровождения отсутствуют.";
        list.append(empty);
      }
      byId("supportForm").hidden = !hasPermission("support.manage");
    } catch (error) {
      setStatus("supportList","Сведения о сопровождении недоступны.");
    }
  }

  byId("supportForm").addEventListener("submit",async event => {
    event.preventDefault();
    if (!psyspaceActiveStudent) return;
    try {
      await apiRequest("api/student-support.php",{method:"POST",body:JSON.stringify({
        student_id:Number(psyspaceActiveStudent.id),
        support_id:byId("supportIdField").value ? Number(byId("supportIdField").value) : null,
        request_type:byId("supportTypeField").value.trim(),
        status:byId("supportStatusField").value,
        start_date:byId("supportStartField").value || null,
        end_date:byId("supportEndField").value || null
      })});
      byId("supportIdField").value = "";
      byId("supportForm").reset();
      loadSupport(psyspaceActiveStudent.id);
    } catch (error) {
      alert("Не удалось сохранить сведения о сопровождении. Проверьте даты и разрешения.");
    }
  });

  const permissionLabels = {
    "classes.view":"Просмотр назначенных классов",
    "students.view":"Просмотр списка и карточек учащихся",
    "students.create":"Добавление учащихся",
    "students.update":"Редактирование карточек",
    "students.archive":"Архивирование учащихся",
    "contacts.view":"Просмотр контактов",
    "contacts.manage":"Управление контактами",
    "support.view":"Просмотр сопровождения",
    "support.manage":"Управление сопровождением",
    "imports.run":"Импорт учащихся",
    "diagnostics.view":"Просмотр результатов психодиагностики",
    "diagnostics.manage":"Управление психодиагностикой",
    "calendar.complete":"Завершение мероприятий календаря",
    "audit.view":"Просмотр журнала действий"
  };

  const settingsSectionTitles={employees:"Сотрудники и учётные записи",permissions:"Права доступа",classes:"Классы и учебный год",audit:"Журнал действий"};
  function openSettingsSection(section,persist=true){
    if(!settingsSectionTitles[section]||section==="permissions"||psyspaceCurrentUser?.role!=="admin")return;
    byId("settingsCatalogScreen").hidden=true;
    Object.keys(settingsSectionTitles).forEach(key=>{byId("settingsScreen"+key[0].toUpperCase()+key.slice(1)).hidden=key!==section;});
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Настройки кабинета",onClick:()=>closeSettingsSection()},{label:settingsSectionTitles[section]}]);
    if(persist)savePsyspaceRoute({page:"settings",view:"settings-section",section,classId:null});
    scrollToPageTop();
    if(section==="audit")loadAudit("auditList");
  }
  function closeSettingsSection(persist=true){
    Object.keys(settingsSectionTitles).forEach(key=>{byId("settingsScreen"+key[0].toUpperCase()+key.slice(1)).hidden=true;});
    byId("settingsCatalogScreen").hidden=false;
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Настройки кабинета"}]);
    if(persist)savePsyspaceRoute({page:"settings",view:"main",classId:null});
    scrollToPageTop();
  }
  document.querySelectorAll("[data-settings-section]").forEach(button=>button.addEventListener("click",()=>openSettingsSection(button.dataset.settingsSection)));
  document.querySelectorAll("[data-settings-back]").forEach(button=>button.addEventListener("click",()=>closeSettingsSection()));

  async function loadAdminPanel() {
    if (!psyspaceCurrentUser || psyspaceCurrentUser.role !== "admin") return;
    try {
      psyspaceAdminData = await apiRequest("api/admin-access.php");
      const select = byId("adminUserSelect");
      const previous = select.value;
      select.replaceChildren();
      (psyspaceAdminData.users || []).filter(user => user.role !== "admin").forEach(user => {
        const option = document.createElement("option");
        option.value = String(user.id);
        const roleLabel = (psyspaceAdminData.roles || []).find(role => role.code === user.role)?.name || user.role;
        option.textContent = user.full_name + " · " + roleLabel + (Number(user.is_active) ? "" : " · отключён");
        select.append(option);
      });
      if (previous && Array.from(select.options).some(option => option.value === previous)) select.value = previous;
      const roleSelect=byId("newUserRole");
      const selectedRole=roleSelect.value;
      roleSelect.replaceChildren();
      (psyspaceAdminData.roles||[]).forEach(role=>{const option=document.createElement("option");option.value=role.code;option.textContent=role.name;roleSelect.append(option);});
      const customOption=document.createElement("option");customOption.value="__new__";customOption.textContent="＋ Создать новую роль";roleSelect.append(customOption);
      if(selectedRole && Array.from(roleSelect.options).some(option=>option.value===selectedRole))roleSelect.value=selectedRole;
      const menuRoleSelect = byId("adminMenuRoleSelect");
      const previousMenuRole = menuRoleSelect.value;
      menuRoleSelect.replaceChildren();
      (psyspaceAdminData.roles || []).forEach(role => {
        const option = document.createElement("option");
        option.value = role.code;
        option.textContent = role.name;
        menuRoleSelect.append(option);
      });
      if (previousMenuRole && Array.from(menuRoleSelect.options).some(option => option.value === previousMenuRole)) menuRoleSelect.value = previousMenuRole;
      renderRoleMenuChecks();
      renderAdminChecks();
      renderAdminClasses();
      loadAudit();
      renderNewUserClassOptions();
      setStatus("adminAccessStatus","Пользователей: " + psyspaceAdminData.users.length + " · классов: " + psyspaceAdminData.classes.length);
    } catch (error) {
      setStatus("adminAccessStatus","Не удалось загрузить административные данные.");
    }
  }

  function renderNewUserClassOptions() {
    const select = byId("newUserClass");
    if (!select || !psyspaceAdminData) return;
    const previous = select.value;
    select.replaceChildren();
    const empty = document.createElement("option");
    empty.value = "";
    empty.textContent = "Выберите один класс";
    select.append(empty);
    (psyspaceAdminData.classes || []).filter(item => Number(item.is_active) === 1).forEach(item => {
      const option = document.createElement("option");
      option.value = String(item.id);
      option.textContent = item.name + (item.academic_year ? " · " + item.academic_year : "");
      select.append(option);
    });
    if (previous && Array.from(select.options).some(option => option.value === previous)) select.value = previous;
  }

  byId("newUserRole").addEventListener("change",() => {
    const roleValue = byId("newUserRole").value;
    const isTeacher = roleValue === "class_teacher";
    const isNewRole = roleValue === "__new__";
    byId("newUserRoleNameField").hidden = !isNewRole;
    byId("newUserRoleName").required = isNewRole;
    byId("newUserClassField").hidden = !isTeacher;
    byId("newUserClass").disabled = !isTeacher;
    byId("newUserClass").required = isTeacher;
  });

  function renderRoleMenuChecks() {
    if (!psyspaceAdminData) return;
    const roleCode = byId("adminMenuRoleSelect").value;
    const savedMenu = (psyspaceAdminData.role_menu_access || []).filter(item => item.role_code === roleCode).map(item => item.menu_code);
    renderSidebarMenuChecks("adminRoleMenuChecks", savedMenu.length ? savedMenu : psyspaceMenuPageCodes);
    byId("saveRoleMenuButton").disabled = !roleCode;
  }
  byId("adminMenuRoleSelect").addEventListener("change", renderRoleMenuChecks);

  function renderAdminChecks() {
    if (!psyspaceAdminData) return;
    const userId = Number(byId("adminUserSelect").value);
    const user = psyspaceAdminData.users.find(item => Number(item.id) === userId);
    const granted = new Set(psyspaceAdminData.permissions.filter(item => Number(item.user_id) === userId).map(item => item.permission_code));
    const assigned = new Set(psyspaceAdminData.class_access.filter(item => Number(item.user_id) === userId).map(item => Number(item.class_id)));
    const permissionWrap = byId("adminPermissionChecks");
    const classWrap = byId("adminClassChecks");
    permissionWrap.replaceChildren();
    classWrap.replaceChildren();
    Object.keys(permissionLabels).forEach(code => {
      const label = document.createElement("label");
      label.className = "check-item";
      const input = document.createElement("input");
      input.type = "checkbox";
      input.value = code;
      input.checked = granted.has(code);
      input.disabled = !user || !Number(user.is_active);
      const text = document.createElement("span");
      text.textContent = permissionLabels[code];
      label.append(input,text);
      permissionWrap.append(label);
    });
    (psyspaceAdminData.classes || []).forEach(item => {
      const label = document.createElement("label");
      label.className = "check-item";
      const input = document.createElement("input");
      input.type = "checkbox";
      input.value = String(item.id);
      input.checked = assigned.has(Number(item.id));
      input.disabled = !user || !Number(user.is_active) || !Number(item.is_active);
      const text = document.createElement("span");
      text.textContent = item.name + (item.academic_year ? " · " + item.academic_year : "") + (!Number(item.is_active) ? " · архив" : "");
      label.append(input,text);
      classWrap.append(label);
    });
    byId("saveAccessButton").disabled = !user || !Number(user.is_active);
    const editButton=byId("editUserButton");if(editButton)editButton.disabled=!user;
    const toggle = byId("toggleUserButton");
    toggle.hidden = !user;
    if (user) {
      toggle.textContent = Number(user.is_active) ? "Отключить учётную запись" : "Включить учётную запись";
      toggle.dataset.action = Number(user.is_active) ? "deactivate" : "activate";
      toggle.dataset.userId = String(user.id);
    }
  }

  function renderAdminClasses() {
    if (!psyspaceAdminData) return;
    const list = byId("adminClassList");
    list.replaceChildren();
    (psyspaceAdminData.classes || []).forEach(item => {
      const row = document.createElement("div");
      row.className = "mini-row";
      const title = document.createElement("strong");
      title.textContent = item.name + " · " + item.academic_year;
      const action = document.createElement("button");
      action.type = "button";
      action.className = Number(item.is_active) ? "danger-btn" : "secondary-btn";
      action.textContent = Number(item.is_active) ? "Закрыть" : "Открыть";
      action.addEventListener("click",async () => {
        const nextAction = Number(item.is_active) ? "deactivate" : "activate";
        if (!confirm(nextAction === "deactivate" ? "Закрыть класс? Это возможно только если в нём нет активных учащихся." : "Снова открыть класс?")) return;
        try {
          await apiRequest("api/admin-classes.php",{method:"PATCH",body:JSON.stringify({class_id:Number(item.id),action:nextAction})});
          await loadAdminPanel();
        } catch (error) {
          alert(error.status === 409 ? "Класс нельзя закрыть, пока в нём числятся активные учащиеся." : "Не удалось изменить статус класса.");
        }
      });
      row.append(title,action);
      list.append(row);
    });
    if (!psyspaceAdminData.classes.length) {
      const empty = document.createElement("div");
      empty.className = "data-status";
      empty.textContent = "Классы ещё не добавлены.";
      list.append(empty);
    }
  }

  byId("createClassForm").addEventListener("submit",async event => {
    event.preventDefault();
    try {
      await apiRequest("api/admin-classes.php",{method:"POST",body:JSON.stringify({
        name:byId("newClassName").value.trim(),
        academic_year:byId("newClassYear").value.trim()
      })});
      byId("newClassName").value = "";
      await loadAdminPanel();
      alert("Класс добавлен. Теперь назначьте его сотрудникам при необходимости.");
    } catch (error) {
      alert(error.status === 409 ? "Такой класс уже есть в выбранном учебном году." : "Не удалось добавить класс. Проверьте название и формат учебного года.");
    }
  });

  let editingAdminUserId=0;
  function openEmployeeEditor(){
    const userId=Number(byId("adminUserSelect").value);
    const user=(psyspaceAdminData?.users||[]).find(item=>Number(item.id)===userId);
    if(!user)return;
    editingAdminUserId=userId;
    byId("settingsScreenEmployees").hidden=true;
    byId("settingsScreenPermissions").hidden=false;
    byId("editEmployeeTitle").textContent="Редактирование: "+user.full_name;
    byId("editUserFullName").value=user.full_name||"";
    byId("editUserLogin").value=user.login||"";
    byId("editUserPassword").value="";
    renderAdminChecks();
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Настройки кабинета",onClick:()=>closeSettingsSection()},{label:"Сотрудники и учётные записи",onClick:()=>backToEmployeeList()},{label:user.full_name}]);
    savePsyspaceRoute({page:"settings",view:"employee-edit",userId,classId:null});
    scrollToPageTop();
  }
  function backToEmployeeList(){
    byId("settingsScreenPermissions").hidden=true;
    byId("settingsScreenEmployees").hidden=false;
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Настройки кабинета",onClick:()=>closeSettingsSection()},{label:settingsSectionTitles.employees}]);
    savePsyspaceRoute({page:"settings",view:"settings-section",section:"employees",classId:null});
    scrollToPageTop();
  }
  byId("editUserButton").addEventListener("click",openEmployeeEditor);
  byId("backToEmployeeList").addEventListener("click",backToEmployeeList);
  byId("saveUserProfileButton").addEventListener("click",async()=>{
    const full_name=byId("editUserFullName").value.trim(),login=byId("editUserLogin").value.trim();
    if(!editingAdminUserId||!full_name||!login){alert("Укажите ФИО и логин сотрудника.");return;}
    try{await apiRequest("api/admin-users.php",{method:"PATCH",body:JSON.stringify({user_id:editingAdminUserId,action:"update_profile",full_name,login})});await loadAdminPanel();byId("adminUserSelect").value=String(editingAdminUserId);byId("editEmployeeTitle").textContent="Редактирование: "+full_name;alert("Данные сотрудника сохранены.");}
    catch(error){alert(error.status===409?"Этот логин уже используется.":"Не удалось сохранить данные сотрудника. Проверьте ФИО и логин.");}
  });
  byId("saveUserPasswordButton").addEventListener("click",async()=>{
    const password=byId("editUserPassword").value;
    if(!editingAdminUserId||password.length<14){alert("Новый пароль должен содержать не менее 14 символов.");return;}
    try{await apiRequest("api/admin-users.php",{method:"PATCH",body:JSON.stringify({user_id:editingAdminUserId,action:"set_password",password})});byId("editUserPassword").value="";alert("Новый пароль установлен.");}
    catch(error){alert("Не удалось изменить пароль. Проверьте длину пароля и повторите попытку.");}
  });

  byId("adminUserSelect").addEventListener("change",renderAdminChecks);
  byId("saveAccessButton").addEventListener("click",async () => {
    const userId = Number(byId("adminUserSelect").value);
    if (!userId) return;
    const permissions = Array.from(byId("adminPermissionChecks").querySelectorAll("input:checked")).map(input => input.value);
    const classIds = Array.from(byId("adminClassChecks").querySelectorAll("input:checked")).map(input => Number(input.value));
    byId("saveAccessButton").disabled = true;
    try {
      await apiRequest("api/admin-access.php",{method:"PUT",body:JSON.stringify({user_id:userId,permissions,class_ids:classIds})});
      await loadAdminPanel();
      byId("adminUserSelect").value = String(userId);
      renderAdminChecks();
      alert("Права и назначения классов сохранены.");
    } catch (error) {
      alert(error.message === "permission_dependency"
        ? "Для выбранного действия сначала включите обязательное базовое разрешение просмотра."
        : "Не удалось сохранить права. Проверьте выбранные значения.");
    } finally {
      byId("saveAccessButton").disabled = false;
    }
  });

  byId("saveRoleMenuButton").addEventListener("click", async () => {
    const roleCode = byId("adminMenuRoleSelect").value;
    if (!roleCode) return;
    const menuPages = Array.from(byId("adminRoleMenuChecks").querySelectorAll('input[type="checkbox"]:checked')).map(input => input.value);
    try {
      await apiRequest("api/admin-access.php", {method:"PUT", body:JSON.stringify({action:"update_role_menu", role_code:roleCode, menu_pages:menuPages})});
      await loadAdminPanel();
      byId("adminMenuRoleSelect").value = roleCode;
      renderRoleMenuChecks();
      alert("Боковое меню роли сохранено. Оно применяется ко всем сотрудникам этой роли.");
    } catch (error) {
      alert("Не удалось сохранить боковое меню роли.");
    }
  });

  byId("toggleUserButton").addEventListener("click",async () => {
    const userId = Number(byId("toggleUserButton").dataset.userId);
    const action = byId("toggleUserButton").dataset.action;
    if (!userId || !action) return;
    if (!confirm(action === "deactivate" ? "Отключить учётную запись сотрудника? Его текущие сеансы перестанут проходить проверку." : "Включить учётную запись сотрудника?")) return;
    try {
      await apiRequest("api/admin-users.php",{method:"PATCH",body:JSON.stringify({user_id:userId,action})});
      await loadAdminPanel();
      byId("adminUserSelect").value = String(userId);
      renderAdminChecks();
    } catch (error) {
      alert("Не удалось изменить статус учётной записи.");
    }
  });

  byId("createUserForm").addEventListener("submit",async event => {
    event.preventDefault();
    const payload = {
      full_name:byId("newUserName").value.trim(),
      login:byId("newUserLogin").value.trim(),
      role:byId("newUserRole").value,
      role_name:byId("newUserRole").value === "__new__" ? byId("newUserRoleName").value.trim() : "",
      password:byId("newUserPassword").value
    };
    if (payload.role === "__new__" && !payload.role_name) { alert("Укажите название новой роли."); return; }
    if (payload.role === "class_teacher") {
      payload.class_id = Number(byId("newUserClass").value);
      if (!payload.class_id) {
        alert("Для классного руководителя выберите ровно один класс.");
        return;
      }
    }
    try {
      const created = await apiRequest("api/admin-users.php",{method:"POST",body:JSON.stringify(payload)});
      byId("createUserForm").reset();
      byId("newUserClassField").hidden = true;
      byId("newUserRoleNameField").hidden = true;
      byId("newUserRoleName").required = false;
      byId("newUserClass").disabled = true;
      byId("newUserClass").required = false;
      await loadAdminPanel();
      if (created.user_id) {
        byId("adminUserSelect").value = String(created.user_id);
        renderAdminChecks();
      }
      alert("Учётная запись создана. Теперь настройте сотруднику разрешения и доступные классы.");
    } catch (error) {
      alert(error.status === 409 ? "Этот логин уже занят." : "Не удалось создать учётную запись. Проверьте логин и пароль (не менее 14 символов).");
    }
  });

  async function loadAudit(containerId = "auditList") {
    const list = byId(containerId);
    list.replaceChildren();
    try {
      const data = await apiRequest("api/audit-list.php");
      (data.events || []).forEach(event => {
        const row = document.createElement("div");
        row.className = "mini-row";
        const title = document.createElement("strong");
        title.textContent = (event.user_name || "Сотрудник") + " · " + event.action;
        const meta = document.createElement("span");
        meta.textContent = event.created_at || "";
        row.append(title,meta);
        list.append(row);
      });
      if (!data.events.length) {
        const empty = document.createElement("div");
        empty.className = "data-status";
        empty.textContent = "Записей пока нет.";
        list.append(empty);
      }
    } catch (error) {
      setStatus(containerId,"Журнал недоступен.");
    }
  }

  const workSectionTitles={consultations:"Консультирование",development:"Коррекционная работа",prevention:"Профилактика"};
  function openWorkClassCatalog(section) {
    savePsyspaceRoute({page:section,view:"folders",classId:null});
    const root=byId(section+"ClassesDropdown");
    if (!root) return;
    byId(section+"Landing").hidden=true;
    const intro=document.querySelector("#page-"+section+" .page-intro"); if(intro)intro.hidden=true;
    root.hidden=false;
    root.open=true;
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:workSectionTitles[section],page:section},{label:"Выбрать класс"}]);
  }
  function closeWorkClassCatalog(section) {
    savePsyspaceRoute({page:section,view:"main",classId:null});
    const root=byId(section+"ClassesDropdown");
    if (!root) return;
    root.hidden=true;
    const intro=document.querySelector("#page-"+section+" .page-intro"); if(intro)intro.hidden=false;
    byId(section+"Landing").hidden=false;
    const select=byId(section+"Class"); if(select)select.value="";
    const folder=byId(section+"Folder"); if(folder)folder.hidden=true;
    const summary=root.querySelector(":scope > summary"); if(summary)summary.hidden=false;
    const grid=byId(section+"ClassFolders"); if(grid)grid.hidden=false;
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:workSectionTitles[section]}]);
  }
  function setWorkFolderView(section, opened) {
    const config = {
      consultations:{root:"consultationsClassesDropdown",grid:"consultationsClassFolders",folder:"consultationsFolder",select:"consultationsClass",title:"Консультирование"},
      development:{root:"developmentClassesDropdown",grid:"developmentClassFolders",folder:"developmentFolder",select:"developmentClass",title:"Коррекционная работа"},
      prevention:{root:"preventionClassesDropdown",grid:"preventionClassFolders",folder:"preventionFolder",select:"preventionClass",title:"Профилактика"}
    }[section];
    if (!config) return;
    const root=byId(config.root), grid=byId(config.grid), folder=byId(config.folder);
    if (!root || !grid || !folder) return;
    // Заголовок направления показывается только на корневом экране, не внутри папок.
    const sectionIntro=document.querySelector("#page-"+section+" > .page-intro");
    if (sectionIntro) sectionIntro.hidden=opened;
    const summary=root.querySelector(":scope > summary");
    if (summary) summary.hidden=opened;
    grid.hidden=opened;
    folder.hidden=!opened;
    root.open=true;
    if (!opened) {
      const select=byId(config.select);
      if (select) select.value="";
      if (byId("page-"+section)?.classList.contains("active")) renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:config.title,page:section,onClick:()=>closeWorkClassCatalog(section)},{label:"Выбрать класс"}]);
      scrollToPageTop();
    } else {
      scrollToPageTop();
    }
  }

  function openDiagnosticsCatalog() {
    psyspaceFlatMethodCatalogMode=true;
    collapseFrontMethodSetup();
    byId("frontTestCreateScreen").hidden=true;
    savePsyspaceRoute({page:"diagnostics",view:"methods",classId:null});
    byId("diagnosticsLanding").hidden=true;
    byId("diagnosticsMethodsDropdown").hidden=false;
    byId("diagnosticsMethodsDropdown").open=true;
    byId("diagnosticsClassesDropdown").hidden=true;
    byId("diagnosticsMethodScreen").hidden=true;
    byId("methodCategoryScreen").hidden=true;
    byId("methodDetailScreen").hidden=true;
    byId("diagnosticsPageIntro").hidden=true;
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics"},{label:"Каталог методик"}]);
  }
  function closeDiagnosticsCatalog() {
    psyspaceFlatMethodCatalogMode=false;
    byId("diagnosticsAggregateFolder").hidden=true;
    savePsyspaceRoute({page:"diagnostics",view:"main",classId:null});
    byId("diagnosticsMethodsDropdown").hidden=true;
    byId("diagnosticsClassesDropdown").hidden=true;
    byId("diagnosticsMethodScreen").hidden=true;
    byId("methodCategoryScreen").hidden=true;
    byId("methodDetailScreen").hidden=true;
    byId("frontTestCreateScreen").hidden=true;
    byId("frontTestFolder").hidden=true;
    byId("methodTestFolder").hidden=true;
    byId("methodTestResultsScreen").hidden=true;
    byId("sociometryInsightScreen").hidden=true;
    byId("diagnosticsClassFolder").hidden=true;
    byId("diagnosticsAggregateFolder").hidden=true;
    byId("sociometryClass").value="";
    byId("sociometryFolder").hidden=true;
    byId("sociometryResults").hidden=true;
    byId("diagnosticsLanding").hidden=false;
    byId("diagnosticsPageIntro").hidden=false;
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика"}]);
  }
  function openDiagnosticsClassCatalog() {
    byId("diagnosticsAggregateFolder").hidden=true;
    byId("frontTestCreateScreen").hidden=true;
    savePsyspaceRoute({page:"diagnostics",view:"classes",classId:null});
    byId("diagnosticsLanding").hidden=true;
    byId("diagnosticsMethodsDropdown").hidden=true;
    byId("diagnosticsClassesDropdown").hidden=false;
    byId("diagnosticsClassesDropdown").open=true;
    const allEntryWrap=byId("showAllDiagnosticsTests")?.closest(".diagnostics-all-entry-wrap");
    if(allEntryWrap)allEntryWrap.hidden=false;
    byId("diagnosticsMethodScreen").hidden=true;
    byId("diagnosticsPageIntro").hidden=true;
    byId("methodTestResultsScreen").hidden=true;
    byId("sociometryInsightScreen").hidden=true;
    byId("diagnosticsClassFolder").hidden=true;
    byId("diagnosticsAggregateFolder").hidden=true;
    byId("frontTestFolder").hidden=true;
    byId("methodTestFolder").hidden=true;
    byId("sociometryFolder").hidden=true;
    setDiagnosticsFolderView(false);
  }
  function refreshDiagnosticsAggregateCounts(classId){
    const activeCount=byId("diagnosticsActiveCount"),completedCount=byId("diagnosticsCompletedCount");
    if(!activeCount||!completedCount)return;
    const requestId=refreshDiagnosticsAggregateCounts._requestId=(refreshDiagnosticsAggregateCounts._requestId||0)+1;
    activeCount.textContent="Считаем…";completedCount.textContent="Считаем…";
    const isCurrent=()=>requestId===refreshDiagnosticsAggregateCounts._requestId&&String(byId("sociometryClass")?.value||"")===String(classId);
    apiRequest("api/diagnostics-sessions.php?class_id="+encodeURIComponent(classId)).then(data=>{
      if(!isCurrent())return;
      const sessions=Array.isArray(data.sessions)?data.sessions:[];
      const active=sessions.filter(row=>row.item?.status==="open").length;
      const completed=sessions.length-active;
      const testWord=count=>count%10===1&&count%100!==11?"тестирование":count%10>=2&&count%10<=4&&(count%100<12||count%100>14)?"тестирования":"тестирований";
      activeCount.textContent=active+" "+testWord(active);
      completedCount.textContent=completed+" "+testWord(completed);
    }).catch(()=>{
      if(!isCurrent())return;
      activeCount.textContent="Нет данных";completedCount.textContent="Нет данных";
    });
  }
  function setDiagnosticsFolderView(opened) {
    // При любом переходе на уровень выбора классов или папки класса
    // сводная папка активных/завершённых тестирований должна закрываться.
    const aggregate=byId("diagnosticsAggregateFolder");
    if(aggregate)aggregate.hidden=true;
    const root=byId("diagnosticsClassesDropdown");
    if (!root) return;
    const summary=root.querySelector(":scope > summary");
    if (summary) summary.hidden=opened;
    byId("diagnosticsClassFolders").hidden=opened;
    byId("sociometryStatus").hidden=opened;
    byId("diagnosticsClassFolder").hidden=!opened;
    const resultsIntro=root.querySelector(":scope > .diagnostics-results-intro");
    if(resultsIntro) resultsIntro.hidden=opened;
    // Кнопка общего архива доступна только на стартовом экране выбора класса.
    const allEntryWrap=byId("showAllDiagnosticsTests")?.closest(".diagnostics-all-entry-wrap");
    if(allEntryWrap) allEntryWrap.hidden=opened || byId("diagnosticsAllTestsHome").hidden===false;
    byId("sociometryFolder").hidden=true;
    byId("frontTestFolder").hidden=true;
    byId("methodTestFolder").hidden=true;
    byId("methodTestResultsScreen").hidden=true;
    byId("sociometryInsightScreen").hidden=true;
    byId("sociometryResults").hidden=true;
    root.open=true;
    if (opened) {
      savePsyspaceRoute({page:"diagnostics",view:"diagnostics-folder",classId:Number(byId("sociometryClass").value)||null});
      const selected=psyspaceClasses.find(item=>Number(item.id)===Number(byId("sociometryClass").value));
      byId("diagnosticsFolderContext").textContent="Открыта папка выбранного класса";
      byId("diagnosticsClassFolderTitle").textContent="Папка класса "+(selected ? selected.name : "");
      if(selected)refreshDiagnosticsAggregateCounts(selected.id);
      renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Результаты тестирований",onClick:()=>setDiagnosticsFolderView(false)},{label:selected ? selected.name : "Класс"}]);
      scrollToPageTop();
    } else {
      savePsyspaceRoute({page:"diagnostics",view:"classes",classId:null});
      byId("sociometryClass").value="";
      renderWorkClassButtons("diagnosticsClassFolders","sociometryClass",async()=>{
        await loadSociometryFolder();
        setDiagnosticsFolderView(true);
      },Object.assign(diagnosticsClassPickerOptions(),{directClass:isClassTeacher}));
      if (!root.hidden) renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics"},{label:"Выбрать класс"}]);
      scrollToPageTop();
    }
  }
  let psyspaceDiagnosticsAggregateStatus="active";
  let psyspaceDiagnosticsAggregateAllClasses=false;
  let psyspaceDiagnosticsAggregateReturnContext=null;
  async function returnToDiagnosticsAggregateFromDetail(){
    const context=psyspaceDiagnosticsAggregateReturnContext;
    if(!context)return false;
    psyspaceDiagnosticsAggregateReturnContext=null;
    const classId=Number(context.classId)||Number(byId("sociometryClass").value)||null;
    if(!classId)return false;
    byId("sociometryClass").value=String(classId);
    byId("diagnosticsClassesDropdown").hidden=false;
    byId("diagnosticsClassesDropdown").open=true;
    byId("diagnosticsClassFolders").hidden=true;
    byId("sociometryStatus").hidden=true;
    byId("diagnosticsClassFolder").hidden=true;
    byId("frontTestFolder").hidden=true;
    byId("sociometryFolder").hidden=true;
    byId("methodTestFolder").hidden=true;
    byId("methodTestResultsScreen").hidden=true;
    byId("sociometryInsightScreen").hidden=true;
    if(context.allClasses){byId("diagnosticsAllTestsHome").hidden=true;await loadDiagnosticsAggregate(context.status,true);}
    else await loadDiagnosticsAggregate(context.status);
    const cls=psyspaceClasses.find(item=>Number(item.id)===classId);
    renderBreadcrumb(context.allClasses?[
      {label:"Рабочее пространство",page:"home"},
      {label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},
      {label:"Все тестирования",onClick:()=>{byId("diagnosticsAggregateFolder").hidden=true;byId("diagnosticsAllTestsHome").hidden=false;}},
      {label:context.status==="completed"?"Завершённые тестирования":"Активные тестирования"}
    ]:[
      {label:"Рабочее пространство",page:"home"},
      {label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},
      {label:"Результаты тестирований",onClick:()=>setDiagnosticsFolderView(false)},
      {label:cls?.name||"Класс"},
      {label:context.status==="completed"?"Завершённые тестирования":"Активные тестирования"}
    ]);
    scrollToPageTop();
    return true;
  }
async function loadDiagnosticsAggregate(status,allClasses=false){
 psyspaceDiagnosticsAggregateAllClasses=Boolean(allClasses);
 psyspaceDiagnosticsAggregateStatus=status==="completed"?"completed":"active";
 const cid=Number(byId("sociometryClass").value),cls=psyspaceClasses.find(x=>Number(x.id)===cid),root=byId("diagnosticsAggregateFolder"),wrap=byId("diagnosticsAggregateList"),active=psyspaceDiagnosticsAggregateStatus==="active";
 const classes=allClasses?psyspaceClasses.filter(x=>Number(x.id)>0):(cls?[cls]:[]);if(!classes.length)return;
 ["diagnosticsClassFolder","diagnosticsAllTestsHome","sociometryFolder","frontTestFolder","methodTestFolder","methodTestResultsScreen","sociometryInsightScreen"].forEach(id=>{const el=byId(id);if(el)el.hidden=true;});
 root.hidden=false;byId("diagnosticsAggregateTitle").textContent=(active?"Активные":"Завершённые")+" тестирования"+(allClasses?" · все классы":" · "+cls.name);byId("diagnosticsAggregateContext").textContent=allClasses?"Общий архив всех доступных классов":(active?"Тестирования в работе":"Архив завершённых тестирований");
 byId("diagnosticsAggregateDescription").textContent=allClasses?"Фронтальные, социометрические, авторские и стандартизированные тестирования всех доступных классов.":"Сводный список фронтальных, социометрических, авторских и стандартизированных тестирований класса.";
 wrap.replaceChildren();const wait=document.createElement("p");wait.className="data-status";wait.textContent="Загружаем тестирования…";wrap.append(wait);
 savePsyspaceRoute({page:"diagnostics",view:allClasses?(active?"all-diagnostics-active":"all-diagnostics-completed"):(active?"diagnostics-active-tests":"diagnostics-completed-tests"),classId:allClasses?null:cid});
 const data=await apiRequest("api/diagnostics-sessions.php"+(allClasses?"":"?class_id="+encodeURIComponent(cid)));
 const rows=(Array.isArray(data.sessions)?data.sessions:[]).filter(row=>allClasses||Number(row.class_id)===cid).map(row=>({kind:row.kind,item:row.item,classId:Number(row.class_id),className:row.class_name,label:row.label,title:row.item.title||"Тестирование"}));
 const list=rows.filter(x=>(x.item.status==="open")===active).sort((a,b)=>new Date(b.item.created_at||0)-new Date(a.item.created_at||0));wrap.replaceChildren();
 if(allClasses){const a=rows.filter(x=>x.item.status==="open").length,c=rows.length-a,w=n=>n%10===1&&n%100!==11?"тестирование":n%10>=2&&n%10<=4&&(n%100<12||n%100>14)?"тестирования":"тестирований";byId("allDiagnosticsActiveCount").textContent=a+" "+w(a);byId("allDiagnosticsCompletedCount").textContent=c+" "+w(c);}
 if(!list.length){const p=document.createElement("p");p.className="data-status";p.textContent=active?"Активных тестирований нет.":"Завершённых тестирований пока нет.";wrap.append(p);return;}
 const group=document.createElement("section");group.className="sociometry-session-group "+(active?"active":"completed");const h=document.createElement("h4");h.className="sociometry-session-group-title";h.textContent=(active?"Активные":"Завершённые")+" · "+list.length;group.append(h);
 list.forEach(row=>{
  const b=document.createElement("button");b.type="button";b.className="sociometry-session-card "+(active?"is-active":"is-completed");
  const top=document.createElement("span");top.className="sociometry-session-card-top";const kind=document.createElement("small");kind.className="sociometry-method-label";kind.textContent=allClasses?(row.label+" · "+row.className):row.label;const state=document.createElement("small");state.className="sociometry-session-state";state.textContent=active?"● В РАБОТЕ":"✓ ЗАВЕРШЕНО";top.append(kind,state);
  const title=document.createElement("strong");title.className="sociometry-session-name";title.textContent=row.title;
  const meta=document.createElement("span");meta.className="sociometry-session-card-meta";const date=document.createElement("span");date.className="sociometry-session-date";date.textContent=formatSociometryStartDate(row.item.created_at);meta.append(date);
  if(!active){const closed=document.createElement("span");closed.className="sociometry-session-completed-date";closed.textContent=formatSociometryCompletionDate(row.item.closed_at);meta.append(closed);}
  const arrow=document.createElement("span");arrow.className="sociometry-session-arrow";arrow.textContent="Открыть тестирование →";b.append(top,title,meta,arrow);
  b.addEventListener("click",async()=>{
   const itemClassId=Number(row.classId)||cid;psyspaceDiagnosticsAggregateReturnContext={classId:itemClassId,status:psyspaceDiagnosticsAggregateStatus,allClasses};
   // Keep the selected class folder as the parent context. The aggregate view
   // is a child screen of this class, never a route back to the class picker.
   byId("sociometryClass").value=String(itemClassId);
   byId("diagnosticsClassesDropdown").hidden=false;
   byId("diagnosticsClassesDropdown").open=true;
   byId("diagnosticsAllTestsHome").hidden=true;byId("diagnosticsClassFolders").hidden=true;
   byId("sociometryStatus").hidden=true;
   byId("diagnosticsClassFolder").hidden=true;
   root.hidden=true;
   byId("frontTestFolder").hidden=true;
   byId("sociometryFolder").hidden=true;
   byId("methodTestFolder").hidden=true;
   byId("methodTestResultsScreen").hidden=true;
   byId("sociometryInsightScreen").hidden=true;
   if(row.kind==="front"){
    // Open the selected aggregate item directly. Reloading the whole folder here
    // resets its list/detail state and is not needed for the selected session.
    byId("frontTestFolder").hidden=false;
    byId("frontTestSessions").hidden=true;
    byId("frontTestDetail").hidden=false;
    await openFrontTestDetail(itemClassId,row.item);
   }else if(row.kind==="socio"){
    await loadSociometryFolder();
    // loadSociometryFolder deliberately leaves its folder hidden; explicitly
    // enter the selected class's methodology folder before showing the card.
    setDiagnosticsMethodFolderView(true);
    const item=sociometrySessionCache.find(x=>Number(x.id)===Number(row.item.id))||row.item;
    openSociometrySessionDetail(itemClassId,item);
   }else{
    byId("methodTestFolder").hidden=false;
    byId("methodTestSessions").hidden=false;
    savePsyspaceRoute({page:"diagnostics",view:"method-test-folder",classId:itemClassId});
    const item=psyspaceMethodSessionCache.find(x=>Number(x.id)===Number(row.item.id))||row.item;
    await openExtraMethodResult(itemClassId,item);
   }
   const aggregateBackLabel=psyspaceDiagnosticsAggregateStatus==="completed"?"← Завершённые тестирования":"← Активные тестирования";
   if(row.kind==="front")psyspaceSetFolderBackLabel("backFromFrontTestFolder",aggregateBackLabel);
   else if(row.kind==="socio")psyspaceSetFolderBackLabel("backFromDiagnosticsSociometry",aggregateBackLabel);
   else psyspaceSetFolderBackLabel("backFromMethodTestFolder",aggregateBackLabel);
   scrollToPageTop();
  });group.append(b);
 });wrap.append(group);
}
function openDiagnosticsAggregate(status,allClasses=false){
 if(!hasPermission("diagnostics.view")&&!hasPermission("diagnostics.manage"))return;
 loadDiagnosticsAggregate(status,allClasses);const cls=psyspaceClasses.find(x=>Number(x.id)===Number(byId("sociometryClass").value));
 renderBreadcrumb(allClasses?[{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Все тестирования"},{label:status==="completed"?"Завершённые тестирования":"Активные тестирования"}]:[{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Результаты тестирований",onClick:()=>setDiagnosticsFolderView(false)},{label:cls?.name||"Класс"},{label:status==="completed"?"Завершённые тестирования":"Активные тестирования"}]);scrollToPageTop();
}
byId("openDiagnosticsActiveTests").addEventListener("click",()=>openDiagnosticsAggregate("active"));
byId("openDiagnosticsCompletedTests").addEventListener("click",()=>openDiagnosticsAggregate("completed"));
byId("backFromDiagnosticsAggregate").addEventListener("click",()=>{byId("diagnosticsAggregateFolder").hidden=true;if(psyspaceDiagnosticsAggregateAllClasses){byId("diagnosticsAllTestsHome").hidden=false;savePsyspaceRoute({page:"diagnostics",view:"all-diagnostics",classId:null});}else{byId("diagnosticsClassFolder").hidden=false;savePsyspaceRoute({page:"diagnostics",view:"diagnostics-folder",classId:Number(byId("sociometryClass").value)||null});}scrollToPageTop();});
byId("refreshDiagnosticsAggregate").addEventListener("click",()=>loadDiagnosticsAggregate(psyspaceDiagnosticsAggregateStatus,psyspaceDiagnosticsAggregateAllClasses));
byId("showAllDiagnosticsTests").addEventListener("click",()=>{
 if(!hasPermission("diagnostics.view")&&!hasPermission("diagnostics.manage"))return;
 byId("diagnosticsClassFolders").hidden=true;byId("sociometryStatus").hidden=true;byId("diagnosticsClassFolder").hidden=true;byId("diagnosticsAllTestsHome").hidden=false;byId("diagnosticsAggregateFolder").hidden=true;
 const resultsIntro=document.querySelector(".diagnostics-results-intro");if(resultsIntro)resultsIntro.hidden=true;const allEntryWrap=byId("showAllDiagnosticsTests").closest(".diagnostics-all-entry-wrap");if(allEntryWrap)allEntryWrap.hidden=true;
 savePsyspaceRoute({page:"diagnostics",view:"all-diagnostics",classId:null});
 apiRequest("api/diagnostics-sessions.php").then(data=>{const rows=Array.isArray(data.sessions)?data.sessions:[],a=rows.filter(x=>x.item?.status==="open").length,c=rows.length-a,w=n=>n%10===1&&n%100!==11?"тестирование":n%10>=2&&n%10<=4&&(n%100<12||n%100>14)?"тестирования":"тестирований";byId("allDiagnosticsActiveCount").textContent=a+" "+w(a);byId("allDiagnosticsCompletedCount").textContent=c+" "+w(c);}).catch(()=>{byId("allDiagnosticsActiveCount").textContent="Нет данных";byId("allDiagnosticsCompletedCount").textContent="Нет данных";});
 renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Все тестирования"}]);scrollToPageTop();
});
byId("backFromAllDiagnosticsTests").addEventListener("click",()=>{byId("diagnosticsAllTestsHome").hidden=true;byId("diagnosticsClassFolders").hidden=false;byId("sociometryStatus").hidden=false;const resultsIntro=document.querySelector(".diagnostics-results-intro");if(resultsIntro)resultsIntro.hidden=false;const allEntryWrap=byId("showAllDiagnosticsTests").closest(".diagnostics-all-entry-wrap");if(allEntryWrap)allEntryWrap.hidden=false;savePsyspaceRoute({page:"diagnostics",view:"classes",classId:null});scrollToPageTop();});
byId("openAllDiagnosticsActive").addEventListener("click",()=>openDiagnosticsAggregate("active",true));
byId("openAllDiagnosticsCompleted").addEventListener("click",()=>openDiagnosticsAggregate("completed",true));
function setDiagnosticsMethodFolderView(opened) {
    const classId=Number(byId("sociometryClass").value)||null;
    const selected=psyspaceClasses.find(item=>Number(item.id)===classId);
    byId("diagnosticsClassFolder").hidden=opened;
    byId("sociometryFolder").hidden=!opened;
    if(opened){
      savePsyspaceRoute({page:"diagnostics",view:"diagnostics-method-folder",classId});
      renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Результаты тестирований",onClick:()=>setDiagnosticsFolderView(false)},{label:selected ? selected.name : "Класс",onClick:()=>setDiagnosticsMethodFolderView(false)},{label:"Социометрия"}]);
      scrollToPageTop();
    }else{
      savePsyspaceRoute({page:"diagnostics",view:"diagnostics-folder",classId});
      byId("sociometryResults").hidden=true;
      renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Результаты тестирований",onClick:()=>setDiagnosticsFolderView(false)},{label:selected ? selected.name : "Класс"}]);
      scrollToPageTop();
    }
  }
  function openDiagnosticsSociometry() {
    if (psyspaceCurrentUser?.role === "class_teacher") return;
    if (!hasPermission("diagnostics.view") && !hasPermission("diagnostics.manage")) return;
    if (!psyspaceMethodIsVisible("sociometry")) return;
    savePsyspaceRoute({page:"diagnostics",view:"sociometry",classId:null});
    byId("diagnosticsMethodsDropdown").hidden=true;
    byId("diagnosticsClassesDropdown").hidden=true;
    byId("diagnosticsPageIntro").hidden=true;
    byId("methodCategoryScreen").hidden=true;
    byId("methodDetailScreen").hidden=true;
    byId("diagnosticsMethodScreen").hidden=false;
    setMethodBackButton("backOneFromDiagnosticsMethod",Boolean(psyspaceSelectedExtraGroup&&psyspaceSelectedExtraSubcategory));
    if (psyspaceCurrentUser?.role === "class_teacher") byId("sociometryCreateForm").hidden=true;
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Каталог методик",onClick:closeDiagnosticsSociometry},{label:"Социометрия"}]);
  }
  function closeDiagnosticsSociometry() { goToMethodCatalogRoot(); }
  function setMethodBackButton(id,visible){const button=byId(id);if(button)button.hidden=!visible;}
  function goToMethodCatalogRoot(){
    collapseFrontMethodSetup();
    if(window.psyspaceCustomFolderStack)window.psyspaceCustomFolderStack.length=0;
    psyspaceSelectedExtraGroup=null;psyspaceSelectedExtraSubcategory=null;psyspaceSelectedExtraMethod=null;
    byId("diagnosticsMethodScreen").hidden=true;byId("methodCategoryScreen").hidden=true;byId("methodDetailScreen").hidden=true;
    byId("diagnosticsMethodsDropdown").hidden=false;byId("diagnosticsClassesDropdown").hidden=true;byId("diagnosticsPageIntro").hidden=true;
    byId("diagnosticsMethodsDropdown").open=true;
    setMethodBackButton("backOneMethodLevel",false);setMethodBackButton("backOneFromMethodDetail",false);setMethodBackButton("backOneFromDiagnosticsMethod",false);
    savePsyspaceRoute({page:"diagnostics",view:"methods",classId:null});
    renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Каталог методик"}]);
    scrollToPageTop();
  }
  function goBackOneMethodLevel(){
    if(!byId("diagnosticsMethodScreen").hidden){
      byId("diagnosticsMethodScreen").hidden=true;
      if(psyspaceSelectedExtraGroup&&psyspaceSelectedExtraSubcategory)openExtraMethodSubcategory(psyspaceSelectedExtraGroup,psyspaceSelectedExtraSubcategory);
      else goToMethodCatalogRoot();
      return;
    }
    if(!byId("methodDetailScreen").hidden){closeExtraMethodDetail();return;}
    if(!byId("methodCategoryScreen").hidden){
      const stack=window.psyspaceCustomFolderStack;
      if(stack&&stack.length>1){stack.pop();window.psyspaceOpenCustomFolder?.(stack[stack.length-1],false);return;}
      if(stack&&stack.length===1){stack.length=0;openExtraMethodGroup(psyspaceSelectedExtraGroup);return;}
      if(psyspaceSelectedExtraSubcategory){openExtraMethodGroup(psyspaceSelectedExtraGroup);return;}
      goToMethodCatalogRoot();
    }
  }

  function makeFolderBackButton(onBack) {
    const bar=document.createElement("div");
    bar.className="folder-backbar";
    const button=document.createElement("button");
    button.type="button";
    button.className="secondary-btn";
    button.textContent="← Все классы";
    button.addEventListener("click",onBack);
    const context=document.createElement("span");
    context.className="folder-context";
    context.textContent="Открыта папка выбранного класса";
    bar.append(button,context);
    return bar;
  }

  function diagnosticsClassPickerOptions(initialLevel=null){
    const resultsIntro=byId("diagnosticsClassesDropdown")?.querySelector(":scope > .diagnostics-results-intro");
    // Заголовок архива нужен только на выборе ступени обучения, но не внутри выбранной ступени.
    if(resultsIntro)resultsIntro.hidden=Boolean(initialLevel);
    return {
      classIcon:"▤",
      itemDescription:()=>"Открыть папку класса",
      initialLevel,
      onLevelOpen:level=>{
        if(resultsIntro)resultsIntro.hidden=true;
        savePsyspaceRoute({page:"diagnostics",view:"class-level",level,classId:null});
      },
      onLevelBack:()=>{
        if(resultsIntro)resultsIntro.hidden=false;
        savePsyspaceRoute({page:"diagnostics",view:"classes",level:null,classId:null});
      }
    };
  }

  function renderWorkClassButtons(targetId, selectId, onChoose, options={}) {
    const select=byId(selectId);
    if(!byId(targetId)||!select)return;
    renderCategorizedClassFolders(targetId,psyspaceClasses,item=>{
      select.value=String(item.id);
      onChoose(item);
    },Object.assign({classIcon:"▤",itemDescription:()=>"Открыть папку класса",directClass:isClassTeacher()},options));
  }

  let psyspaceClassesLoadPromise=null;
  function loadSociometryClasses(){
    if(psyspaceClassesLoadPromise)return psyspaceClassesLoadPromise;
    psyspaceClassesLoadPromise=loadSociometryClassesNow().finally(()=>{psyspaceClassesLoadPromise=null;});
    return psyspaceClassesLoadPromise;
  }
  async function loadSociometryClassesNow() {
    const canViewDiagnostics = hasPermission("diagnostics.view") || hasPermission("diagnostics.manage");
    if (!canViewDiagnostics || !hasPermission("classes.view")) {
      setStatus("sociometryStatus","Нет разрешения на просмотр психодиагностики.");
      return;
    }
    const isClassTeacher = psyspaceCurrentUser?.role === "class_teacher";
    byId("sociometryCreateForm").hidden = isClassTeacher;
    const clearDiagnosticsWorkButton=byId("clearDiagnosticsWork");
    if(clearDiagnosticsWorkButton)clearDiagnosticsWorkButton.hidden=true;
    byId("openFrontTestCreate").hidden = isClassTeacher || !hasPermission("diagnostics.manage") || !psyspaceMethodIsVisible("sociometry");
    try {
      const data = await apiRequest("api/classes-list.php");
      psyspaceClasses = data.classes || [];
      const fillSelect = (id, selectedValue = "") => {
        const select = byId(id);
        if (!select) return;
        select.replaceChildren();
        const empty = document.createElement("option");
        empty.value = "";
        empty.textContent = "Выберите класс";
        select.append(empty);
        psyspaceClasses.forEach(item => {
          const option = document.createElement("option");
          option.value = String(item.id);
          option.textContent = item.name + (item.academic_year ? " · " + item.academic_year : "");
          select.append(option);
        });
        if (selectedValue && Array.from(select.options).some(option => option.value === selectedValue)) select.value = selectedValue;
      };
      const previousFolder = byId("sociometryClass").value;
      const previousCreate = byId("sociometryCreateClass").value;
      fillSelect("sociometryClass", previousFolder);
      fillSelect("sociometryCreateClass", previousCreate);
      renderWorkClassButtons("diagnosticsClassFolders","sociometryClass",async () => {
        await loadSociometryFolder();
        setDiagnosticsFolderView(true);
      },diagnosticsClassPickerOptions());
      const diagnosticsCount=byId("diagnosticsClassCount");
      if(diagnosticsCount){const number=diagnosticsCount.querySelector("strong"),label=diagnosticsCount.querySelector("small");if(number)number.textContent=String(psyspaceClasses.length);if(label)label.textContent="классов";}
      if (byId("sociometryClass").value) { await loadSociometryFolder(); setDiagnosticsFolderView(true); }
      else {
        setDiagnosticsFolderView(false);
        setStatus("sociometryStatus",isClassTeacher ? "Откройте папку своего класса, чтобы посмотреть завершённые результаты." : "Выберите класс, чтобы открыть папку с результатами.");
      }
    } catch (error) {
      setStatus("sociometryStatus","Не удалось загрузить доступные классы.");
    }
  }

  async function requestAdminPassword(title, description) {
    if (psyspaceCurrentUser?.role !== "admin") return null;
    return new Promise(resolve => {
      const dialog = document.createElement("dialog");
      dialog.className = "admin-password-dialog";
      const form = document.createElement("form");
      form.noValidate = true;
      const heading = document.createElement("h3");
      heading.textContent = title || "Подтверждение администратора";
      const note = document.createElement("p");
      note.textContent = description || "Для продолжения введите пароль текущей учётной записи администратора.";
      const label = document.createElement("label");
      label.textContent = "Пароль администратора";
      const input = document.createElement("input");
      input.type = "password";
      input.autocomplete = "current-password";
      input.maxLength = 4096;
      input.required = true;
      input.placeholder = "Введите пароль";
      label.append(input);
      const actions = document.createElement("div");
      actions.className = "admin-password-actions";
      const cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "secondary-btn";
      cancel.textContent = "Отмена";
      const submit = document.createElement("button");
      submit.type = "submit";
      submit.className = "danger-btn";
      submit.textContent = "Подтвердить";
      actions.append(cancel, submit);
      form.append(heading, note, label, actions);
      dialog.append(form);
      document.body.append(dialog);
      let settled = false;
      const finish = value => {
        if (settled) return;
        settled = true;
        resolve(value);
        if (dialog.open) dialog.close();
        dialog.remove();
      };
      cancel.addEventListener("click", () => finish(null));
      dialog.addEventListener("cancel", event => { event.preventDefault(); finish(null); });
      form.addEventListener("submit", event => {
        event.preventDefault();
        const password = input.value;
        if (!password) { input.focus(); return; }
        finish(password);
      });
      dialog.addEventListener("click", event => {
        if (event.target === dialog) finish(null);
      });
      dialog.showModal();
      input.focus();
    });
  }

  async function deleteDiagnosticSession(kind, sessionId, title, onSuccess) {
    if (psyspaceCurrentUser?.role !== "admin" || !sessionId) return;
    const label = title || "выбранное тестирование";
    if (!window.confirm("Безвозвратно удалить «" + label + "»?\n\nБудут удалены карточка тестирования, ответы и связанные результаты. Если оно входит во фронтальный комплекс, будет удалён и весь комплекс. Восстановить данные будет нельзя.")) return;
    const password = await requestAdminPassword("Удаление тестирования", "Подтвердите действие паролем текущей учётной записи администратора.");
    if (!password) return;
    try {
      await apiRequest("api/diagnostics-session-delete.php", {
        method: "POST",
        body: JSON.stringify({kind, session_id: Number(sessionId), admin_password: password})
      });
      alert("Тестирование безвозвратно удалено из истории.");
      if (typeof onSuccess === "function") await onSuccess();
    } catch (error) {
      if (error.message === "admin_password_invalid") alert("Пароль администратора не подошёл. Тестирование не удалено.");
      else alert("Не удалось удалить тестирование. Данные не были изменены.");
    }
  }

  async function clearClassWork(section, classId, className, onSuccess) {
    if (!classId || !className) return;
    const sectionNames = {
      diagnostics: "психодиагностике",
      consultations: "консультированию",
      development: "коррекционной работе",
      prevention: "профилактике"
    };
    const sectionName = sectionNames[section];
    if (!sectionName) return;
    const confirmed = window.confirm(
      "Очистить работу в разделе «" + sectionName + "» для класса " + className + "?\n\n" +
      "Будут безвозвратно удалены все текущие и завершённые тестирования этого класса, ответы и результаты. Восстановить данные будет нельзя."
    );
    if (!confirmed) return;
    const password = section === "diagnostics"
      ? await requestAdminPassword("Очистка психодиагностики", "Для удаления всех тестирований и результатов класса введите пароль текущей учётной записи администратора.")
      : null;
    if (section === "diagnostics" && !password) return;
    try {
      const data = await apiRequest("api/work-clear.php", {
        method: "POST",
        body: JSON.stringify({section, class_id: classId, ...(password ? {admin_password: password} : {})})
      });
      window.alert("Готово. Удалено записей: " + Number(data.deleted || 0) + ".");
      if (typeof onSuccess === "function") await onSuccess();
    } catch (error) {
      if (error.message === "section_not_ready") {
        window.alert("В разделе «" + sectionName + "» пока нет подключённого хранилища записей. Поэтому удалять пока нечего. Кнопка уже предусмотрена; очистка заработает после подключения сохранения этой работы.");
      } else if (error.message === "admin_password_invalid") {
        window.alert("Пароль администратора не подошёл. Данные не были изменены.");
      } else {
        window.alert("Не удалось очистить папку класса. Данные не были изменены. Проверьте разрешения и подключение к базе данных.");
      }
    }
  }

  function makeWorkClearButton(section, classId, className, onSuccess) {
    const button = document.createElement("button");
    button.type = "button";
    button.className = "danger-btn";
    button.textContent = "Очистить работу";
    button.addEventListener("click", () => clearClassWork(section, classId, className, onSuccess));
    return button;
  }

  async function loadWorkClassFolders() {
    if (!hasPermission("classes.view")) return;
    try {
      if (!psyspaceClasses.length) {
        const data = await apiRequest("api/classes-list.php");
        psyspaceClasses = data.classes || [];
      }
      [
        ["consultations","consultationsClass","consultationsClassCount","consultationsFolder","результаты консультаций","consultationsClassFolders"],
        ["development","developmentClass","developmentClassCount","developmentFolder","результаты проведённых занятий","developmentClassFolders"],
        ["prevention","preventionClass","preventionClassCount","preventionFolder","результаты профилактических мероприятий","preventionClassFolders"]
      ].forEach(([section,selectId,countId,folderId,description,gridId]) => {
        const select=byId(selectId);
        if (!select) return;
        const previous=select.value;
        select.replaceChildren();
        const empty=document.createElement("option");
        empty.value="";
        empty.textContent="Выберите класс";
        select.append(empty);
        psyspaceClasses.forEach(item=>{
          const option=document.createElement("option");
          option.value=String(item.id);
          option.textContent=item.name;
          select.append(option);
        });
        if(previous && Array.from(select.options).some(option=>option.value===previous)) select.value=previous;
        setStatus(countId,String(psyspaceClasses.length)+" классов");
        const openFolder=(item)=>{
          savePsyspaceRoute({page:section,view:"work-folder",classId:Number(item.id)});
          const folder=byId(folderId);
          folder.replaceChildren();
          folder.append(makeFolderBackButton(()=>{
            savePsyspaceRoute({page:section,view:"folders",classId:null});
            setWorkFolderView(section,false);
            renderWorkClassButtons(gridId,selectId,openFolder);
          }));
          const icon=document.createElement("div"); icon.className="class-empty-icon"; icon.textContent="▤";
          const title=document.createElement("h3"); title.textContent="Папка класса "+item.name;
          const message=document.createElement("p"); message.textContent="Пока нет сохранённых записей: "+description+".";
          folder.append(icon,title,message);
          if (section === "consultations") {
            loadConsultationsWorkspace(Number(item.id), item.name, folder);
          } else if (psyspaceCurrentUser?.role !== "class_teacher") {
            folder.append(makeWorkClearButton(section,Number(item.id),item.name,()=>loadWorkClassFolders()));
          }
          setWorkFolderView(section,true);
          if (byId("page-"+section)?.classList.contains("active")) renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:({consultations:"Консультирование",development:"Коррекционная работа",prevention:"Профилактика"}[section]),page:section,onClick:()=>{byId(selectId).value="";showPage(section);}},{label:item.name}]);
        };
        renderWorkClassButtons(gridId,selectId,openFolder);
        if(select.value) {
          const item=psyspaceClasses.find(x=>Number(x.id)===Number(select.value));
          if(item) openFolder(item);
        } else {
          setWorkFolderView(section,false);
          byId(folderId).replaceChildren();
        }
      });
    } catch (error) {
      ["consultationsFolder","developmentFolder","preventionFolder"].forEach(id=>setStatus(id,"Не удалось загрузить список доступных классов."));
    }
  }


  // Консультации: учёт факта проведения и закрытая психологическая документация.
  function consultationElement(tag, className, textValue) {
    const element=document.createElement(tag);
    if(className) element.className=className;
    if(textValue!==undefined) element.textContent=String(textValue);
    return element;
  }
  function consultationField(labelText, control, wide=false) {
    const label=consultationElement("label","consultation-field"+(wide?" consultation-field--wide":""));
    label.append(consultationElement("span","",labelText),control);
    return label;
  }
  function consultationInput(type, name, placeholder="") {
    const input=document.createElement("input");input.type=type;input.name=name;
    if(placeholder)input.placeholder=placeholder;
    if(type==="file"){input.accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png";}
    return input;
  }
  function consultationSelect(name, options) {
    const select=document.createElement("select");select.name=name;
    options.forEach(item=>{const option=document.createElement("option");option.value=item.value;option.textContent=item.label;select.append(option);});
    return select;
  }
  function consultationButton(label, handler, secondary=false) {
    const button=document.createElement("button");button.type="button";button.className=secondary?"secondary-btn":"primary-btn";button.textContent=label;
    button.addEventListener("click",handler);return button;
  }
  function consultationDisclosure(title, icon, eyebrow) {
    const details=consultationElement("details","consultation-disclosure");
    const summary=consultationElement("summary","consultation-disclosure-summary");
    summary.append(consultationElement("span","consultation-disclosure-icon",icon));
    const copy=consultationElement("span","consultation-disclosure-copy");
    copy.append(consultationElement("small","",eyebrow),consultationElement("strong","",title));
    summary.append(copy,consultationElement("span","consultation-disclosure-chevron","⌄"));
    const body=consultationElement("div","consultation-disclosure-body");
    details.append(summary,body);
    return {details,body};
  }
  function consultationDateLabel(value) {
    if(!value)return "Дата не указана";
    const date=new Date(String(value).replace(" ","T"));
    return Number.isNaN(date.getTime())?String(value):date.toLocaleString("ru-RU",{day:"2-digit",month:"long",year:"numeric",hour:"2-digit",minute:"2-digit"});
  }
  function renderCompletedConsultationJournal(listPanel, records, staff, className) {
    const journal=consultationDisclosure("Журнал проведённых консультаций","📚","История консультационной работы · "+className);
    journal.details.classList.add("consultation-journal");
    const rows=(records||[]).filter(row=>row.status==="completed");
    const recordList=consultationElement("div","consultation-record-list");
    if(!rows.length) recordList.append(consultationElement("p","data-status","Проведённых консультаций пока нет."));
    rows.forEach(row=>{
      const card=consultationElement("button","consultation-record consultation-record-card");
      card.type="button";
      card.setAttribute("aria-label","Открыть сведения о консультации: "+(row.participant_label||"Участник"));
      const head=consultationElement("div","consultation-record-head");
      head.append(consultationElement("strong","",row.participant_label||"Участник"),consultationElement("span","consultation-status","Проведена"));
      card.append(head);
      card.append(consultationElement("div","consultation-record-meta",consultationDateLabel(row.consultation_date)+" · Специалист: "+(row.provider_name||"не указан")));
      if(row.subject_type==="student"||row.subject_type==="parent") card.append(consultationElement("div","consultation-record-meta","Класс: "+className));
      card.append(consultationElement("div","consultation-record-open-hint", "Нажмите, чтобы открыть карточку консультации →"));
      card.addEventListener("click",()=>openConsultationRecord(row,staff,className));
      recordList.append(card);
    });
    journal.body.append(recordList);
    listPanel.append(journal.details);
  }

  function openConsultationRecord(row, staff, className) {
    const modal=consultationElement("div","consultation-disclosure consultation-registration-modal consultation-record-modal");
    modal.setAttribute("role","dialog");modal.setAttribute("aria-modal","true");
    const body=consultationElement("div","consultation-disclosure-body");
    const heading=consultationElement("div","consultation-modal-heading");
    const copy=consultationElement("div","consultation-modal-heading-copy");
    copy.append(consultationElement("small","","Журнал консультаций · "+className));
    copy.append(consultationElement("strong","",row.participant_label||"Консультация"));
    copy.append(consultationElement("span","",consultationDateLabel(row.consultation_date)+" · "+(row.provider_name||"Специалист не указан")));
    const close=consultationButton("×",()=>modal.remove(),true);close.classList.add("consultation-modal-close");close.setAttribute("aria-label","Закрыть окно");
    heading.append(copy,close);body.append(heading);
    const addDetail=(label,value)=>{
      const section=consultationElement("section","consultation-record-modal-section");
      section.append(consultationElement("h4","",label));
      section.append(consultationElement("div","consultation-record-detail",value||"Не заполнено"));
      body.append(section);
    };
    const meta=consultationElement("div","consultation-record-modal-meta");
    meta.append(consultationElement("span","","Статус: Проведена"));
    meta.append(consultationElement("span","","Класс: "+className));
    meta.append(consultationElement("span","","Участник: "+(row.participant_label||"не указан")));
    meta.append(consultationElement("span","","Дата: "+consultationDateLabel(row.consultation_date)));
    meta.append(consultationElement("span","","Специалист: "+(row.provider_name||"не указан")));
    body.append(meta);
    if(staff){
      addDetail("Обращение / запрос",row.request_text);
      addDetail("Итоги консультации",row.result_text);
      if(row.protocol_path && psyspaceCurrentUser?.role==="psychologist"){
        const protocol=consultationElement("a","consultation-record-protocol","Открыть скан протокола беседы");
        protocol.href="api/consultation-protocol.php?id="+encodeURIComponent(row.id);
        protocol.target="_blank";protocol.rel="noopener";body.append(protocol);
      }else if(row.protocol_path){
        body.append(consultationElement("p","consultation-private-note","Скан протокола приложен. Доступ к сканам предоставлен только психологам."));
      }else{
        body.append(consultationElement("p","consultation-private-note","Скан протокола к этой консультации не прикреплён."));
      }
    }else{
      body.append(consultationElement("p","consultation-private-note","Подробные записи беседы, результаты, рекомендации и протокол относятся к закрытой документации. Полный просмотр доступен психологам и администратору."));
    }
    modal.append(body);
    modal.addEventListener("click",event=>{if(event.target===modal)modal.remove();});
    const onKey=event=>{if(event.key==="Escape"){modal.remove();document.removeEventListener("keydown",onKey);}};
    document.addEventListener("keydown",onKey);
    document.body.append(modal);close.focus();
  }

  async function consultationPost(formData) {
    const response=await fetch("api/consultations.php",{method:"POST",credentials:"same-origin",cache:"no-store",headers:{"Accept":"application/json","X-CSRF-TOKEN":psyspaceCsrfToken},body:formData});
    let data={};try{data=await response.json();}catch(e){throw new Error("invalid_json_response");}
    if(!response.ok||!data.ok)throw new Error(data.error||"request_failed");
    return data;
  }
  async function loadConsultationsWorkspace(classId,className,folder) {
    folder.querySelectorAll(":scope > .consultation-workspace").forEach(node=>node.remove());
    const staff=["admin","psychologist"].includes(psyspaceCurrentUser?.role);
    const teacherRole=psyspaceCurrentUser?.role==="class_teacher";
    const workspace=consultationElement("div","consultation-workspace");
    const mainPanel=consultationElement("section","consultation-panel");
    const listPanel=consultationElement("section","consultation-panel");
    workspace.append(mainPanel,listPanel);folder.append(workspace);
    if(!staff&&!teacherRole){mainPanel.append(consultationElement("p","data-status","Доступ к журналу консультаций не предоставлен."));return;}
    let data;
    try{
      data=await apiRequest("api/consultations.php?class_id="+encodeURIComponent(classId));
    }catch(error){
      mainPanel.append(consultationElement("p","data-status","Не удалось загрузить журнал консультаций. Проверьте, выполнена ли миграция базы данных."));
      return;
    }
    const providers=data.providers||[];
    const studentsData=await apiRequest("api/students-list.php?class_id="+encodeURIComponent(classId)).catch(()=>({students:[]}));
    const students=studentsData.students||[];
    const studentOptions=[{value:"",label:"Выберите учащегося"},...students.map(s=>({value:String(s.id),label:s.display_name}))];
    const providerOptions=[{value:"",label:"Выберите психолога"},...providers.map(p=>({value:String(p.id),label:p.full_name+" · психолог"}))];
    const currentProvider=providers.find(p=>Number(p.id)===Number(psyspaceCurrentUser?.id));

    function subjectControls(form, prefix) {
      const type=consultationSelect("subject_type",[
        {value:"student",label:"Учащийся"},{value:"teacher",label:"Классный руководитель (я)"},{value:"parent",label:"Родитель учащегося"}
      ]);
      const student=consultationSelect("student_id",studentOptions);
      const parentName=consultationSelect("subject_name",[
        {value:"",label:"Не указывать"},
        {value:"Мать",label:"Мать"},
        {value:"Отец",label:"Отец"},
        {value:"Бабушка",label:"Бабушка"},
        {value:"Дедушка",label:"Дедушка"},
        {value:"Опекун",label:"Опекун"},
        {value:"Другой родственник",label:"Другой родственник"},
        {value:"other",label:"Свой вариант"}
      ]);
      const parentOther=consultationInput("text","subject_relation_other","Например: тётя, дядя, старший брат");
      const teacherName=consultationInput("text","subject_name",psyspaceCurrentUser?.full_name||"ФИО сотрудника");
      const studentField=consultationField("Учащийся",student);
      const parentField=consultationField("Кто придёт от семьи (необязательно)",parentName);
      const parentOtherField=consultationField("Уточните, кто придёт",parentOther);
      const teacherField=consultationField("ФИО классного руководителя",teacherName);
      parentField.hidden=true;parentOtherField.hidden=true;teacherField.hidden=true;
      parentName.disabled=true;parentOther.disabled=true;teacherName.disabled=true;
      student.required=true;
      const updateParentOther=()=>{
        const show=type.value==="parent"&&parentName.value==="other";
        parentOtherField.hidden=!show;
        parentOther.disabled=!show;
      };
      parentName.addEventListener("change",updateParentOther);
      type.addEventListener("change",()=>{
        const selected=type.value;
        studentField.hidden=selected==="teacher";
        parentField.hidden=selected!=="parent";
        teacherField.hidden=selected!=="teacher";
        student.disabled=selected==="teacher";
        student.required=selected!=="teacher";
        parentName.disabled=selected!=="parent";
        parentName.required=false;
        teacherName.disabled=selected!=="teacher";
        teacherName.required=selected==="teacher";
        updateParentOther();
        if(selected==="teacher")teacherName.value=["admin","psychologist"].includes(psyspaceCurrentUser?.role)?"":(psyspaceCurrentUser?.full_name||"");
      });
      form.append(consultationField("Кого записываем",type),studentField,parentField,parentOtherField,teacherField);
      return {type,student,parentName,parentOther,teacherName};
    }

    if(staff){
      mainPanel.classList.add("consultation-staff-panel");

      const planning=consultationDisclosure("Запланировать консультацию","📅","Новая встреча · статус «Назначена»");
      mainPanel.append(planning.details);
      const planningForm=document.createElement("form");
      planningForm.className="consultation-form-grid consultation-staff-form";
      const planningSubject=subjectControls(planningForm,"planning");
      const planningDate=consultationInput("datetime-local","desired_datetime");
      planningDate.required=true;
      const nowLocal=new Date();
      const localDateTime=new Date(nowLocal.getTime()-nowLocal.getTimezoneOffset()*60000).toISOString().slice(0,16);
      planningDate.min=localDateTime;
      const planningProvider=consultationSelect("provider_id",providerOptions);
      planningProvider.required=true;
      if(currentProvider)planningProvider.value=String(currentProvider.id);
      const planningRequest=document.createElement("textarea");
      planningRequest.name="request_text";
      planningRequest.required=true;
      planningRequest.placeholder="Кратко укажите тему или запрос, с которым планируется консультация";
      planningForm.append(
        consultationField("Участник консультации",planningSubject.type),
        consultationField("Дата и время",planningDate),
        consultationField("Психолог",planningProvider),
        consultationField("Тема / запрос",planningRequest,true)
      );
      const planningActions=consultationElement("div","consultation-form-actions");
      const planningSave=consultationButton("Сохранить запланированную консультацию",async()=>{
        if(!planningForm.reportValidity())return;
        const fd=new FormData(planningForm);
        fd.append("action","create_schedule");
        fd.append("class_id",String(classId));
        planningSave.disabled=true;
        planningSave.textContent="Сохраняем…";
        try{
          await consultationPost(fd);
          await loadConsultationsWorkspace(classId,className,folder);
          window.alert("Консультация запланирована и добавлена в календарь.");
        }catch(error){
          window.alert(error.message==="day_full"?"На выбранную дату уже запланировано две консультации. Выберите другой день.":"Не удалось запланировать консультацию: "+error.message);
        }finally{
          planningSave.disabled=false;
          planningSave.textContent="Сохранить запланированную консультацию";
        }
      });
      const planningReset=consultationButton("Очистить форму",()=>{
        planningForm.reset();
        planningSubject.type.dispatchEvent(new Event("change"));
        if(currentProvider)planningProvider.value=String(currentProvider.id);
      },true);
      planningActions.append(planningSave,planningReset);
      planningForm.append(planningActions);
      planning.body.append(planningForm);
      planning.body.append(consultationElement("p","consultation-private-note","Запись сразу получает статус «Назначена». После фактического проведения её можно будет оформить отдельно в блоке регистрации консультации."));

      const registration=consultationDisclosure("Регистрация консультации","✚","Журнал психологической службы");
      mainPanel.append(registration.details);
      const form=document.createElement("form");form.className="consultation-form-grid consultation-staff-form";
      const requestId=consultationInput("hidden","id");
      const subject=subjectControls(form,"staff");
      const date=consultationInput("datetime-local","consultation_date");
      const provider=consultationSelect("provider_id",providerOptions);
      if(currentProvider)provider.value=String(currentProvider.id);
      const requestText=document.createElement("textarea");requestText.name="request_text";requestText.required=true;requestText.placeholder="С каким запросом обратились";
      const resultText=document.createElement("textarea");resultText.name="result_text";resultText.required=true;resultText.placeholder="Итог консультации, принятые решения, рекомендации";
      const protocol=consultationInput("file","protocol");
      form.append(consultationField("Дата и время консультации",date),consultationField("Психолог, проводивший консультацию",provider),
        consultationField("Запрос, с которым обратились",requestText,true),consultationField("Результат, решения и рекомендации",resultText,true),
        consultationField("Скан протокола беседы · PDF, JPG или PNG · до 20 МБ",protocol,true));
      const actions=consultationElement("div","consultation-form-actions");
      const save=consultationButton("Сохранить консультацию",async()=>{
        if(!form.reportValidity())return;
        const fd=new FormData(form);fd.append("action","complete");fd.append("class_id",String(classId));
        save.disabled=true;save.textContent="Сохраняем…";
        try{
          await consultationPost(fd);
          if(registration.details.dataset.calendarStandalone==="1"){
            registration.details.remove();
            await loadPsyspaceCalendar();
            await loadHomeConsultationCount();
          }else{
            await loadConsultationsWorkspace(classId,className,folder);
          }
        }
        catch(error){window.alert("Не удалось сохранить консультацию: "+error.message);}
        finally{save.disabled=false;save.textContent="Сохранить консультацию";}
      });
      const reset=consultationButton("Очистить форму",()=>{form.reset();requestId.value="";subject.type.dispatchEvent(new Event("change"));if(currentProvider)provider.value=String(currentProvider.id);},true);
      actions.append(save,reset);form.append(requestId,actions);
      const modalHeader=consultationElement("div","consultation-modal-heading");
      const modalCopy=consultationElement("div","consultation-modal-heading-copy");
      modalCopy.append(consultationElement("small","","Оформление консультации"),consultationElement("strong","","Регистрация проведённой консультации"),consultationElement("span","","Заполните результат, рекомендации и при необходимости приложите скан протокола беседы."));
      const modalClose=consultationButton("×",()=>{
        if(registration.details.dataset.calendarStandalone==="1"){
          registration.details.remove();
          return;
        }
        registration.details.classList.remove("consultation-registration-modal");
        registration.details.open=false;
        modalHeader.hidden=true;
      },true);
      modalClose.className="consultation-modal-close";
      modalClose.setAttribute("aria-label","Закрыть окно регистрации консультации");
      modalHeader.append(modalCopy,modalClose);modalHeader.hidden=true;
      registration.body.append(modalHeader,form);
      registration.body.append(consultationElement("p","consultation-private-note","Скан хранится в закрытой папке сервера. Ссылка на протокол выдаётся только после повторной проверки прав психолога или администратора."));
      const requests=(data.consultations||[]).filter(row=>["pending","scheduled"].includes(row.status));
      if(requests.length){
        mainPanel.append(consultationElement("h4","","Запланированные консультации и заявки"));
        const requestList=consultationElement("div","consultation-record-list");
        requests.forEach(row=>{
          const card=consultationElement("article","consultation-record");
          const head=consultationElement("div","consultation-record-head");
          head.append(consultationElement("strong","",row.participant_label||"Участник"),consultationElement("span","consultation-status",row.status==="pending"?"Ожидает подтверждения":"Назначена"));
          card.append(head,consultationElement("div","consultation-record-meta","Желаемое время: "+consultationDateLabel(row.desired_datetime)+" · Заявитель: "+(row.requester_name||"—")+" · Специалист: "+(row.provider_name||"не назначен")));
          card.append(consultationElement("span","consultation-status consultation-online-status",row.consultation_mode==="online"?"Онлайн · MAX":"Очная консультация"));
          if(row.request_text)card.append(consultationElement("div","consultation-record-detail","Комментарий: "+row.request_text));
          const buttons=consultationElement("div","consultation-record-actions");
          if(row.status==="pending"){
            buttons.append(consultationButton("Подтвердить запись",async()=>{
              const fd=new FormData();fd.append("action","schedule");fd.append("id",String(row.id));fd.append("provider_id",String(row.provider_id||currentProvider?.id||""));fd.append("desired_datetime",String(row.desired_datetime||""));
              if(row.consultation_mode==="online"){
                const meetingUrl=window.prompt("Создайте комнату в MAX и вставьте сюда ссылку на неё. Без ссылки онлайн-консультация не будет подтверждена:","");
                if(meetingUrl===null)return;
                if(!meetingUrl.trim()){window.alert("Для онлайн-консультации необходимо указать ссылку на комнату MAX.");return;}
                fd.append("meeting_url",meetingUrl.trim());
              }
              try{await consultationPost(fd);await loadConsultationsWorkspace(classId,className,folder);}catch(error){window.alert(error.message==="invalid_max_link"?"Укажите корректную HTTPS-ссылку на комнату MAX.":"Не удалось подтвердить запись: "+error.message);}
            },true));
          }
          const finishButton=consultationButton("Оформить проведённой",()=>{
            registration.details.open=true;
            requestId.value=String(row.id);subject.type.value=row.subject_type||"student";subject.type.dispatchEvent(new Event("change"));
            if(row.student_id)subject.student.value=String(row.student_id);
            if(row.subject_type==="parent"){
              const known=["Мать","Отец","Бабушка","Дедушка","Опекун","Другой родственник"];
              subject.parentName.value=known.includes(row.subject_name)?row.subject_name:(row.subject_name?"other":"");
              if(subject.parentName.value==="other")subject.parentOther.value=row.subject_name||"";
              subject.parentName.dispatchEvent(new Event("change"));
            }
            if(row.subject_type==="teacher")subject.teacherName.value=row.subject_name||"";
            if(psyspaceCurrentUser?.role==="psychologist"&&currentProvider)provider.value=String(currentProvider.id);
            else if(row.provider_id)provider.value=String(row.provider_id);
            if(row.desired_datetime)date.value=String(row.desired_datetime).replace(" ","T").slice(0,16);
            requestText.value=row.request_text||"";resultText.focus();
            form.scrollIntoView({behavior:"smooth",block:"center"});
          },true);
          buttons.append(finishButton);
          if(Number(window.psyspaceCalendarCompletionTarget)===Number(row.id)){
            window.psyspaceCalendarCompletionTarget=null;
            registration.details.open=true;
            registration.details.classList.add("consultation-registration-modal");
            modalHeader.hidden=false;
            requestId.value=String(row.id);
            subject.type.value=row.subject_type||"student";
            subject.type.dispatchEvent(new Event("change"));
            if(row.student_id)subject.student.value=String(row.student_id);
            if(row.subject_type==="parent"){
              const known=["Мать","Отец","Бабушка","Дедушка","Опекун","Другой родственник"];
              subject.parentName.value=known.includes(row.subject_name)?row.subject_name:(row.subject_name?"other":"");
              if(subject.parentName.value==="other")subject.parentOther.value=row.subject_name||"";
              subject.parentName.dispatchEvent(new Event("change"));
            }
            if(row.subject_type==="teacher")subject.teacherName.value=row.subject_name||"";
            if(psyspaceCurrentUser?.role==="psychologist"&&currentProvider)provider.value=String(currentProvider.id);
            else if(row.provider_id)provider.value=String(row.provider_id);
            if(row.desired_datetime)date.value=String(row.desired_datetime).replace(" ","T").slice(0,16);
            requestText.value=row.request_text||"";
            resultText.focus({preventScroll:true});
          }
          requestList.append(card);
        });
        mainPanel.append(requestList);
      }

      renderCompletedConsultationJournal(listPanel,(data.consultations||[]).filter(row=>row.status==="completed"),true,className);
    }else{
      renderCompletedConsultationJournal(listPanel,data.consultations||[],false,className);
      if((data.own_requests||[]).length){
        listPanel.append(consultationElement("h4","","Мои заявки"));
        const ownList=consultationElement("div","consultation-record-list");
        data.own_requests.forEach(row=>{
          const card=consultationElement("article","consultation-record");
          card.append(consultationElement("strong","",row.participant_label||"Участник"));
          card.append(consultationElement("div","consultation-record-meta",
            (row.status==="pending"?"Ожидает подтверждения":"Назначена")+" · "+
            consultationDateLabel(row.desired_datetime)+" · "+(row.provider_name||"специалист не назначен")));
          if(row.consultation_mode==="online")card.append(consultationElement("span","consultation-status consultation-online-status","Онлайн · MAX"));
          if(row.meeting_url)card.append(consultationButton("Подключиться к MAX",()=>window.open(row.meeting_url,"_blank","noopener,noreferrer"),true));
          ownList.append(card);
        });
        listPanel.append(ownList);
      }
    }
  }

  async function openConsultationBookingModal(){
    if(psyspaceCurrentUser?.role!=="class_teacher")return;
    if(!Array.isArray(psyspaceClasses)||!psyspaceClasses.length){
      try{
        const classData=await apiRequest("api/classes-list.php");
        psyspaceClasses=classData.classes||[];
      }catch(error){
        window.alert("Не удалось загрузить доступные классы. Обновите страницу и повторите попытку.");
        return;
      }
    }
    if(!psyspaceClasses.length){
      window.alert("Администратор ещё не назначил вашей учётной записи доступ к классам.");
      return;
    }
    const consultationsRootIntro=document.querySelector("#page-consultations > .page-intro");
    if(consultationsRootIntro)consultationsRootIntro.hidden=true;
    const overlay=consultationElement("div","consultation-booking-overlay");
    overlay.setAttribute("role","presentation");
    const dialog=consultationElement("section","consultation-booking-dialog");
    dialog.setAttribute("role","dialog");dialog.setAttribute("aria-modal","true");
    dialog.setAttribute("aria-labelledby","consultationBookingTitle");
    const header=consultationElement("div","consultation-booking-header");
    const heading=consultationElement("div","consultation-booking-heading");
    heading.append(consultationElement("small","","ЗАПИСЬ НА ВСТРЕЧУ"),consultationElement("h2","","Запросить консультацию"));
    let onEscapeHandler=null;
    let dateOverlay=null;
    let digitalPromptOverlay=null;
    const closeBooking=()=>{
      if(dateOverlay?.isConnected)dateOverlay.remove();
      if(digitalPromptOverlay?.isConnected)digitalPromptOverlay.remove();
      dateOverlay=null;digitalPromptOverlay=null;overlay.remove();
      if(consultationsRootIntro)consultationsRootIntro.hidden=false;
      if(onEscapeHandler)document.removeEventListener("keydown",onEscapeHandler);
    };
    function showDigitalPsychologistDialog(type, day){
      if(!["student","parent"].includes(type))return;
      if(digitalPromptOverlay?.isConnected)digitalPromptOverlay.remove();
      const guideUrl="https://www.leocdn.ru/uploadsForSiteId/37379/content/c659e278-e001-422e-9a2e-131d4d9be4ef.pdf";
      const guideFileUrl=new URL("api/digital-psychologist-guide.php",location.href).href;
      const isParent=type==="parent";
      const title=isParent?"Помощь для родителя":"Психологическая помощь для ученика";
      const dayLabel=new Date(day+"T12:00:00").toLocaleDateString("ru-RU",{day:"numeric",month:"long",year:"numeric"});
      const message=isParent
        ?"Здравствуйте! На выбранную дату ("+dayLabel+") у школьных педагогов-психологов нет свободных мест. Можно воспользоваться федеральным сервисом «Цифровой психолог»: https://psy.edu.ru/client . Там родитель может подобрать доступного педагога-психолога и выбрать свободное время для консультации. Пошаговую памятку по регистрации и записи прикрепляем к сообщению. Контакты на последней странице указаны для Самарской области; для других регионов используйте поддержку портала."
        :"Здравствуйте! На выбранную дату ("+dayLabel+") у школьных педагогов-психологов нет свободных мест. Ученик тоже может получить психологическую помощь через федеральный сервис «Цифровой психолог»: https://psy.edu.ru/client . Порядок входа и самостоятельной записи зависит от возраста и настроек учётной записи; при необходимости с регистрацией поможет родитель или законный представитель. Пошаговую памятку прикрепляем к сообщению. Контакты на последней странице указаны для Самарской области; для других регионов используйте поддержку портала.";
      const styleId="digitalPsychologistShareStyles";
      if(!document.getElementById(styleId)){
        const style=document.createElement("style");style.id=styleId;
        style.textContent=".digital-psychologist-overlay{position:fixed;inset:0;z-index:10070;background:rgba(10,25,23,.62);backdrop-filter:blur(7px);display:grid;place-items:center;padding:18px;}.digital-psychologist-dialog{width:min(540px,100%);max-height:min(82vh,760px);overflow:auto;background:linear-gradient(155deg,#fff 0%,#f4faf7 100%);border:1px solid #d7e9df;border-radius:24px;padding:26px;box-shadow:0 24px 80px rgba(0,0,0,.25);color:#19352c;}.digital-psychologist-dialog h3{font-size:clamp(21px,4vw,27px);line-height:1.2;margin:8px 0 12px;}.digital-psychologist-kicker{font-size:11px;letter-spacing:.13em;font-weight:800;color:#32805c;text-transform:uppercase;}.digital-psychologist-copy{font-size:14px;line-height:1.65;color:#496158;margin:0 0 16px;}.digital-psychologist-link{display:inline-block;color:#176b49;font-weight:700;overflow-wrap:anywhere;margin:0 0 18px;}.digital-psychologist-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px;}.digital-psychologist-actions button{min-height:46px;border-radius:13px;padding:11px 17px;font-weight:750;}.digital-psychologist-share{background:#176b49;color:#fff;border:1px solid #176b49;flex:1;}.digital-psychologist-close{background:#edf3ef;color:#315448;border:1px solid #d8e5dc;}.consultation-booking-day.is-full{border-color:#e4b4a7;background:#fff4f0;color:#9b4937;}";
        document.head.append(style);
      }
      digitalPromptOverlay=consultationElement("div","digital-psychologist-overlay");
      digitalPromptOverlay.setAttribute("role","presentation");
      const card=consultationElement("section","digital-psychologist-dialog");
      card.setAttribute("role","dialog");card.setAttribute("aria-modal","true");
      card.setAttribute("aria-labelledby","digitalPsychologistTitle");
      card.append(consultationElement("div","digital-psychologist-kicker","АЛЬТЕРНАТИВНЫЙ СПОСОБ ПОЛУЧИТЬ ПОМОЩЬ"));
      const h=consultationElement("h3","","");h.id="digitalPsychologistTitle";h.textContent=title;card.append(h);
      card.append(consultationElement("p","digital-psychologist-copy",isParent
        ?"На выбранную дату у школьных психологов свободных мест нет. Если важно получить помощь именно сейчас, родитель может самостоятельно подобрать специалиста и доступное время в федеральном сервисе «Цифровой психолог». Сервис также предназначен для психологической поддержки обучающихся."
        :"На выбранную дату у школьных психологов свободных мест нет. Обучающиеся также могут получать психологическую помощь через федеральный сервис «Цифровой психолог». Условия самостоятельной регистрации зависят от возраста и настроек учётной записи; младшему ученику может понадобиться помощь родителя или законного представителя."));
      const link=consultationElement("a","digital-psychologist-link","Открыть сервис «Цифровой психолог»");
      link.href="https://psy.edu.ru/client";link.target="_blank";link.rel="noopener noreferrer";card.append(link);
      const guideLink=consultationElement("a","digital-psychologist-link","Скачать памятку по регистрации и записи (PDF)");
      guideLink.href=guideUrl;guideLink.target="_blank";guideLink.rel="noopener noreferrer";guideLink.setAttribute("download","digital-psychologist-guide.pdf");card.append(guideLink);
      card.append(consultationElement("p","digital-psychologist-copy","Памятка содержит порядок регистрации для родителей и несовершеннолетних. Контакты на последней странице относятся к Самарской области; для других регионов используйте поддержку самого портала."));
      card.append(consultationElement("p","digital-psychologist-copy","Кнопка ниже откроет системное меню «Поделиться». Выберите доступный мессенджер, затем родителя или ученика. Если браузер поддерживает отправку файлов, памятка будет приложена как PDF; в остальных случаях отправится ссылка на неё."));
      const actions=consultationElement("div","digital-psychologist-actions");
      let guideFile=null;
      const share=consultationButton("Готовим памятку…",()=>{
        const shareData={title:"Цифровой психолог — инструкция",text:message};
        try{
          if(guideFile&&navigator.canShare&&navigator.canShare({files:[guideFile]})){
            const result=navigator.share({...shareData,files:[guideFile]});
            if(result&&typeof result.catch==="function")result.catch(error=>{if(error&&error.name!=="AbortError")window.alert("Не удалось открыть меню отправки. Памятка доступна по ссылке: "+guideUrl);});
          }else if(navigator.share){
            const result=navigator.share({...shareData,url:guideUrl});
            if(result&&typeof result.catch==="function")result.catch(error=>{if(error&&error.name!=="AbortError")window.alert("Не удалось открыть меню отправки. Памятка доступна по ссылке: "+guideUrl);});
          }else{
            Promise.resolve(navigator.clipboard?.writeText(message+"\\n\\nПамятка: "+guideUrl)).then(()=>window.alert("Текст сообщения скопирован. Памятка доступна по ссылке: "+guideUrl)).catch(()=>window.alert("Скопируйте текст сообщения и откройте памятку по ссылке: "+guideUrl));
            window.open(guideUrl,"_blank","noopener");
          }
        }catch(error){
          if(error&&error.name!=="AbortError")window.alert("Не удалось открыть меню отправки. Памятка доступна по ссылке: "+guideUrl);
        }
      },true);
      share.className="digital-psychologist-share";
      share.disabled=true;
      fetch(guideFileUrl,{credentials:"same-origin",cache:"force-cache"}).then(response=>{
        if(!response.ok)throw new Error("guide_unavailable");
        return response.blob();
      }).then(blob=>{
        if(blob.size>0)guideFile=new File([blob],"Pamyatka-Cifrovoy-psiholog.pdf",{type:"application/pdf"});
      }).catch(()=>{}).finally(()=>{
        if(share.isConnected){
          share.disabled=false;
          share.textContent=isParent?"Поделиться с родителем":"Поделиться инструкцией";
        }
      });
      const dismiss=consultationButton("Вернуться к календарю",()=>{digitalPromptOverlay.remove();digitalPromptOverlay=null;},true);
      dismiss.className="digital-psychologist-close";
      actions.append(share,dismiss);card.append(actions);
      digitalPromptOverlay.append(card);
      digitalPromptOverlay.addEventListener("click",event=>{if(event.target===digitalPromptOverlay){digitalPromptOverlay.remove();digitalPromptOverlay=null;}});
      document.body.append(digitalPromptOverlay);share.focus();
    }
    const close=consultationButton("×",closeBooking,true);
    close.className="consultation-booking-close";close.setAttribute("aria-label","Закрыть окно записи");
    header.append(heading,close);heading.querySelector("h2").id="consultationBookingTitle";
    const intro=consultationElement("p","consultation-booking-intro","Выберите класс, участника, психолога и свободное время. Психолог получит уведомление о вашей заявке.");
    const form=document.createElement("form");form.className="consultation-form-grid consultation-booking-form";
    const classSelect=consultationSelect("class_id",[{value:"",label:"Выберите класс"},...psyspaceClasses.map(x=>({value:String(x.id),label:x.name}))]);
    classSelect.required=true;
    const subjectType=consultationSelect("subject_type",[
      {value:"student",label:"Учащийся"},
      {value:"teacher",label:"Классный руководитель — я"},
      {value:"parent",label:"Родитель учащегося"}
    ]);
    const studentSelect=consultationSelect("student_id",[{value:"",label:"Сначала выберите класс"}]);
    const studentField=consultationField("Учащийся",studentSelect);
    const relationSelect=consultationSelect("subject_name",[
      {value:"",label:"Кто придёт от семьи (необязательно)"},
      {value:"Мать",label:"Мать"},{value:"Отец",label:"Отец"},
      {value:"Бабушка",label:"Бабушка"},{value:"Дедушка",label:"Дедушка"},
      {value:"Опекун",label:"Опекун"},{value:"Другой родственник",label:"Другой родственник"}
    ]);
    const relationField=consultationField("Кто придёт от семьи",relationSelect);
    const providerSelect=consultationSelect("provider_id",[{value:"",label:"Сначала выберите класс"}]);
    providerSelect.required=true;
    const modeSelect=consultationSelect("consultation_mode",[
      {value:"in_person",label:"Очная"},
      {value:"online",label:"Онлайн через MAX"}
    ]);
    const dateButton=consultationButton("Выбрать дату и время",()=>openDatePicker(),true);
    dateButton.className="consultation-booking-date-trigger";
    const dateField=consultationField("Свободная дата и время",dateButton,true);
    const dateHint=consultationElement("small","consultation-booking-date-hint","Дата и время пока не выбраны");
    dateField.append(dateHint);
    const note=document.createElement("textarea");note.name="request_text";note.maxLength=4000;
    note.placeholder="Кратко опишите тему обращения (необязательно)";
    const noteField=consultationField("Тема / комментарий",note,true);
    form.append(
      consultationField("Класс",classSelect),
      consultationField("Кого записываем",subjectType),
      studentField,relationField,
      consultationField("Психолог",providerSelect),
      consultationField("Формат консультации",modeSelect),
      dateField,noteField
    );
    const actions=consultationElement("div","consultation-form-actions consultation-booking-actions");
    const submit=consultationButton("Отправить заявку",async()=>{
      if(!form.reportValidity())return;
      if(!selectedDateTime){window.alert("Выберите дату и свободное время в календаре.");return;}
      const fd=new FormData();
      fd.append("action","request");fd.append("class_id",classSelect.value);
      fd.append("subject_type",subjectType.value);
      if(subjectType.value==="student"||subjectType.value==="parent")fd.append("student_id",studentSelect.value);
      if(subjectType.value==="parent")fd.append("subject_name",relationSelect.value);
      if(subjectType.value==="teacher")fd.append("subject_name",psyspaceCurrentUser?.full_name||"");
      fd.append("provider_id",providerSelect.value);fd.append("desired_datetime",selectedDateTime);
      fd.append("consultation_mode",modeSelect.value);
      fd.append("request_text",note.value.trim());
      submit.disabled=true;submit.textContent="Отправляем…";
      try{
        await consultationPost(fd);
        closeBooking();
        window.alert("Заявка отправлена. Психологи получили уведомление.");
      }catch(error){
        const messages={
          day_full:"На выбранную дату уже достигнут дневной лимит записей. Выберите другой день.",
          slot_taken:"Это время только что заняли. Откройте календарь и выберите другой интервал.",
          calendar_busy:"Календарь сейчас обновляется. Попробуйте ещё раз через несколько секунд."
        };
        if(error.message==="day_full"&&["student","parent"].includes(subjectType.value)){
          showDigitalPsychologistDialog(subjectType.value,selectedDateTime.slice(0,10));
        }else{
          window.alert(messages[error.message]||("Не удалось отправить заявку: "+error.message));
        }
        if(error.message==="slot_taken")dateHint.textContent="Время стало недоступно. Выберите другой интервал.";
      }finally{submit.disabled=false;submit.textContent="Отправить заявку";}
    });
    actions.append(submit,consultationButton("Отмена",closeBooking,true));
    form.append(actions);
    dialog.append(header,intro,form);overlay.append(dialog);
    overlay.addEventListener("click",event=>{if(event.target===overlay)closeBooking();});
    onEscapeHandler=event=>{
      if(event.key!=="Escape")return;
      if(dateOverlay?.isConnected){dateOverlay.remove();dateOverlay=null;return;}
      closeBooking();
    };
    document.addEventListener("keydown",onEscapeHandler);
    document.body.append(overlay);close.focus();

    let selectedDateTime="";
    let currentStudents=[];
    let providers=[];
    let bookingMonth=new Date(new Date().getFullYear(),new Date().getMonth(),1);
    let dayCounts={};
    let activeDate="";
    const updateParticipantFields=()=>{
      const type=subjectType.value;
      studentField.hidden=!(type==="student"||type==="parent");
      relationField.hidden=type!=="parent";
      studentSelect.required=type==="student"||type==="parent";
    };
    subjectType.addEventListener("change",updateParticipantFields);updateParticipantFields();
    const resetDate=()=>{
      selectedDateTime="";activeDate="";
      dateButton.textContent="Выбрать дату и время";
      dateHint.textContent="Дата и время пока не выбраны";
    };
    async function loadClassOptions(){
      const classId=classSelect.value;
      resetDate();
      studentSelect.replaceChildren(new Option("Загружаем список учащихся…",""));
      providerSelect.replaceChildren(new Option("Загружаем психологов…",""));
      if(!classId){
        studentSelect.replaceChildren(new Option("Сначала выберите класс",""));
        providerSelect.replaceChildren(new Option("Сначала выберите класс",""));
        return;
      }
      try{
        const [studentData,consultationData]=await Promise.all([
          apiRequest("api/students-list.php?class_id="+encodeURIComponent(classId)),
          apiRequest("api/consultations.php?class_id="+encodeURIComponent(classId))
        ]);
        currentStudents=studentData.students||[];
        providers=consultationData.providers||[];
        studentSelect.replaceChildren(new Option("Выберите учащегося",""));
        currentStudents.forEach(student=>studentSelect.add(new Option(student.display_name,String(student.id))));
        providerSelect.replaceChildren(new Option("Выберите психолога",""));
        providers.forEach(provider=>providerSelect.add(new Option(provider.full_name,String(provider.id))));
        if(!providers.length)providerSelect.replaceChildren(new Option("Нет доступных психологов",""));
      }catch(error){
        studentSelect.replaceChildren(new Option("Не удалось загрузить учащихся",""));
        providerSelect.replaceChildren(new Option("Не удалось загрузить психологов",""));
        window.alert("Не удалось загрузить список класса или психологов. Попробуйте ещё раз.");
      }
    }
    classSelect.addEventListener("change",loadClassOptions);
    providerSelect.addEventListener("change",resetDate);

    function openDatePicker(){
      if(!classSelect.value){window.alert("Сначала выберите класс.");classSelect.focus();return;}
      if(!providerSelect.value){window.alert("Сначала выберите психолога.");providerSelect.focus();return;}
      dateOverlay=consultationElement("div","consultation-booking-calendar-overlay");
      const calendarDialog=consultationElement("section","consultation-booking-calendar-dialog");
      calendarDialog.setAttribute("role","dialog");calendarDialog.setAttribute("aria-modal","true");
      const calendarHeader=consultationElement("div","consultation-booking-calendar-title");
      const titleCopy=consultationElement("div","");
      titleCopy.append(consultationElement("small","","ВЫБОР ВРЕМЕНИ"),consultationElement("h3","","Свободные даты"));
      const calendarClose=consultationButton("×",()=>{dateOverlay?.remove();dateOverlay=null;},true);
      calendarClose.className="consultation-booking-close";
      calendarHeader.append(titleCopy,calendarClose);
      const monthHead=consultationElement("div","consultation-booking-month-head");
      const prev=consultationButton("‹",()=>{bookingMonth=new Date(bookingMonth.getFullYear(),bookingMonth.getMonth()-1,1);renderMonth();},true);
      const monthTitle=consultationElement("strong","","");
      const next=consultationButton("›",()=>{bookingMonth=new Date(bookingMonth.getFullYear(),bookingMonth.getMonth()+1,1);renderMonth();},true);
      monthHead.append(prev,monthTitle,next);
      const calendar=consultationElement("div","consultation-booking-calendar");
      const weekdays=consultationElement("div","consultation-booking-weekdays");
      ["Пн","Вт","Ср","Чт","Пт","Сб","Вс"].forEach(x=>weekdays.append(consultationElement("span","",x)));
      const days=consultationElement("div","consultation-booking-days");
      calendar.append(weekdays,days);
      const slotsPanel=consultationElement("div","consultation-booking-slots");
      slotsPanel.append(consultationElement("p","consultation-booking-slots-hint","Выберите дату, чтобы увидеть свободное время."));
      calendarDialog.append(calendarHeader,monthHead,calendar,slotsPanel);
      dateOverlay.append(calendarDialog);
      dateOverlay.addEventListener("click",event=>{if(event.target===dateOverlay)dateOverlay.remove();});
      document.body.append(dateOverlay);
      renderMonth();
      calendarClose.focus();

      async function renderMonth(){
        days.replaceChildren();slotsPanel.replaceChildren();
        slotsPanel.append(consultationElement("p","consultation-booking-slots-hint","Выберите дату, чтобы увидеть свободное время."));
        const monthKey=bookingMonth.getFullYear()+"-"+String(bookingMonth.getMonth()+1).padStart(2,"0");
        monthTitle.textContent=bookingMonth.toLocaleDateString("ru-RU",{month:"long",year:"numeric"});
        try{
          const data=await apiRequest("api/calendar.php?month="+encodeURIComponent(monthKey));
          dayCounts=data.availability||{};
        }catch(error){dayCounts={};}
        const firstDay=new Date(bookingMonth.getFullYear(),bookingMonth.getMonth(),1);
        const offset=(firstDay.getDay()+6)%7;
        for(let n=0;n<offset;n++)days.append(consultationElement("span","consultation-booking-day-empty",""));
        const total=new Date(bookingMonth.getFullYear(),bookingMonth.getMonth()+1,0).getDate();
        const now=new Date(),todayKey=now.getFullYear()+"-"+String(now.getMonth()+1).padStart(2,"0")+"-"+String(now.getDate()).padStart(2,"0");
        for(let day=1;day<=total;day++){
          const key=monthKey+"-"+String(day).padStart(2,"0");
          const count=Number(dayCounts[key]||0);
          const button=consultationButton(String(day),async()=>{
            activeDate=key;
            days.querySelectorAll("button").forEach(node=>node.classList.toggle("is-selected",node.dataset.date===key));
            await loadSlots(key);
          },true);
          button.className="consultation-booking-day";
          button.dataset.date=key;
          button.disabled=key<todayKey;
          if(count>=2)button.classList.add("is-full");
          if(key===selectedDateTime.slice(0,10))button.classList.add("is-selected");
          button.title=button.disabled?(count>=2?"Все места на этот день заняты":"Дата уже прошла"):"Проверить свободное время";
          days.append(button);
        }
      }
      async function loadSlots(day){
        slotsPanel.replaceChildren();
        slotsPanel.append(consultationElement("p","consultation-booking-slots-hint","Проверяем свободные интервалы у школьных психологов…"));
        try{
          // Обновляем дневной счётчик при каждом выборе даты: значение, загруженное
          // при открытии календаря, могло устареть, пока форма оставалась открытой.
          const monthKey=day.slice(0,7);
          const calendarData=await apiRequest("api/calendar.php?month="+encodeURIComponent(monthKey));
          dayCounts=calendarData.availability||{};
          if(Number(dayCounts[day]||0)>=2){
            slotsPanel.replaceChildren(consultationElement("p","consultation-booking-no-slots","На эту дату уже записаны две консультации."));
            if(["student","parent"].includes(subjectType.value))showDigitalPsychologistDialog(subjectType.value,day);
            return;
          }
          const checks=await Promise.all(providers.map(async provider=>{
            const params=new URLSearchParams({availability:"1",class_id:classSelect.value,provider_id:String(provider.id),date:day});
            const data=await apiRequest("api/consultations.php?"+params.toString());
            return {provider,slots:Array.isArray(data.slots)?data.slots:[],dayFull:data.day_full===true};
          }));
          if(checks.some(item=>item.dayFull)){
            slotsPanel.replaceChildren(consultationElement("p","consultation-booking-no-slots","На эту дату уже записаны две консультации."));
            if(["student","parent"].includes(subjectType.value))showDigitalPsychologistDialog(subjectType.value,day);
            return;
          }
          const available=checks.filter(item=>item.slots.length>0);
          if(!available.length){
            slotsPanel.replaceChildren(consultationElement("p","consultation-booking-no-slots","На выбранную дату у школьных психологов свободных интервалов нет."));
            return;
          }
          const selected=available.find(item=>Number(item.provider.id)===Number(providerSelect.value));
          const chosen=selected||available[0];
          slotsPanel.replaceChildren();
          if(!selected){
            providerSelect.value=String(chosen.provider.id);
            slotsPanel.append(consultationElement("p","consultation-booking-slots-hint","У выбранного психолога мест нет. Ниже показано свободное время у специалиста: "+chosen.provider.full_name+"."));
          }
          slotsPanel.append(consultationElement("strong","consultation-booking-slots-title",
            new Date(day+"T12:00:00").toLocaleDateString("ru-RU",{weekday:"long",day:"numeric",month:"long"})+" · свободное время"));
          const slotGrid=consultationElement("div","consultation-booking-slot-grid");
          chosen.slots.forEach(time=>{
            const slot=consultationButton(time,()=>{
              selectedDateTime=day+"T"+time;
              dateButton.textContent=new Date(selectedDateTime).toLocaleString("ru-RU",{day:"numeric",month:"long",year:"numeric",hour:"2-digit",minute:"2-digit"});
              dateHint.textContent="Выбран свободный интервал продолжительностью 30 минут · "+chosen.provider.full_name;
              dateOverlay.remove();dateOverlay=null;
            },true);
            slot.className="consultation-booking-slot";
            slotGrid.append(slot);
          });
          slotsPanel.append(slotGrid);
        }catch(error){
          slotsPanel.replaceChildren(consultationElement("p","consultation-booking-no-slots","Не удалось проверить занятость. Закройте календарь и попробуйте ещё раз."));
        }
      }
    }
  }

  let sociometrySessionCache=[];

  function formatSociometryStartDate(value) {
    if (!value) return "Дата начала не указана";
    const date = new Date(String(value).replace(" ","T"));
    if (Number.isNaN(date.getTime())) return "Начато: " + String(value);
    return "Начато: " + date.toLocaleString("ru-RU",{day:"2-digit",month:"long",year:"numeric",hour:"2-digit",minute:"2-digit"});
  }
  function formatSociometryCompletionDate(value) {
    if (!value) return "Дата завершения не сохранена";
    const date = new Date(String(value).replace(" ","T"));
    if (Number.isNaN(date.getTime())) return "Завершено: " + String(value);
    return "Завершено: " + date.toLocaleString("ru-RU",{day:"2-digit",month:"long",year:"numeric",hour:"2-digit",minute:"2-digit"});
  }
  function renderSociometrySessionOverview(item,isOpen,targetId="sociometrySessionMeta") {
    const target=byId(targetId);
    if(!target)return;
    target.replaceChildren();
    const answered=Math.max(0,Number(item.response_count)||0);
    const total=Math.max(0,Number(item.students_total)||0);
    const percent=total?Math.min(100,Math.round(answered/total*100)):0;
    const makeCard=(icon,label,value,note,kind)=>{
      const card=document.createElement("div");card.className="sociometry-overview-card "+kind;
      const heading=document.createElement("span");heading.className="sociometry-overview-label";heading.textContent=icon+" "+label;
      const main=document.createElement("strong");main.className="sociometry-overview-value";main.textContent=value;
      const caption=document.createElement("small");caption.className="sociometry-overview-note";caption.textContent=note;
      card.append(heading,main,caption);target.append(card);return card;
    };
    makeCard("🟢","Начало",formatSociometryStartDate(item.created_at).replace(/^Начато:\s*/,""),"Дата и время запуска тестирования","is-start");
    makeCard(isOpen?"⏳":"🏁","Завершение",isOpen?"Ещё идёт":formatSociometryCompletionDate(item.closed_at).replace(/^Завершено:\s*/,""),isOpen?"Сбор ответов продолжается":(item.closed_at?"Дата и время закрытия тестирования":"Для старых тестирований дата закрытия не записывалась"),isOpen?"is-pending":"is-end");
    const progress=makeCard("📊","Участие учащихся",answered+" / "+total,percent+"% класса прошли тестирование","is-progress");
    const track=document.createElement("div");track.className="sociometry-overview-track";track.setAttribute("role","progressbar");track.setAttribute("aria-valuemin","0");track.setAttribute("aria-valuemax","100");track.setAttribute("aria-valuenow",String(percent));track.setAttribute("aria-label","Доля учащихся, прошедших тестирование");
    const fill=document.createElement("div");fill.className="sociometry-overview-fill";fill.style.width=percent+"%";track.append(fill);progress.append(track);
  }

  let psyspaceSociometryInsightStack=[];
  let psyspaceCurrentSociometryInsight=null;

  function openSociometryInsightScreen(kind,classId,sessionId,pushHistory=true){
    const screen=byId("sociometryInsightScreen");
    const target=byId("sociometryResults");
    if(pushHistory){
      psyspaceSociometryInsightStack.push(psyspaceCurrentSociometryInsight
        ? {...psyspaceCurrentSociometryInsight}
        : {kind:"session",classId:Number(classId),sessionId:Number(sessionId)});
    }
    psyspaceCurrentSociometryInsight={kind,classId:Number(classId),sessionId:Number(sessionId)};
    const previous=psyspaceSociometryInsightStack[psyspaceSociometryInsightStack.length-1];
    byId("backFromSociometryInsight").textContent="← "+(previous?.kind==="analysis"?"Социометрический анализ":previous?.kind==="results"?"Результаты тестирования":"Карточка тестирования");
    byId("diagnosticsClassesDropdown").hidden=true;
    screen.hidden=false;
    target.hidden=false;
    const isAnalysis=kind==="analysis";
    const insightHead=screen.querySelector(".panel-head");
    if(insightHead)insightHead.hidden=true;
    byId("sociometryInsightTitle").textContent=isAnalysis?"Социометрический анализ":"Результаты тестирования";
    const parentContext=psyspaceSociometryInsightReturnContext;
    const methodContext=parentContext?.methodTitle||"Социометрия";
    byId("sociometryInsightContext").textContent=isAnalysis?"Анализ · "+methodContext:"Результаты · "+methodContext;
    byId("sociometryInsightDescription").textContent=isAnalysis
      ?"Взаимные выборы, социальные связи и положение учащихся в группе."
      :"Ответы учащихся, участие в тестировании и сводка выборов.";
    const selected=psyspaceClasses.find(item=>Number(item.id)===Number(classId));
    const className=selected?selected.name:"Класс";
    renderBreadcrumb([
      {label:"Рабочее пространство",page:"home"},
      {label:"Психодиагностика",page:"diagnostics"},
      {label:"Результаты тестирований"},
      {label:className},
      {label:parentContext?.frontTitle||"Социометрия"},
      {label:isAnalysis?"Социометрический анализ":"Результаты"}
    ]);
    scrollToPageTop();
  }

  function returnFromSociometryInsight(){
    const previous=psyspaceSociometryInsightStack.pop();
    const screen=byId("sociometryInsightScreen");
    if(!previous)return;
    if(previous.kind==="session" && psyspaceSociometryInsightReturnContext){
      const parent=psyspaceSociometryInsightReturnContext;
      psyspaceSociometryInsightReturnContext=null;
      psyspaceCurrentSociometryInsight=null;
      psyspaceSociometryInsightStack=[];
      screen.hidden=true;
      byId("sociometryResults").hidden=true;
      byId("diagnosticsClassesDropdown").hidden=false;
      byId("diagnosticsClassFolder").hidden=true;
      byId("sociometryFolder").hidden=true;
      byId("frontTestFolder").hidden=false;
      byId("frontTestSessions").hidden=true;
      byId("frontTestDetail").hidden=false;
      savePsyspaceRoute({page:"diagnostics",view:"front-test-folder",classId:parent.classId});
      renderBreadcrumb([
        {label:"Рабочее пространство",page:"home"},
        {label:"Психодиагностика",page:"diagnostics"},
        {label:"Результаты тестирований"},
        {label:psyspaceClasses.find(item=>Number(item.id)===parent.classId)?.name||"Класс"},
        {label:"Фронтальное тестирование"},
        {label:parent.frontTitle}
      ]);
      scrollToPageTop();
      return;
    }
    if(previous.kind==="session"){
      psyspaceCurrentSociometryInsight=null;
      screen.hidden=true;
      byId("sociometryResults").hidden=true;
      byId("diagnosticsClassesDropdown").hidden=false;
      byId("diagnosticsClassFolder").hidden=true;
      byId("sociometryFolder").hidden=false;
      byId("sociometrySessions").hidden=true;
      byId("sociometrySessionDetail").hidden=false;
      savePsyspaceRoute({page:"diagnostics",view:"diagnostics-method-folder",classId:previous.classId});
      renderBreadcrumb([
        {label:"Рабочее пространство",page:"home"},
        {label:"Психодиагностика",page:"diagnostics"},
        {label:"Результаты тестирований"},
        {label:psyspaceClasses.find(item=>Number(item.id)===previous.classId)?.name||"Класс"},
        {label:"Социометрия"},
        {label:"Карточка тестирования"}
      ]);
      scrollToPageTop();
      return;
    }
    const label=previous.kind==="analysis"?"Социометрический анализ":"Результаты тестирования";
    byId("backFromSociometryInsight").textContent="← "+label;
    if(previous.kind==="analysis")loadSociometryAnalysis(previous.classId,previous.sessionId,false);
    else loadSociometryResults(previous.classId,previous.sessionId,false);
  }

  byId("backFromSociometryInsight").addEventListener("click",returnFromSociometryInsight);

  function openSociometrySessionDetail(classId,item) {
    psyspaceSociometryInsightReturnContext=null;
    psyspaceSociometryInsightStack=[];
    psyspaceCurrentSociometryInsight=null;
    const list=byId("sociometrySessions"),detail=byId("sociometrySessionDetail");
    const actions=byId("sociometrySessionActions"),results=byId("sociometryResults");
    const isOpen=item.status==="open";
    const canManage=hasPermission("diagnostics.manage") && psyspaceCurrentUser?.role!=="class_teacher";
    list.hidden=true;detail.hidden=false;results.hidden=true;results.replaceChildren();
    psyspaceSetFolderBackLabel("backFromDiagnosticsSociometry","← Все тестирования");psyspaceSetDetailBackbarHidden("sociometrySessionDetail",true);
    const selectedClass=psyspaceClasses.find(entry=>Number(entry.id)===Number(classId));
    const classLabel=selectedClass?.name||"Класс";
    byId("sociometrySessionTitle").textContent=(item.title||"Социометрия")+" · "+classLabel;
    byId("sociometrySessionStatus").textContent=isOpen?"● Тестирование в работе":"✓ Тестирование завершено";
    byId("sociometrySessionStatus").className="muted-tag "+(isOpen?"sociometry-status-active":"sociometry-status-complete");
    renderSociometrySessionOverview(item,isOpen);
    scrollToPageTop();
    actions.replaceChildren();
    actions.className="sociometry-actions-layout";
    const groups={};
    const getGroup=(key,title,subtitle)=>{
      if(groups[key])return groups[key];
      const section=document.createElement("section");section.className="sociometry-action-group";
      const head=document.createElement("div");head.className="sociometry-action-group-head";
      const heading=document.createElement("h4");heading.textContent=title;
      const note=document.createElement("p");note.textContent=subtitle;
      head.append(heading,note);
      const grid=document.createElement("div");grid.className="sociometry-action-grid";
      section.append(head,grid);actions.append(section);groups[key]=grid;return grid;
    };
    const addAction=(groupKey,groupTitle,groupSubtitle,icon,label,description,handler,kind="")=>{
      const grid=getGroup(groupKey,groupTitle,groupSubtitle);
      const button=document.createElement("button");button.type="button";
      button.className="sociometry-action-card"+(kind==="danger"?" is-danger":"");
      const symbol=document.createElement("span");symbol.className="sociometry-action-icon";symbol.textContent=icon;
      const copy=document.createElement("span");copy.className="sociometry-action-copy";
      const title=document.createElement("strong");title.textContent=label;
      const detail=document.createElement("small");detail.textContent=description;
      copy.append(title,detail);
      const arrow=document.createElement("span");arrow.className="sociometry-action-arrow";arrow.textContent="›";
      button.append(symbol,copy,arrow);button.addEventListener("click",handler);grid.append(button);return button;
    };
    if(!isOpen || canManage || psyspaceCurrentUser?.role==="class_teacher"){
      addAction("insights","Результаты и анализ","Изучение ответов и социальная картина класса","📋","Посмотреть результаты","Ответы учащихся и индивидуальные данные",()=>loadSociometryResults(classId,Number(item.id),true));
    }
    if(isOpen && canManage){
      addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","🔢","PIN-коды учеников","Просмотр основных PIN-кодов учащихся",()=>openSociometryPins(classId,Number(item.id),item.title));
      if(item.public_token && Number(item.connections_open)===1){
        addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","🛟","Резервные PIN-коды","Отдельный служебный список для восстановления незавершённых попыток",()=>openSociometryRecoveryPins(classId,Number(item.id),item.title));
        addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","▦","Показать QR-код","Открыть QR-код для подключения к тестированию",()=>{
          const link=new URL("sociometry.html",location.href);link.searchParams.set("token",item.public_token);
          openSociometryQr(link.href,item.title,Number(item.id),classId);
        });
      }else if(item.public_token){
        addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","🛟","Резервные PIN-коды","Отдельный служебный список для восстановления незавершённых попыток",()=>openSociometryRecoveryPins(classId,Number(item.id),item.title));
        addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","↻","Снова открыть QR-код","Возобновить приём ответов по ссылке",async()=>{
          try{
            await apiRequest("api/sociometry-admin.php",{method:"PATCH",body:JSON.stringify({session_id:Number(item.id),action:"open_connections"})});
            const link=new URL("sociometry.html",location.href);link.searchParams.set("token",item.public_token);
            await loadSociometryFolder();setDiagnosticsMethodFolderView(true);openSociometryQr(link.href,item.title,Number(item.id),classId);
          }catch(e){alert("Не удалось снова открыть подключение. Возможно, срок тестирования истёк.");}
        });
      }
      addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","✓","Завершить тестирование","Закрыть сбор ответов и зафиксировать результаты",async()=>{
        if(!confirm("Завершить сбор ответов? После этого ссылка перестанет принимать ответы."))return;
        try{await apiRequest("api/sociometry-admin.php",{method:"PATCH",body:JSON.stringify({session_id:Number(item.id)})});await loadSociometryFolder();setDiagnosticsMethodFolderView(true);}
        catch(e){alert("Не удалось завершить тестирование.");}
      },"danger");
    }
    if(psyspaceCurrentUser?.role==="admin"){
      addAction("delete","Безвозвратное удаление","Удаление карточки, ответов и всех связанных результатов","🗑","Удалить тестирование безвозвратно","Удалить это тестирование из истории без возможности восстановления",()=>deleteDiagnosticSession("sociometry",Number(item.id),item.title,async()=>{await loadSociometryFolder();setDiagnosticsMethodFolderView(true);}),"danger");
    }
  }

  async function loadSociometryFolder() {
    const classId=Number(byId("sociometryClass").value);
    const classItem=psyspaceClasses.find(item=>Number(item.id)===classId);
    const folder=byId("sociometryFolder"),results=byId("sociometryResults");
    results.hidden=true;results.replaceChildren();
    byId("sociometrySessionDetail").hidden=true;byId("sociometrySessions").hidden=false;
    if(!classId||!classItem){folder.hidden=true;return;}
    folder.hidden=true;
    setStatus("sociometryStatus","Загружаем тестирования класса…");
    try{
      const data=await apiRequest("api/sociometry-admin.php?class_id="+encodeURIComponent(classId));
      const wrap=byId("sociometrySessions");wrap.replaceChildren();
      const sessions=data.sessions||[];
      sociometrySessionCache=sessions;
      const active=sessions.filter(item=>item.status==="open").sort((a,b)=>new Date(b.created_at)-new Date(a.created_at));
      const completed=sessions.filter(item=>item.status!=="open").sort((a,b)=>new Date(b.created_at)-new Date(a.created_at));
      const makeSection=(title,items,isActive)=>{
        const section=document.createElement("section");section.className="sociometry-session-group"+(isActive?" active":" completed");
        const heading=document.createElement("h4");heading.className="sociometry-session-group-title";heading.textContent=title+" · "+items.length;section.append(heading);
        if(!items.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent=isActive?"Сейчас нет тестирований в работе.":"Завершённых тестирований пока нет.";section.append(empty);}
        items.forEach(item=>{
          const cardWrap=document.createElement("div");cardWrap.className="sociometry-session-card-wrap";
          const card=document.createElement("button");card.type="button";card.className="sociometry-session-card"+(isActive?" is-active":" is-completed");
          card.addEventListener("click",()=>openSociometrySessionDetail(classId,item));
          const top=document.createElement("span");top.className="sociometry-session-card-top";
          const method=document.createElement("small");method.className="sociometry-method-label";method.textContent="📊 Социометрия";
          const status=document.createElement("small");status.className="sociometry-session-state";status.textContent=isActive?"● В РАБОТЕ":"✓ ЗАВЕРШЕНО";top.append(method,status);
          const name=document.createElement("strong");name.className="sociometry-session-name";name.textContent=item.title||"Тестирование";
          const meta=document.createElement("span");meta.className="sociometry-session-card-meta";
          const dates=document.createElement("span");dates.className="sociometry-session-dates";
          const date=document.createElement("span");date.className="sociometry-session-date";date.textContent=formatSociometryStartDate(item.created_at);dates.append(date);
          if(!isActive){const completedDate=document.createElement("span");completedDate.className="sociometry-session-completed-date";completedDate.textContent=formatSociometryCompletionDate(item.closed_at);dates.append(completedDate);}
          const answered=Math.max(0,Number(item.response_count)||0),total=Math.max(0,Number(item.students_total)||0);
          const progress=document.createElement("span");progress.className="sociometry-session-progress-badge";
          const percent=total?Math.min(100,answered/total*100):0;progress.style.setProperty("--progress",percent+"%");
          progress.setAttribute("role","img");progress.setAttribute("aria-label","Ответили: "+answered+" из "+total+" учащихся");
          const progressInner=document.createElement("span");progressInner.className="sociometry-session-progress-badge-inner";progressInner.textContent=answered+"/"+total;progress.append(progressInner);
          meta.append(dates,progress);
          const arrow=document.createElement("span");arrow.className="sociometry-session-arrow";arrow.textContent="Открыть тестирование →";
          card.append(top,name,meta,arrow);
          cardWrap.append(card);
          section.append(cardWrap);
        });
        wrap.append(section);
      };
      makeSection("Активные тестирования",active,true);
      makeSection("Завершённые тестирования",completed,false);
      setStatus("sociometryStatus",psyspaceCurrentUser?.role==="class_teacher"
        ?"Здесь отображаются активные и завершённые тестирования вашего класса. В активных доступен только просмотр хода прохождения; результаты и анализ — после завершения."
        :"Активные тестирования расположены сверху, завершённые — ниже. Откройте карточку, чтобы перейти к результатам и инструментам тестирования.");
    }catch(error){setStatus("sociometryStatus","Не удалось открыть папку класса. Проверьте разрешения и наличие миграции БД.");}
  }

  async function copySociometryLink(classId, sessionId) {
    if (!confirm("Выпустить новую ссылку? Старая ссылка и текущие подключения перестанут работать. Уже отправленные ответы сохранятся, а подключение класса начнётся заново.")) return;
    try {
      const data = await apiRequest("api/sociometry-admin.php", {
        method:"PATCH",
        body:JSON.stringify({session_id:sessionId,action:"rotate_token"})
      });
      const link = new URL("sociometry.html",location.href);
      link.searchParams.set("token",data.token);
      try {
        await navigator.clipboard.writeText(link.href);
        alert("Новая ссылка скопирована. Предыдущая ссылка больше не действует.");
      } catch (clipboardError) {
        prompt("Скопируйте новую ссылку для учеников. Предыдущая ссылка больше не действует:",link.href);
      }
    } catch (error) {
      alert(error.message === "session_unavailable"
        ? "Тестирование закрыто или срок его действия истёк."
        : "Не удалось выпустить новую ссылку. Проверьте разрешения и повторите попытку.");
    }
  }

  let psyspaceSociometryResultsOpenPath=[];
  let psyspaceSociometryAnalysisOpenFolder="";
  let psyspaceSociometryChangeWatchController=null;
  let psyspaceSociometryChangeWatchKey="";
  function startSociometryChangeWatch(kind,classId,sessionId,knownFingerprint){
    const key=kind+":"+Number(classId)+":"+Number(sessionId);
    if(psyspaceSociometryChangeWatchController)psyspaceSociometryChangeWatchController.abort();
    psyspaceSociometryChangeWatchController=null;
    psyspaceSociometryChangeWatchKey=key;
    const controller=new AbortController();psyspaceSociometryChangeWatchController=controller;
    let lastFingerprint=String(knownFingerprint||"");
    const watch=async()=>{
      while(!controller.signal.aborted&&psyspaceSociometryChangeWatchKey===key){
        const current=psyspaceCurrentSociometryInsight,screen=byId("sociometryInsightScreen");
        if(!screen||screen.hidden||!current||current.kind!==kind||Number(current.classId)!==Number(classId)||Number(current.sessionId)!==Number(sessionId))break;
        try{
          const url="api/sociometry-admin.php?class_id="+encodeURIComponent(classId)+"&session_id="+encodeURIComponent(sessionId)+"&action=wait_for_response&known_fingerprint="+encodeURIComponent(lastFingerprint);
          const response=await fetch(url,{method:"GET",credentials:"same-origin",cache:"no-store",headers:{"Accept":"application/json"},signal:controller.signal});
          const data=await response.json();
          if(!response.ok||!data.ok)break;
          lastFingerprint=String(data.fingerprint||lastFingerprint);
          if(data.changed){
            if(kind==="results")await loadSociometryResults(classId,sessionId,false,psyspaceSociometryResultsOpenPath.slice());
            else await loadSociometryAnalysis(classId,sessionId,false,psyspaceSociometryAnalysisOpenFolder);
            return;
          }
          // Наблюдение продолжается и после закрытия сессии: администратор
          // может исправить или удалить ответы уже после завершения тестирования.
        }catch(error){
          if(error?.name!=="AbortError")console.warn("Не удалось дождаться нового ответа социометрии:",error);
          break;
        }
      }
      if(psyspaceSociometryChangeWatchController===controller)psyspaceSociometryChangeWatchController=null;
    };
    watch();
  }

  async function loadSociometryResults(classId, sessionId, pushHistory=true, restorePath=[]) {
    openSociometryInsightScreen("results",classId,sessionId,pushHistory);
    const target=byId("sociometryResults");
    target.hidden=false;
    target.replaceChildren();
    try {
      const data=await apiRequest("api/sociometry-admin.php?class_id="+encodeURIComponent(classId)+"&session_id="+encodeURIComponent(sessionId));
      const conclusionResponse=await apiRequest("api/sociometry-conclusion.php?class_id="+encodeURIComponent(classId)+"&session_id="+encodeURIComponent(sessionId));
      let conclusion=conclusionResponse.conclusion||null;
      let conclusionContentNode=null;
      const labels={
        seat_positive:"Хотел бы сидеть за одной партой",
        seat_negative:"Не хотел бы сидеть за одной партой",
        birthday_positive:"Позвал бы на день рождения",
        birthday_negative:"Не позвал бы на день рождения"
      };
      const roster=Array.isArray(data.class_students)?data.class_students:[];
      const responses=Array.isArray(data.responses)?data.responses:[];
      const responded=roster.filter(student=>student.responded===1||student.responded==="1").length;
      const total=Number(data.students_total)||roster.length;
      const makeFolder=(icon,title,description,count,unit,handler)=>{
        const card=document.createElement("button");
        card.type="button";
        card.className="sociometry-results-folder-card";
        card.setAttribute("aria-label","Открыть раздел: "+title);
        const top=document.createElement("span");top.className="sociometry-results-folder-top";
        const symbol=document.createElement("span");symbol.className="sociometry-results-folder-icon";symbol.textContent=icon;
        const arrow=document.createElement("span");arrow.className="sociometry-results-folder-arrow";arrow.textContent="↗";
        top.append(symbol,arrow);
        const name=document.createElement("strong");name.textContent=title;
        const note=document.createElement("span");note.className="sociometry-results-folder-description";note.textContent=description;
        const meta=document.createElement("span");meta.className="sociometry-results-folder-count";meta.textContent=count+" "+unit;
        card.append(top,name,note,meta);
        card.addEventListener("click",handler);
        return card;
      };
      // One adaptive back button for all nested result folders. The global
      // breadcrumb remains the first navigation level; this history is strictly
      // one-step-at-a-time and never creates additional navigation bars.
      const sectionHistory=[];
      let currentSection=null;
      const returnOneSection=()=>{
        const previous=sectionHistory.pop();
        if(!previous)return;
        psyspaceSociometryResultsOpenPath.pop();
        currentSection=previous;
        previous.render();
      };
      const openSection=(title,description,render)=>{
        if(currentSection)sectionHistory.push(currentSection);
        psyspaceSociometryResultsOpenPath.push(title);
        currentSection={title,render:()=>renderSection(title,description,render)};
        renderSection(title,description,render);
      };
      const renderSection=(title,description,render)=>{
        target.replaceChildren();
        const page=document.createElement("section");page.className="sociometry-result-section-screen";
        const backbar=document.createElement("div");backbar.className="folder-backbar";
        const back=document.createElement("button");back.type="button";back.className="secondary-btn";
        back.textContent="← "+(sectionHistory[sectionHistory.length-1]?.title||"Все разделы результатов");
        back.addEventListener("click",returnOneSection);
        const context=document.createElement("span");context.className="folder-context";context.textContent="Результаты тестирования · "+title;
        backbar.append(back,context);
        const heading=document.createElement("div");heading.className="sociometry-result-section-heading";
        const h=document.createElement("h3");h.textContent=title;
        const p=document.createElement("p");p.textContent=description;
        heading.append(h,p);
        const body=document.createElement("div");body.className="sociometry-result-section-content";
        page.append(backbar,heading,body);
        target.append(page);
        render(body);
        scrollToPageTop();
      };
      const renderConclusionSection=content=>{
        conclusionContentNode=content;
        content.replaceChildren();
        const panel=document.createElement("section");panel.className="socio-conclusion-panel";
        const status=document.createElement("div");
        status.className="socio-conclusion-status "+(conclusion?"is-ready":"is-empty");
        const statusIcon=document.createElement("span");statusIcon.className="socio-conclusion-status-icon";statusIcon.textContent=conclusion?"✓":"✧";
        statusIcon.setAttribute("aria-hidden","true");
        const statusCopy=document.createElement("div");statusCopy.className="socio-conclusion-status-copy";
        const statusTitle=document.createElement("strong");
        const statusText=document.createElement("p");
        if(conclusion){
          statusTitle.textContent="Заключение подготовлено";
          statusText.textContent="Психолого-педагогическая служба добавила заключение по результатам этого тестирования.";
        }else{
          statusTitle.textContent="Заключение пока не подготовлено";
          statusText.textContent="Психолого-педагогическая служба ещё не подготовила заключение по этому тестированию. Когда специалист добавит текст, он появится здесь и станет доступен всем пользователям, которым разрешён просмотр результатов.";
        }
        statusCopy.append(statusTitle,statusText);status.append(statusIcon,statusCopy);panel.append(status);
        if(conclusion){
          const textBlock=document.createElement("div");textBlock.className="socio-conclusion-text";
          textBlock.textContent=String(conclusion.content||"");panel.append(textBlock);
        }
        const actions=document.createElement("div");actions.className="socio-conclusion-actions";
        const role=String(psyspaceCurrentUser?.role||"");
        const canCreate=!conclusion&&["admin","psychologist"].includes(role);
        const canAdmin=role==="admin";
        if(canCreate){
          const add=document.createElement("button");add.type="button";add.className="socio-conclusion-action is-primary";
          add.innerHTML="<span aria-hidden=\"true\">＋</span><span>Добавить заключение</span>";
          add.addEventListener("click",()=>openConclusionEditor(false));actions.append(add);
        }
        if(conclusion&&canAdmin){
          const edit=document.createElement("button");edit.type="button";edit.className="socio-conclusion-action is-primary";
          edit.textContent="✎ Изменить заключение";edit.addEventListener("click",()=>openConclusionEditor(true));
          const remove=document.createElement("button");remove.type="button";remove.className="socio-conclusion-action is-danger";
          remove.textContent="⌫ Удалить заключение";remove.addEventListener("click",async()=>{
            if(!confirm("Удалить заключение по этому тестированию? Это действие нельзя отменить."))return;
            remove.disabled=true;
            try{
              await apiRequest("api/sociometry-conclusion.php",{method:"DELETE",body:JSON.stringify({class_id:Number(classId),session_id:Number(sessionId)})});
              conclusion=null;renderConclusionSection(conclusionContentNode);
            }catch(error){alert(error?.message==="forbidden"?"Недостаточно прав для удаления заключения.":"Не удалось удалить заключение. Попробуйте ещё раз.");remove.disabled=false;}
          });
          actions.append(edit,remove);
        }
        if(actions.childElementCount)panel.append(actions);
        content.append(panel);
      };
      const openConclusionEditor=isEditing=>{
        const overlay=document.createElement("div");overlay.className="socio-conclusion-modal-overlay";
        const dialog=document.createElement("section");dialog.className="socio-conclusion-dialog";
        dialog.setAttribute("role","dialog");dialog.setAttribute("aria-modal","true");dialog.setAttribute("aria-labelledby","socioConclusionDialogTitle");
        const head=document.createElement("div");head.className="socio-conclusion-dialog-head";
        const copy=document.createElement("div");const title=document.createElement("h3");title.id="socioConclusionDialogTitle";
        title.textContent=isEditing?"Изменение заключения":"Новое заключение";
        const intro=document.createElement("p");intro.textContent="Введите текст заключения психолого-педагогической службы. После сохранения его смогут прочитать все пользователи с доступом к результатам.";
        copy.append(title,intro);
        const closeButton=document.createElement("button");closeButton.type="button";closeButton.className="socio-conclusion-dialog-close";closeButton.textContent="×";closeButton.setAttribute("aria-label","Закрыть окно");
        head.append(copy,closeButton);
        const textarea=document.createElement("textarea");textarea.maxLength=30000;textarea.required=true;
        textarea.placeholder="Введите заключение по результатам тестирования…";textarea.value=isEditing?String(conclusion?.content||""):"";
        const note=document.createElement("p");note.className="socio-conclusion-dialog-note";note.textContent="До 30 000 символов. Текст сохраняется как обычный текст с сохранением абзацев.";
        const error=document.createElement("p");error.className="socio-conclusion-dialog-error";error.setAttribute("aria-live","polite");
        const footer=document.createElement("div");footer.className="socio-conclusion-dialog-footer";
        const cancel=document.createElement("button");cancel.type="button";cancel.className="socio-conclusion-action";cancel.textContent="Отмена";
        const save=document.createElement("button");save.type="button";save.className="socio-conclusion-action is-primary";save.textContent="Сохранить заключение";
        footer.append(cancel,save);dialog.append(head,textarea,note,error,footer);overlay.append(dialog);document.body.append(overlay);
        const close=()=>{overlay.remove();document.removeEventListener("keydown",onKeyDown);};
        const onKeyDown=event=>{if(event.key==="Escape"){event.preventDefault();close();}};
        closeButton.addEventListener("click",close);cancel.addEventListener("click",close);
        overlay.addEventListener("click",event=>{if(event.target===overlay)close();});
        document.addEventListener("keydown",onKeyDown);
        textarea.focus();
        save.addEventListener("click",async()=>{
          const content=textarea.value.trim();
          if(!content){error.textContent="Введите текст заключения перед сохранением.";textarea.focus();return;}
          save.disabled=true;cancel.disabled=true;closeButton.disabled=true;error.textContent="Сохраняем заключение…";
          try{
            const result=await apiRequest("api/sociometry-conclusion.php",{method:isEditing?"PUT":"POST",body:JSON.stringify({class_id:Number(classId),session_id:Number(sessionId),content})});
            conclusion=result.conclusion||null;close();renderConclusionSection(conclusionContentNode);
          }catch(requestError){
            const code=requestError?.message||"";
            error.textContent=code==="already_exists"?"Заключение уже добавлено. Обновите результаты и откройте его для просмотра.":code==="forbidden"?"У вашей учётной записи нет права на это действие.":"Не удалось сохранить заключение. Проверьте соединение и попробуйте ещё раз.";
            save.disabled=false;cancel.disabled=false;closeButton.disabled=false;
          }
        });
      };
      const renderLanding=()=>{
        psyspaceSociometryResultsOpenPath=[];
        currentSection={title:"Результаты тестирования",render:renderLanding};
        target.replaceChildren();
        const grid=document.createElement("div");grid.className="sociometry-results-folder-grid";
        const conclusionFolder=makeFolder("🧠","Заключение психолого-педагогической службы","Профессиональное заключение по результатам этого тестирования",conclusion?"Подготовлено":"Ожидает",conclusion?"службой":"заключения",()=>openSection("Заключение психолого-педагогической службы","Профессиональное заключение по результатам выбранного тестирования.",renderConclusionSection));
        conclusionFolder.classList.add("socio-conclusion-folder-card");
        grid.append(
          conclusionFolder,
          makeFolder("📋","Участие класса","Список учащихся и отметки о прохождении",responded,"из "+total,body=>{
            openSection("Участие класса","Кто уже отправил ответы, а кто ещё не прошёл тестирование.",content=>{
              const stat=document.createElement("div");stat.className="sociometry-result-stat";
              const value=document.createElement("strong");value.textContent=responded+" / "+total;
              const caption=document.createElement("span");caption.textContent="Учащихся завершили тестирование";
              stat.append(value,caption);content.append(stat);
              const list=document.createElement("div");list.className="sociometry-result-roster";
              if(!roster.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Список учащихся для этого класса не найден.";list.append(empty);}
              roster.forEach(student=>{
                const row=document.createElement("div");row.className="sociometry-result-roster-row";
                const person=document.createElement("div");person.className="sociometry-result-roster-person";
                const genderRaw=String(student.gender||"").trim().toUpperCase().replace(/Ё/g,"Е");
                const genderClass=(["Ж","ЖЕН","ЖЕНСКИЙ","F","FEMALE","GIRL"].includes(genderRaw)||genderRaw.startsWith("ЖЕН"))?"girl":(["М","МУЖ","МУЖСКИЙ","M","MALE","BOY"].includes(genderRaw)||genderRaw.startsWith("МУЖ"))?"boy":"unknown";
                const avatar=document.createElement("span");avatar.className="sociometry-result-roster-avatar"+(genderClass==="boy"?" is-boy":genderClass==="girl"?" is-girl":"");
                avatar.textContent=genderClass==="boy"?"💁‍♂️":genderClass==="girl"?"💁‍♀️":"";avatar.hidden=genderClass==="unknown";avatar.setAttribute("aria-hidden","true");
                const name=document.createElement("strong");name.textContent=String(student.display_name||"Ученик");
                person.append(avatar,name);
                const state=document.createElement("span");const done=student.responded===1||student.responded==="1";
                state.className="sociometry-result-response-state "+(done?"is-done":"is-waiting");
                const stateIcon=document.createElement("span");stateIcon.className="sociometry-result-response-state-icon";stateIcon.textContent=done?"✅":"❌";stateIcon.setAttribute("aria-hidden","true");
                const stateText=document.createElement("span");stateText.textContent=done?"Пройдено":"Ожидает прохождения";
                state.append(stateIcon,stateText);state.setAttribute("aria-label",done?"Тестирование пройдено":"Ожидает прохождения тестирования");
                row.append(person,state);list.append(row);
              });
              content.append(list);
            });
          }),
          makeFolder("📊","Сводка выборов","Четыре отдельных рейтинга по вопросам социометрии",4,"вопроса",()=>{
            openSection("Сводка выборов","Выберите вопрос, чтобы посмотреть рейтинг учащихся по количеству полученных выборов.",content=>{
              const questionGrid=document.createElement("div");questionGrid.className="sociometry-results-folder-grid";
              const questionMeta={
                seat_positive:{icon:"🪑",positive:true,description:"Кто чаще всего получает положительные выборы для совместной посадки"},
                seat_negative:{icon:"🚫",positive:false,description:"Кого чаще всего не выбирают для совместной посадки"},
                birthday_positive:{icon:"🎂",positive:true,description:"Кого чаще всего хотели бы пригласить на день рождения"},
                birthday_negative:{icon:"💔",positive:false,description:"Кого чаще всего не хотели бы приглашать на день рождения"}
              };
              Object.keys(labels).forEach(key=>{
                const meta=questionMeta[key]||{icon:"📊",positive:key.endsWith("_positive"),description:"Количество полученных выборов по вопросу"};
                const summaryItems=(data.summary&&data.summary[key])||[];
                const countsByStudent=new Map(summaryItems.map(item=>[Number(item.student_id),Number(item.count)||0]));
                const items=roster.map(student=>({student_id:Number(student.id),name:String(student.display_name||"Ученик"),gender:student.gender,count:countsByStudent.get(Number(student.id))||0}));
                questionGrid.append(makeFolder(meta.icon,labels[key],meta.description,items.length,"учащ.",()=>{
                  openSection(labels[key],meta.positive
                    ?"Положительные выборы: сверху учащиеся, получившие больше всего выборов. По мере уменьшения количества цвет плавно меняется с зелёного на красный."
                    :"Отрицательные выборы: сверху учащиеся, получившие больше всего отрицательных выборов. По мере уменьшения количества цвет плавно меняется с красного на зелёный.",list=>{
                    const sorted=items.slice().sort((a,b)=>(Number(b.count)||0)-(Number(a.count)||0)||String(a.name||"").localeCompare(String(b.name||""),"ru"));
                    if(!sorted.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Пока нет выборов по этому вопросу.";list.append(empty);return;}
                    const range=Math.max(1,sorted.length-1);
                    sorted.forEach((item,index)=>{
                      const progress=index/range;
                      const hue=meta.positive?Math.round(125-progress*120):Math.round(5+progress*120);
                      const row=document.createElement("div");row.className="sociometry-result-summary-row";
                      row.style.background="hsl("+hue+" 58% 94%)";
                      row.style.border="1px solid hsl("+hue+" 38% 84%)";
                      const name=document.createElement("span");name.className="student-name-with-gender";name.append(createStudentGenderIcon(item.gender),document.createTextNode(String(item.name||"Ученик")));
                      const count=document.createElement("strong");count.textContent=String(Number(item.count)||0);
                      count.style.background="hsl("+hue+" 52% 86%)";
                      count.style.color="hsl("+hue+" 48% 27%)";
                      row.append(name,count);list.append(row);
                    });
                  });
                }));
              });
              content.append(questionGrid);
            });
          }),
          makeFolder("📝","Индивидуальные ответы","Ответы каждого участника по всем вопросам",responses.length,"участников",()=>{
            openSection("Индивидуальные ответы","Персональные ответы учащихся в рамках выбранного тестирования.",content=>{
              if(!responses.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Ответов пока нет.";content.append(empty);return;}
              const list=document.createElement("div");list.className="sociometry-result-individual-list";
              const questionMeta={
                seat_positive:{icon:"🪑",tone:"positive"},
                seat_negative:{icon:"🚫",tone:"negative"},
                birthday_positive:{icon:"🎂",tone:"positive"},
                birthday_negative:{icon:"💔",tone:"negative"}
              };
              const rosterByStudentId=new Map(roster.map(student=>[Number(student.id),student]));
              responses.forEach((response,index)=>{
                const answers=response.answers||{};
                const student=rosterByStudentId.get(Number(response.student_id));
                const genderRaw=String(student?.gender||response.gender||"").trim().toUpperCase().replace(/Ё/g,"Е");
                const genderClass=(["Ж","ЖЕН","ЖЕНСКИЙ","F","FEMALE","GIRL"].includes(genderRaw)||genderRaw.startsWith("ЖЕН"))?"girl":(["М","МУЖ","МУЖСКИЙ","M","MALE","BOY"].includes(genderRaw)||genderRaw.startsWith("МУЖ"))?"boy":"unknown";
                const selectedCount=Object.keys(labels).reduce((sum,key)=>{
                  const choices=Array.isArray(answers[key])?answers[key]:[];
                  return sum+choices.length;
                },0);
                const card=document.createElement("details");card.className="sociometry-result-individual-card";
                const summary=document.createElement("summary");summary.className="sociometry-result-individual-summary";
                const icon=document.createElement("span");icon.className="sociometry-result-student-icon"+(genderClass==="boy"?" is-boy":genderClass==="girl"?" is-girl":"");icon.textContent=genderClass==="boy"?"💁‍♂️":genderClass==="girl"?"💁‍♀️":"";icon.hidden=genderClass==="unknown";icon.setAttribute("aria-hidden","true");
                const copy=document.createElement("span");copy.className="sociometry-result-student-copy";
                const name=document.createElement("strong");name.textContent=String(response.display_name||"Ученик");
                const hint=document.createElement("small");hint.textContent="Индивидуальные ответы · нажмите, чтобы раскрыть";
                copy.append(name,hint);
                const count=document.createElement("span");count.className="sociometry-result-student-count";
                count.textContent=selectedCount+" "+(selectedCount===1?"выбор":selectedCount>=2&&selectedCount<=4?"выбора":"выборов");
                const chevron=document.createElement("span");chevron.className="sociometry-result-individual-chevron";chevron.textContent="⌄";chevron.setAttribute("aria-hidden","true");
                summary.append(icon,copy,count,chevron);card.append(summary);
                const body=document.createElement("div");body.className="sociometry-result-individual-body";
                Object.keys(labels).forEach((key,questionIndex)=>{
                  const question=document.createElement("section");question.className="sociometry-result-individual-question";
                  const questionHead=document.createElement("div");questionHead.className="sociometry-result-individual-question-head";
                  const questionIcon=document.createElement("span");questionIcon.className="sociometry-result-individual-question-icon";questionIcon.textContent=questionMeta[key]?.icon||"💬";questionIcon.setAttribute("aria-hidden","true");
                  const label=document.createElement("strong");label.className="sociometry-result-individual-question-title";label.textContent=(questionIndex+1)+". "+labels[key];
                  questionHead.append(questionIcon,label);
                  const choicesWrap=document.createElement("div");choicesWrap.className="sociometry-result-individual-choices";
                  const choices=Array.isArray(answers[key])?answers[key]:[];
                  if(choices.length){
                    choices.forEach(choice=>{
                      const chip=document.createElement("span");chip.className="sociometry-result-individual-choice student-name-with-gender";chip.append(createStudentGenderIcon(choice?.gender),document.createTextNode(String(choice?.name||"Ученик")));choicesWrap.append(chip);
                    });
                  }else{
                    const empty=document.createElement("span");empty.className="sociometry-result-individual-empty";empty.textContent="Ученик никого не выбрал";choicesWrap.append(empty);
                  }
                  question.append(questionHead,choicesWrap);body.append(question);
                });
                card.append(body);list.append(card);
              });
              content.append(list);
            });
          })
        );
        grid.append(makeFolder(
          "📈",
          "Социометрический анализ",
          "Аналитическая справка, взаимность выборов и структура отношений в классе",
          "Полный",
          "анализ",
          ()=>loadSociometryAnalysis(classId,sessionId,true)
        ));
        target.append(grid);
      };
      renderLanding();
      (Array.isArray(restorePath)?restorePath:[]).forEach(title=>{
        const card=Array.from(target.querySelectorAll(".sociometry-results-folder-card")).find(el=>el.getAttribute("aria-label")==="Открыть раздел: "+title);
        if(card)card.click();
      });
      startSociometryChangeWatch("results",classId,sessionId,data.data_fingerprint||"");
    } catch(error) {
      target.replaceChildren();
      const message=document.createElement("p");message.className="data-status";
      message.textContent="Не удалось загрузить результаты. Проверьте разрешения.";
      target.append(message);
    }
  }

  async function loadSociometryAnalysis(classId, sessionId, pushHistory=true, restoreFolderTitle="") {
    openSociometryInsightScreen("analysis",classId,sessionId,pushHistory);
    const target=byId("sociometryResults");
    target.hidden=false; target.replaceChildren();
    const loading=document.createElement("p"); loading.className="data-status"; loading.textContent="Формируем аналитическую панель по актуальным ответам…"; target.append(loading);
    try{
      const data=await apiRequest("api/sociometry-admin.php?class_id="+encodeURIComponent(classId)+"&session_id="+encodeURIComponent(sessionId));
      target.replaceChildren();
      const responses=Array.isArray(data.responses)?data.responses:[];
      const roster=Array.isArray(data.class_students)?data.class_students:[];
      const total=Number(data.students_total)||roster.length, answered=responses.length, coverage=total?Math.round(answered/total*100):0;
      const questions=[
        {key:"seat_positive",label:"Хотели бы сидеть за одной партой",kind:"positive",context:"Учебное взаимодействие"},
        {key:"seat_negative",label:"Не хотели бы сидеть за одной партой",kind:"negative",context:"Учебное взаимодействие"},
        {key:"birthday_positive",label:"Пригласили бы на день рождения",kind:"positive",context:"Личное общение"},
        {key:"birthday_negative",label:"Не пригласили бы на день рождения",kind:"negative",context:"Личное общение"}
      ];
      const qKeys=questions.map(q=>q.key);
      const students=roster.map(s=>({id:Number(s.id),name:String(s.display_name||"Ученик"),gender:String(s.gender||"Не указан"),responded:s.responded===1||s.responded==="1"}));
      const byId=new Map(students.map(s=>[s.id,s]));
      responses.forEach(r=>{const id=Number(r.student_id);if(!byId.has(id)){const s={id,name:String(r.display_name||"Ученик"),responded:true};students.push(s);byId.set(id,s);}else byId.get(id).responded=true;});
      const incoming={}; qKeys.forEach(k=>incoming[k]=new Map(students.map(s=>[s.id,0])));
      const outgoing=new Map();
      responses.forEach(r=>{
        const from=Number(r.student_id); const answers=r.answers||{}; outgoing.set(from,answers);
        qKeys.forEach(k=>(answers[k]||[]).forEach(choice=>{const id=Number(choice.student_id);if(!incoming[k].has(id))incoming[k].set(id,0);incoming[k].set(id,incoming[k].get(id)+1);}));
      });
      const positiveTotal=id=>(incoming.seat_positive.get(id)||0)+(incoming.birthday_positive.get(id)||0);
      const negativeTotal=id=>(incoming.seat_negative.get(id)||0)+(incoming.birthday_negative.get(id)||0);
      const mean=arr=>arr.length?arr.reduce((a,b)=>a+b,0)/arr.length:0;
      const sd=arr=>{if(!arr.length)return 0;const m=mean(arr);return Math.sqrt(mean(arr.map(x=>(x-m)*(x-m))));};
      const posValues=students.map(s=>positiveTotal(s.id)), posMean=mean(posValues), posSd=sd(posValues);
      const statusFor=s=>{
        const p=positiveTotal(s.id);
        if(p===0)return {label:"Нет полученных положительных выборов",className:"none"};
        if(p>posMean+posSd && p>posMean)return {label:"Высокая частота положительных выборов",className:"high"};
        if(p<Math.max(0,posMean-posSd))return {label:"Низкая частота положительных выборов",className:"low"};
        return {label:"Средняя частота положительных выборов",className:""};
      };
      const mutualPairs={}; const mutualEdges=new Set(); const mutualRelations=[]; const mutualAdj=new Map(students.map(s=>[s.id,new Set()]));
      qKeys.forEach(k=>{
        const pairs=new Set();
        responses.forEach(r=>{
          const from=Number(r.student_id);
          (r.answers?.[k]||[]).forEach(choice=>{
            const to=Number(choice.student_id), other=outgoing.get(to);
            if(from!==to&&other&&(other[k]||[]).some(x=>Number(x.student_id)===from)){
              const pair=[Math.min(from,to),Math.max(from,to)].join(":");
              if(!pairs.has(pair)){pairs.add(pair);mutualRelations.push({key:k,from:Math.min(from,to),to:Math.max(from,to)});}
              if(questions.find(q=>q.key===k).kind==="positive"){mutualEdges.add(pair);mutualAdj.get(from)?.add(to);mutualAdj.get(to)?.add(from);}
            }
          });
        });
        mutualPairs[k]=pairs.size;
      });
      const directedPositive=responses.reduce((sum,r)=>sum+["seat_positive","birthday_positive"].reduce((n,k)=>n+(r.answers?.[k]||[]).filter(x=>outgoing.has(Number(x.student_id))).length,0),0);
      const reciprocalPositive=mutualPairs.seat_positive*2+mutualPairs.birthday_positive*2;
      const reciprocity=directedPositive?Math.round(reciprocalPositive/directedPositive*100):0;
      const noMutual=students.filter(s=>s.responded&&(mutualAdj.get(s.id)?.size||0)===0);
      const noPositive=students.filter(s=>positiveTotal(s.id)===0);
      const noResponse=students.filter(s=>!s.responded);
      // Группы рассчитываем до климатического блока: он использует их количество.
      const mutualGroups=[];
      const groupsVisited=new Set();
      students.forEach(s=>{if(groupsVisited.has(s.id))return;const stack=[s.id],component=[];groupsVisited.add(s.id);while(stack.length){const id=stack.pop();component.push(id);(mutualAdj.get(id)||[]).forEach(next=>{if(!groupsVisited.has(next)){groupsVisited.add(next);stack.push(next);}});}if(component.length>1)mutualGroups.push(component);});
      mutualGroups.sort((a,b)=>b.length-a.length);
      const section=(title,subtitle)=>{
        const el=document.createElement("section");el.className="socio-panel";
        const h=document.createElement("h4");h.textContent=title;el.append(h);
        if(subtitle){const p=document.createElement("p");p.className="socio-subtitle";p.textContent=subtitle;el.append(p);}
        return el;
      };
      const metric=(value,label)=>{
        const el=document.createElement("div");el.className="socio-metric";
        const strong=document.createElement("strong");strong.textContent=String(value);
        const span=document.createElement("span");span.textContent=label;el.append(strong,span);return el;
      };
      const addText=(parent,tag,text,className)=>{
        const el=document.createElement(tag);el.textContent=text;if(className)el.className=className;parent.append(el);return el;
      };
      const wrap=document.createElement("div");wrap.className="socio-analysis";
      const head=document.createElement("div");head.className="socio-callout";
      const sessionIsOpen = !!data.session && data.session.status === "open";
      head.textContent=(sessionIsOpen || answered<total?"Промежуточный анализ · ":"Анализ по всем полученным ответам · ")+data.session.title+" · ответили "+answered+" из "+total+" учащихся ("+coverage+"%). "+(sessionIsOpen?"Тестирование ещё продолжается; выводы предварительные. ":"")+"В каждом вопросе разрешено не более трёх выборов.";
      wrap.append(head);
      // Общая картина — автоматически формируемая психолого-педагогическая справка
      // по текущим ответам. Все формулировки описательные, без диагностических ярлыков.
      const generalPicture=document.createElement("div");
      generalPicture.className="socio-general-report";
      const reportTop=document.createElement("div");reportTop.className="socio-report-cover";
      const reportKicker=document.createElement("span");reportKicker.className="socio-report-kicker";reportKicker.textContent=sessionIsOpen||answered<total?"ПРЕДВАРИТЕЛЬНАЯ АНАЛИТИЧЕСКАЯ СПРАВКА":"АНАЛИТИЧЕСКАЯ СПРАВКА";
      const reportTitle=document.createElement("h3");reportTitle.textContent="Общая оценка межличностных отношений";
      const reportMeta=document.createElement("p");reportMeta.textContent=(data.session?.title||"Социометрическое исследование")+" · участие "+answered+" из "+total+" учащихся · охват "+coverage+"%";
      const reportDate=document.createElement("small");reportDate.textContent="Сформировано: "+new Date().toLocaleString("ru-RU");
      reportTop.append(reportKicker,reportTitle,reportMeta,reportDate);generalPicture.append(reportTop);
      const reportStats=document.createElement("div");reportStats.className="socio-report-stats";
      [
        {value:answered+"/"+total,label:"Участие в исследовании",icon:"📊"},
        {value:String(mutualPairs.seat_positive+mutualPairs.birthday_positive),label:"Взаимных положительных пар",icon:"💚"},
        {value:String(mutualPairs.seat_negative+mutualPairs.birthday_negative),label:"Взаимных отрицательных пар",icon:"⚠️"},
        {value:String(noPositive.length),label:"Без положительных выборов",icon:"🔎"}
      ].forEach(item=>{const card=document.createElement("div");card.className="socio-report-stat";const icon=document.createElement("span");icon.textContent=item.icon;const value=document.createElement("strong");value.textContent=item.value;const label=document.createElement("small");label.textContent=item.label;card.append(icon,value,label);reportStats.append(card);});
      generalPicture.append(reportStats);
      const reportSection=(icon,title,subtitle)=>{
        const tone=title.includes("Звёздочки")?"stars":
          title.includes("отрицательных выборов")?"alert":
          title.includes("без выборов")?"attention":
          title.includes("дополнительного внимания")?"attention":
          title.includes("Микрогруппы")?"groups":
          title.includes("Положительные отношения")?"positive":
          title.includes("Рекомендации")?"guidance":
          title.includes("психолого-педагогическая оценка")?"evaluation":"overview";
        const block=document.createElement("section");block.className="socio-report-section socio-report-tone-"+tone+" is-collapsed";
        const heading=document.createElement("div");heading.className="socio-report-section-heading";
        const toggle=document.createElement("button");toggle.type="button";toggle.className="socio-report-section-toggle";toggle.setAttribute("aria-expanded","false");
        const mark=document.createElement("span");mark.className="socio-report-section-icon";mark.textContent=icon;
        const copy=document.createElement("span");copy.className="socio-report-section-copy";
        const h=document.createElement("span");h.className="socio-report-section-title";h.textContent=title;copy.append(h);
        if(subtitle){const p=document.createElement("span");p.className="socio-report-section-subtitle";p.textContent=subtitle;copy.append(p);}
        const chevron=document.createElement("span");chevron.className="socio-report-section-chevron";chevron.textContent="⌄";chevron.setAttribute("aria-hidden","true");
        toggle.append(mark,copy,chevron);heading.append(toggle);block.append(heading);
        toggle.addEventListener("click",()=>{
          const expanded=block.classList.toggle("is-collapsed")===false;
          toggle.setAttribute("aria-expanded",String(expanded));
        });
        return block;
      };
      const reportParagraph=(parent,text,className="")=>{const p=document.createElement("p");p.className="socio-report-text"+(className?" "+className:"");p.textContent=text;parent.append(p);return p;};
      const positiveStatusCounts={high:0,middle:0,low:0,none:0};
      students.forEach(st=>{const key=statusFor(st).className;positiveStatusCounts[key in positiveStatusCounts?key:"middle"]++;});
      const noPositiveResponded=noPositive.filter(st=>st.responded);
      const noPositiveUnanswered=noPositive.filter(st=>!st.responded);
      const negativeRecipients=students.filter(st=>negativeTotal(st.id)>0);
      const topNegative=negativeRecipients.slice().sort((a,b)=>negativeTotal(b.id)-negativeTotal(a.id)).slice(0,5);
      const largestGroup=mutualGroups[0]?.length||0;
      const situation=reportSection("🌿","Общая характеристика класса","Что показывают текущие социометрические данные");
      reportParagraph(situation,"В текущем срезе прослеживается неоднородная система межличностных отношений. В коллективе есть учащиеся, получающие заметную поддержку одноклассников, и достаточно много взаимных положительных контактов. Одновременно выявлены отдельные зоны напряжённости и учащиеся, чьё положение требует дополнительного внимания.");
      reportParagraph(situation,"Положительные взаимные связи указывают на наличие двусторонних симпатий и являются ресурсом класса. При этом взаимные отрицательные выборы показывают, что в отдельных парах присутствует выраженное нежелание взаимодействовать. Само по себе это не доказывает наличие конфликта или травли.");
      const statusLine="По частоте полученных положительных выборов: высокая — "+positiveStatusCounts.high+", средняя — "+positiveStatusCounts.middle+", низкая — "+positiveStatusCounts.low+", нет положительных выборов — "+positiveStatusCounts.none+". Это относительные показатели внутри данного класса, а не нормативная оценка личности.";
      reportParagraph(situation,statusLine,"socio-report-note");
      generalPicture.append(situation);
      const relations=reportSection("🔗","Положительные отношения и взаимность","Связи в учебном и личном взаимодействии");
      reportParagraph(relations,"Взаимные положительные выборы: "+mutualPairs.seat_positive+" пар при выборе соседа по парте и "+mutualPairs.birthday_positive+" пар при выборе гостя на день рождения. Всего — "+(mutualPairs.seat_positive+mutualPairs.birthday_positive)+" взаимных пар по двум ситуациям.");
      reportParagraph(relations,"Взаимные отрицательные выборы: "+mutualPairs.seat_negative+" пар при выборе места за партой и "+mutualPairs.birthday_negative+" пар при выборе приглашения на день рождения. Всего — "+(mutualPairs.seat_negative+mutualPairs.birthday_negative)+" взаимных отрицательных пар.");
      reportParagraph(relations,"Различия между учебными и личными предпочтениями естественны: ребёнок может хотеть общаться с одноклассником вне уроков, но не выбирать его в качестве соседа по парте. Если взаимное нежелание взаимодействовать повторяется в разных ситуациях, стоит уточнить характер отношений и возможные причины.");
      generalPicture.append(relations);
      const attention=reportSection("🧭","Зоны дополнительного внимания","Индикаторы для наблюдения и индивидуальной беседы, а не готовые заключения");
      reportParagraph(attention,"Не получили положительных выборов: "+noPositive.length+" учащихся. Из них проходили тестирование — "+noPositiveResponded.length+", ещё "+noPositiveUnanswered.length+" не ответили, поэтому их собственные предпочтения неизвестны.");
      reportParagraph(attention,"Получили хотя бы один отрицательный выбор: "+negativeRecipients.length+" учащихся. Наибольшее количество отрицательных выборов у: "+(topNegative.length?topNegative.map(st=>st.name+" ("+negativeTotal(st.id)+")").join("; "):"пока не выявлено")+".");
      const noMutualResponded=noMutual.length;
      reportParagraph(attention,"Среди ответивших "+noMutualResponded+" учащихся пока не имеют взаимных положительных связей. По взаимным положительным контактам выделено "+mutualGroups.length+" связных объединений; крупнейшее включает "+largestGroup+" учащихся.");
      reportParagraph(attention,"Особого внимания требуют сочетания нескольких показателей: отсутствие положительных выборов, большое число отрицательных выборов и отсутствие взаимных положительных связей. Эти признаки следует проверять в беседе и наблюдении, не используя их как публичные характеристики детей.");
      generalPicture.append(attention);
      // Углублённая интерпретация микрогрупп, недостатка взаимности и положения звёздочек.
      // Связная микрогруппа — компонент сети взаимных положительных связей, а не группа,
      // в которой каждый участник обязательно выбрал каждого.
      const groupsSection=reportSection("🕸️","Микрогруппы и взаимные связи","Как устроена сеть взаимной поддержки внутри класса");
      reportParagraph(groupsSection,"По взаимным положительным выборам выделено "+mutualGroups.length+" связных микрогрупп. В крупнейшей — "+largestGroup+" учащихся. Участники одной микрогруппы связаны цепочкой взаимных положительных контактов; это не означает, что каждый из них обязательно состоит во взаимной паре со всеми остальными.");
      if(mutualGroups.length){
        const groupList=document.createElement("div");groupList.className="socio-report-people-list";
        mutualGroups.slice(0,10).forEach((ids,index)=>{
          const names=ids.map(id=>byId.get(id)).filter(Boolean).sort((a,b)=>a.name.localeCompare(b.name,"ru"));
          const item=document.createElement("div");item.className="socio-report-person-row socio-report-group-row";
          const label=document.createElement("strong");label.textContent="Микрогруппа "+(index+1)+" · "+ids.length+" уч.";
          const people=document.createElement("span");people.className="student-name-with-gender";names.forEach((student,index)=>{if(index)people.append(document.createTextNode(", "));people.append(createStudentGenderIcon(student.gender),document.createTextNode(student.name));});
          item.append(label,people);groupList.append(item);
        });
        groupsSection.append(groupList);
        if(mutualGroups.length>10)reportParagraph(groupsSection,"В справке показаны 10 крупнейших микрогрупп из "+mutualGroups.length+". Остальные связи доступны на схеме микрогрупп.");
      }else{
        reportParagraph(groupsSection,"Пока не обнаружено объединений из двух и более учащихся, связанных взаимными положительными выборами. Это может быть связано с реальной разобщённостью, малым охватом, особенностями формулировок вопросов или тем, что дети выбирали разных одноклассников без взаимного совпадения.");
      }
      reportParagraph(groupsSection,"Если несколько устойчивых микрогрупп почти не связаны между собой, класс может быть разделён на компании. Это не обязательно проблема: важнее проверить, могут ли дети спокойно взаимодействовать за пределами своей привычной компании, нет ли закрытости, соперничества или исключения отдельных одноклассников.");
      reportParagraph(groupsSection,"Что делать: использовать короткие совместные задания в меняющихся парах и тройках; объединять группы вокруг общей цели; давать каждому понятную и значимую роль; не разрушать дружеские связи принудительно и не назначать популярных детей ответственными за чужую адаптацию.");
      generalPicture.append(groupsSection);

      const inclusionSection=reportSection("🧭","Учащиеся без выборов и без взаимности","Разные показатели требуют разных вопросов и мер поддержки");
      reportParagraph(inclusionSection,"Без полученных положительных выборов — "+noPositive.length+" учащихся. Среди них ответили на тест "+noPositiveResponded.length+", не ответили — "+noPositiveUnanswered.length+". Неучастие нельзя трактовать как отвержение: мы просто не знаем их собственных предпочтений, а отсутствие входящих выборов нужно перепроверять после расширения охвата.");
      if(noPositive.length){
        const list=document.createElement("div");list.className="socio-report-people-list";
        noPositive.forEach(st=>{
          const item=document.createElement("div");item.className="socio-report-person-row";
          const name=document.createElement("strong");name.className="student-name-with-gender";name.append(createStudentGenderIcon(st.gender),document.createTextNode(st.name));
          const detail=document.createElement("span");detail.textContent=st.responded?"Не получил положительных выборов":"Не участвовал(а) в тестировании; исходящие выборы неизвестны";
          item.append(name,detail);list.append(item);
        });
        inclusionSection.append(list);
      }
      reportParagraph(inclusionSection,"Почему так могло произойти: ребёнок недавно пришёл в класс или редко взаимодействует с одноклассниками; предпочитает общаться с детьми из другого класса или вне школы; стеснителен либо не проявляет инициативу; интересы и привычные компании не совпадают; в конкретных вопросах дети выбирали близких друзей, а не всех приятных им одноклассников. Возможны и трудности общения или исключение из группы — это отдельная гипотеза, которую нужно проверять, а не готовый вывод.");
      reportParagraph(inclusionSection,"У "+noMutual.length+" ответивших учащихся нет ни одной взаимной положительной связи в рассмотренных ситуациях. При этом отсутствие взаимности не тождественно отсутствию симпатий: ребёнок мог выбирать одноклассников, которые не выбрали его, или получать односторонние выборы, не совпавшие по конкретному вопросу.");
      if(noMutual.length){
        const list=document.createElement("div");list.className="socio-report-people-list";
        noMutual.forEach(st=>{
          const item=document.createElement("div");item.className="socio-report-person-row";
          const name=document.createElement("strong");name.className="student-name-with-gender";name.append(createStudentGenderIcon(st.gender),document.createTextNode(st.name));
          const detail=document.createElement("span");detail.textContent="Ответил(а), но взаимные положительные связи не выявлены";
          item.append(name,detail);list.append(item);
        });
        inclusionSection.append(list);
      }
      reportParagraph(inclusionSection,"Как работать: сначала спокойно поговорить с ребёнком наедине — с кем ему комфортно, с кем хотелось бы общаться, как проходят перемены и групповые задания. Затем понаблюдать за реальными ситуациями, уточнить у педагогов, предложить добровольные пары по общим интересам и небольшие роли в совместных делах. Не говорить ребёнку «тебя никто не выбрал», не показывать ему рейтинги и не устраивать публичное обсуждение результатов.");
      generalPicture.append(inclusionSection);

      const negativeSection=reportSection("🛡️","Наибольшее число отрицательных выборов","Сигнал о напряжении во взаимодействии, который требует проверки контекста");
      reportParagraph(negativeSection,"Больше всего отрицательных выборов получили: "+(topNegative.length?topNegative.map(st=>st.name+" — "+negativeTotal(st.id)).join("; "):"учащихся с отрицательными выборами не выявлено")+". Учитывается сумма по вопросам о совместной парте и приглашении на день рождения; отдельно важно смотреть, в какой именно ситуации возник выбор.");
      if(topNegative.length){
        const list=document.createElement("div");list.className="socio-report-people-list";
        topNegative.forEach(st=>{
          const item=document.createElement("div");item.className="socio-report-person-row socio-report-negative-row";
          const name=document.createElement("strong");name.className="student-name-with-gender";name.append(createStudentGenderIcon(st.gender),document.createTextNode(st.name));
          const detail=document.createElement("span");detail.textContent=negativeTotal(st.id)+" отрицат. выбор(а)";
          item.append(name,detail);list.append(item);
        });
        negativeSection.append(list);
      }
      reportParagraph(negativeSection,"Возможные причины: недавний спор или конкретный неприятный эпизод; несовпадение темпераментов и интересов; конкуренция; импульсивное поведение или трудности соблюдения границ; влияние мнения компании; накопившиеся конфликты. Иногда отрицательный выбор отражает только нежелание сидеть рядом или приглашать на личный праздник, а не общее отношение к ребёнку.");
      reportParagraph(negativeSection,"Что делать: не обвинять и не маркировать ребёнка как «отвергаемого». Проверить повторяемость и направленность выборов, отдельно поговорить с участниками без раскрытия авторов ответов, наблюдать за конкретными эпизодами. Если есть признаки систематических унижений, угроз, изоляции или страха, провести отдельную проверку безопасности и действовать по школьному алгоритму профилактики травли. Не ограничиваться примирением сторон, пока не оценены безопасность и баланс сил.");
      generalPicture.append(negativeSection);

      const stars=students.filter(st=>statusFor(st).className==="high").sort((a,b)=>positiveTotal(b.id)-positiveTotal(a.id)||a.name.localeCompare(b.name,"ru"));
      const starsSection=reportSection("⭐","Звёздочки — ресурс и влиятельные участники коллектива","Учащиеся с высокой частотой положительных выборов относительно показателей этого класса");
      reportParagraph(starsSection,"По принятому в анализе критерию к этой группе отнесены "+stars.length+" учащихся: они получили больше положительных выборов, чем среднее значение по классу плюс одно стандартное отклонение. Это относительный статистический критерий, а не оценка ценности, лидерских качеств или личностной зрелости.");
      if(stars.length){
        const list=document.createElement("div");list.className="socio-report-people-list";
        stars.forEach(st=>{
          const item=document.createElement("div");item.className="socio-report-person-row socio-report-star-row";
          const name=document.createElement("strong");name.className="student-name-with-gender";name.append(document.createTextNode("⭐ "),createStudentGenderIcon(st.gender),document.createTextNode(st.name));
          const detail=document.createElement("span");detail.textContent=positiveTotal(st.id)+" положительных выборов";
          item.append(name,detail);list.append(item);
        });
        starsSection.append(list);
      }
      reportParagraph(starsSection,"Какую роль они могут занимать: быть заметными точками притяжения, инициаторами совместных дел, посредниками между одноклассниками или носителями групповых норм. Но популярность не всегда означает лидерство: важно выяснить, за что именно их выбирают, проявляют ли они заботу, умеют ли сотрудничать и не используют ли влияние для давления.");
      reportParagraph(starsSection,"Как работать со звёздочками: давать возможность проявлять инициативу и ответственность в общих проектах; предлагать роли организатора, наставника или координатора только по желанию ребёнка; развивать эмпатию, включение менее заметных одноклассников и уважительное лидерство. Не делать их «помощниками психолога», не возлагать на них обязанность дружить со всеми и не создавать привилегий или публичного рейтинга.");
      reportParagraph(starsSection,"Важно проверить и обратную сторону статуса: не становится ли ребёнок объектом зависти, чрезмерных ожиданий или давления; есть ли у него собственные близкие отношения и возможность обращаться за поддержкой. Звёздочка тоже нуждается в границах и поддержке, а её высокий показатель не отменяет возможных отрицательных выборов.");
      generalPicture.append(starsSection);

      const evaluation=reportSection("📘","Общая психолого-педагогическая оценка","Предварительная интерпретация результатов");
      const climateText=mutualGroups.length&&mutualPairs.seat_positive+mutualPairs.birthday_positive>0
        ?"В классе сформирован ресурс положительных отношений: присутствуют взаимные симпатии и объединения учащихся, связанные двусторонними контактами. Вместе с тем структура отношений неоднородна, а выявленные отрицательные выборы и низкая включённость отдельных детей требуют адресного внимания."
        :"В текущем срезе пока недостаточно выражена сеть взаимных положительных контактов. Это требует осторожной дополнительной проверки после расширения охвата и сопоставления с повседневными наблюдениями.";
      reportParagraph(evaluation,climateText);
      reportParagraph(evaluation,"При охвате "+coverage+"% выводы предварительны. Ответы не прошедших тестирование учащихся могут изменить картину взаимности и групповых связей. Социометрия отражает выборы в конкретных ситуациях и не позволяет самостоятельно установить причины отношений.");
      generalPicture.append(evaluation);
      const teacher=reportSection("🏫","Рекомендации классному руководителю","Практические действия в повседневной жизни класса");
      [
        "Постепенно расширять взаимодействие между учащимися через меняющиеся пары и небольшие смешанные группы, не разрушая существующие дружеские связи.",
        "Наблюдать за общением на переменах и во время групповых заданий: замечать повторяющееся исключение из общения, насмешки, демонстративное игнорирование и конфликты.",
        "Проводить совместные дела и проекты, в которых значим вклад каждого ученика и есть возможность проявить разные сильные стороны.",
        "Не объявлять социометрические рейтинги и не сообщать классу, кто кого выбрал или не выбрал.",
        "При повторяющихся конфликтных эпизодах обсуждать с педагогом-психологом конкретные ситуации и согласовывать поддерживающие меры."
      ].forEach((t,i)=>{const row=document.createElement("div");row.className="socio-report-recommendation";const n=document.createElement("span");n.textContent=String(i+1);const p=document.createElement("p");p.textContent=t;row.append(n,p);teacher.append(row);});
      generalPicture.append(teacher);
      const parents=reportSection("🏡","Рекомендации родителям","Поддержка ребёнка без давления и сравнения с одноклассниками");
      [
        "Ненавязчиво интересоваться тем, с кем ребёнку комфортно общаться и как он чувствует себя в классе.",
        "Слушать переживания ребёнка без обесценивания и не требовать немедленно помириться или дружить с конкретным одноклассником.",
        "Поддерживать возможности для общения вне школы: кружки, секции, общие интересы и встречи по взаимному желанию детей.",
        "Помогать ребёнку осваивать спокойное обозначение личных границ и способы разрешения разногласий.",
        "При устойчивых жалобах на унижение, исключение из общения, тревоге или нежелании посещать школу обратиться к классному руководителю и педагогу-психологу."
      ].forEach((t,i)=>{const row=document.createElement("div");row.className="socio-report-recommendation";const n=document.createElement("span");n.textContent=String(i+1);const p=document.createElement("p");p.textContent=t;row.append(n,p);parents.append(row);});
      generalPicture.append(parents);
      const psychologist=reportSection("🧠","Рекомендации педагогу-психологу","Приоритеты дальнейшей диагностической и профилактической работы");
      [
        "Завершить сбор ответов и повторно оценить показатели при максимально полном охвате класса.",
        "Провести деликатные индивидуальные беседы с учащимися без положительных выборов и с наибольшим числом отрицательных выборов.",
        "Сопоставить социометрические показатели с наблюдениями педагогов, обращениями детей и родителей; отдельно проверить возможные эпизоды исключения или систематических конфликтов.",
        "При необходимости организовать упражнения на сотрудничество, навыки общения и конструктивное разрешение разногласий.",
        "Оценивать динамику отношений повторно, не превращая однократный результат в постоянную характеристику ученика."
      ].forEach((t,i)=>{const row=document.createElement("div");row.className="socio-report-recommendation";const n=document.createElement("span");n.textContent=String(i+1);const p=document.createElement("p");p.textContent=t;row.append(n,p);psychologist.append(row);});
      generalPicture.append(psychologist);
      const caution=document.createElement("div");caution.className="socio-report-caution";
      caution.textContent="Важно: отрицательные выборы не являются доказательством травли, а отсутствие положительных выборов само по себе не доказывает социальную изоляцию. Социометрические показатели — ориентир для профессионального наблюдения и беседы. Справка предназначена для конфиденциальной работы специалиста.";
      generalPicture.append(caution);
      const mutualPanel=section("Взаимность отношений","Показаны только пары, в которых оба учащихся взаимно выбрали друг друга в одном и том же вопросе. Зелёные связи — взаимные положительные выборы, коралловые — взаимные отрицательные.");
      const mutualSummary=document.createElement("div");mutualSummary.className="socio-mutual-summary";
      questions.forEach(q=>{
        const pill=document.createElement("div");pill.className="socio-mutual-summary-item "+(q.kind==="positive"?"is-positive":"is-negative");
        const label=document.createElement("span");label.textContent=q.label;
        const value=document.createElement("strong");value.textContent=mutualPairs[q.key]+" взаимн. пар";
        pill.append(label,value);mutualSummary.append(pill);
      });
      mutualPanel.append(mutualSummary);
      const mutualVisual=document.createElement("div");mutualVisual.className="socio-mutual-visual";
      const mutualByQuestion=questions.map(q=>({question:q,relations:mutualRelations.filter(rel=>rel.key===q.key)})).filter(group=>group.relations.length);
      const personLabel=id=>{
        const parts=String(byId.get(id)?.name||"Ученик").trim().split(/\\s+/).filter(Boolean);
        return parts.length>1?parts[0]+"\\n"+parts[1]:(parts[0]||"Ученик");
      };
      mutualByQuestion.forEach(group=>{
        const groupBox=document.createElement("section");groupBox.className="socio-mutual-group "+(group.question.kind==="positive"?"is-positive":"is-negative");
        const groupHead=document.createElement("div");groupHead.className="socio-mutual-group-head";
        const groupTitle=document.createElement("strong");groupTitle.textContent=group.question.label;
        const groupCount=document.createElement("span");groupCount.textContent=group.relations.length+" взаимн. пар";
        groupHead.append(groupTitle,groupCount);groupBox.append(groupHead);
        const pairGrid=document.createElement("div");pairGrid.className="socio-mutual-pair-grid";
        group.relations.forEach(rel=>{
          const pair=document.createElement("article");pair.className="socio-mutual-pair";
          const nodeA=document.createElement("div");nodeA.className="socio-mutual-node";nodeA.textContent=personLabel(rel.from);nodeA.title=byId.get(rel.from)?.name||"";
          const connector=document.createElement("div");connector.className="socio-mutual-connector";connector.setAttribute("aria-label","Взаимная связь");
          const link=document.createElement("span");link.className="socio-mutual-link";
          const linkDotA=document.createElement("i"),linkDotB=document.createElement("i");linkDotA.className="socio-mutual-link-dot";linkDotB.className="socio-mutual-link-dot";
          connector.append(linkDotA,link,linkDotB);
          const nodeB=document.createElement("div");nodeB.className="socio-mutual-node";nodeB.textContent=personLabel(rel.to);nodeB.title=byId.get(rel.to)?.name||"";
          pair.append(nodeA,connector,nodeB);pairGrid.append(pair);
        });
        groupBox.append(pairGrid);mutualVisual.append(groupBox);
      });
      if(!mutualByQuestion.length)addText(mutualVisual,"p","Взаимных пар пока не выявлено. Они появятся здесь, когда оба участника выберут друг друга в одном и том же вопросе.","socio-mutual-empty");
      mutualPanel.append(mutualVisual);
      addText(mutualPanel,"p","Коэффициент взаимности положительных выборов: "+reciprocity+"% от всех положительных выборов между ответившими участниками. Это описательный показатель, а не нормативная оценка сплочённости.","socio-subtitle");
      wrap.append(mutualPanel);
      // Отдельный блок состава микрогрупп. Он выводится после интерактивной социограммы.
      const microGroupsPanel=section("Состав взаимных микрогрупп","Кто объединён взаимными положительными выборами и сколько участников входит в каждую группу.");
      microGroupsPanel.classList.add("socio-microgroups-panel");
      const groupedStudentIds=new Set(mutualGroups.flat());
      const groupedStudentCount=groupedStudentIds.size;
      const climateSummary=document.createElement("div");climateSummary.className="socio-climate-summary";
      [
        {value:mutualGroups.length,label:"микрогрупп выявлено"},
        {value:mutualGroups[0]?.length||0,label:"учеников в самой большой группе"},
        {value:groupedStudentCount,label:"учеников входят в микрогруппы"},
        {value:students.length-groupedStudentCount,label:"учеников пока вне микрогрупп"}
      ].forEach(item=>{
        const stat=document.createElement("div");stat.className="socio-climate-summary-item";
        const value=document.createElement("strong");value.textContent=String(item.value);
        const label=document.createElement("span");label.textContent=item.label;
        stat.append(value,label);climateSummary.append(stat);
      });
      microGroupsPanel.append(climateSummary);
      addText(microGroupsPanel,"p","Микрогруппа — это объединение из двух и более учеников, связанных взаимными положительными выборами. Связь может проходить через других участников: это не означает, что каждый выбрал каждого.","socio-climate-explainer");
      const microGroupsGrid=document.createElement("div");microGroupsGrid.className="socio-climate-groups";
      if(mutualGroups.length){
        mutualGroups.forEach((ids,index)=>{
          const members=new Set(ids);
          const internalLinks=ids.reduce((sum,id)=>sum+Array.from(mutualAdj.get(id)||[]).filter(other=>members.has(other)).length,0)/2;
          const card=document.createElement("article");card.className="socio-climate-group-card";
          const head=document.createElement("div");head.className="socio-climate-group-head";
          const title=document.createElement("strong");title.textContent="Микрогруппа "+(index+1);
          const size=document.createElement("span");size.textContent=ids.length+" "+(ids.length===1?"участник":ids.length>=2&&ids.length<=4?"участника":"участников");
          head.append(title,size);
          const detail=document.createElement("p");detail.textContent=internalLinks+" взаимных положительных "+(internalLinks===1?"связь":internalLinks>=2&&internalLinks<=4?"связи":"связей");
          const people=document.createElement("div");people.className="socio-climate-group-members";
          ids.map(id=>byId.get(id)).filter(Boolean).sort((a,b)=>String(a.name).localeCompare(String(b.name),"ru")).forEach(st=>{
            const person=document.createElement("span");person.className="socio-climate-member";
            const gender=String(st.gender||"").trim().toUpperCase().replace(/Ё/g,"Е");
            const isGirl=["Ж","ЖЕН","ЖЕНСКИЙ","F","FEMALE","GIRL"].includes(gender)||gender.startsWith("ЖЕН");
            const isBoy=["М","МУЖ","МУЖСКИЙ","M","MALE","BOY"].includes(gender)||gender.startsWith("МУЖ");
            const icon=document.createElement("i");icon.textContent=isGirl?"💁‍♀️":isBoy?"💁‍♂️":"";icon.hidden=!isGirl&&!isBoy;
            const name=document.createElement("b");name.textContent=st.name;
            person.append(icon,name);people.append(person);
          });
          card.append(head,detail,people);microGroupsGrid.append(card);
        });
      }else{
        const empty=document.createElement("div");empty.className="socio-climate-empty";
        const icon=document.createElement("span");icon.textContent="🧩";
        const title=document.createElement("strong");title.textContent="Взаимные микрогруппы пока не выявлены";
        const note=document.createElement("p");note.textContent="Среди полученных ответов пока не обнаружено групп из двух и более учеников, которые выбрали друг друга. Это не означает, что дети не общаются или не дружат: часть симпатий может быть односторонней, а результаты могут измениться после участия остальных учеников.";
        empty.append(icon,title,note);microGroupsGrid.append(empty);
      }
      microGroupsPanel.append(microGroupsGrid);
      addText(microGroupsPanel,"p","Состав групп отражает только ответы на это тестирование. Не стоит воспринимать границы микрогрупп как разделение класса на постоянные компании или делать выводы о качестве дружбы между детьми.","socio-climate-note");

      const sociogramPanel=section("Интерактивная социограмма","");
      sociogramPanel.classList.add("socio-sociogram-panel");
      const sociogramHeroIcon=document.createElement("div");sociogramHeroIcon.className="socio-sociogram-hero-icon";sociogramHeroIcon.textContent="🕸️";sociogramHeroIcon.setAttribute("role","img");sociogramHeroIcon.setAttribute("aria-label","Схема социальных связей класса");
      const legendWrap=document.createElement("div");legendWrap.className="socio-sociogram-legends";
      const genderLegend=document.createElement("div");genderLegend.className="socio-sociogram-legend-row";
      addText(genderLegend,"strong","Пол учащихся:","socio-sociogram-legend-title");
      [["boy","Мальчики"],["girl","Девочки"],["unknown","Не указан"]].forEach(([kind,label])=>{
        const item=document.createElement("span");item.className="socio-sociogram-legend-item";
        const mark=document.createElement("span");mark.className="socio-sociogram-gender-mark "+kind;
        item.append(mark,document.createTextNode(label));genderLegend.append(item);
      });
      const statusLegend=document.createElement("div");statusLegend.className="socio-sociogram-legend-row";
      addText(statusLegend,"strong","Цвет обводки — статус:","socio-sociogram-legend-title");
      [["Звёзды","#23865d"],["Предпочитаемые","#4388c7"],["Принятые","#d5a02b"],["Низкая частота","#d9534f"],["Нет положительных выборов","#929b96"]].forEach(([label,color])=>{
        const item=document.createElement("span");item.className="socio-sociogram-legend-item";
        const mark=document.createElement("i");mark.className="socio-sociogram-status-mark";mark.style.background=color;
        item.append(mark,document.createTextNode(label));statusLegend.append(item);
      });
      const edgeLegend=document.createElement("div");edgeLegend.className="socio-sociogram-legend-row";
      addText(edgeLegend,"strong","Взаимные связи:","socio-sociogram-legend-title");
      [
        ["Парта — положительная","#299765","solid"],["День рождения — положительная","#4388c7","solid"],
        ["Парта — отрицательная","#d66b5e","dashed"],["День рождения — отрицательная","#9a72b8","dashed"]
      ].forEach(([label,color,kind])=>{
        const item=document.createElement("span");item.className="socio-sociogram-legend-item";
        const mark=document.createElement("i");mark.className="socio-sociogram-edge-mark "+kind;mark.style.setProperty("--legend-color",color);
        item.append(mark,document.createTextNode(label));edgeLegend.append(item);
      });
      const negativeLegend=document.createElement("div");negativeLegend.className="socio-sociogram-legend-row socio-sociogram-negative-legend";
      const negativeMark=document.createElement("span");negativeMark.className="socio-sociogram-negative-mark";negativeMark.style.cssText="display:inline-flex;width:22px;height:22px;align-items:center;justify-content:center;border-radius:50%;background:#d66b5e;color:#fff;font-size:11px;font-weight:800";negativeMark.textContent="2";
      const negativeText=document.createElement("span");negativeText.className="socio-sociogram-legend-item socio-sociogram-negative-text";negativeText.textContent="Цифра в красном кружке — количество полученных отрицательных выборов по вопросам о совместной парте и приглашении на день рождения.";
      negativeLegend.append(negativeMark,negativeText);
      legendWrap.append(genderLegend,statusLegend,edgeLegend,negativeLegend);
      const legendScroll=document.createElement("div");legendScroll.className="socio-sociogram-legend-scroll";
      const legendScrollIndicator=document.createElement("div");legendScrollIndicator.className="socio-sociogram-scroll-indicator";
      const legendScrollThumb=document.createElement("div");legendScrollThumb.className="socio-sociogram-scroll-thumb";
      legendScrollIndicator.append(legendScrollThumb);legendScroll.append(legendWrap,legendScrollIndicator);
      const updateLegendScrollIndicator=()=>{
        const maxScroll=legendScroll.scrollHeight-legendScroll.clientHeight;
        const visible=maxScroll>2;
        legendScrollIndicator.classList.toggle("is-visible",visible);
        if(!visible)return;
        const trackHeight=legendScrollIndicator.clientHeight;
        const thumbHeight=Math.max(24,trackHeight*legendScroll.clientHeight/legendScroll.scrollHeight);
        legendScrollThumb.style.height=thumbHeight+"px";
        legendScrollThumb.style.transform="translateY("+((trackHeight-thumbHeight)*(legendScroll.scrollTop/maxScroll))+"px)";
      };
      legendScroll.addEventListener("scroll",updateLegendScrollIndicator,{passive:true});
      if(typeof ResizeObserver!=="undefined"){
        const legendResizeObserver=new ResizeObserver(updateLegendScrollIndicator);
        legendResizeObserver.observe(legendScroll);legendResizeObserver.observe(legendWrap);
      }
      window.addEventListener("resize",updateLegendScrollIndicator,{passive:true});
      requestAnimationFrame(updateLegendScrollIndicator);
      const sociogramScroll=document.createElement("div");sociogramScroll.className="socio-sociogram-scroll";
      const svgNS="http://www.w3.org/2000/svg",svg=document.createElementNS(svgNS,"svg");
      const centerX=900,centerY=650;
      svg.setAttribute("viewBox","0 0 1800 1300");svg.setAttribute("role","img");
      svg.setAttribute("aria-label","Схема микрогрупп и взаимных социометрических связей класса");
      const svgEl=(tag,attrs={})=>{
        const el=document.createElementNS(svgNS,tag);
        Object.entries(attrs).forEach(([key,value])=>el.setAttribute(key,String(value)));
        return el;
      };
      const positions=new Map();
      const positiveDegree=new Map(students.map(st=>[st.id,mutualAdj.get(st.id)?.size||0]));
      const knownInGroups=new Set(mutualGroups.flat());
      const ungroupedStudents=students.filter(st=>!knownInGroups.has(st.id));
      // Основной цвет узла повторяет взаимоисключающие категории раздела
      // «Социометрический статус учащихся». Отрицательные выборы отображаются
      // отдельно пунктирным красным кольцом ниже и не меняют базовый статус.
      const statusInfo=st=>{
        const p=positiveTotal(st.id);
        if(p>posMean+posSd&&p>posMean)return {label:"Звёзды",color:"#23865d"};
        if(p>posMean)return {label:"Предпочитаемые",color:"#4388c7"};
        if(p>0)return {label:"Принятые",color:"#d5a02b"};
        return {label:"Нет полученных положительных выборов",color:"#929b96"};
      };
      const orderedGroups=mutualGroups.slice().sort((a,b)=>b.length-a.length);
      // Лидер микрогрупп определяется по совокупности популярности, внешних
      // положительных выборов, статуса участников, взаимной сплочённости и негатива.
      const leadershipRaw=orderedGroups.map(ids=>{
        const memberSet=new Set(ids),size=ids.length;
        const positiveReceived=ids.reduce((sum,id)=>sum+positiveTotal(id),0);
        const averagePositive=positiveReceived/Math.max(1,size);
        const averageNegative=ids.reduce((sum,id)=>sum+negativeTotal(id),0)/Math.max(1,size);
        const highStatusShare=ids.filter(id=>statusFor(byId.get(id)).className==="high").length/Math.max(1,size);
        const internalLinks=ids.reduce((sum,id)=>sum+Array.from(mutualAdj.get(id)||[]).filter(other=>memberSet.has(other)).length,0)/2;
        const possibleLinks=size*(size-1)/2;
        const cohesion=possibleLinks?internalLinks/possibleLinks:0;
        const externalPositive=responses.reduce((sum,response)=>{
          const from=Number(response.student_id);
          if(memberSet.has(from))return sum;
          return sum+["seat_positive","birthday_positive"].reduce((n,key)=>n+(response.answers?.[key]||[]).filter(choice=>memberSet.has(Number(choice.student_id))).length,0);
        },0);
        return {ids,size,averagePositive,averageNegative,highStatusShare,internalLinks,cohesion,externalPositive,linksPerMember:internalLinks/Math.max(1,size)};
      });
      const maxMetric=key=>Math.max(0,...leadershipRaw.map(group=>group[key]));
      const leadershipMax={averagePositive:maxMetric("averagePositive"),externalPositive:maxMetric("externalPositive"),highStatusShare:maxMetric("highStatusShare"),cohesion:maxMetric("cohesion"),linksPerMember:maxMetric("linksPerMember"),size:maxMetric("size"),averageNegative:maxMetric("averageNegative")};
      const leaderScores=leadershipRaw.map(group=>{
        const norm=key=>leadershipMax[key]>0?group[key]/leadershipMax[key]:0;
        const positiveScore=norm("averagePositive")*.28+norm("externalPositive")*.20+norm("highStatusShare")*.18+norm("cohesion")*.14+norm("linksPerMember")*.12+norm("size")*.08;
        const negativePenalty=norm("averageNegative")*.12;
        return {...group,score:positiveScore-negativePenalty};
      });
      let leaderGroupIndex=-1;
      if(leaderScores.length)leaderGroupIndex=leaderScores.reduce((best,group,index)=>group.score>leaderScores[best].score?index:best,0);
      // Самая слабая микрогруппа определяется по тому же совокупному индексу; сравнение имеет смысл при наличии минимум двух групп.
      let weakestGroupIndex=-1;
      if(leaderScores.length>1)weakestGroupIndex=leaderScores.reduce((weakest,group,index)=>group.score<leaderScores[weakest].score?index:weakest,0);
      // Карточки располагаются по рассчитанному индексу лидерства:
      // самая сильная микрогруппа первой, самая слабая — последней.
      // Цвета сохраняют ту же классификацию, что и ореолы на социограмме.
      const microGroupCards=Array.from(microGroupsGrid.children);
      microGroupCards.forEach((card,index)=>{
        const isLeader=index===leaderGroupIndex;
        const isWeakest=weakestGroupIndex>=0&&index===weakestGroupIndex&&!isLeader;
        card.classList.add(isLeader?"is-leader":isWeakest?"is-weakest":"is-middle");
      });
      const rankedGroupIndexes=leaderScores
        .map((group,index)=>({index,score:group.score}))
        .sort((a,b)=>b.score-a.score||a.index-b.index);
      rankedGroupIndexes.forEach((item,rank)=>{
        const card=microGroupCards[item.index];
        if(!card)return;
        const title=card.querySelector(".socio-climate-group-head strong");
        if(title)title.textContent="Микрогруппа "+(rank+1);
        microGroupsGrid.append(card);
      });
      // Радиальная композиция: лидер в центре, остальные микрогруппы вокруг,
      // статусные категории — отдельными компактными островками по внешнему кольцу.
      // Увеличенный шаг рассчитан с запасом под внешний контур кружка и подпись ученика.
      // Это предотвращает визуальное наложение соседних карточек даже при длинных фамилиях.
      const nodeGap=190,nodeRadius=55,groupGap=220,categoryGap=170;
      const groupData=orderedGroups.map(ids=>{
        const members=ids.map(id=>byId.get(id)).filter(Boolean).sort((a,b)=>(positiveDegree.get(b.id)||0)-(positiveDegree.get(a.id)||0)||positiveTotal(b.id)-positiveTotal(a.id)||a.name.localeCompare(b.name,"ru"));
        const radius=members.length>1?Math.max(58,(members.length-1)*nodeGap/(Math.PI*2)):0;
        return {members,radius};
      });
      const placeGroup=(group,cx,cy)=>{
        const count=group.members.length;
        group.members.forEach((st,j)=>{
          if(count===1){positions.set(st.id,{x:cx,y:cy});return;}
          const angle=-Math.PI/2+j*Math.PI*2/count;
          positions.set(st.id,{x:cx+Math.cos(angle)*group.radius,y:cy+Math.sin(angle)*group.radius});
        });
      };
      const leaderGroup=leaderGroupIndex>=0?groupData[leaderGroupIndex]:null;
      const otherGroups=groupData.map((group,index)=>({group,index})).filter(item=>item.index!==leaderGroupIndex);
      const leaderRadius=leaderGroup?.radius||nodeRadius;
      let groupClusterRadius=leaderRadius;
      placeGroup(leaderGroup||{members:[],radius:0},0,0);
      if(otherGroups.length){
        const maxOtherRadius=Math.max(nodeRadius,...otherGroups.map(item=>item.group.radius));
        const count=otherGroups.length;
        const ringForSeparation=count>1?(2*maxOtherRadius+groupGap)/(2*Math.sin(Math.PI/count)):0;
        const groupRingRadius=Math.max(leaderRadius+maxOtherRadius+groupGap,ringForSeparation);
        otherGroups.forEach((item,index)=>{
          const angle=-Math.PI/2+index*Math.PI*2/count;
          const cx=Math.cos(angle)*groupRingRadius,cy=Math.sin(angle)*groupRingRadius;
          placeGroup(item.group,cx,cy);
          groupClusterRadius=Math.max(groupClusterRadius,Math.hypot(cx,cy)+item.group.radius);
        });
      }

      // Участники вне микрогрупп располагаются вокруг общего ядра.
      // Внутри каждой категории — одинаковый шаг между узлами; между категориями
      // оставлен увеличенный интервал, чтобы статусы визуально не смешивались.
      const statusBuckets=[
        {key:"stars",test:st=>statusInfo(st).label==="Звёзды"},
        {key:"preferred",test:st=>statusInfo(st).label==="Предпочитаемые"},
        {key:"accepted",test:st=>statusInfo(st).label==="Принятые"},
        {key:"isolated",test:st=>positiveTotal(st.id)===0&&negativeTotal(st.id)===0},
        {key:"rejected",test:st=>statusInfo(st).label==="Низкая частота положительных выборов"||(positiveTotal(st.id)===0&&negativeTotal(st.id)>0)}
      ].map(category=>({...category,members:ungroupedStudents.filter(category.test).sort((a,b)=>positiveTotal(b.id)-positiveTotal(a.id)||negativeTotal(a.id)-negativeTotal(b.id)||a.name.localeCompare(b.name,"ru"))})).filter(category=>category.members.length);
      const statusNodeGap=175,statusColumns=5;
      const statusBlocks=statusBuckets.map(category=>{
        const cols=Math.min(statusColumns,category.members.length);
        const rows=Math.ceil(category.members.length/cols);
        const width=Math.max(0,(cols-1)*statusNodeGap);
        const height=Math.max(0,(rows-1)*statusNodeGap);
        const radius=Math.hypot(width/2,height/2)+nodeRadius;
        return {...category,cols,rows,width,height,radius};
      });
      if(statusBlocks.length){
        const maxBlockRadius=Math.max(...statusBlocks.map(block=>block.radius));
        const count=statusBlocks.length;
        const ringForSeparation=count>1?(2*maxBlockRadius+categoryGap)/(2*Math.sin(Math.PI/count)):0;
        const statusRingRadius=Math.max(groupClusterRadius+maxBlockRadius+categoryGap,ringForSeparation);
        statusBlocks.forEach((block,index)=>{
          const angle=-Math.PI/2+index*Math.PI*2/count;
          const cx=Math.cos(angle)*statusRingRadius,cy=Math.sin(angle)*statusRingRadius;
          block.members.forEach((st,memberIndex)=>{
            const col=memberIndex%block.cols,row=Math.floor(memberIndex/block.cols);
            const rowCount=Math.min(block.cols,block.members.length-row*block.cols);
            const rowWidth=(rowCount-1)*statusNodeGap;
            const startX=cx-rowWidth/2;
            const x=startX+col*statusNodeGap;
            const y=cy+(row-(block.rows-1)/2)*statusNodeGap;
            positions.set(st.id,{x,y});
          });
        });
      }
      const nodeList=students.map(st=>positions.get(st.id)).filter(Boolean);
      const nodePadding=180;
      const allX=nodeList.map(p=>p.x),allY=nodeList.map(p=>p.y);
      const minX=Math.min(0,...allX)-nodePadding;
      const maxX=Math.max(0,...allX)+nodePadding;
      const minY=Math.min(0,...allY)-nodePadding;
      const maxY=Math.max(0,...allY)+nodePadding;
      positions.forEach(point=>{point.x-=minX;point.y-=minY;});
      svg.setAttribute("viewBox","0 0 "+(maxX-minX)+" "+(maxY-minY));

      const backgroundDefs=svgEl("defs");
      const backgroundGradient=svgEl("linearGradient",{id:"sociogram-bg-gradient",x1:"0",y1:"0",x2:"1",y2:"1"});
      backgroundGradient.append(
        svgEl("stop",{offset:"0%","stop-color":"#f5fbf5"}),
        svgEl("stop",{offset:"52%","stop-color":"#eaf4eb"}),
        svgEl("stop",{offset:"100%","stop-color":"#e1eee4"})
      );
      const leafPattern=svgEl("pattern",{id:"sociogram-leaf-pattern",width:72,height:72,patternUnits:"userSpaceOnUse"});
      leafPattern.append(
        svgEl("path",{d:"M12 35 Q17 17 34 13 Q31 30 12 35Z",fill:"#7aa889",opacity:".10"}),
        svgEl("path",{d:"M12 35 Q24 26 34 13",fill:"none",stroke:"#648f73","stroke-width":1,opacity:".13"}),
        svgEl("circle",{cx:57,cy:55,r:1.4,fill:"#7aa889",opacity:".16"})
      );
      backgroundDefs.append(backgroundGradient,leafPattern);
      svg.append(backgroundDefs);
      svg.append(svgEl("rect",{x:0,y:0,width:"100%",height:"100%",fill:"url(#sociogram-bg-gradient)"}));
      svg.append(svgEl("rect",{x:0,y:0,width:"100%",height:"100%",fill:"url(#sociogram-leaf-pattern)"}));
      svg.append(svgEl("rect",{x:10,y:10,width:"calc(100% - 20px)",height:"calc(100% - 20px)",rx:28,fill:"none",stroke:"#91b59a","stroke-width":2,opacity:".45"}));

      // Небольшое доступное окно с объяснением позиции выбранной микрогруппы.
      const groupInfoOverlay=document.createElement("div");
      groupInfoOverlay.className="socio-group-info-overlay";
      groupInfoOverlay.hidden=true;
      groupInfoOverlay.setAttribute("role","presentation");
      const groupInfoDialog=document.createElement("section");
      groupInfoDialog.className="socio-group-info-dialog";
      groupInfoDialog.setAttribute("role","dialog");
      groupInfoDialog.setAttribute("aria-modal","true");
      groupInfoDialog.setAttribute("aria-labelledby","socioGroupInfoTitle");
      const groupInfoClose=document.createElement("button");
      groupInfoClose.type="button";groupInfoClose.className="socio-group-info-close";
      groupInfoClose.textContent="×";groupInfoClose.setAttribute("aria-label","Закрыть описание микрогруппы");
      const groupInfoKicker=document.createElement("p");groupInfoKicker.className="socio-group-info-kicker";
      const groupInfoTitle=document.createElement("h2");groupInfoTitle.className="socio-group-info-title";groupInfoTitle.id="socioGroupInfoTitle";
      const groupInfoSummary=document.createElement("p");groupInfoSummary.className="socio-group-info-summary";
      const groupInfoPlain=document.createElement("p");groupInfoPlain.className="socio-group-info-plain";
      const groupInfoMetrics=document.createElement("div");groupInfoMetrics.className="socio-group-info-metrics";
      const groupInfoNote=document.createElement("p");groupInfoNote.className="socio-group-info-note";
      const groupInfoScrollHint=document.createElement("div");
      groupInfoScrollHint.className="socio-group-info-scroll-hint";
      groupInfoScrollHint.setAttribute("aria-hidden","true");
      const groupInfoScrollArrow=document.createElement("span");
      groupInfoScrollArrow.className="socio-group-info-scroll-arrow";
      groupInfoScrollArrow.textContent="⌄";
      const groupInfoScrollLabel=document.createElement("span");
      groupInfoScrollLabel.textContent="Листайте вниз — продолжение описания";
      groupInfoScrollHint.append(groupInfoScrollArrow,groupInfoScrollLabel);
      groupInfoDialog.append(groupInfoClose,groupInfoKicker,groupInfoTitle,groupInfoSummary,groupInfoPlain,groupInfoMetrics,groupInfoNote,groupInfoScrollHint);
      const updateGroupInfoScrollHint=()=>{
        const canScroll=groupInfoDialog.scrollHeight>groupInfoDialog.clientHeight+24;
        const reachedBottom=groupInfoDialog.scrollTop+groupInfoDialog.clientHeight>=groupInfoDialog.scrollHeight-14;
        groupInfoScrollHint.hidden=!canScroll||reachedBottom;
      };
      groupInfoDialog.addEventListener("scroll",updateGroupInfoScrollHint,{passive:true});
      groupInfoOverlay.append(groupInfoDialog);
      const closeGroupInfo=()=>{groupInfoOverlay.hidden=true;groupInfoOverlay.remove();};
      groupInfoClose.addEventListener("click",closeGroupInfo);
      groupInfoOverlay.addEventListener("click",event=>{if(event.target===groupInfoOverlay)closeGroupInfo();});
      const groupMetricNumber=value=>Number(value||0).toLocaleString("ru-RU",{maximumFractionDigits:1});
      const showGroupInfo=index=>{
        const metrics=leaderScores[index];if(!metrics)return;
        const rank=leaderScores.filter(item=>item.score>metrics.score).length+1;
        const total=leaderScores.length;
        const isLeader=index===leaderGroupIndex;
        const isWeakest=index===weakestGroupIndex;
        const title=isLeader?"Лидирующая микрогруппа":isWeakest?"Микрогруппа с наименее благоприятным социометрическим положением":"Микрогруппа промежуточного социометрического положения";
        groupInfoKicker.textContent="Положение среди выявленных микрогрупп · "+rank+" из "+total;
        groupInfoTitle.textContent=title;
        groupInfoPlain.textContent="Как понимать место группы? Это её относительная позиция среди обнаруженных микрогрупп по результатам именно этого опроса: насколько часто её участников выбирают, есть ли положительные связи за пределами объединения, насколько взаимны связи внутри него и сколько отрицательных выборов они получают. Первое место означает наиболее благоприятное сочетание этих показателей, последнее — наименее благоприятное, промежуточное — сочетание между ними. Это не оценка ценности детей и не постоянный ярлык: результаты могут меняться и требуют сопоставления с наблюдением и беседой.";
        const positives=groupMetricNumber(metrics.averagePositive);
        const external=groupMetricNumber(metrics.externalPositive);
        const high=groupMetricNumber(metrics.highStatusShare*100)+"%";
        const cohesion=groupMetricNumber(metrics.cohesion*100)+"%";
        const negative=groupMetricNumber(metrics.averageNegative);
        if(isLeader){
          groupInfoSummary.textContent="Психологическая характеристика. Эта микрогруппа занимает наиболее благоприятную позицию: её участников в среднем чаще выбирают положительно, а её связи могут выходить за пределы собственного круга. Внутри объединения может ощущаться принятие, уверенность и взаимная поддержка; участникам нередко проще объединяться, договариваться и влиять на общие решения. На других одноклассников такая группа может влиять через пример, нормы общения, приглашение к совместным делам и признание — как объединяя класс, так и невольно усиливая разделение на «своих» и «не своих». Лидерство здесь не означает, что каждый участник популярен или что группа всегда действует конструктивно: это характеристика группового положения, а не личностная оценка.";
        }else if(isWeakest){
          groupInfoSummary.textContent="Психологическая характеристика. У этой микрогруппы наиболее уязвимое положение среди выявленных объединений: её участников реже выбирают положительно, связи с остальным классом могут быть ограниченными, а отрицательные выборы — заметнее. В такой ситуации участники могут переживать недостаток принятия, неуверенность, настороженность или ощущение дистанции от класса; иногда собственный круг становится для них важной опорой и источником принадлежности. На других учеников группа может влиять менее заметно, но её обособленность способна усиливать дистанцию между подгруппами; при этом отдельные участники могут искать контакт и становиться мостом между ними. Это возможные переживания и механизмы, а не вывод о чувствах конкретных детей: их нельзя установить по одним выборам. Низкая позиция не означает, что дети хуже других или что группа обязательно отвергаема во всех ситуациях.";
        }else{
          groupInfoSummary.textContent="Психологическая характеристика. Это объединение занимает промежуточное положение: у него есть взаимные связи и определённая поддержка внутри своего круга, однако по совокупности показателей оно уступает лидирующей группе и превосходит группу с наименее благоприятной позицией. Участники могут ощущать принадлежность и комфорт в своём кругу, но при этом не всегда иметь заметное влияние на весь класс или устойчивые контакты за его пределами. На коллектив такая микрогруппа может влиять через дружеские связи, локальные инициативы и посредничество между другими учениками; её роль зависит от открытости внешним контактам и характера внутренних отношений. Промежуточное положение не означает пассивность или отсутствие значимости: группа может быть важной опорой для своих участников и связующим звеном в классе.";
        }
        groupInfoMetrics.replaceChildren();
        const metricItems=[
          ["+"+positives,"Среднее число полученных положительных выборов на одного участника"],
          [external,"Положительные выборы от учеников вне микрогруппы"],
          [high,"Доля участников с высоким социометрическим статусом"],
          [cohesion,"Внутренняя взаимосвязанность: доля взаимных связей от возможных"],
          [groupMetricNumber(metrics.internalLinks),"Число взаимных связей внутри микрогруппы"],
          ["−"+negative,"Среднее число полученных отрицательных выборов на одного участника"]
        ];
        metricItems.forEach(([value,label])=>{
          const card=document.createElement("div");card.className="socio-group-info-metric";
          const strong=document.createElement("strong");strong.textContent=value;
          const caption=document.createElement("span");caption.textContent=label;
          card.append(strong,caption);groupInfoMetrics.append(card);
        });
        groupInfoNote.textContent="Позиция рассчитывается сравнительно — по совокупности показателей: среднее число положительных выборов (28%), внешние положительные выборы (20%), доля участников с высоким статусом (18%), внутренняя сплочённость (14%), взаимные связи на участника (12%), численность (8%); среднее число отрицательных выборов учитывается как понижающий фактор (до 12%). Это характеристика результатов данной социометрии, а не постоянная характеристика детей или доказательство причин их поведения.";
        groupInfoDialog.scrollTop=0;
        document.body.append(groupInfoOverlay);groupInfoOverlay.hidden=false;
        requestAnimationFrame(updateGroupInfoScrollHint);
        groupInfoClose.focus();
      };
      const makeGroupHaloInteractive=(halo,index,label)=>{
        halo.setAttribute("role","button");halo.setAttribute("tabindex","0");
        halo.setAttribute("aria-label","Открыть описание: "+label);
        halo.addEventListener("click",()=>showGroupInfo(index));
        halo.addEventListener("keydown",event=>{if(event.key==="Enter"||event.key===" "){event.preventDefault();showGroupInfo(index);}});
      };
      groupInfoOverlay.addEventListener("keydown",event=>{if(event.key==="Escape")closeGroupInfo();});

      // Все микрогруппы, кроме лидирующей и самой слабой, получают синий ореол.
      groupData.forEach((group,index)=>{
        if(index===leaderGroupIndex||index===weakestGroupIndex)return;
        const points=group.members.map(member=>positions.get(member.id)).filter(Boolean);
        if(!points.length)return;
        const center={x:points.reduce((sum,p)=>sum+p.x,0)/points.length,y:points.reduce((sum,p)=>sum+p.y,0)/points.length};
        const radius=Math.max(48,...points.map(p=>Math.hypot(p.x-center.x,p.y-center.y)))+66;
        const halo=svgEl("circle",{class:"socio-sociogram-group-halo",cx:center.x,cy:center.y,r:radius});
        const haloTitle=svgEl("title");haloTitle.textContent="Микрогруппа промежуточного социометрического положения";halo.append(haloTitle);
        makeGroupHaloInteractive(halo,index,"микрогруппа промежуточного социометрического положения");svg.append(halo);
      });

      if(leaderGroupIndex>=0){
        const leader=groupData[leaderGroupIndex];
        const leaderPoints=leader.members.map(member=>positions.get(member.id)).filter(Boolean);
        if(leaderPoints.length){
          const center={x:leaderPoints.reduce((sum,p)=>sum+p.x,0)/leaderPoints.length,y:leaderPoints.reduce((sum,p)=>sum+p.y,0)/leaderPoints.length};
          const radius=Math.max(48,...leaderPoints.map(p=>Math.hypot(p.x-center.x,p.y-center.y)))+66;
          const halo=svgEl("circle",{class:"socio-sociogram-leader-halo",cx:center.x,cy:center.y,r:radius});
          const haloTitle=svgEl("title");haloTitle.textContent="Лидирующая микрогруппа";halo.append(haloTitle);
          makeGroupHaloInteractive(halo,leaderGroupIndex,"лидирующая микрогруппа");svg.append(halo);
        }
      }
      if(weakestGroupIndex>=0){
        const weakest=groupData[weakestGroupIndex];
        const weakestPoints=weakest.members.map(member=>positions.get(member.id)).filter(Boolean);
        if(weakestPoints.length){
          const center={x:weakestPoints.reduce((sum,p)=>sum+p.x,0)/weakestPoints.length,y:weakestPoints.reduce((sum,p)=>sum+p.y,0)/weakestPoints.length};
          const radius=Math.max(48,...weakestPoints.map(p=>Math.hypot(p.x-center.x,p.y-center.y)))+66;
          const halo=svgEl("circle",{class:"socio-sociogram-weakest-halo",cx:center.x,cy:center.y,r:radius});
          const haloTitle=svgEl("title");haloTitle.textContent="Микрогруппа с наименее благоприятным социометрическим положением";halo.append(haloTitle);
          makeGroupHaloInteractive(halo,weakestGroupIndex,"микрогруппа с наименее благоприятным социометрическим положением");svg.append(halo);
        }
      }

      const relationColors={
        seat_positive:{color:"#299765",dash:"",label:"Парта — положительная"},
        birthday_positive:{color:"#4388c7",dash:"",label:"День рождения — положительная"},
        seat_negative:{color:"#d66b5e",dash:"9 7",label:"Парта — отрицательная"},
        birthday_negative:{color:"#9a72b8",dash:"3 7",label:"День рождения — отрицательная"}
      };
      const relationGroups=new Map();
      mutualRelations.forEach(rel=>{
        const pair=[Math.min(rel.from,rel.to),Math.max(rel.from,rel.to)].join(":");
        if(!relationGroups.has(pair))relationGroups.set(pair,[]);
        relationGroups.get(pair).push(rel);
      });
      relationGroups.forEach(relations=>{
        const first=relations[0],a=positions.get(first.from),b=positions.get(first.to);
        if(!a||!b)return;
        const dx=b.x-a.x,dy=b.y-a.y,length=Math.hypot(dx,dy)||1,nx=-dy/length,ny=dx/length;
        relations.forEach((rel,index)=>{
          const style=relationColors[rel.key]||relationColors.seat_positive;
          const offset=(index-(relations.length-1)/2)*8;
          const line=svgEl("line",{x1:a.x+nx*offset,y1:a.y+ny*offset,x2:b.x+nx*offset,y2:b.y+ny*offset,stroke:style.color,"stroke-width":rel.key.includes("negative")?3:4,"stroke-linecap":"round",opacity:.88});
          if(style.dash)line.setAttribute("stroke-dasharray",style.dash);
          const title=svgEl("title");title.textContent=(byId.get(rel.from)?.name||"Ученик")+" ↔ "+(byId.get(rel.to)?.name||"Ученик")+" · "+style.label;
          line.append(title);svg.append(line);
          [a,b].forEach(point=>svg.append(svgEl("circle",{cx:point.x+nx*offset,cy:point.y+ny*offset,r:3.5,fill:style.color})));
        });
      });
      students.forEach(st=>{
        const point=positions.get(st.id);if(!point)return;
        const info=statusInfo(st),genderRaw=String(st.gender||"").trim().toUpperCase();
        const gender=genderRaw.replace(/Ё/g,"Е");
        const genderClass=(["Ж","ЖЕН","ЖЕНСКИЙ","F","FEMALE","GIRL"].includes(gender)||gender.startsWith("ЖЕН"))?"girl":(["М","МУЖ","МУЖСКИЙ","M","MALE","BOY"].includes(gender)||gender.startsWith("МУЖ"))?"boy":"unknown";
        const node=svgEl("g",{class:"socio-sociogram-node",transform:"translate("+point.x+" "+point.y+")"});
        const title=svgEl("title");
        title.textContent=st.name+" · "+(genderClass==="girl"?"Девочка":genderClass==="boy"?"Мальчик":"Пол не указан")+" · "+info.label+" · положительных выборов: "+positiveTotal(st.id)+" · отрицательных: "+negativeTotal(st.id);
        node.append(title);
        node.append(svgEl("circle",{r:31,fill:"none",stroke:info.color,"stroke-width":5}));
        if(negativeTotal(st.id)>0)node.append(svgEl("circle",{r:37,fill:"none",stroke:"#d66b5e","stroke-width":2,"stroke-dasharray":"5 5"}));
        const genderSymbol=svgEl("foreignObject",{x:-27,y:-27,width:54,height:54});
        const genderIcon=document.createElement("div");
        genderIcon.setAttribute("xmlns","http://www.w3.org/1999/xhtml");
        genderIcon.style.cssText="width:54px;height:54px;display:flex;align-items:center;justify-content:center;font-family:system-ui,'Apple Color Emoji','Segoe UI Emoji','Noto Color Emoji',sans-serif;font-size:38px;line-height:1;";
        genderIcon.textContent=genderClass==="girl"?"💁‍♀️":genderClass==="boy"?"💁‍♂️":"";genderIcon.hidden=genderClass==="unknown";
        genderSymbol.append(genderIcon);
        node.append(genderSymbol);
        const parts=String(st.name||"Ученик").trim().split(/\s+/).filter(Boolean);
        const shortName=(parts[0]||"Ученик")+(parts[1]?" "+Array.from(parts[1])[0]+".":"");
        const label=svgEl("text",{x:0,y:54,"text-anchor":"middle","font-size":12,"font-weight":750,fill:"#263a30"});
        label.textContent=shortName;
        node.append(label);
        if(negativeTotal(st.id)>0){
          const badge=svgEl("g",{transform:"translate(34 -34)"});
          badge.append(svgEl("circle",{r:11,fill:"#d66b5e",stroke:"#fff","stroke-width":2}));
          const count=svgEl("text",{x:0,y:4,"text-anchor":"middle","font-size":10,"font-weight":800,fill:"#fff"});count.textContent=String(Math.min(negativeTotal(st.id),99));badge.append(count);node.append(badge);
        }
        svg.append(node);
      });
      if(!students.length){
        const empty=svgEl("text",{x:centerX,y:centerY,"text-anchor":"middle","font-size":22,fill:"#75847a"});empty.textContent="Нет данных для построения схемы";svg.append(empty);
      }
      sociogramScroll.append(svg);
      // Подгоняем область SVG под фактические границы всех узлов и связей,
      // чтобы ни один ученик не обрезался при первом открытии схемы.
      try{
        const graphBounds=svg.getBBox(),graphPadding=105;
        if(graphBounds.width>0&&graphBounds.height>0){
          const left=graphBounds.x-graphPadding,top=graphBounds.y-graphPadding;
          svg.setAttribute("viewBox",[left,top,graphBounds.width+graphPadding*2,graphBounds.height+graphPadding*2].join(" "));
        }
      }catch(_){/* Если браузер не поддерживает getBBox до показа SVG, остаётся исходный viewBox. */}

      const sociogramOpenButton=document.createElement("button");
      sociogramOpenButton.type="button";
      sociogramOpenButton.className="primary-btn sociogram-open-button";
      sociogramOpenButton.textContent="Открыть интерактивную социограмму";
      sociogramOpenButton.setAttribute("aria-haspopup","dialog");

      const sociogramModal=document.createElement("div");
      sociogramModal.className="socio-sociogram-overlay";
      sociogramModal.hidden=true;
      const sociogramWarning=document.createElement("section");
      sociogramWarning.className="socio-sociogram-orientation-warning";
      sociogramWarning.setAttribute("role","alertdialog");
      sociogramWarning.setAttribute("aria-modal","true");
      sociogramWarning.setAttribute("aria-labelledby","socioSociogramOrientationTitle");
      const warningIcon=document.createElement("span");warningIcon.className="socio-sociogram-warning-icon";warningIcon.textContent="📱";
      const warningTitle=document.createElement("h2");warningTitle.id="socioSociogramOrientationTitle";warningTitle.textContent="Поверните телефон горизонтально";
      const warningText=document.createElement("p");warningText.textContent="Интерактивная социограмма большого класса удобнее для просмотра в альбомной ориентации. Разверните устройство — схема автоматически откроется на весь экран.";
      const warningClose=document.createElement("button");warningClose.type="button";warningClose.className="socio-sociogram-warning-close";warningClose.textContent="Закрыть";
      sociogramWarning.append(warningIcon,warningTitle,warningText,warningClose);
      sociogramModal.setAttribute("role","dialog");
      sociogramModal.setAttribute("aria-modal","true");
      sociogramModal.setAttribute("aria-label","Интерактивная социограмма класса");
      const sociogramDialog=document.createElement("section");
      sociogramDialog.className="socio-sociogram-dialog";
      const sociogramClose=document.createElement("button");
      sociogramClose.type="button";
      sociogramClose.className="socio-sociogram-close socio-sociogram-floating-close";
      sociogramClose.textContent="Закрыть ✕";
      sociogramClose.setAttribute("aria-label","Закрыть интерактивную социограмму");
      const descriptionToggle=document.createElement("button");
      descriptionToggle.type="button";
      descriptionToggle.className="socio-sociogram-description-toggle";
      descriptionToggle.textContent="☰ Описание значений";
      descriptionToggle.setAttribute("aria-expanded","false");
      const descriptionDrawer=document.createElement("aside");
      descriptionDrawer.className="socio-sociogram-description-drawer";
      descriptionDrawer.setAttribute("aria-label","Описание значений социограммы");
      const descriptionHeading=document.createElement("div");
      descriptionHeading.className="socio-sociogram-description-heading";
      descriptionHeading.textContent="Как читать социограмму";
      const descriptionClose=document.createElement("button");
      descriptionClose.type="button";
      descriptionClose.className="socio-sociogram-description-close";
      descriptionClose.textContent="Закрыть ✕";
      descriptionClose.setAttribute("aria-label","Закрыть описание");
      const descriptionHead=document.createElement("div");
      descriptionHead.className="socio-sociogram-description-head";
      descriptionHead.append(descriptionHeading,descriptionClose);
      descriptionDrawer.append(descriptionHead,legendScroll);
      const setDescriptionOpen=open=>{
        sociogramModal.classList.toggle("is-description-open",open);
        descriptionToggle.setAttribute("aria-expanded",String(open));
        descriptionToggle.textContent=open?"☰ Скрыть описание":"☰ Описание значений";
      };
      descriptionToggle.addEventListener("click",()=>setDescriptionOpen(!sociogramModal.classList.contains("is-description-open")));
      descriptionClose.addEventListener("click",()=>setDescriptionOpen(false));
      const sociogramModalContent=document.createElement("div");
      sociogramModalContent.className="socio-analysis socio-sociogram-modal-content";
      const orientationHint=document.createElement("p");
      orientationHint.className="socio-sociogram-orientation-hint";
      orientationHint.textContent="Для просмотра всей схемы разверните телефон горизонтально. В альбомной ориентации карта откроется на весь экран.";
      sociogramModalContent.append(sociogramScroll,orientationHint);
      let sociogramZoom=1,sociogramFitZoom=1;
      const clampSociogramZoom=value=>Math.max(sociogramFitZoom,Math.min(4,Number(value)||sociogramFitZoom));
      // Масштабируем SVG в пикселях, не меняя процентную ширину контейнера.
      // Все события колеса/жеста объединяются в один кадр, чтобы не создавать
      // очередь конкурирующих перерасчётов scrollWidth и scrollHeight.
      let zoomFrame=0,zoomFrame2=0,pendingZoomPoint=null;
      const zoomAt=(nextZoom,clientX,clientY)=>{
        sociogramZoom=clampSociogramZoom(nextZoom);
        pendingZoomPoint={zoom:sociogramZoom,x:clientX,y:clientY};
        if(zoomFrame)return;
        zoomFrame=requestAnimationFrame(()=>{
          zoomFrame=0;
          const pending=pendingZoomPoint;
          if(!pending||!sociogramModal.isConnected)return;
          const rect=sociogramScroll.getBoundingClientRect();
          const focalX=pending.x==null?rect.width/2:pending.x-rect.left;
          const focalY=pending.y==null?rect.height/2:pending.y-rect.top;
          const oldWidth=Math.max(1,sociogramScroll.scrollWidth),oldHeight=Math.max(1,sociogramScroll.scrollHeight);
          const relativeX=(sociogramScroll.scrollLeft+focalX)/oldWidth;
          const relativeY=(sociogramScroll.scrollTop+focalY)/oldHeight;
          svg.style.width=Math.max(1,rect.width*pending.zoom)+"px";
          svg.style.height="auto";
          // Снимаем CSS-ограничение 78vh: иначе увеличенная схема
          // визуально обрезается по высоте и верхние узлы недоступны прокрутке.
          svg.style.maxHeight="none";
          svg.style.margin="0 auto";
          if(zoomFrame2)cancelAnimationFrame(zoomFrame2);
          zoomFrame2=requestAnimationFrame(()=>{
            zoomFrame2=0;
            if(!sociogramModal.isConnected)return;
            const newWidth=Math.max(1,sociogramScroll.scrollWidth),newHeight=Math.max(1,sociogramScroll.scrollHeight);
            sociogramScroll.scrollLeft=Math.max(0,relativeX*newWidth-focalX);
            sociogramScroll.scrollTop=Math.max(0,relativeY*newHeight-focalY);
          });
        });
      };
      sociogramScroll.addEventListener("wheel",event=>{
        event.preventDefault();
        zoomAt(sociogramZoom*Math.exp(-event.deltaY*.002),event.clientX,event.clientY);
      },{passive:false});
      let touchStartDistance=0,touchStartZoom=1,touchStartX=0,touchStartY=0,lastTouchX=0,lastTouchY=0;
      const touchDistance=touches=>Math.hypot(touches[0].clientX-touches[1].clientX,touches[0].clientY-touches[1].clientY);
      const touchMidpoint=touches=>({x:(touches[0].clientX+touches[1].clientX)/2,y:(touches[0].clientY+touches[1].clientY)/2});
      sociogramScroll.addEventListener("touchstart",event=>{
        if(event.touches.length===2){
          touchStartDistance=touchDistance(event.touches);touchStartZoom=sociogramZoom;
          const mid=touchMidpoint(event.touches);touchStartX=mid.x;touchStartY=mid.y;
        }else if(event.touches.length===1){lastTouchX=event.touches[0].clientX;lastTouchY=event.touches[0].clientY;}
      },{passive:true});
      sociogramScroll.addEventListener("touchmove",event=>{
        if(event.touches.length===2){
          event.preventDefault();
          const distance=touchDistance(event.touches),mid=touchMidpoint(event.touches);
          if(touchStartDistance>0)zoomAt(touchStartZoom*distance/touchStartDistance,mid.x,mid.y);
        }else if(event.touches.length===1){
          event.preventDefault();
          const touch=event.touches[0];
          sociogramScroll.scrollLeft-=touch.clientX-lastTouchX;
          sociogramScroll.scrollTop-=touch.clientY-lastTouchY;
          lastTouchX=touch.clientX;lastTouchY=touch.clientY;
        }
      },{passive:false});
      let mousePanning=false,mousePanMoved=false,mousePointerId=null,mouseStartX=0,mouseStartY=0,mouseX=0,mouseY=0;
      sociogramScroll.addEventListener("pointerdown",event=>{
        if(event.pointerType!=="mouse"||event.button!==0)return;
        // Не захватываем указатель при обычном клике по SVG-ореолу:
        // захват до начала перетаскивания перехватывает click и не даёт
        // обработчику микрогруппы открыть окно описания на компьютере.
        mousePanning=true;mousePanMoved=false;mousePointerId=event.pointerId;
        mouseStartX=mouseX=event.clientX;mouseStartY=mouseY=event.clientY;
      });
      sociogramScroll.addEventListener("pointermove",event=>{
        if(!mousePanning||event.pointerId!==mousePointerId)return;
        if(!mousePanMoved){
          if(Math.hypot(event.clientX-mouseStartX,event.clientY-mouseStartY)<5)return;
          mousePanMoved=true;
          sociogramScroll.setPointerCapture(event.pointerId);
        }
        event.preventDefault();
        sociogramScroll.scrollLeft-=event.clientX-mouseX;
        sociogramScroll.scrollTop-=event.clientY-mouseY;
        mouseX=event.clientX;mouseY=event.clientY;
      });
      const stopMousePan=event=>{
        if(event&&mousePointerId!==null&&event.pointerId!==mousePointerId)return;
        mousePanning=false;mousePanMoved=false;mousePointerId=null;
      };
      sociogramScroll.addEventListener("pointerup",stopMousePan);
      sociogramScroll.addEventListener("pointercancel",stopMousePan);
      sociogramDialog.append(sociogramModalContent);
      sociogramModal.append(sociogramWarning,sociogramDialog,sociogramClose,descriptionToggle,descriptionDrawer);

      let previousBodyOverflow="",refitOnViewportChange=null;
      const closeSociogram=()=>{
        sociogramModal.hidden=true;
        sociogramModal.remove();
        document.body.style.overflow=previousBodyOverflow;
        document.removeEventListener("keydown",sociogramEscapeHandler);
        window.removeEventListener("resize",syncSociogramOrientation);
        window.removeEventListener("orientationchange",syncSociogramOrientation);
        if(refitOnViewportChange){
          window.removeEventListener("resize",refitOnViewportChange);
          window.removeEventListener("orientationchange",refitOnViewportChange);
          refitOnViewportChange=null;
        }
        sociogramModal.classList.remove("is-landscape-map","is-portrait-warning","is-desktop-map","is-description-open");
        descriptionToggle.setAttribute("aria-expanded","false");
        sociogramOpenButton.focus();
      };
      const sociogramEscapeHandler=event=>{
        if(event.key==="Escape"&&!sociogramModal.hidden)closeSociogram();
      };
      const syncSociogramOrientation=()=>{
        const isOpen=!sociogramModal.hidden;
        const isMobile=window.matchMedia("(max-width: 1024px)").matches;
        const mobilePortrait=isMobile&&window.matchMedia("(orientation: portrait)").matches;
        const mobileLandscape=isMobile&&window.matchMedia("(orientation: landscape)").matches;
        const desktop=!isMobile;
        sociogramModal.classList.toggle("is-portrait-warning",isOpen&&mobilePortrait);
        sociogramModal.classList.toggle("is-landscape-map",isOpen&&mobileLandscape);
        sociogramModal.classList.toggle("is-desktop-map",isOpen&&desktop);
        if(isOpen&&mobilePortrait&&document.activeElement!==warningClose)warningClose.focus({preventScroll:true});
        else if(isOpen&&(mobileLandscape||desktop)&&document.activeElement!==sociogramClose&&document.activeElement!==descriptionToggle)sociogramClose.focus({preventScroll:true});
      };
      const openSociogram=()=>{
        previousBodyOverflow=document.body.style.overflow;
        document.body.append(sociogramModal);
        sociogramModal.hidden=false;
        document.body.style.overflow="hidden";
        setDescriptionOpen(false);
        // Максимально увеличиваем схему настолько, насколько позволяет экран,
        // но не допускаем обрезания ни по ширине, ни по высоте.
        const fitSociogramToScreen=()=>{
          const box=svg.viewBox.baseVal;
          const areaWidth=Math.max(1,sociogramScroll.clientWidth);
          const areaHeight=Math.max(1,sociogramScroll.clientHeight);
          const aspect=box.width>0&&box.height>0?box.width/box.height:1;
          const fitScale=Math.min(1,areaHeight*aspect/areaWidth);
          sociogramFitZoom=Math.max(.01,fitScale);
          sociogramZoom=sociogramFitZoom;
          // Фиксированная пиксельная ширина исключает «качание» SVG,
          // возникающее при одновременном изменении процентов и полос прокрутки.
          svg.style.width=Math.max(1,areaWidth*sociogramFitZoom)+"px";
          svg.style.height="auto";
          svg.style.maxHeight="none";
          svg.style.margin="0 auto";
          sociogramScroll.scrollLeft=0;
          sociogramScroll.scrollTop=0;
        };
        sociogramFitZoom=1;
        sociogramZoom=1;
        svg.style.width="100%";svg.style.height="auto";
        sociogramScroll.scrollLeft=0;sociogramScroll.scrollTop=0;
        syncSociogramOrientation();
        requestAnimationFrame(()=>requestAnimationFrame(()=>{
          fitSociogramToScreen();
          updateLegendScrollIndicator();
        }));
        // После изменения ориентации/размера окна снова подбираем максимальный
        // масштаб, при котором вся схема остаётся внутри видимой области.
        refitOnViewportChange=()=>{
          if(sociogramModal.hidden)return;
          requestAnimationFrame(()=>requestAnimationFrame(fitSociogramToScreen));
        };
        window.addEventListener("resize",refitOnViewportChange,{passive:true});
        window.addEventListener("orientationchange",refitOnViewportChange,{passive:true});
        document.addEventListener("keydown",sociogramEscapeHandler);
        window.addEventListener("resize",syncSociogramOrientation);
        window.addEventListener("orientationchange",syncSociogramOrientation);
        if(!window.matchMedia("(max-width: 1024px) and (orientation: portrait)").matches)sociogramClose.focus();
      };
      sociogramOpenButton.addEventListener("click",openSociogram);
      sociogramClose.addEventListener("click",closeSociogram);
      warningClose.addEventListener("click",closeSociogram);
      sociogramModal.addEventListener("click",event=>{
        if(event.target===sociogramModal)closeSociogram();
      });

      sociogramPanel.append(sociogramHeroIcon,sociogramOpenButton);
      const sociogramIntro=document.createElement("div");sociogramIntro.className="socio-sociogram-intro";
      const sociogramIntroHeading=document.createElement("h5");sociogramIntroHeading.className="socio-sociogram-intro-heading";sociogramIntroHeading.textContent="💡 Что такое интерактивная социограмма?";
      const sociogramIntroCopy=document.createElement("p");sociogramIntroCopy.className="socio-sociogram-intro-copy";
      sociogramIntroCopy.append(document.createTextNode("Это наглядная карта отношений внутри класса. Она превращает ответы учащихся в "),Object.assign(document.createElement("strong"),{textContent:"схему социальных связей"}),document.createTextNode(" — помогает увидеть, как складываются взаимные симпатии, какие микрогруппы формируются и какое место занимает каждый участник в общей структуре общения."));
      const sociogramFeatures=document.createElement("div");sociogramFeatures.className="socio-sociogram-feature-grid";
      [
        ["🔗","Взаимные связи","Кто выбирает друг друга в разных ситуациях."],
        ["🤝","Микрогруппы","Какие небольшие объединения видны по взаимным выборам."],
        ["🌟","Положение в классе","Как распределяются социометрические статусы учащихся."]
      ].forEach(([icon,label,description])=>{
        const feature=document.createElement("div");feature.className="socio-sociogram-feature";
        const featureIcon=document.createElement("span");featureIcon.className="socio-sociogram-feature-icon";featureIcon.textContent=icon;featureIcon.setAttribute("aria-hidden","true");
        const featureText=document.createElement("div");
        const featureTitle=document.createElement("strong");featureTitle.textContent=label;
        const featureDescription=document.createElement("small");featureDescription.textContent=description;
        featureText.append(featureTitle,featureDescription);feature.append(featureIcon,featureText);sociogramFeatures.append(feature);
      });
      sociogramIntro.append(sociogramIntroHeading,sociogramIntroCopy,sociogramFeatures);sociogramPanel.append(sociogramIntro);
      if(mutualGroups.length===0)addText(sociogramPanel,"p","Взаимные положительные микрогруппы пока не выявлены. Все учащиеся будут показаны отдельно; взаимные отрицательные связи, если они есть, также отображаются.","socio-subtitle");
      wrap.append(sociogramPanel);

      const risk=section("Зоны повышенного внимания","Сигналы для внимательного наблюдения и индивидуальной беседы. Сами по себе они не устанавливают причины трудностей и не являются доказательством травли.");
      risk.classList.add("socio-risk-panel");
      const riskGrid=document.createElement("div");riskGrid.className="socio-risk-grid";
      const riskCards=[
        ["Нет полученных положительных выборов",noPositive.map(s=>s.name),"◎"],
        ["Нет взаимных положительных связей",noMutual.map(s=>s.name),"↔"],
        ["Наибольшее число отрицательных выборов",students.slice().sort((a,b)=>negativeTotal(b.id)-negativeTotal(a.id)).filter(s=>negativeTotal(s.id)>0).slice(0,5).map(s=>s.name+" ("+negativeTotal(s.id)+")"),"⚑"]
      ];
      riskCards.forEach(([label,items,icon])=>{
        const card=document.createElement("article");card.className="socio-risk-indicator";
        const head=document.createElement("div");head.className="socio-risk-indicator-head";
        const marker=document.createElement("span");marker.className="socio-risk-indicator-icon";marker.textContent=icon;marker.setAttribute("aria-hidden","true");
        const title=document.createElement("strong");title.textContent=label;
        const count=document.createElement("span");count.className="socio-risk-indicator-count";count.textContent=String(items.length);
        head.append(marker,title,count);
        const people=document.createElement("div");people.className="socio-risk-people";
        if(items.length){items.forEach(person=>{const chip=document.createElement("span");chip.className="socio-risk-person";chip.textContent=person;people.append(chip);});}
        else{const empty=document.createElement("span");empty.className="socio-risk-empty";empty.textContent="По текущим ответам таких случаев нет";people.append(empty);}
        card.append(head,people);riskGrid.append(card);
      });
      risk.append(riskGrid);wrap.append(risk);
      const tablePanel=section("Индивидуальная сводка","Количество полученных выборов по каждому вопросу. Список предназначен только для специалиста.");
      const tableWrap=document.createElement("div");tableWrap.className="socio-table-wrap";const table=document.createElement("table");
      const thead=document.createElement("thead"),trh=document.createElement("tr");
      ["Ученик","Парта +","Парта −","День рождения +","День рождения −","Статус"].forEach(label=>addText(trh,"th",label));thead.append(trh);table.append(thead);
      const tbody=document.createElement("tbody");
      students.slice().sort((a,b)=>a.name.localeCompare(b.name,"ru")).forEach(s=>{const tr=document.createElement("tr");addText(tr,"td",s.name+(s.responded?"":" · не ответил"));qKeys.forEach(k=>{const td=addText(tr,"td",String(incoming[k].get(s.id)||0));td.className="num";});const td=document.createElement("td");const badge=document.createElement("span");const st=statusFor(s);badge.className="socio-badge "+st.className;badge.textContent=st.label;td.append(badge);tr.append(td);tbody.append(tr);});
      table.append(tbody);tableWrap.append(table);tablePanel.append(tableWrap);wrap.append(tablePanel);
      const conclusion=section("Предварительное аналитическое резюме","Автоматически сформированное описание текущего среза. Интерпретацию необходимо сопоставлять с наблюдением и другими данными.");
      const lines=[];
      lines.push("В исследовании участвовали "+answered+" из "+total+" учащихся (охват "+coverage+"%).");
      lines.push("Получено "+directedPositive+" положительных выборов; выявлено "+(mutualPairs.seat_positive+mutualPairs.birthday_positive)+" взаимных положительных пар по двум ситуациям.");
      lines.push("Без полученных положительных выборов — "+noPositive.length+" учащихся; без взаимных положительных связей — "+noMutual.length+". Эти показатели требуют индивидуальной проверки и не равнозначны социальной изоляции.");
      lines.push("По взаимным положительным связям выделено "+mutualGroups.length+" связных объединений. При неполном охвате структура может измениться.");
      lines.forEach(t=>addText(conclusion,"p",t,"socio-subtitle"));
      const caveat=document.createElement("div");caveat.className="socio-callout";caveat.textContent="Методика отражает выборы в конкретный момент времени. Отрицательные выборы сами по себе не подтверждают конфликт или буллинг. Учащиеся, не прошедшие тестирование, не считаются отвергнутыми; их исходящие выборы неизвестны. Для выводов о классе желательно обеспечить максимально полный охват.";conclusion.append(caveat);wrap.append(conclusion);
      // Категории социометрического статуса: положительные выборы задают уровень принятия,
      // отрицательные показываются отдельно и не обнуляют полученные положительные выборы.
      const statusCategories=[
        {key:"stars",icon:"⭐",title:"Звёздочки",description:"Наибольшее количество положительных выборов; высокий уровень предпочтения в данном классе.",test:s=>{const p=positiveTotal(s.id);return p>posMean+posSd&&p>posMean;}},
        {key:"preferred",icon:"🌟",title:"Предпочитаемые",description:"Получили больше положительных выборов, чем средний показатель по классу, но не вошли в группу «Звёзды».",test:s=>{const p=positiveTotal(s.id);return p>posMean&&!(p>posMean+posSd&&p>posMean);}},
        {key:"accepted",icon:"🌱",title:"Принятые",description:"Получили положительные выборы, но их количество не превышает среднего показателя класса.",test:s=>{const p=positiveTotal(s.id);return p>0&&p<=posMean;}},
        {key:"isolated",icon:"○",title:"Изолированные",description:"Не получили ни положительных, ни отрицательных выборов в рамках этого тестирования.",test:s=>positiveTotal(s.id)===0&&negativeTotal(s.id)===0},
        {key:"rejected",icon:"⚠️",title:"Отвергаемые",description:"Получили один или несколько отрицательных выборов. При этом у некоторых из них могут быть и положительные выборы.",test:s=>negativeTotal(s.id)>0}
      ];
      const statusPanel=document.createElement("section");statusPanel.className="socio-panel";
      const statusGrid=document.createElement("div");statusGrid.className="socio-status-category-grid";
      statusCategories.forEach(category=>{
        const members=students.filter(category.test).sort((a,b)=>positiveTotal(b.id)-positiveTotal(a.id)||negativeTotal(b.id)-negativeTotal(a.id)||a.name.localeCompare(b.name,"ru"));
        const card=document.createElement("section");card.className="socio-status-category socio-status-"+category.key;
        const categoryPalette={
          stars:{background:"#d9f0df",border:"#8fc9a1",badge:"#b9e2c5",text:"#205c3b"},
          preferred:{background:"#dcecff",border:"#91b9e4",badge:"#c1dcf7",text:"#285f91"},
          accepted:{background:"#f8ebc4",border:"#dfc36c",badge:"#f0d994",text:"#795b13"},
          isolated:{background:"#e3e9e6",border:"#aebbb4",badge:"#cbd6d0",text:"#53635a"},
          rejected:{background:"#f9dfd8",border:"#e5a99a",badge:"#f2c5b9",text:"#963f30"}
        };
        const palette=categoryPalette[category.key]||categoryPalette.isolated;
        card.style.background=palette.background;card.style.borderColor=palette.border;
        const toggle=document.createElement("button");toggle.type="button";toggle.className="socio-status-category-toggle";
        toggle.setAttribute("aria-expanded","false");
        const top=document.createElement("div");top.className="socio-status-category-head";
        const title=document.createElement("h4");title.textContent=category.icon+" "+category.title;
        const count=document.createElement("strong");count.textContent=String(members.length);
        count.style.background=palette.badge;count.style.color=palette.text;
        top.append(title,count);
        const chevron=document.createElement("span");chevron.className="socio-status-category-chevron";chevron.textContent="⌄";chevron.setAttribute("aria-hidden","true");
        toggle.append(top,chevron);
        const body=document.createElement("div");body.className="socio-status-category-body";body.hidden=true;
        toggle.addEventListener("click",()=>{
          const expanded=toggle.getAttribute("aria-expanded")==="true";
          toggle.setAttribute("aria-expanded",String(!expanded));
          body.hidden=expanded;
          card.classList.toggle("is-open",!expanded);
        });
        const desc=addText(body,"p",category.description,"socio-subtitle");
        const list=document.createElement("div");list.className="socio-status-student-list";
        if(!members.length){addText(list,"p","В этой категории пока нет учащихся.","socio-status-empty");}
        members.forEach(student=>{
          const item=document.createElement("div");item.className="socio-status-student";
          item.style.setProperty("--student-card-bg",palette.background);
          item.style.setProperty("--student-card-border",palette.border);
          item.style.setProperty("--student-card-text",palette.text);
          const genderRaw=String(student.gender||"").trim().toUpperCase().replace(/Ё/g,"Е");
          const genderClass=(["Ж","ЖЕН","ЖЕНСКИЙ","F","FEMALE","GIRL"].includes(genderRaw)||genderRaw.startsWith("ЖЕН"))?"girl":(["М","МУЖ","МУЖСКИЙ","M","MALE","BOY"].includes(genderRaw)||genderRaw.startsWith("МУЖ"))?"boy":"unknown";
          const nameWrap=document.createElement("div");nameWrap.className="socio-status-student-name";
          const avatar=document.createElement("span");avatar.className="socio-status-student-avatar"+(genderClass==="boy"?" is-boy":genderClass==="girl"?" is-girl":"");
          avatar.textContent=genderClass==="boy"?"💁‍♂️":genderClass==="girl"?"💁‍♀️":"";avatar.hidden=genderClass==="unknown";avatar.setAttribute("aria-hidden","true");
          const name=document.createElement("strong");name.textContent=student.name;
          nameWrap.append(avatar,name);          const stats=document.createElement("div");stats.className="socio-status-stats";
          const positive=document.createElement("span");positive.className="socio-status-positive";
          const positiveLabel=document.createElement("small");positiveLabel.className="socio-status-stats-label";positiveLabel.textContent="＋ Положительные";
          const positiveValue=document.createElement("b");positiveValue.textContent=String(positiveTotal(student.id));
          positive.append(positiveLabel,positiveValue);
          const negative=document.createElement("span");negative.className="socio-status-negative";
          const negativeLabel=document.createElement("small");negativeLabel.className="socio-status-stats-label";negativeLabel.textContent="− Отрицательные";
          const negativeValue=document.createElement("b");negativeValue.textContent=String(negativeTotal(student.id));
          negative.append(negativeLabel,negativeValue);
          stats.append(positive,negative);
          item.append(nameWrap,stats);list.append(item);
        });
        body.append(list);
        card.append(toggle,body);statusGrid.append(card);
      });
      statusPanel.append(statusGrid);
      const statusCategoryNote=addText(statusPanel,"div","Категории могут пересекаться: например, учащийся с большим числом положительных выборов может одновременно получить и отрицательный выбор. Поэтому отрицательные выборы показаны отдельной категорией и не отменяют положительный статус. Учащиеся, не прошедшие тестирование, также могут получить входящие выборы; их собственные исходящие выборы неизвестны. Все выводы предварительны и предназначены для конфиденциальной работы психолога.","socio-callout socio-status-note");
      const folderDefinitions=[
        {icon:"🌿",title:"Общая картина",description:"Развёрнутая психолого-педагогическая справка, оценка ситуации и рекомендации",count:"Оценка · выводы · рекомендации",nodes:[generalPicture]},
        {icon:"⭐",title:"Социометрический статус учащихся",description:"Автоматическое распределение по пяти категориям на основании полученных положительных и отрицательных выборов",count:statusCategories.reduce((n,c)=>n+students.filter(c.test).length,0)+" включений в категории",nodes:[statusPanel]},
        {icon:"🔗",title:"Выборы и взаимность",description:"Полученные выборы по вопросам и взаимные отношения между учащимися",count:questions.length+" показателя",nodes:[mutualPanel]},
        {icon:"🤝",title:"Климат и микрогруппы",description:"Интерактивная социограмма, состав взаимных микрогрупп и понятные показатели отношений в классе",count:mutualGroups.length+" микрогрупп · "+students.length+" учащихся",nodes:[sociogramPanel,microGroupsPanel]},
        {icon:"🚨",title:"Тревожный анализ",description:"Зоны повышенного внимания: сигналы, которые требуют более внимательного рассмотрения психологом",count:"3 индикатора внимания",nodes:[risk],alert:true}
      ];
      const renderAnalysisLanding=()=>{
        psyspaceSociometryAnalysisOpenFolder="";
        target.replaceChildren();
        const heading=document.createElement("div");heading.className="sociometry-results-heading";
        const title=document.createElement("h3");title.textContent="Социометрический анализ";
        const subtitle=document.createElement("p");subtitle.textContent="Выберите папку, чтобы открыть соответствующий блок аналитики на отдельном экране.";
        heading.append(title,subtitle);
        const grid=document.createElement("div");grid.className="sociometry-results-folder-grid sociometry-analysis-folder-grid";
        folderDefinitions.forEach(folder=>{
          const card=document.createElement("button");card.type="button";card.className="sociometry-results-folder-card"+(folder.alert?" socio-folder-alert":"");
          const top=document.createElement("span");top.className="sociometry-results-folder-top";
          const icon=document.createElement("span");icon.className="sociometry-results-folder-icon";icon.textContent=folder.icon;
          const arrow=document.createElement("span");arrow.className="sociometry-results-folder-arrow";arrow.textContent="↗";top.append(icon,arrow);
          const name=document.createElement("strong");name.textContent=folder.title;
          const note=document.createElement("span");note.className="sociometry-results-folder-description";note.textContent=folder.description;
          const count=document.createElement("span");count.className="sociometry-results-folder-count";count.textContent=folder.count;
          card.append(top,name,note,count);
          card.addEventListener("click",()=>openAnalysisFolder(folder));
          grid.append(card);
        });
        target.append(heading,grid);
      };
      const openAnalysisFolder=folder=>{
        psyspaceSociometryAnalysisOpenFolder=folder.title;
        target.replaceChildren();
        const page=document.createElement("section");page.className="sociometry-result-section-screen socio-analysis-folder-screen";
        const backbar=document.createElement("div");backbar.className="folder-backbar";
        const back=document.createElement("button");back.type="button";back.className="secondary-btn";back.textContent="← Все разделы анализа";
        back.addEventListener("click",renderAnalysisLanding);
        const context=document.createElement("span");context.className="folder-context";context.textContent="Социометрический анализ · "+folder.title;
        backbar.append(back,context);
        const heading=document.createElement("div");heading.className="sociometry-result-section-heading";
        const h=document.createElement("h3");h.textContent=folder.title;
        const p=document.createElement("p");p.textContent=folder.description;
        heading.append(h,p);
        const content=document.createElement("div");content.className="socio-analysis socio-analysis-folder-content";
        folder.nodes.forEach(node=>content.append(node));
        page.append(backbar,heading,content);
        target.append(page);
        scrollToPageTop();
      };
      renderAnalysisLanding();
      if(restoreFolderTitle){
        const card=Array.from(target.querySelectorAll(".sociometry-results-folder-card")).find(el=>el.querySelector("strong")?.textContent===restoreFolderTitle);
        if(card)card.click();
      }
      startSociometryChangeWatch("analysis",classId,sessionId,data.data_fingerprint||"");
    }catch(error){
      console.error("Ошибка построения социометрического анализа:",error);
      target.replaceChildren();
      const message=document.createElement("p");
      message.className="data-status";
      const detail=String(error?.message||error||"Неизвестная ошибка").slice(0,240);
      message.textContent="Не удалось построить анализ. Причина: "+detail;
      target.append(message);
    }
  }

  byId("sociometryClass").addEventListener("change",loadSociometryFolder);
  ["consultationsClass","developmentClass","preventionClass"].forEach(id => {
    byId(id).addEventListener("change",() => loadWorkClassFolders());
  });
  const qrOverlay=byId("sociometryQrOverlay");
  const pinsOverlay=byId("sociometryPinsOverlay");
  const recoveryPinsOverlay=byId("sociometryRecoveryPinsOverlay");
  let sociometryCreatedUrl="",sociometryQrSessionId=0,sociometryQrClassId=0,sociometryQrTimer=null,sociometryQrMode="sociometry";
  let sociometryPinsTimer=null,sociometryPinsClassId=0,sociometryPinsSessionId=0,sociometryPinsMode="sociometry";
  function closeSociometryQr(){qrOverlay.hidden=true;if(sociometryQrTimer){clearInterval(sociometryQrTimer);sociometryQrTimer=null;}document.body.style.overflow=(pinsOverlay.hidden&&recoveryPinsOverlay.hidden)?"":"hidden";}
  function closeSociometryPins(){pinsOverlay.hidden=true;if(sociometryPinsTimer){clearInterval(sociometryPinsTimer);sociometryPinsTimer=null;}document.body.style.overflow=(qrOverlay.hidden&&recoveryPinsOverlay.hidden)?"":"hidden";}
  function closeRecoveryPins(){recoveryPinsOverlay.hidden=true;document.body.style.overflow=(qrOverlay.hidden&&pinsOverlay.hidden)?"":"hidden";}
  byId("sociometryQrClose").addEventListener("click",closeSociometryQr);
  byId("sociometryPinsClose").addEventListener("click",closeSociometryPins);
  byId("sociometryRecoveryPinsClose").addEventListener("click",closeRecoveryPins);
  qrOverlay.addEventListener("click",event=>{if(event.target===qrOverlay)closeSociometryQr();});
  pinsOverlay.addEventListener("click",event=>{if(event.target===pinsOverlay)closeSociometryPins();});
  recoveryPinsOverlay.addEventListener("click",event=>{if(event.target===recoveryPinsOverlay)closeRecoveryPins();});
  document.addEventListener("keydown",event=>{if(event.key==="Escape"){if(!recoveryPinsOverlay.hidden)closeRecoveryPins();else if(!pinsOverlay.hidden)closeSociometryPins();else if(!qrOverlay.hidden)closeSociometryQr();}});
  byId("sociometryQrCopy").addEventListener("click",async()=>{if(!sociometryCreatedUrl)return;try{await navigator.clipboard.writeText(sociometryCreatedUrl);byId("sociometryQrCopy").textContent="Ссылка скопирована";}catch(e){prompt("Скопируйте ссылку:",sociometryCreatedUrl);}});
  async function refreshSociometryConnections(){
    if(!sociometryQrSessionId||qrOverlay.hidden)return;
    try{
      const endpoint=sociometryQrMode==="front"?"api/front-test-admin.php":(sociometryQrMode==="method"?"api/method-test-admin.php":"api/sociometry-admin.php");
      const data=await apiRequest(endpoint+"?class_id="+encodeURIComponent(sociometryQrClassId)+"&session_id="+encodeURIComponent(sociometryQrSessionId)+"&action=connection_status");
      byId("sociometryQrCounter").textContent=data.connected+"/"+data.students_total;
      byId("sociometryQrCounterText").textContent=data.connected+" из "+data.students_total+" устройств класса активно подключены";
      const open=!!data.connections_open;
      byId("sociometryQrState").textContent=open?"Подключение открыто · счётчик обновляется автоматически":"Подключение закрыто · можно переходить к PIN-кодам";
      byId("sociometryQrCloseConnections").disabled=!open;
      byId("sociometryQrCloseConnections").textContent=open?"Закрыть подключение и перейти к PIN-кодам":"Подключение уже закрыто";
    }catch(e){byId("sociometryQrCounterText").textContent="Не удалось обновить счётчик. Повторяем запрос…";}
  }
  async function refreshSociometryPinsCounter(){
    if(!sociometryPinsSessionId||pinsOverlay.hidden)return;
    try{
      const endpoint=sociometryPinsMode==="front"?"api/front-test-admin.php":(sociometryPinsMode==="method"?"api/method-test-admin.php":"api/sociometry-admin.php");
      const url=endpoint+"?class_id="+encodeURIComponent(sociometryPinsClassId)+"&session_id="+encodeURIComponent(sociometryPinsSessionId)+"&action=pin_status";
      const data=await apiRequest(url);
      byId("sociometryPinsCounter").textContent="Завершили: "+data.completed+"/"+data.students_total;
    }catch(e){
      byId("sociometryPinsCounter").textContent="Счётчик временно недоступен";
    }
  }
  async function openSociometryPins(classId,sessionId,title,mode="sociometry"){
    const list=byId("sociometryPinsList");list.replaceChildren();byId("sociometryPinsTitle").textContent="Основные PIN-коды · "+(title||"Тестирование");
    const loading=document.createElement("p");loading.className="data-status";loading.textContent="Подготавливаем индивидуальные коды…";list.append(loading);
    pinsOverlay.hidden=false;document.body.style.overflow="hidden";
    sociometryPinsClassId=Number(classId)||0;sociometryPinsSessionId=Number(sessionId)||0;sociometryPinsMode=mode;
    byId("sociometryPinsCounter").textContent="Завершили: —/—";
    if(sociometryPinsTimer)clearInterval(sociometryPinsTimer);
    refreshSociometryPinsCounter();
    sociometryPinsTimer=setInterval(refreshSociometryPinsCounter,3000);
    try{
      const endpoint=mode==="front"?"api/front-test-admin.php":(mode==="method"?"api/method-test-admin.php":"api/sociometry-admin.php");
      const data=await apiRequest(endpoint,{method:"PATCH",body:JSON.stringify({session_id:sessionId,action:"get_pins"})});
      list.replaceChildren();
      (data.pins||[]).forEach(item=>{
        const card=document.createElement("div");card.className="pin-card"+(item.used?" used":"");
        const name=document.createElement("strong");
        const fullName=String(item.display_name||"").trim().replace(/\s+/g," ");
        const parts=fullName.split(" ").filter(Boolean);
        const surname=parts.shift()||"Ученик";
        const initials=parts.map(part=>Array.from(part)[0].toLocaleUpperCase("ru-RU")+".").join(" ");
        name.textContent=initials?surname+" "+initials:surname;
        const normalLabel=document.createElement("small");normalLabel.className="pin-code-label";normalLabel.textContent="Основной PIN";
        const code=document.createElement("code");code.textContent=item.pin;
        const state=document.createElement("small");state.textContent=item.used?"Тестирование завершено":"Основной PIN доступен";
        card.append(name,normalLabel,code,state);list.append(card);
      });
      if(!(data.pins||[]).length){const empty=document.createElement("p");empty.textContent="В списке пока нет учащихся.";list.append(empty);}
      refreshSociometryPinsCounter();
    }catch(e){list.replaceChildren();const error=document.createElement("p");error.className="data-status";error.textContent="Не удалось получить PIN-коды. Проверьте миграцию базы данных и настройки кабинета.";list.append(error);}
  }
  async function openSociometryRecoveryPins(classId,sessionId,title,mode="sociometry"){
    const list=byId("sociometryRecoveryPinsList");list.replaceChildren();
    byId("sociometryRecoveryPinsTitle").textContent="Резервные PIN-коды · "+(title||"Тестирование");
    const loading=document.createElement("p");loading.className="data-status";loading.textContent="Загружаем служебные коды…";list.append(loading);
    recoveryPinsOverlay.hidden=false;document.body.style.overflow="hidden";
    try{
      const endpoint=mode==="front"?"api/front-test-admin.php":(mode==="method"?"api/method-test-admin.php":"api/sociometry-admin.php");
      const data=await apiRequest(endpoint,{method:"PATCH",body:JSON.stringify({session_id:Number(sessionId),action:"get_pins"})});
      list.replaceChildren();
      (data.pins||[]).forEach(item=>{
        const card=document.createElement("div");card.className="pin-card"+(item.used?" used":"");
        const name=document.createElement("strong");
        const fullName=String(item.display_name||"").trim().replace(/\s+/g," ");
        const parts=fullName.split(" ").filter(Boolean);
        const surname=parts.shift()||"Ученик";
        const initials=parts.map(part=>Array.from(part)[0].toLocaleUpperCase("ru-RU")+".").join(" ");
        name.textContent=initials?surname+" "+initials:surname;
        const label=document.createElement("small");label.className="pin-code-label recovery";label.textContent="Резервный PIN · только для психолога";
        const code=document.createElement("code");code.className="recovery-pin-code";code.textContent=item.recovery_pin||"Не создан";
        const state=document.createElement("small");state.textContent=item.used?"Тестирование завершено · вход закрыт":"Можно восстановить незавершённое тестирование";
        card.append(name,label,code,state);list.append(card);
      });
      if(!(data.pins||[]).length){const empty=document.createElement("p");empty.textContent="В списке пока нет учащихся.";list.append(empty);}
    }catch(e){list.replaceChildren();const error=document.createElement("p");error.className="data-status";error.textContent="Не удалось получить резервные PIN-коды. Проверьте миграцию базы данных и права доступа.";list.append(error);}
  }
  byId("sociometryPinsPrint").addEventListener("click",()=>window.print());
  byId("sociometryQrCloseConnections").addEventListener("click",async()=>{
    if(!sociometryQrSessionId)return;
    const button=byId("sociometryQrCloseConnections");button.disabled=true;
    try{
      const endpoint=sociometryQrMode==="front"?"api/front-test-admin.php":(sociometryQrMode==="method"?"api/method-test-admin.php":"api/sociometry-admin.php");
      await apiRequest(endpoint,{method:"PATCH",body:JSON.stringify({session_id:sociometryQrSessionId,action:"close_connections"})});
      await refreshSociometryConnections();const classId=sociometryQrClassId,sessionId=sociometryQrSessionId,title=byId("sociometryQrTitle").textContent,mode=sociometryQrMode;
      closeSociometryQr();if(mode==="sociometry")await loadSociometryFolder();else if(mode==="method")await loadExtraMethodResults();else await loadFrontTestFolder();await openSociometryPins(classId,sessionId,title,mode);
    }catch(e){alert("Не удалось закрыть подключение. Попробуйте ещё раз.");button.disabled=false;}
  });
  function openSociometryQr(url,title,sessionId=0,classId=0,mode="sociometry"){
    sociometryCreatedUrl=url;sociometryQrSessionId=Number(sessionId)||0;sociometryQrClassId=Number(classId)||0;sociometryQrMode=mode;
    byId("sociometryQrTitle").textContent=title||"Ссылка на тестирование";
    const target=byId("sociometryQrCode");target.replaceChildren();byId("sociometryQrCopy").textContent="Скопировать ссылку";
    if(typeof QRCode==="undefined"){target.textContent="Генератор QR-кода не загрузился. Проверьте подключение к интернету и обновите страницу.";}
    else new QRCode(target,{text:url,width:500,height:500,colorDark:"#102b24",colorLight:"#ffffff",correctLevel:QRCode.CorrectLevel.H});
    qrOverlay.hidden=false;document.body.style.overflow="hidden";byId("sociometryQrClose").focus();
    byId("sociometryQrCounter").textContent="0/0";byId("sociometryQrCounterText").textContent="Загружаем число подключений…";
    if(sociometryQrTimer)clearInterval(sociometryQrTimer);
    refreshSociometryConnections();sociometryQrTimer=setInterval(refreshSociometryConnections,3000);
  }


// Дополнительные методики: единый каталог, создание, ученические формы и результаты.
const psyspaceExtraMethodGroups=[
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
const psyspaceMethodPresentation={
 sociometry:{questions:4,description:"Социометрия помогает увидеть, как складываются межличностные предпочтения и связи внутри класса. Четыре вопроса посвящены выбору одноклассников для совместного места за партой и приглашения на день рождения — отдельно фиксируются желательные и нежелательные выборы. По ответам можно изучать взаимность симпатий, особенности включённости отдельных учеников и общую структуру отношений. Результаты важно рассматривать как срез конкретной группы на момент опроса, а не как постоянные характеристики детей или оценку их личности. Анализ следует проводить бережно, не оглашая индивидуальные выборы и не используя их для публичного ранжирования учащихся."},
 class_climate:{questions:8,description:"Анкета направлена на изучение того, как учащиеся воспринимают психологическую атмосферу своего класса. Вопросы затрагивают чувство принадлежности к коллективу, взаимную поддержку, уважение к различным мнениям, возможность свободно высказаться, обратиться за помощью и спокойно обсуждать разногласия. Ответы помогают выявить сильные стороны классного взаимодействия и области, которым может потребоваться внимание: доверие, принятие, сотрудничество и качество повседневного общения. Результаты полезно сопоставлять с наблюдениями педагога и обсуждением ситуации с классом; они не являются самостоятельным диагнозом отношений."},
 conflict_strategies:{questions:8,description:"Методика помогает обсудить привычные способы поведения ученика в ситуациях разногласий и напряжённого общения. Вопросы охватывают готовность выслушать другую сторону, спокойно обозначить свою позицию, искать компромисс, признавать ошибки, брать паузу и обращаться за помощью к взрослому. Ответы дают ориентир, какие конструктивные стратегии уже доступны ребёнку и какие навыки можно развивать: саморегуляцию, уважительный диалог, поиск взаимоприемлемых решений и безопасное разрешение споров. Это самооценка типичных реакций, а не проверка «правильности» поведения или основание навешивать на ученика ярлык."},
 leadership_potential:{questions:8,description:"Опросник посвящён инициативности и участию ученика в организации совместных дел. Он затрагивает готовность предлагать идеи, брать ответственность за свою часть работы, помогать группе договариваться, поддерживать участников и доводить поручения до результата. Ответы позволяют увидеть, насколько ребёнок ощущает себя готовым включаться в общие задачи и какие формы участия ему ближе. Результаты не следует трактовать как окончательное определение лидерских качеств: инициативность может проявляться по-разному в разных ситуациях, а спокойный или не стремящийся к публичности ученик также может вносить значимый вклад в коллектив."},
 school_anxiety:{questions:8,description:"Анкета помогает предварительно определить школьные ситуации, в которых ученик чаще испытывает волнение и напряжение. Вопросы касаются ответов перед классом, оценивания, контрольных работ, страха ошибки, ожиданий учителя и общения со сверстниками. Ответы могут подсказать, какие обстоятельства субъективно переживаются как наиболее трудные и где ребёнку может понадобиться поддержка, изменение условий или дополнительная беседа. Опросник не устанавливает тревожное расстройство и не заменяет клиническую диагностику. Его результаты необходимо интерпретировать осторожно, с учётом возраста, текущих событий и индивидуального разговора с учеником."},
 psychological_safety:{questions:8,description:"Методика изучает субъективное ощущение безопасности и защищённости ребёнка в школьной среде. Вопросы затрагивают возможность обратиться к взрослому, получить помощь при обиде или угрозе, сообщить о неприятном событии без страха насмешек, а также уважение личных границ и повседневную безопасность в школе. Ответы помогают определить, насколько понятны ученикам пути получения поддержки и какие ситуации требуют дополнительного внимания со стороны взрослых. Даже благополучные суммарные показатели не исключают отдельных проблемных случаев: сообщения о конкретной угрозе или травле необходимо рассматривать отдельно и своевременно."},
 emotional_wellbeing:{questions:8,description:"Опросник посвящён повседневному эмоциональному самочувствию школьника и доступности поддержки. Утверждения помогают обратить внимание на ощущение спокойствия, способность распознавать собственные чувства, наличие человека для доверительного разговора, восстановление после неприятных событий и возможность попросить о помощи. Ответы дают предварительную картину субъективного состояния в школьной жизни и могут стать отправной точкой для бережной беседы. Они не являются медицинской оценкой психического здоровья и не позволяют делать выводы о состоянии ребёнка без дополнительного контекста, наблюдения и индивидуального разговора."},
 school_subject_interests:{questions:3,description:"Короткий качественный опрос помогает узнать, какие школьные предметы ученик называет любимыми, какие кажутся ему интересными и какие он считает важными. Три ответа отражают субъективное отношение ребёнка к учебным дисциплинам и могут стать отправной точкой для беседы об учебных интересах, познавательной мотивации и личных образовательных предпочтениях. Ответы не оцениваются баллами и не являются показателем способностей или успеваемости."},
 learning_motivation:{questions:8,description:"Анкета помогает изучить отношение ученика к учебной деятельности: интерес к новым знаниям, стремление разобраться в сложной теме, готовность задавать вопросы, замечать собственный прогресс и доводить задания до конца. Она затрагивает как познавательный интерес, так и настойчивость при столкновении с трудностями и желание применять знания на практике. Ответы могут подсказать, какие стороны учебного процесса вызывают вовлечённость, а где ребёнку нужна дополнительная поддержка или более подходящие условия. Результаты не следует сводить к оценке способностей или прилежания: на мотивацию влияют предмет, нагрузка, отношения и текущая ситуация ученика."},
 spielberger_andreeva_learning_motivation:{questions:40,description:"Методика изучает мотивацию учения и эмоциональное отношение к школьным урокам по четырём шкалам: познавательная активность (ПА), мотивация достижения (МД), тревожность (ТР) и гнев (ГН). По ответам рассчитывается интегральный показатель ПА + МД − ТР − ГН с диапазоном от −60 до +60 и уровнями I–V. Один пропуск в пределах шкалы допускает расчёт по среднему значению девяти ответов с округлением вверх; при двух и более пропусках шкала не рассчитывается. Возрастно-половые нормативы требуют возраста ученика, которого текущий API результатов не передаёт, поэтому в карточке будут показаны сырые баллы без выдуманного нормативного уровня."},
 school_adaptation:{questions:8,description:"Методика предназначена для предварительного изучения того, насколько ребёнок освоился в школьной жизни или в новой образовательной среде. Вопросы касаются понимания школьных правил и ожиданий, ориентации в том, к кому обратиться за помощью, чувства принадлежности к классу, общения со сверстниками и переживания учебной нагрузки. Ответы помогают заметить области, в которых адаптация проходит уверенно, и темы, требующие внимания взрослых. Особенно полезно рассматривать результаты в динамике и вместе с наблюдениями семьи и педагогов. Опросник не заменяет комплексную оценку адаптации и не предназначен для постановки диагнозов."},
 self_esteem:{questions:8,description:"Опросник предлагает ученику оценить собственное отношение к себе и уверенность в повседневных действиях. Вопросы затрагивают способность замечать сильные стороны и успехи, пробовать снова после ошибки, высказывать мнение, принимать посильные решения и обращаться за помощью. Ответы помогают понять, в каких ситуациях ребёнок чувствует опору на собственные возможности, а где может сомневаться или нуждаться в поддержке. Это не измерение ценности личности и не окончательный вывод об уровне самооценки: важно учитывать возраст, конкретные обстоятельства и то, насколько свободно ученик воспринимает формулировки анкеты."},
 values_orientation:{questions:8,description:"Методика помогает школьнику поразмышлять о принципах и отношениях, которые он считает значимыми. Вопросы посвящены справедливости, ответственности за обещания и поступки, уважению личных границ, готовности помогать, самостоятельности и вниманию к мнению других людей. Ответы отражают то, как ученик сам воспринимает эти ориентиры, и могут стать основой для разговора о жизненных ситуациях и личном выборе. Анкета не проверяет моральность ребёнка, не делит ответы на «хорошие» и «плохие» и не должна использоваться для оценки или сравнения личных убеждений учащихся."},
 career_interests:{questions:8,description:"Опросник предназначен для первичного знакомства с областями деятельности, которые могут вызывать у подростка интерес. Вопросы охватывают технические и исследовательские задачи, творчество, помощь людям, организацию проектов, практическую работу и взаимодействие с информацией и данными. Ответы помогают обозначить направления, которые стоит изучить подробнее, и предложить подходящие пробы, проекты или профориентационные беседы. Результаты не определяют будущую профессию и не являются тестом профессиональной пригодности: интересы могут меняться по мере знакомства с новыми предметами, занятиями и возможностями."},
 communication_skills:{questions:8,description:"Методика посвящена навыкам общения и сотрудничества в учебных и повседневных ситуациях. Вопросы затрагивают умение слушать собеседника, работать в паре и группе, делиться идеями, распределять задачи, учитывать мнения участников, просить разъяснения и включать в совместную работу тех, кто оказался в стороне. Ответы помогают увидеть, какие формы взаимодействия ученик считает привычными и какие навыки можно поддержать через групповые задания и совместные проекты. Самооценка не заменяет наблюдения за реальным взаимодействием: поведение ребёнка может различаться в зависимости от состава группы и условий общения."}
};

// Полные структурированные описания дополнительных методик.
// Формулировки опираются на содержание соответствующих анкет и предназначены
// для профессионального ознакомления, а не для постановки диагнозов.
const psyspaceMethodDescriptionSections={
 class_climate:{
  goal:"Получить предварительное представление о том, как учащиеся воспринимают психологическую атмосферу своего класса, и определить стороны взаимодействия, которые поддерживают комфорт и чувство принадлежности.",
  study:"Чувство принятия и включённости; взаимная поддержка; доверие; уважение к разным мнениям; возможность высказаться и обратиться за помощью; способы обсуждения разногласий.",
  content:"Восемь утверждений о повседневном опыте ученика в классе: комфорт, помощь одноклассников, свобода выражения мнения, уважительное отношение, доступность общения и ощущение себя частью коллектива.",
  procedure:"Учащиеся самостоятельно отмечают, насколько часто описанные ситуации соответствуют их опыту. Перед началом важно объяснить добровольность участия, конфиденциальность ответов и отсутствие влияния на отметки. Желательно проводить опрос в спокойной обстановке.",
  analysis:"Рассматривайте распределение ответов по каждому утверждению и общую картину ответивших. Отдельно отмечайте ресурсы класса и темы, по которым чаще встречаются ответы о недостатке поддержки или комфорта. Сопоставляйте результаты с наблюдениями; не устанавливайте нормативные уровни по произвольным порогам.",
  application:"Планирование классных обсуждений, совместных дел и упражнений на поддержку; уточнение правил уважительного общения; выбор тем для бесед с педагогами и учащимися; повторный опрос для наблюдения динамики.",
  limits:"Анкета отражает субъективное восприятие и не измеряет климат как объективную характеристику. Ответы зависят от текущих событий, состава класса и готовности учащихся говорить откровенно. Неблагоприятный ответ требует уточнения ситуации, а не автоматического вывода о причине.",
  privacy:"Индивидуальные ответы следует показывать только специалистам, которым они необходимы для работы. Не публикуйте персональные оценки и не используйте результаты для сравнения или публичного ранжирования классов и детей."
 },
 conflict_strategies:{
  goal:"Предварительно изучить, какие способы поведения ученик обычно выбирает при разногласиях, и определить навыки конструктивного общения, которые можно поддержать.",
  study:"Готовность выслушивать другую сторону; спокойное выражение позиции; поиск компромисса; признание ошибок; саморегуляция и умение взять паузу; обращение за помощью к взрослому.",
  content:"Восемь утверждений описывают действия в ситуациях спора: выслушать собеседника, объяснить свою точку зрения, учитывать интересы обеих сторон, остановить эскалацию, признать ошибку и искать безопасное решение.",
  procedure:"Ученик самостоятельно оценивает частоту описанных действий. До опроса объясните, что здесь нет отметок за «правильный» ответ и что можно отвечать исходя из реального опыта. При необходимости прочитайте формулировки нейтрально, не подсказывая желательный вариант.",
  analysis:"Изучайте ответы по каждому утверждению, отмечая уже доступные способы взаимодействия и действия, которые ученик выбирает реже. Не присваивайте ребёнку тип конфликтного поведения по одному опросу; уточняйте примеры в беседе и наблюдении.",
  application:"Подбор упражнений на активное слушание, «я-высказывания», паузу и саморегуляцию; разбор учебных ситуаций; тренировка переговоров и поиска взаимоприемлемых решений; планирование индивидуальной поддержки.",
  limits:"Это самооценка типичных реакций, а не наблюдение за реальным поведением и не стандартизированная классификация стратегий. Реакции зависят от участников конфликта, безопасности ситуации и эмоционального состояния.",
  privacy:"Не используйте ответы для обвинения или навешивания ярлыков. Обсуждайте индивидуальные результаты конфиденциально и только в поддерживающем формате."
 },
 leadership_potential:{
  goal:"Увидеть, как ученик оценивает собственную готовность проявлять инициативу и участвовать в организации общих дел класса.",
  study:"Предложение идей; принятие ответственности за свою часть задачи; помощь группе в планировании; поддержка участников; доведение поручений до конца; распределение совместной работы.",
  content:"Восемь утверждений о поведении в общих делах: инициатива, ответственность, организация взаимодействия, поддержка команды и готовность отвечать за результат.",
  procedure:"Ученик отмечает частоту описанных действий на основе собственного опыта. Важно подчеркнуть, что активная публичная роль не является обязательной и что разные формы вклада в общее дело одинаково значимы.",
  analysis:"Рассматривайте ответы по отдельным проявлениям инициативы, а не сводите их к единому рейтингу лидерства. Уточняйте, в каких условиях ребёнку комфортно брать ответственность и какие роли он предпочитает.",
  application:"Распределение разнообразных ролей в проектах; создание возможностей для инициативы без принуждения; развитие навыков планирования, сотрудничества и ответственности; поддержка тихих и непубличных форм лидерского вклада.",
  limits:"Опросник не определяет лидерский статус и не прогнозирует успешность руководства. Самооценка может отличаться от наблюдаемого поведения; отсутствие желания руководить не означает недостатка способностей или ценности для коллектива.",
  privacy:"Не публикуйте рейтинги лидерского потенциала и не закрепляйте за детьми постоянные роли. Используйте ответы как повод предложить возможности, а не как основание для отбора или исключения."
 },
 school_anxiety:{
  goal:"Предварительно определить школьные ситуации, в которых ученик чаще испытывает волнение или напряжение, чтобы понять, где может потребоваться дополнительная поддержка.",
  study:"Волнение при ответе перед классом; переживания из-за отметок и контрольных; страх ошибки; ожидания учителя; напряжение в общении со сверстниками и трудность переключения после неприятных событий.",
  content:"Восемь утверждений о переживаниях в учебных и социальных ситуациях школьной жизни. Они помогают уточнить, какие именно обстоятельства ученик считает наиболее напряжёнными.",
  procedure:"Предложите отвечать самостоятельно и без спешки, в спокойной обстановке. Объясните, что ответы конфиденциальны и не влияют на оценки. Если ребёнок затрудняется, разъясняйте смысл фразы нейтрально, не оценивая его переживания.",
  analysis:"Сначала изучайте отдельные ситуации с наиболее частыми ответами, затем уточняйте их в индивидуальной беседе. Учитывайте возраст, недавние события, учебную нагрузку и контекст. Не делайте медицинских выводов и не устанавливайте диагноз по сумме баллов.",
  application:"Выбор тем для поддерживающей беседы; обсуждение способов подготовки к ответам и контрольным; согласование посильной поддержки с педагогами и семьёй; обучение простым приёмам саморегуляции.",
  limits:"Анкета не является клинической шкалой, не устанавливает тревожное расстройство и не заменяет диагностику специалиста. Высокая частота отдельного переживания требует уточнения, но сама по себе не объясняет его причину.",
  privacy:"Особенно бережно обращайтесь с ответами о страхе и напряжении. Не передавайте индивидуальные данные одноклассникам и не используйте их для дисциплинарных решений. При сообщении о непосредственной угрозе действуйте по установленному в школе порядку защиты ребёнка."
 },
 psychological_safety:{
  goal:"Получить предварительное представление о том, насколько ребёнок ощущает себя защищённым в школе и знает, где получить помощь в неприятной или угрожающей ситуации.",
  study:"Ощущение физической и психологической безопасности; доступность доверенного взрослого; возможность сообщить об обиде; реакция взрослых на происходящее; уважение границ и безопасность общения на переменах.",
  content:"Восемь утверждений о повседневной безопасности, обращении за помощью, реакции окружающих на просьбу остановиться и возможности сообщить о неприятном событии без страха насмешек.",
  procedure:"Проводите опрос в спокойной обстановке, без присутствия сверстников, если это помогает ребёнку отвечать свободнее. До начала назовите доступных взрослых, к которым можно обратиться. Объясните конфиденциальность и её границы: сведения о непосредственной опасности требуют действий по защите.",
  analysis:"Не ограничивайтесь средними значениями. Внимательно проверяйте каждый ответ, указывающий на угрозу, унижение, страх сообщить или отсутствие доступной помощи. Конкретные сообщения рассматривайте отдельно и своевременно, независимо от общей картины.",
  application:"Уточнение доступности школьных маршрутов помощи; профилактические занятия о личных границах и безопасном обращении за поддержкой; обсуждение организационных мер с ответственными взрослыми; проверка того, знают ли дети, к кому обратиться.",
  limits:"Опросник не является расследованием инцидентов и не подтверждает и не опровергает травлю. Благополучные ответы большинства не исключают единичных или скрытых случаев. Любое конкретное сообщение о насилии или угрозе требует отдельного внимания.",
  privacy:"Не обещайте абсолютную тайну, если ребёнок сообщает об угрозе его безопасности. Передавайте сведения только тем ответственным взрослым, которым необходимо принять меры, соблюдая школьный порядок защиты и минимизируя распространение персональных данных."
 },
 emotional_wellbeing:{
  goal:"Предварительно изучить повседневное эмоциональное самочувствие школьника и понять, ощущает ли он доступность поддержки в школе и за её пределами.",
  study:"Ощущение спокойствия; распознавание собственных чувств; наличие человека для доверительного разговора; восстановление после неприятных событий; положительные переживания и умение попросить о помощи.",
  content:"Восемь утверждений о чувствах и способах справляться с повседневными переживаниями: спокойствие, понимание эмоций, доверительный контакт, восстановление и доступность поддержки.",
  procedure:"Предложите ученику отвечать в комфортном темпе и напомните, что речь идёт о его собственном опыте. Не требуйте объяснять ответы перед классом. При необходимости предусмотрите возможность обсудить отдельные пункты лично со специалистом.",
  analysis:"Рассматривайте сочетание ответов, а не один показатель. Уточняйте, в каких ситуациях ребёнку спокойно, что помогает восстановиться и к кому он может обратиться. Сопоставляйте ответы с наблюдениями и беседой, не делая выводов о психическом здоровье по анкете.",
  application:"Планирование бесед о распознавании эмоций и доступной поддержке; подбор упражнений на саморегуляцию; укрепление понятных маршрутов обращения за помощью; обсуждение поддерживающих условий с семьёй и педагогами.",
  limits:"Анкета не является медицинской оценкой и не выявляет психические расстройства. Самочувствие меняется со временем и зависит от обстоятельств; ответы требуют контекста и не заменяют индивидуального разговора.",
  privacy:"Индивидуальные переживания относятся к конфиденциальной информации. Обсуждайте их только с самим ребёнком и необходимыми специалистами, не раскрывая ответы классу."
 },
 learning_motivation:{
  goal:"Изучить, какие стороны учебной деятельности вызывают у ученика интерес и насколько он готов сохранять усилия при затруднениях.",
  study:"Познавательный интерес; стремление разобраться в непонятной теме; готовность задавать вопросы; удовольствие от прогресса; настойчивость; желание применять знания на практике.",
  content:"Восемь утверждений об интересе к новому, размышлении над задачами, самостоятельном поиске понимания, замечании собственного прогресса и завершении учебной работы.",
  procedure:"Ученик самостоятельно оценивает частоту описанных действий. Желательно проводить опрос без привязки к конкретной отметке или оценке учителя. При разъяснении формулировок не подменяйте ответ ребёнка собственным мнением о его прилежании.",
  analysis:"Изучайте профиль ответов по отдельным аспектам: интерес, настойчивость, вопросы, практическое применение. Уточняйте различия между предметами и типами заданий. Не трактуйте ответы как оценку способностей, старания или отношения к конкретному учителю.",
  application:"Подбор учебных задач с учётом интересов; обсуждение достижимых целей; поддержка самостоятельности и права задавать вопросы; поиск практических форм применения знаний; согласование посильной нагрузки.",
  limits:"Мотивация зависит от предмета, сложности материала, усталости, отношений и текущих обстоятельств. Опросник не измеряет интеллект, успеваемость или способности и не позволяет объяснить причины учебных трудностей сам по себе.",
  privacy:"Не используйте ответы для публичного сравнения детей или давления на ученика. Делитесь индивидуальными выводами только в рамках необходимой педагогической поддержки."
 },
 school_adaptation:{
  goal:"Предварительно оценить, насколько ребёнок освоился в школьной жизни или новой образовательной среде и какие стороны адаптации требуют внимания.",
  study:"Понимание школьных правил и ожиданий; ориентация в доступной помощи; чувство принадлежности к классу; общение со сверстниками; освоение расписания и восприятие учебной нагрузки.",
  content:"Восемь утверждений о повседневном опыте школьника: понимание требований, обращение за помощью, включённость в класс, привыкание к распорядку и уверенность в обычных учебных задачах.",
  procedure:"Проводите опрос с учётом возраста и навыка чтения ребёнка. Для младших школьников можно спокойно разъяснять формулировки, не подсказывая ответ. При переходе в новую школу учитывайте, сколько времени прошло с момента адаптации.",
  analysis:"Рассматривайте ответы по отдельным областям и сопоставляйте их с наблюдениями семьи и педагогов. Отмечайте конкретные затруднения: правила, нагрузка, отношения или доступность помощи. Полезнее отслеживать изменения во времени, чем делать вывод по одному срезу.",
  application:"Планирование адаптационных бесед и занятий; знакомство ребёнка с правилами и взрослыми, к которым можно обратиться; поддержка контактов со сверстниками; согласование посильной нагрузки и помощи с педагогами и семьёй.",
  limits:"Опросник не заменяет комплексную оценку адаптации. Ответы зависят от возраста, срока обучения, смены класса или школы и текущих событий. Нельзя делать вывод о дезадаптации только по одному ответу или сумме баллов.",
  privacy:"Не маркируйте ребёнка как «неадаптированного». Обсуждайте выявленные трудности деликатно и передавайте сведения только тем взрослым, которые участвуют в поддержке ученика."
 },
 self_esteem:{
  goal:"Помочь предварительно понять, как ученик воспринимает собственные возможности, замечает успехи и чувствует себя в повседневных ситуациях.",
  study:"Осознание сильных сторон; вера в возможность научиться новому; выражение собственного мнения; отношение к ошибкам; признание небольших успехов; обращение за помощью и самостоятельность.",
  content:"Восемь утверждений о самовосприятии и уверенности в действиях: назвать свои сильные стороны, попробовать снова после ошибки, высказать мнение, попросить о помощи и принимать посильные решения.",
  procedure:"Предложите отвечать самостоятельно, без сравнения с другими учащимися. Объясните, что здесь нет правильного образа ребёнка и что можно честно отмечать как уверенные, так и трудные ситуации. Не оценивайте ответы вслух.",
  analysis:"Рассматривайте каждый аспект отдельно: отношение к ошибкам, выражение мнения, замечание успехов и обращение за помощью. Уточняйте примеры в беседе. Не сводите результат к единой оценке ценности или «уровня» личности.",
  application:"Поддержка реалистичного представления о сильных сторонах; постановка небольших достижимых целей; упражнения на уверенное общение и принятие ошибок; создание ситуаций успеха без соревнования и сравнения.",
  limits:"Самооценка зависит от возраста, настроения, опыта и понимания формулировок. Анкета не является стандартизированной шкалой самооценки и не позволяет делать окончательные выводы о личности ребёнка.",
  privacy:"Обсуждайте ответы уважительно, не используйте их для публичной характеристики ученика и не сравнивайте детей между собой. Важно сохранять поддерживающий, неоценочный тон."
 },
 values_orientation:{
  goal:"Создать возможность для осмысления личных ориентиров ученика и понять, какие принципы и отношения он считает важными в повседневной жизни.",
  study:"Представления о справедливости; ответственность за обещания и поступки; уважение личных границ; готовность помогать; самостоятельность решений; учёт последствий и мнения других.",
  content:"Восемь утверждений о ценностях и жизненных ориентирах. Они касаются справедливости, уважения, помощи, ответственности, самостоятельного выбора и возможности каждого высказаться.",
  procedure:"Предложите отвечать спокойно и самостоятельно. Подчеркните, что анкета не проверяет моральность и не предполагает единственного правильного набора убеждений. Не обсуждайте личные ответы в присутствии класса.",
  analysis:"Используйте ответы как основу для беседы о конкретных жизненных ситуациях и личном выборе. Не присваивайте ученику моральные оценки и не трактуйте редкое согласие с утверждением как доказательство отсутствия соответствующей ценности.",
  application:"Классные обсуждения этических ситуаций; занятия о личных границах, ответственности и уважительном взаимодействии; рефлексивные упражнения и совместные социально полезные проекты.",
  limits:"Ответы отражают самооценку и понимание формулировок в конкретный момент. Ценности нельзя надёжно ранжировать по короткой анкете; взгляды ребёнка могут развиваться и зависеть от контекста.",
  privacy:"Не используйте результаты для моральной аттестации, наказания или сравнения учащихся. Личные убеждения обсуждайте деликатно и только в подходящем контексте."
 },
 career_interests:{
  goal:"Провести первичное знакомство с областями деятельности, которые вызывают у подростка интерес, и наметить направления для дальнейших профориентационных проб.",
  study:"Интерес к технике и технологиям; исследованию природы и закономерностей; творчеству; помощи людям; организации проектов; практической работе; информации, числам и данным.",
  content:"Восемь утверждений о разных видах деятельности. Они охватывают технические, исследовательские, творческие, социальные, организационные и практические задачи, а также работу с информацией.",
  procedure:"Предложите подростку оценивать интерес к описанным занятиям, а не предполагаемые способности или престиж профессии. При необходимости обсудите, знаком ли он с соответствующей деятельностью на практике.",
  analysis:"Рассматривайте несколько наиболее интересных областей и сочетания предпочтений. Уточняйте, какие занятия подросток уже пробовал и что хотел бы попробовать. Не определяйте единственную подходящую профессию по сумме ответов.",
  application:"Подбор профессиональных проб, экскурсий, проектов, кружков и бесед со специалистами; знакомство с образовательными маршрутами и реальными задачами разных профессий.",
  limits:"Анкета не является тестом профессиональной пригодности и не прогнозирует будущую карьеру. Интересы меняются с опытом и возрастом; низкий интерес к незнакомой области не означает отсутствия способностей.",
  privacy:"Не ограничивайте образовательные возможности подростка на основании анкеты. Обсуждайте результаты как варианты для исследования, уважая самостоятельность и меняющиеся интересы ученика."
 },
 communication_skills:{
  goal:"Предварительно изучить, как ученик оценивает собственные навыки общения и сотрудничества в учебных и повседневных ситуациях.",
  study:"Внимательное слушание; работа в паре и группе; обмен идеями; распределение задач; учёт чужого мнения; просьба о разъяснении; включение участников, оставшихся в стороне.",
  content:"Восемь утверждений о взаимодействии с другими: слушать собеседника, работать совместно, договариваться о задачах, учитывать мнения и поддерживать участие каждого.",
  procedure:"Ученик самостоятельно отмечает частоту описанных действий. Важно предложить вспомнить разные ситуации и не ориентироваться только на одну удачную или конфликтную группу. Не подсказывайте социально желательные ответы.",
  analysis:"Рассматривайте отдельные навыки, а не формируйте общий рейтинг общительности. Сопоставляйте самооценку с наблюдением в парной и групповой работе; учитывайте, что поведение зависит от состава команды и психологической безопасности.",
  application:"Подбор упражнений на активное слушание, распределение ролей, совместное планирование и уважительное обсуждение; организация смешанных групп; поддержка включения детей, которым трудно вступать во взаимодействие.",
  limits:"Самооценка не заменяет наблюдения за реальным общением. Спокойный или малоразговорчивый ученик может успешно сотрудничать; частота отдельных действий зависит от условий и предоставленных возможностей.",
  privacy:"Не используйте результаты для ярлыков «общительный» или «необщительный». Индивидуальные ответы обсуждайте конфиденциально и в контексте развития навыков."
 }
};

let psyspaceSelectedExtraMethod=null;
let psyspaceSelectedExtraGroup=null;
let psyspaceFlatMethodCatalogMode=false;
let psyspaceSelectedExtraSubcategory=null;
let psyspaceMethodSessionCache=[];
let psyspaceResultsGroupKey=null;
let psyspaceResultsCategoryKey=null;
let psyspaceResultsMethodKey=null;
let psyspaceResultsSociometryReturn=false;

let psyspaceHiddenMethodKeys=new Set();
function psyspaceMethodIsVisible(key){return !psyspaceHiddenMethodKeys.has(String(key));}
function psyspaceMethodTitle(key){
 if(key==="sociometry")return "Социометрия";
 return psyspaceExtraMethodGroups.flatMap(group=>group.items).find(item=>item[0]===key)?.[1]||String(key);
}
let psyspaceFrontMethodSetupKeys=[];
async function psyspaceFrontMethodSetupRead(){
 try{const data=await apiRequest("api/front-test-set.php");psyspaceFrontMethodSetupKeys=Array.isArray(data.methods)?Array.from(new Set(data.methods.map(String))):[];}
 catch(error){psyspaceFrontMethodSetupKeys=[];const note=byId("frontMethodSetupNote");if(note)note.textContent="Не удалось загрузить общий набор. Обратитесь к администратору.";}
 return psyspaceFrontMethodSetupKeys;
}
async function psyspaceFrontMethodSetupSave(){
 if(psyspaceCurrentUser?.role!=="admin")return false;
 try{await apiRequest("api/front-test-set.php",{method:"PUT",body:JSON.stringify({methods:psyspaceFrontMethodSetupKeys})});return true;}
 catch(error){alert("Не удалось сохранить общий набор.");return false;}
}
function psyspaceFrontMethodSetupOptions(){
 const options=[["sociometry","Социометрия"]];
 psyspaceExtraMethodGroups.forEach(group=>group.items.forEach(item=>options.push([String(item[0]),String(item[1])])));
 const seen=new Set();
 return options.filter(([key])=>{if(seen.has(key)||!psyspaceMethodIsVisible(key))return false;seen.add(key);return true;});
}
function renderFrontMethodSetup(){
 const root=byId("frontMethodSetupList"),select=byId("frontMethodPickerSelect");
 if(!root||!select)return;
 const options=psyspaceFrontMethodSetupOptions(),allowed=new Set(options.map(item=>item[0]));
 psyspaceFrontMethodSetupKeys=psyspaceFrontMethodSetupKeys.filter(key=>allowed.has(key));root.replaceChildren();
 if(!psyspaceFrontMethodSetupKeys.length){
  const empty=document.createElement("p");empty.className="front-method-setup-empty";empty.textContent="Пока не добавлено ни одной методики. Нажмите «+», чтобы выбрать методику из каталога.";root.append(empty);
 }else{
  psyspaceFrontMethodSetupKeys.forEach((key,index)=>{
   const row=document.createElement("div");row.className="front-method-setup-item";
   const number=document.createElement("span");number.className="front-method-setup-item-index";number.textContent=String(index+1);
   const title=document.createElement("strong");title.className="front-method-setup-item-title";title.textContent=options.find(item=>item[0]===key)?.[1]||psyspaceMethodTitle(key);
   const reorder=document.createElement("div");reorder.className="front-method-setup-reorder";
   const up=document.createElement("button");up.type="button";up.className="front-method-setup-move";up.textContent="↑";up.title="Переместить выше";up.setAttribute("aria-label","Переместить выше: "+title.textContent);up.disabled=index===0;
   up.addEventListener("click",()=>moveFrontMethodSetup(key,-1));
   const down=document.createElement("button");down.type="button";down.className="front-method-setup-move";down.textContent="↓";down.title="Переместить ниже";down.setAttribute("aria-label","Переместить ниже: "+title.textContent);down.disabled=index===psyspaceFrontMethodSetupKeys.length-1;
   down.addEventListener("click",()=>moveFrontMethodSetup(key,1));
   reorder.append(up,down);
   const remove=document.createElement("button");remove.type="button";remove.className="front-method-setup-remove";remove.textContent="×";remove.title="Убрать методику из настройки";remove.setAttribute("aria-label","Убрать методику: "+title.textContent);
   remove.addEventListener("click",async()=>{const previous=[...psyspaceFrontMethodSetupKeys];psyspaceFrontMethodSetupKeys=psyspaceFrontMethodSetupKeys.filter(item=>item!==key);if(await psyspaceFrontMethodSetupSave())renderFrontMethodSetup();else psyspaceFrontMethodSetupKeys=previous;});
   row.append(number,title,reorder,remove);root.append(row);
  });
 }
 const previous=select.value;select.replaceChildren(new Option("Выберите методику",""));
 options.filter(([key])=>!psyspaceFrontMethodSetupKeys.includes(key)).forEach(([key,title])=>select.append(new Option(title,key)));
 if(previous&&Array.from(select.options).some(option=>option.value===previous))select.value=previous;
 byId("frontMethodPickerConfirm").disabled=!select.value;
 byId("frontMethodAddButton").hidden=options.every(([key])=>psyspaceFrontMethodSetupKeys.includes(key));
}
function openFrontMethodPicker(){
 const picker=byId("frontMethodPicker");if(!picker)return;
 renderFrontMethodSetup();picker.hidden=false;byId("frontMethodAddButton").hidden=true;byId("frontMethodPickerSelect").focus();
}
function closeFrontMethodPicker(){
 byId("frontMethodPicker").hidden=true;
 byId("frontMethodAddButton").hidden=psyspaceFrontMethodSetupOptions().every(([key])=>psyspaceFrontMethodSetupKeys.includes(key));
}
async function moveFrontMethodSetup(key,direction){
 const previous=[...psyspaceFrontMethodSetupKeys],index=psyspaceFrontMethodSetupKeys.indexOf(key),target=index+direction;
 if(index<0||target<0||target>=psyspaceFrontMethodSetupKeys.length)return;
 const next=[...psyspaceFrontMethodSetupKeys];[next[index],next[target]]=[next[target],next[index]];
 psyspaceFrontMethodSetupKeys=next;renderFrontMethodSetup();
 if(!await psyspaceFrontMethodSetupSave()){psyspaceFrontMethodSetupKeys=previous;renderFrontMethodSetup();}
}
async function addFrontMethodFromPicker(){
 const select=byId("frontMethodPickerSelect"),key=String(select.value||"");
 if(!key||psyspaceFrontMethodSetupKeys.includes(key)||!psyspaceFrontMethodSetupOptions().some(item=>item[0]===key))return;
 psyspaceFrontMethodSetupKeys.push(key);if(await psyspaceFrontMethodSetupSave()){renderFrontMethodSetup();closeFrontMethodPicker();}else{psyspaceFrontMethodSetupKeys.pop();}
}
// Видимость панели и загрузка общего набора настраиваются после авторизации пользователя в loadMethodCatalog().
function renderMethodCatalogAdminTools(){
 const panel=byId("methodCatalogAdminTools");if(!panel)return;
 const isAdmin=psyspaceCurrentUser?.role==="admin";
 panel.hidden=!isAdmin;if(!isAdmin)return;
 const select=byId("methodCatalogAdminSelect"),previous=select.value;
 select.replaceChildren(new Option("Выберите методику",""));
 const all=psyspaceExtraMethodGroups.flatMap(group=>group.items).filter((item,index,items)=>items.findIndex(other=>other[0]===item[0])===index);
 all.forEach(item=>{
  if(psyspaceMethodIsVisible(item[0]))select.append(new Option(item[1],item[0]));
 });
 if(previous&&Array.from(select.options).some(option=>option.value===previous))select.value=previous;
 byId("hideMethodCatalogButton").disabled=!select.value;
 const list=byId("hiddenMethodCatalogList");list.replaceChildren();
 const hidden=Array.from(psyspaceHiddenMethodKeys);
 if(!hidden.length){
  const empty=document.createElement("p");empty.className="data-status";empty.textContent="Скрытых методик пока нет.";list.append(empty);
 }else{
  hidden.forEach(key=>{
   const row=document.createElement("div");row.className="mini-row";
   const title=document.createElement("strong");title.textContent=psyspaceMethodTitle(key);
   const button=document.createElement("button");button.type="button";button.className="secondary-btn";button.textContent="Вернуть в каталог";
   button.addEventListener("click",()=>changeMethodCatalogVisibility(key,"restore"));
   row.append(title,button);list.append(row);
  });
 }
}
let psyspaceTestingRequestClasses=[];
async function openTestingRequestPanel(){
 const panel=byId("testingRequestPanel"),classSelect=byId("testingRequestClass"),methodSelect=byId("testingRequestMethod");
 if(!panel||!classSelect||!methodSelect)return;
 panel.hidden=false;
 byId("testingRequestStatus").textContent="";
 byId("testingRequestStatus").classList.remove("is-error");
 const launch=byId("openTestingRequest");if(launch)launch.setAttribute("aria-expanded","true");
 if(!psyspaceTestingRequestClasses.length){
  classSelect.replaceChildren(new Option("Загружаем классы…",""));
  try{
   const data=await apiRequest("api/classes-list.php");
   psyspaceTestingRequestClasses=Array.isArray(data.classes)?data.classes:[];
   classSelect.replaceChildren(new Option("Выберите класс",""));
   psyspaceTestingRequestClasses.forEach(item=>classSelect.append(new Option(item.name,String(item.id))));
   if(!psyspaceTestingRequestClasses.length)classSelect.replaceChildren(new Option("Нет доступных классов",""));
  }catch(error){
   classSelect.replaceChildren(new Option("Не удалось загрузить классы",""));
   byId("testingRequestStatus").textContent="Не удалось загрузить список классов. Проверьте доступ к классам и повторите попытку.";
   byId("testingRequestStatus").classList.add("is-error");
  }
 }
 methodSelect.replaceChildren(new Option("Загружаем каталог методик…",""));
 try{
  const catalog=await apiRequest("api/testing-request.php");
  const methods=Array.isArray(catalog.methods)?catalog.methods:[];
  methodSelect.replaceChildren(new Option("Выберите методику",""));
  methods.forEach(item=>methodSelect.append(new Option(String(item.title||"Методика"),String(item.key||""))));
  if(!methods.length)methodSelect.replaceChildren(new Option("Нет доступных методик",""));
 }catch(error){
  methodSelect.replaceChildren(new Option("Не удалось загрузить методики",""));
  byId("testingRequestStatus").textContent="Не удалось загрузить каталог методик. Обновите страницу и попробуйте снова.";
  byId("testingRequestStatus").classList.add("is-error");
 }
 const dateField=byId("testingRequestDate");
 if(!dateField.value){const d=new Date();d.setDate(d.getDate()+1);dateField.value=d.getFullYear()+"-"+String(d.getMonth()+1).padStart(2,"0")+"-"+String(d.getDate()).padStart(2,"0");}
 const today=new Date();dateField.min=today.getFullYear()+"-"+String(today.getMonth()+1).padStart(2,"0")+"-"+String(today.getDate()).padStart(2,"0");
 panel.scrollIntoView({behavior:"smooth",block:"nearest"});
}
function closeTestingRequestPanel(){
 const panel=byId("testingRequestPanel");if(panel)panel.hidden=true;
 const launch=byId("openTestingRequest");if(launch)launch.setAttribute("aria-expanded","false");
}
async function loadMethodCatalog(){
 try{
  const setupPanel=byId("frontMethodSetup");
  const isAdmin=psyspaceCurrentUser?.role==="admin";
  if(setupPanel)setupPanel.hidden=!isAdmin;
  const data=await apiRequest("api/method-catalog-admin.php");
  psyspaceHiddenMethodKeys=new Set((data.hidden_methods||[]).map(String));
  if(isAdmin){await psyspaceFrontMethodSetupRead();}
  renderFrontMethodSetup();
  const frontCheckbox=document.querySelector('input[name="frontTestMethod"][value="sociometry"]');
  if(frontCheckbox){
   frontCheckbox.checked=psyspaceMethodIsVisible("sociometry");
   frontCheckbox.disabled=!psyspaceMethodIsVisible("sociometry");
   const field=frontCheckbox.closest(".form-field");
   if(field)field.hidden=!psyspaceMethodIsVisible("sociometry");
  }
  const frontButton=byId("openFrontTestCreate");
  if(frontButton)frontButton.hidden=psyspaceCurrentUser?.role==="class_teacher"||!hasPermission("diagnostics.manage")||!psyspaceMethodIsVisible("sociometry");
  renderExtraMethodCategories();
  renderMethodCatalogAdminTools();
  return true;
 }catch(error){
  renderExtraMethodCategories();
  renderMethodCatalogAdminTools();
  const status=byId("methodCatalogAdminStatus");
  if(status&&psyspaceCurrentUser?.role==="admin")status.textContent="Не удалось загрузить настройки каталога. Проверьте применение миграции управления методиками.";
  return false;
 }
}
async function changeMethodCatalogVisibility(key,action){
 if(psyspaceCurrentUser?.role!=="admin")return;
 const title=psyspaceMethodTitle(key);
 if(action==="hide"&&!confirm("Убрать методику «"+title+"» из каталога? Уже созданные тестирования и результаты сохранятся."))return;
 try{
  await apiRequest("api/method-catalog-admin.php",{method:"PATCH",body:JSON.stringify({method_key:key,action})});
  const status=byId("methodCatalogAdminStatus");
  if(status)status.textContent=action==="hide"?"Методика «"+title+"» скрыта. История и результаты сохранены.":"Методика «"+title+"» возвращена в каталог.";
  await loadMethodCatalog();
  if(!byId("methodCategoryScreen").hidden&&psyspaceSelectedExtraGroup){
   openExtraMethodGroup(psyspaceSelectedExtraGroup);
  }
  if(!byId("methodDetailScreen").hidden&&!psyspaceMethodIsVisible(psyspaceSelectedExtraMethod)){
   closeExtraMethodDetail();closeExtraMethodGroup();
  }
 }catch(error){
  alert("Не удалось изменить каталог. Проверьте права администратора и применение миграции.");
 }
}
function renderExtraMethodCategories(){
 const root=byId("additionalMethodCategories");if(!root)return;root.replaceChildren();
 const search=byId("diagnosticsMethodSearch");
 const query=(search?.value||"").trim().toLocaleLowerCase("ru");
 const methods=[],seen=new Set();
 psyspaceExtraMethodGroups.forEach(group=>{
  (group.items||[]).forEach(item=>{
   const key=String(item[0]);
   if(seen.has(key)||!psyspaceMethodIsVisible(key))return;
   seen.add(key);
   methods.push({key,title:String(item[1]||""),summary:String(item[2]||""),age:String(item[3]||""),group:group.title,groupKey:group.key});
  });
 });
 const filtered=methods.filter(method=>
  (method.title+" "+method.summary+" "+method.group).toLocaleLowerCase("ru").includes(query)
 );
 const count=byId("diagnosticsMethodCount");
 if(count)count.textContent=filtered.length+" "+(filtered.length===1?"методика":filtered.length>=2&&filtered.length<=4?"методики":"методик");
 filtered.forEach(method=>{
  const info=psyspaceMethodPresentation[method.key]||{questions:8};
  const icons={
   class_climate:"🌿",school_anxiety:"🫧",psychological_safety:"🛡️",
   learning_motivation:"🎓",school_subject_interests:"📚",self_esteem:"✨",conflict_strategies:"🤝",
   emotional_wellbeing:"☀️",communication_skills:"💬",career_interests:"🧭",
   leadership_potential:"🌟",values_orientation:"💎",school_adaptation:"🏫",
   raven_spm_a:"🧩",raven_spm_b:"🧩",raven_spm_c:"🧩",raven_spm_d:"🧩",raven_spm_e:"🧩",
   spielberger_state_anxiety:"🫧",mipt_khvan_zaitseva:"🧭",sociometry:"👥"
  };
  const card=document.createElement("article");
  card.className="class-card method-card method-card-item diagnostics-flat-method-card";
  const main=document.createElement("button");
  main.type="button";main.className="method-card-main";
  main.setAttribute("aria-label","Открыть методику: "+method.title);
  const icon=document.createElement("span");
  icon.className="class-card-icon method-card-symbol";icon.textContent=icons[method.key]||"✳";
  const heading=document.createElement("span");heading.className="method-card-heading";
  const name=document.createElement("strong");name.textContent=method.title;
  const questions=document.createElement("span");questions.className="method-question-count";
  questions.textContent=info.questions+" "+(info.questions===1?"вопрос":info.questions<5?"вопроса":"вопросов");
  heading.append(name,questions);
  const teaser=document.createElement("span");teaser.className="method-card-teaser";teaser.textContent=method.summary;
  const meta=document.createElement("span");meta.className="method-card-meta";
  const groupLabel=document.createElement("span");groupLabel.textContent=method.group;
  const ageLabel=document.createElement("span");ageLabel.textContent="Возраст: "+(method.age||"по решению психолога");
  const timeLabel=document.createElement("span");
  timeLabel.textContent=String(method.key).startsWith("raven_spm_")?"Время задаёт психолог":method.key==="mipt_khvan_zaitseva"?"Около 5 минут":"5–7 минут";
  meta.append(groupLabel,ageLabel,timeLabel);
  const arrow=document.createElement("span");arrow.className="method-card-open-arrow";arrow.textContent="↗";
  main.append(icon,heading,teaser,meta,arrow);
  main.addEventListener("click",()=>{
   psyspaceFlatMethodCatalogMode=true;
   psyspaceSelectedExtraGroup=method.groupKey;
   psyspaceSelectedExtraSubcategory=null;
   openExtraMethodDetail(method.key);
  });
  card.append(main);root.append(card);
 });
 if(!filtered.length){
  const empty=document.createElement("div");empty.className="data-status";
  empty.textContent=query?"По вашему запросу методики не найдены.":"В каталоге пока нет доступных методик.";
  root.append(empty);
 }
 if(search&&!search.dataset.bound){
  search.dataset.bound="1";
  search.addEventListener("input",renderExtraMethodCategories);
 }
}
function renderExtraMethodSubcategoryFolders(group){
 const root=byId("methodCategoryItems");root.replaceChildren();
 (group.categories||[]).forEach(category=>{
  const items=group.items.filter(item=>category.methodKeys.includes(item[0])&&psyspaceMethodIsVisible(item[0]));
  if(!items.length)return;
  const card=document.createElement("button");card.type="button";card.className="class-card method-card method-category-folder";
  const icon=document.createElement("span");icon.className="class-card-icon";icon.textContent=category.icon;
  const heading=document.createElement("span");heading.className="method-category-heading";
  const title=document.createElement("strong");title.textContent=category.title;
  const count=document.createElement("span");count.className="method-category-count";
  const word=items.length===1?"методика":items.length>=2&&items.length<=4?"методики":"методик";
  count.textContent=items.length+" "+word;heading.append(title,count);
  const description=document.createElement("span");description.className="method-category-description";description.textContent=category.description;
  const arrow=document.createElement("span");arrow.className="class-card-arrow";arrow.textContent="↗";
  card.append(icon,heading,description,arrow);
  card.addEventListener("click",()=>openExtraMethodSubcategory(group.key,category.key));
  root.append(card);
 });
}
function renderExtraMethodItems(group,items){
 const root=byId("methodCategoryItems");root.replaceChildren();
 items.filter(item=>psyspaceMethodIsVisible(item[0])).forEach(([methodKey,title,shortDescription,age])=>{
  const info=psyspaceMethodPresentation[methodKey]||{questions:8,description:shortDescription};
  const methodIcons={
   class_climate:"🌿",school_anxiety:"🫧",psychological_safety:"🛡️",
   learning_motivation:"🎓",school_subject_interests:"📚",self_esteem:"✨",conflict_strategies:"🤝",
   emotional_wellbeing:"☀️",communication_skills:"💬",career_interests:"🧭",
   leadership_potential:"🌟",values_orientation:"💎",school_adaptation:"🏫",raven_spm_a:"🧩",raven_spm_b:"🧩",raven_spm_c:"🧩",raven_spm_d:"🧩",raven_spm_e:"🧩",spielberger_state_anxiety:"🫧",mipt_khvan_zaitseva:"🧭"
  };
  const card=document.createElement("article");card.className="class-card method-card method-card-item method-card-item--"+methodKey;
  const main=document.createElement("button");main.type="button";main.className="method-card-main";
  main.setAttribute("aria-label","Открыть методику: "+title);
  const icon=document.createElement("span");icon.className="class-card-icon method-card-symbol";icon.textContent=methodIcons[methodKey]||"✳";
  const heading=document.createElement("span");heading.className="method-card-heading";
  const name=document.createElement("strong");name.textContent=title;
  const count=document.createElement("span");count.className="method-question-count";count.textContent=info.questions+" "+(info.questions===1?"вопрос":info.questions<5?"вопроса":"вопросов");
  heading.append(name,count);
  const teaser=document.createElement("span");teaser.className="method-card-teaser";teaser.textContent=shortDescription;
  const meta=document.createElement("span");meta.className="method-card-meta";
  const ageLabel=document.createElement("span");ageLabel.textContent="Возраст: "+age;
  const timeLabel=document.createElement("span");timeLabel.textContent=String(methodKey).startsWith("raven_spm_")?"Время задаёт психолог":methodKey==="mipt_khvan_zaitseva"?"Около 5 минут":"5–7 минут";
  meta.append(ageLabel,timeLabel);
  const arrow=document.createElement("span");arrow.className="method-card-open-arrow";arrow.textContent="↗";
  main.append(icon,heading,teaser,meta,arrow);main.addEventListener("click",()=>openExtraMethodDetail(methodKey));
  card.append(main);root.append(card);
 });
}
function openExtraMethodGroup(key){
 psyspaceFlatMethodCatalogMode=false;
 const group=psyspaceExtraMethodGroups.find(x=>x.key===key);if(!group)return;
 psyspaceSelectedExtraGroup=key;psyspaceSelectedExtraSubcategory=null;
 const visibleItems=group.items.filter(item=>psyspaceMethodIsVisible(item[0]));
 if(!visibleItems.length){closeExtraMethodGroup();return;}
 byId("diagnosticsMethodsDropdown").hidden=true;byId("diagnosticsMethodScreen").hidden=true;byId("methodCategoryScreen").hidden=false;byId("methodDetailScreen").hidden=true;
 setMethodBackButton("backOneMethodLevel",false);
 byId("methodCategoryTitle").textContent=group.title;byId("methodCategoryDescription").textContent=group.description;
 renderExtraMethodSubcategoryFolders(group);
 savePsyspaceRoute({page:"diagnostics",view:"method-category",category:key,subcategory:null});
 renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Каталог методик",onClick:closeExtraMethodGroup},{label:group.title}]);
 scrollToPageTop();
}
function openExtraMethodSubcategory(groupKey,subcategoryKey){
 psyspaceFlatMethodCatalogMode=false;
 const group=psyspaceExtraMethodGroups.find(x=>x.key===groupKey);
 const category=group?.categories?.find(x=>x.key===subcategoryKey);if(!group||!category)return;
 const items=group.items.filter(item=>category.methodKeys.includes(item[0])&&psyspaceMethodIsVisible(item[0]));
 if(!items.length)return;
 psyspaceSelectedExtraGroup=groupKey;psyspaceSelectedExtraSubcategory=subcategoryKey;
 byId("diagnosticsMethodsDropdown").hidden=true;byId("diagnosticsMethodScreen").hidden=true;byId("methodCategoryScreen").hidden=false;byId("methodDetailScreen").hidden=true;
 setMethodBackButton("backOneMethodLevel",true);
 byId("methodCategoryTitle").textContent=category.title;byId("methodCategoryDescription").textContent=category.description;
 renderExtraMethodItems(group,items);
 savePsyspaceRoute({page:"diagnostics",view:"method-subcategory",category:groupKey,subcategory:subcategoryKey});
 renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Каталог методик",onClick:closeExtraMethodGroup},{label:group.title,onClick:closeExtraMethodGroup},{label:category.title}]);
 scrollToPageTop();
}
function closeExtraMethodGroup(){
 if(window.psyspaceCustomFolderStack&&window.psyspaceCustomFolderStack.length>1){
  window.psyspaceCustomFolderStack.pop();
  if(typeof window.psyspaceOpenCustomFolder==='function')window.psyspaceOpenCustomFolder(window.psyspaceCustomFolderStack[window.psyspaceCustomFolderStack.length-1],false);
  return;
 }
 if(window.psyspaceCustomFolderStack&&window.psyspaceCustomFolderStack.length===1)window.psyspaceCustomFolderStack.length=0;
 if(psyspaceSelectedExtraSubcategory){
  const group=psyspaceExtraMethodGroups.find(x=>x.key===psyspaceSelectedExtraGroup);
  psyspaceSelectedExtraSubcategory=null;
  if(group){openExtraMethodGroup(group.key);return;}
 }
 byId("methodCategoryScreen").hidden=true;byId("methodDetailScreen").hidden=true;byId("diagnosticsMethodsDropdown").hidden=false;
 psyspaceSelectedExtraSubcategory=null;
 savePsyspaceRoute({page:"diagnostics",view:"methods",subcategory:null});renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Каталог методик"}]);
 scrollToPageTop();
}

psyspaceMethodPresentation.spielberger_state_anxiety={questions:20,description:"Шкала ситуативной тревожности: 20 утверждений о текущем самочувствии. Ученик выбирает один из четырёх вариантов ответа для каждого утверждения. Итог рассчитывается по ключу с прямым и обратным начислением баллов; диапазон суммы — от 20 до 80 баллов. Результат следует интерпретировать в контексте обследования и беседы, не рассматривая его как самостоятельный диагноз."};
psyspaceMethodPresentation.mipt_khvan_zaitseva={questions:30,description:"30 ситуаций и четыре варианта ответа от 0 до 3 баллов. Рассчитываются общий показатель тревожности и четыре частные шкалы: отношения со сверстниками, отношения с родителями, тревожность будущего и тревожность самооценки. Возрастная группа — 15–17 лет. Обработка выполняется по ключу Хван — Зайцева; обратных пунктов нет."};
psyspaceMethodPresentation.luscher={questions:7,description:"Адаптированный исследовательский опрос о субъективных цветовых предпочтениях. Ученик ранжирует восемь цветов от наиболее приятного к наименее приятному, затем выбирает цвет для школы, дома, общения с друзьями, а также для размышлений о прошлом, настоящем и будущем. В результатах показываются распределения выборов и индивидуальная последовательность без нормативных оценок и автоматических психологических заключений."};
psyspaceMethodPresentation.raven_spm_a={questions:12,description:"Невербальные задания серии A прогрессивных матриц Равена. Ученик последовательно выбирает один из фрагментов, который дополняет каждую матрицу."};
psyspaceMethodPresentation.raven_spm_b={questions:12,description:"Невербальные задания серии B прогрессивных матриц Равена. Ученик последовательно выбирает один из фрагментов, который дополняет каждую матрицу."};
psyspaceMethodPresentation.raven_spm_c={questions:12,description:"Невербальные задания серии C прогрессивных матриц Равена. Ученик последовательно выбирает один из фрагментов, который дополняет каждую матрицу."};
psyspaceMethodPresentation.raven_spm_d={questions:12,description:"Невербальные задания серии D прогрессивных матриц Равена. Ученик последовательно выбирает один из фрагментов, который дополняет каждую матрицу."};
psyspaceMethodPresentation.raven_spm_e={questions:12,description:"Невербальные задания серии E прогрессивных матриц Равена. Ученик последовательно выбирает один из фрагментов, который дополняет каждую матрицу."};
psyspaceMethodDescriptionSections.luscher={
 goal:"Получить описательное представление о том, какие цвета ученик субъективно связывает с разными контекстами своей жизни и временными перспективами.",
 study:"Порядок предпочтения восьми цветовых карточек; отдельные цветовые ассоциации со школой, домом, друзьями, прошлым, настоящим и будущим.",
 content:"Семь заданий: одно ранжирование восьми цветов от самого приятного к самому неприятному и шесть самостоятельных выборов цвета для указанных ситуаций.",
 procedure:"Ученик самостоятельно располагает цветовые карточки от самого приятного к самому неприятному, затем выбирает по одному цвету для каждой ситуации. Перед началом объясните, что нет правильных цветов, а выбор не влияет на отметки. Участие должно быть добровольным.",
 analysis:"Смотрите частоту выбора каждого цвета в разных ситуациях и распределение цветов по каждой позиции ранжирования. Сопоставляйте ответы с беседой и наблюдением; не используйте универсальные таблицы значений цветов или автоматические типологии как доказательство состояния ребёнка.",
 application:"Использование как нейтрального повода для беседы о субъективных ассоциациях, школьном опыте и ожиданиях. Можно уточнить у ученика, почему конкретный цвет связан у него с определённой ситуацией.",
 limits:"Это адаптированный опрос по мотивам цветового теста, а не полная стандартизированная процедура Люшера и не самостоятельный диагностический инструмент. Цветовые предпочтения зависят от культуры, личного опыта, освещения, экрана и индивидуальных ассоциаций. По ним нельзя устанавливать диагноз, определять характер или делать выводы о психическом состоянии без дополнительной оценки.",
 privacy:"Индивидуальные цветовые ответы доступны только специалистам, которым они необходимы для сопровождения ученика. Не публикуйте персональные результаты и не используйте их для сравнения детей."
};
psyspaceMethodDescriptionSections.mipt_khvan_zaitseva={
 goal:"Оценить, насколько неприятными и тревожащими для старшеклассника оказываются ситуации, связанные с отношениями со сверстниками и родителями, будущим и самооценкой.",
 study:"Общий показатель тревожности и четыре частные области: отношения со сверстниками, отношения с родителями, тревожность будущего и тревожность самооценки.",
 content:"30 ситуаций. Для каждой выбирается один ответ: 0 — совершенно безразлично; 1 — немного беспокоит; 2 — сильно неприятно; 3 — постоянно думаешь о ситуации. Максимум общего показателя — 90 баллов.",
 procedure:"Рекомендуемый возраст — 15–17 лет. Перед началом попросите ученика внимательно прочитать инструкцию и представить себя в каждой ситуации. Важно отвечать быстро и самостоятельно. Участие должно быть добровольным, а ответы — конфиденциальными.",
 analysis:"Баллы суммируются напрямую, обратных пунктов нет. Частные шкалы: сверстники — пункты 4, 9, 11, 15, 20, 23, 24, 27 (0–24); родители — 1, 3, 5, 10, 14, 18, 19 (0–21); будущее — 2, 7, 16, 17, 21, 25, 26, 30 (0–24); самооценка — 6, 8, 12, 13, 22, 28, 29 (0–21). Дополнительно рассчитывается сумма всех 30 пунктов (0–90) и перевод в стены по таблице методики.",
 application:"Результаты могут помочь определить темы для индивидуальной беседы и планирования психологической поддержки. Особенно важно уточнять конкретные ситуации, которые ученик оценивает как сильно неприятные или постоянно обдумываемые.",
 limits:"Это не медицинская диагностика и не самостоятельное основание для заключений о психическом состоянии. Стены отражают нормативное преобразование сырых баллов в рамках предоставленной таблицы; их следует рассматривать вместе с беседой, наблюдением и другими данными. Высокие значения по шкале самооценки в описании методики связаны с низкой самооценкой; низкие — с высокой или завышенной самооценкой.",
 privacy:"Индивидуальные ответы и результаты предназначены для конфиденциальной профессиональной работы педагога-психолога. Не показывайте ученикам результаты других участников и не используйте показатели для публичного сравнения."
};
function renderExtraMethodDescription(key,item,info){
 const data=psyspaceMethodDescriptionSections[key];
 const detailHead=byId("methodDetailDescription").parentElement;
 const previous=byId("methodDetailExpandedDescription");if(previous)previous.remove();
 if(!data)return;
 const expanded=document.createElement("details");
 expanded.id="methodDetailExpandedDescription";
 expanded.className="sociometry-method-description";
 const summary=document.createElement("summary");summary.className="socio-method-summary";
 const copy=document.createElement("span");copy.className="socio-method-summary-copy";
 const eyebrow=document.createElement("span");eyebrow.className="socio-method-eyebrow";eyebrow.textContent="ПСИХОДИАГНОСТИЧЕСКАЯ МЕТОДИКА";
 const title=document.createElement("span");title.className="socio-method-summary-title";title.textContent="Полное описание методики";
 const subtitle=document.createElement("span");subtitle.className="socio-method-summary-subtitle";subtitle.textContent="Цель, содержание опроса, проведение, анализ результатов и рекомендации";
 copy.append(eyebrow,title,subtitle);
 const chevron=document.createElement("span");chevron.className="socio-method-chevron";chevron.setAttribute("aria-hidden","true");chevron.textContent="⌄";
 summary.append(copy,chevron);
 const body=document.createElement("div");body.className="socio-method-content";
 const lead=document.createElement("section");lead.className="socio-method-lead";
 const leadEyebrow=document.createElement("span");leadEyebrow.className="socio-method-eyebrow";leadEyebrow.textContent="НАЗНАЧЕНИЕ МЕТОДИКИ";
 const leadTitle=document.createElement("h4");leadTitle.textContent="Цель методики";
 const leadText=document.createElement("p");leadText.textContent=data.goal;
 lead.append(leadEyebrow,leadTitle,leadText);body.append(lead);
 const grid=document.createElement("div");grid.className="socio-method-grid";
 const blocks=[
  ["🔎","Что позволяет изучить",data.study],
  ["📝","Содержание опроса",data.content],
  ["📋","Порядок проведения",data.procedure],
  ["📊","Анализ результатов",data.analysis],
  ["🌱","Практическое применение",data.application]
 ];
 blocks.forEach(([icon,label,text])=>{
  const block=document.createElement("section");block.className="socio-method-block";
  const heading=document.createElement("h5");heading.textContent=icon+" "+label;
  const paragraph=document.createElement("p");paragraph.textContent=text;
  block.append(heading,paragraph);grid.append(block);
 });
 body.append(grid);
 const warning=document.createElement("section");warning.className="socio-method-warning";
 const warningTitle=document.createElement("strong");warningTitle.textContent="⚠️ Ограничения и корректная интерпретация";
 const warningText=document.createElement("p");warningText.textContent=data.limits;
 warning.append(warningTitle,warningText);body.append(warning);
 const privacy=document.createElement("section");privacy.className="socio-method-privacy";
 const privacyIcon=document.createElement("span");privacyIcon.textContent="🔒";privacyIcon.setAttribute("aria-hidden","true");
 const privacyText=document.createElement("p");
 const privacyStrong=document.createElement("strong");privacyStrong.textContent="Конфиденциальность. ";
 privacyText.append(privacyStrong,document.createTextNode(data.privacy));
 privacy.append(privacyIcon,privacyText);body.append(privacy);
 const age=document.createElement("span");age.className="socio-method-eyebrow";age.style.margin="0 4px 2px";
 age.textContent="Рекомендуемый возраст: "+item[3]+" · "+info.questions+" вопросов · около 5–7 минут";
 body.append(age);
 expanded.append(summary,body);detailHead.append(expanded);
}
function openExtraMethodDetail(key){
 const group=psyspaceExtraMethodGroups.find(g=>g.key===psyspaceSelectedExtraGroup);const item=group?.items.find(x=>x[0]===key);if(!item||!psyspaceMethodIsVisible(key))return;
 if(key==="sociometry"){openDiagnosticsSociometry();return;}
 if(!hasPermission("diagnostics.manage")){alert("У вашей учётной записи нет разрешения на создание тестирований.");return;}
 psyspaceSelectedExtraMethod=key;
 // Экран подготовки тестирования открывается отдельно: каталог и список методик
 // скрываются, чтобы форма не оказывалась внизу длинного перечня.
 byId("diagnosticsMethodsDropdown").hidden=true;
 byId("methodCategoryScreen").hidden=true;
 byId("diagnosticsMethodScreen").hidden=true;
 byId("methodDetailScreen").hidden=false;
 setMethodBackButton("backOneFromMethodDetail",true);
 const info=psyspaceMethodPresentation[key]||{questions:8,description:item[2]};
 byId("methodDetailTitle").textContent=item[1];
 byId("methodDetailDescription").textContent=item[2]+" В анкете "+info.questions+" вопросов. Рекомендуемый возраст: "+item[3]+"."+(String(key).startsWith("raven_spm_")?" Время проведения определяет педагог-психолог.":key==="mipt_khvan_zaitseva"?" Время прохождения — около 5 минут.":" Время прохождения — около 5–7 минут.");
 renderExtraMethodDescription(key,item,info);
 byId("methodDetailContext").textContent=(group.categories?.find(category=>category.key===psyspaceSelectedExtraSubcategory)?.title||group.title)+" · "+item[1];byId("methodTestTitle").value=item[1];
 const select=byId("methodTestClass");select.replaceChildren(new Option("Выберите класс",""));
 psyspaceClasses.forEach(x=>select.append(new Option(x.name+(x.academic_year?" · "+x.academic_year:""),String(x.id))));
 byId("methodTestCreated").replaceChildren();
 savePsyspaceRoute({page:"diagnostics",view:"method-detail",category:psyspaceSelectedExtraGroup,subcategory:psyspaceSelectedExtraSubcategory,method:key});
 renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Каталог методик",onClick:closeExtraMethodGroup},{label:group.title,onClick:closeExtraMethodDetail},{label:item[1]}]);
 scrollToPageTop();
}
function closeExtraMethodDetail(){
 byId("methodDetailScreen").hidden=true;
 if(psyspaceFlatMethodCatalogMode){
  byId("methodCategoryScreen").hidden=true;
  byId("diagnosticsMethodsDropdown").hidden=false;
  byId("diagnosticsMethodsDropdown").open=true;
  setMethodBackButton("backOneFromMethodDetail",false);
  savePsyspaceRoute({page:"diagnostics",view:"methods",classId:null});
  renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Каталог методик"}]);
  scrollToPageTop();
  return;
 }
 byId("methodCategoryScreen").hidden=false;
 setMethodBackButton("backOneFromMethodDetail",Boolean(psyspaceSelectedExtraSubcategory||(window.psyspaceCustomFolderStack&&window.psyspaceCustomFolderStack.length)));
 const group=psyspaceExtraMethodGroups.find(g=>g.key===psyspaceSelectedExtraGroup);
 savePsyspaceRoute({page:"diagnostics",view:psyspaceSelectedExtraSubcategory?"method-subcategory":"method-category",category:psyspaceSelectedExtraGroup,subcategory:psyspaceSelectedExtraSubcategory});
 renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics",onClick:closeDiagnosticsCatalog},{label:"Каталог методик",onClick:closeExtraMethodGroup},{label:group?.categories?.find(category=>category.key===psyspaceSelectedExtraSubcategory)?.title||group?.title||"Методики"}]);
 scrollToPageTop();
}
async function createExtraMethodTest(event){
 event.preventDefault();if(!hasPermission("diagnostics.manage")||!psyspaceSelectedExtraMethod)return;
 const classId=Number(byId("methodTestClass").value);if(!classId){alert("Выберите класс.");return;}
 const button=event.submitter;if(button)button.disabled=true;
 try{
  const data=await apiRequest("api/method-test-admin.php",{method:"POST",body:JSON.stringify({class_id:classId,method_key:psyspaceSelectedExtraMethod,title:byId("methodTestTitle").value.trim()})});
  const url=new URL(data.url,location.href).href;const box=byId("methodTestCreated");box.replaceChildren();
  const note=document.createElement("p");note.className="data-status";note.textContent="Тестирование создано. Управление подключением, QR-код и индивидуальные PIN-коды открываются в отдельных окнах, как в социометрии.";box.append(note);
  openSociometryQr(url,byId("methodTestTitle").value.trim()||"Тестирование",Number(data.session_id),classId,"method");
  if(Number(byId("sociometryClass").value)===classId)await loadExtraMethodResults();
 }catch(error){alert(error.message==="class_needs_two_students"?"В классе должно быть не менее двух активных учащихся.":"Не удалось создать тестирование. Проверьте миграцию и права доступа.");}
 finally{if(button)button.disabled=false;}
}
async function showExtraMethodPins(sessionId,box){
 const classId=Number(byId("sociometryClass").value)||Number(byId("methodTestClass").value)||0;
 const item=psyspaceMethodSessionCache.find(x=>Number(x.id)===Number(sessionId));
 await openSociometryPins(classId,sessionId,item?.title||byId("methodTestTitle").value||"Тестирование","method");
}
function psyspaceResultsGroup(groupKey){
 return psyspaceExtraMethodGroups.find(group=>group.key===groupKey)||null;
}
function psyspaceResultsCategory(group,categoryKey){
 return (group?.categories||[]).find(category=>category.key===categoryKey)||null;
}
function psyspaceResultsCount(methodKeys){
 const additional=psyspaceMethodSessionCache.filter(item=>methodKeys.includes(String(item.method_key))).length;
 const sociometryCount=methodKeys.includes("sociometry")&&typeof sociometrySessionCache!=="undefined"?sociometrySessionCache.length:0;
 return additional+sociometryCount;
}
function psyspaceResultsSaveRoute(){
 savePsyspaceRoute({
  page:"diagnostics",view:"method-test-folder",
  classId:Number(byId("sociometryClass").value)||null,
  resultsGroup:psyspaceResultsGroupKey,
  resultsCategory:psyspaceResultsCategoryKey,
  resultsMethod:psyspaceResultsMethodKey
 });
}
function psyspaceResultsBreadcrumb(parts){
 const selected=psyspaceClasses.find(x=>Number(x.id)===Number(byId("sociometryClass").value));
 renderBreadcrumb([
  {label:"Рабочее пространство",page:"home"},
  {label:"Психодиагностика",page:"diagnostics"},
  {label:"Результаты тестирований"},
  {label:selected?.name||"Класс"},
  ...parts
 ]);
}
function psyspaceResultsFolderCard(icon,title,description,count,onClick){
 const card=document.createElement("button");card.type="button";card.className="class-card method-card method-category-folder";
 const symbol=document.createElement("span");symbol.className="class-card-icon";symbol.textContent=icon||"📁";
 const heading=document.createElement("span");heading.className="method-category-heading";
 const name=document.createElement("strong");name.textContent=title;
 const countLabel=document.createElement("span");countLabel.className="method-category-count";
 countLabel.textContent=String(count)+" "+(count===1?"тестирование":count>=2&&count<=4?"тестирования":"тестирований");
 heading.append(name,countLabel);
 const note=document.createElement("span");note.className="method-category-description";note.textContent=description||"Открыть папку";
 const arrow=document.createElement("span");arrow.className="class-card-arrow";arrow.textContent="↗";
 card.append(symbol,heading,note,arrow);card.addEventListener("click",onClick);return card;
}
function psyspaceSetFolderBackLabel(buttonId,label){
 const button=byId(buttonId);if(button)button.textContent=label;
}
function psyspaceSetDetailBackbarHidden(detailId,hidden){
 const detail=byId(detailId);const bar=detail?.querySelector(":scope > .folder-backbar");if(bar)bar.hidden=hidden;
}
function renderExtraMethodResultsRoot(){
 const wrap=byId("methodTestSessions");wrap.replaceChildren();wrap.hidden=false;
 byId("methodTestResultDetail").hidden=true;psyspaceSetDetailBackbarHidden("methodTestResultDetail",false);
 psyspaceSetFolderBackLabel("backFromMethodTestFolder","← Папка класса");
 byId("methodTestFolderTitle").textContent="Результаты методик · "+(psyspaceClasses.find(x=>Number(x.id)===Number(byId("sociometryClass").value))?.name||"Класс");
 const grid=document.createElement("div");grid.className="classes-grid direction-entry-grid";
 psyspaceExtraMethodGroups.forEach(group=>{
  const keys=group.items.map(item=>item[0]);
  grid.append(psyspaceResultsFolderCard(group.icon,group.title,group.description,psyspaceResultsCount(keys),()=>openExtraMethodResultsGroup(group.key)));
 });
 wrap.append(grid);
 psyspaceResultsBreadcrumb([{label:"Методики"}]);
 psyspaceResultsSaveRoute();
}
function openExtraMethodResultsGroup(groupKey){
 const group=psyspaceResultsGroup(groupKey);if(!group)return;
 psyspaceResultsGroupKey=group.key;psyspaceResultsCategoryKey=null;psyspaceResultsMethodKey=null;
 const wrap=byId("methodTestSessions");wrap.replaceChildren();wrap.hidden=false;byId("methodTestResultDetail").hidden=true;
 byId("methodTestFolderTitle").textContent=group.title+" · "+(psyspaceClasses.find(x=>Number(x.id)===Number(byId("sociometryClass").value))?.name||"Класс");
 psyspaceSetFolderBackLabel("backFromMethodTestFolder","← Папка класса");
 const grid=document.createElement("div");grid.className="classes-grid direction-entry-grid";
 (group.categories||[]).forEach(category=>{
  const keys=category.methodKeys.filter(key=>group.items.some(item=>item[0]===key)&&psyspaceMethodIsVisible(key));
  if(!keys.length)return;
  grid.append(psyspaceResultsFolderCard(category.icon,category.title,category.description,psyspaceResultsCount(keys),()=>openExtraMethodResultsCategory(group.key,category.key)));
 });
 if(!grid.children.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="В этой группе пока нет доступных методик.";wrap.append(empty);}else wrap.append(grid);
 psyspaceResultsBreadcrumb([{label:group.title}]);psyspaceResultsSaveRoute();scrollToPageTop();
}
function openExtraMethodResultsCategory(groupKey,categoryKey){
 const group=psyspaceResultsGroup(groupKey),category=psyspaceResultsCategory(group,categoryKey);if(!group||!category)return;
 psyspaceResultsGroupKey=group.key;psyspaceResultsCategoryKey=category.key;psyspaceResultsMethodKey=null;
 const wrap=byId("methodTestSessions");wrap.replaceChildren();wrap.hidden=false;byId("methodTestResultDetail").hidden=true;
 byId("methodTestFolderTitle").textContent=category.title+" · "+(psyspaceClasses.find(x=>Number(x.id)===Number(byId("sociometryClass").value))?.name||"Класс");
 psyspaceSetFolderBackLabel("backFromMethodTestFolder","← Назад к направлениям");
 const grid=document.createElement("div");grid.className="classes-grid direction-entry-grid";
 category.methodKeys.forEach(key=>{
  if(!psyspaceMethodIsVisible(key))return;
  const item=group.items.find(entry=>entry[0]===key);if(!item)return;
  grid.append(psyspaceResultsFolderCard(key==="sociometry"?"📊":"📝",item[1],item[2],psyspaceResultsCount([key]),()=>openExtraMethodResultsMethod(group.key,category.key,key)));
 });
 if(!grid.children.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="В этой категории пока нет доступных методик.";wrap.append(empty);}else wrap.append(grid);
 psyspaceResultsBreadcrumb([{label:group.title,page:"diagnostics"},{label:category.title}]);psyspaceResultsSaveRoute();scrollToPageTop();
}
async function openExtraMethodResultsMethod(groupKey,categoryKey,methodKey){
 const group=psyspaceResultsGroup(groupKey),category=psyspaceResultsCategory(group,categoryKey);if(!group||!category)return;
 psyspaceResultsGroupKey=group.key;psyspaceResultsCategoryKey=category.key;psyspaceResultsMethodKey=methodKey;
 if(methodKey==="sociometry"){
  psyspaceResultsSociometryReturn=true;
  await loadSociometryFolder();
  byId("methodTestFolder").hidden=true;byId("methodTestResultDetail").hidden=true;
  byId("sociometryFolder").hidden=false;
  psyspaceSetFolderBackLabel("backFromDiagnosticsSociometry","← Назад к категории");
  const title=byId("sociometryFolderTitle");
  const selected=psyspaceClasses.find(x=>Number(x.id)===Number(byId("sociometryClass").value));
  if(title)title.textContent="Социометрия · "+(selected?.name||"Класс");
  savePsyspaceRoute({page:"diagnostics",view:"method-test-folder",classId:Number(byId("sociometryClass").value)||null,resultsGroup:group.key,resultsCategory:category.key,resultsMethod:methodKey});
  psyspaceResultsBreadcrumb([{label:group.title},{label:category.title},{label:"Социометрия"}]);scrollToPageTop();return;
 }
 const matches=psyspaceMethodSessionCache.filter(item=>String(item.method_key)===String(methodKey)).sort((a,b)=>new Date(b.created_at)-new Date(a.created_at));
 renderExtraMethodResultsForMethod(group,category,methodKey,matches);
}
function renderExtraMethodResultsForMethod(group,category,methodKey,items){
 const wrap=byId("methodTestSessions");wrap.replaceChildren();wrap.hidden=false;byId("methodTestResultDetail").hidden=true;
 const methodTitle=psyspaceMethodTitle(methodKey);
 byId("methodTestFolderTitle").textContent=methodTitle+" · "+(psyspaceClasses.find(x=>Number(x.id)===Number(byId("sociometryClass").value))?.name||"Класс");
 psyspaceSetFolderBackLabel("backFromMethodTestFolder","← Назад к категории");
 const draw=(label,rows,active)=>{
  const section=document.createElement("section");section.className="sociometry-session-group"+(active?" active":" completed");
  const heading=document.createElement("h4");heading.className="sociometry-session-group-title";heading.textContent=label+" · "+rows.length;section.append(heading);
  if(!rows.length){const p=document.createElement("p");p.className="data-status";p.textContent=active?"Сейчас нет тестирований в работе.":"Завершённых тестирований пока нет.";section.append(p);}
  rows.forEach(item=>{
   const holder=document.createElement("div");holder.className="sociometry-session-card-wrap";
   const card=document.createElement("button");card.type="button";card.className="sociometry-session-card"+(active?" is-active":" is-completed");
   card.addEventListener("click",()=>openExtraMethodResult(Number(byId("sociometryClass").value),item));
   const top=document.createElement("span");top.className="sociometry-session-card-top";
   const method=document.createElement("small");method.className="sociometry-method-label";method.textContent=methodTitle;
   const status=document.createElement("small");status.className="sociometry-session-state";status.textContent=active?"● В РАБОТЕ":"✓ ЗАВЕРШЕНО";top.append(method,status);
   const name=document.createElement("strong");name.className="sociometry-session-name";name.textContent=item.title||"Тестирование";
   const meta=document.createElement("span");meta.className="sociometry-session-card-meta";
   const dates=document.createElement("span");dates.className="sociometry-session-dates";
   const date=document.createElement("span");date.className="sociometry-session-date";date.textContent=formatSociometryStartDate(item.created_at);dates.append(date);
   if(!active){const completedDate=document.createElement("span");completedDate.className="sociometry-session-completed-date";completedDate.textContent=formatSociometryCompletionDate(item.closed_at);dates.append(completedDate);}
   const answered=Math.max(0,Number(item.response_count)||0),total=Math.max(0,Number(item.students_total)||0);
   const progress=document.createElement("span");progress.className="sociometry-session-progress-badge";
   const percent=total?Math.min(100,answered/total*100):0;progress.style.setProperty("--progress",percent+"%");
   progress.setAttribute("role","img");progress.setAttribute("aria-label","Ответили: "+answered+" из "+total+" учащихся");
   const progressInner=document.createElement("span");progressInner.className="sociometry-session-progress-badge-inner";progressInner.textContent=answered+"/"+total;progress.append(progressInner);
   meta.append(dates,progress);
   const arrow=document.createElement("span");arrow.className="sociometry-session-arrow";arrow.textContent="Открыть тестирование →";
   card.append(top,name,meta,arrow);holder.append(card);section.append(holder);
  });
  wrap.append(section);
 };
 const active=items.filter(x=>x.status==="open"),closed=items.filter(x=>x.status!=="open");
 draw("Активные тестирования",active,true);draw("Завершённые тестирования",closed,false);
 psyspaceResultsBreadcrumb([{label:group.title},{label:category.title},{label:methodTitle}]);psyspaceResultsSaveRoute();scrollToPageTop();
}
async function loadExtraMethodResults(){
 const classId=Number(byId("sociometryClass").value);if(!classId)return;
 const selected=psyspaceClasses.find(x=>Number(x.id)===classId);
 byId("methodTestFolderTitle").textContent="Результаты методик · "+(selected?.name||"Класс");
 const wrap=byId("methodTestSessions");wrap.replaceChildren();byId("methodTestResultDetail").hidden=true;wrap.hidden=false;
 try{
  const data=await apiRequest("api/method-test-admin.php?class_id="+encodeURIComponent(classId));
  psyspaceMethodSessionCache=data.sessions||[];
  try{
   const sociometryData=await apiRequest("api/sociometry-admin.php?class_id="+encodeURIComponent(classId));
   sociometrySessionCache=sociometryData.sessions||[];
  }catch(sociometryLoadError){sociometrySessionCache=[];}
  if(psyspaceResultsGroupKey&&psyspaceResultsCategoryKey&&psyspaceResultsMethodKey){
   const group=psyspaceResultsGroup(psyspaceResultsGroupKey),category=psyspaceResultsCategory(group,psyspaceResultsCategoryKey);
   if(psyspaceResultsMethodKey==="sociometry"&&group&&category){
    await loadSociometryFolder();byId("methodTestFolder").hidden=true;byId("sociometryFolder").hidden=false;psyspaceSetFolderBackLabel("backFromDiagnosticsSociometry","← Назад к категории");psyspaceResultsSociometryReturn=true;return;
   }
   if(group&&category){renderExtraMethodResultsForMethod(group,category,psyspaceResultsMethodKey,psyspaceMethodSessionCache.filter(item=>String(item.method_key)===String(psyspaceResultsMethodKey)));return;}
  }
  if(psyspaceResultsGroupKey&&psyspaceResultsCategoryKey){openExtraMethodResultsCategory(psyspaceResultsGroupKey,psyspaceResultsCategoryKey);return;}
  if(psyspaceResultsGroupKey){openExtraMethodResultsGroup(psyspaceResultsGroupKey);return;}
  psyspaceResultsGroupKey=null;psyspaceResultsCategoryKey=null;psyspaceResultsMethodKey=null;
  renderExtraMethodResultsRoot();
 }catch(e){
  psyspaceMethodSessionCache=[];
  if(psyspaceResultsGroupKey&&psyspaceResultsCategoryKey&&psyspaceResultsMethodKey){
   const group=psyspaceResultsGroup(psyspaceResultsGroupKey),category=psyspaceResultsCategory(group,psyspaceResultsCategoryKey);
   if(psyspaceResultsMethodKey==="sociometry"&&group&&category){
    await openExtraMethodResultsMethod(group.key,category.key,"sociometry");
   }else if(group&&category)renderExtraMethodResultsForMethod(group,category,psyspaceResultsMethodKey,[]);
   else renderExtraMethodResultsRoot();
  }else if(psyspaceResultsGroupKey&&psyspaceResultsCategoryKey)openExtraMethodResultsCategory(psyspaceResultsGroupKey,psyspaceResultsCategoryKey);
  else if(psyspaceResultsGroupKey)openExtraMethodResultsGroup(psyspaceResultsGroupKey);
  else renderExtraMethodResultsRoot();
  const note=document.createElement("p");note.className="data-status";note.textContent="Не удалось загрузить часть тестирований авторских методик. Проверьте миграцию базы данных и права доступа.";byId("methodTestSessions").append(note);
 }
}
let psyspaceExtraMethodResultContext=null;
let psyspaceExtraMethodResultsOpenFolder="";
// Сохраняем предыдущие экраны результатов вместе с обработчиками элементов.
let psyspaceExtraMethodResultsHistory=[];
let psyspaceMethodResultsWatchController=null;
let psyspaceMethodResultsWatchKey="";
function openExtraMethodResultsScreen(classId,item,data){
 psyspaceExtraMethodResultContext={classId:Number(classId),item,data};
 psyspaceExtraMethodResultsOpenFolder="";
 psyspaceExtraMethodResultsHistory=[];
 const backButton=byId("backFromMethodTestResults");
 if(backButton)backButton.textContent="← Карточка тестирования";
 const folder=byId("methodTestFolder"),screen=byId("methodTestResultsScreen");
 // Результаты Люшера — отдельный экран. Скрываем все соседние уровни,
 // чтобы сводная папка класса не оставалась под ним при переходе из агрегированного списка.
 ["diagnosticsClassFolder","diagnosticsAggregateFolder","frontTestFolder","sociometryFolder","sociometryInsightScreen"].forEach(id=>{const el=byId(id);if(el)el.hidden=true;});
 folder.hidden=true;screen.hidden=false;
 renderExtraMethodResultsLanding(classId,item,data);
 if(data.session?.status==="open")startMethodTestResultsChangeWatch(classId,item,data.responses?.length||0);
 renderBreadcrumb([
  {label:"Рабочее пространство",page:"home"},
  {label:"Психодиагностика",page:"diagnostics"},
  {label:"Результаты тестирований"},
  {label:psyspaceClasses.find(x=>Number(x.id)===Number(classId))?.name||"Класс"},
  {label:"Другие методики"},
  {label:item.title||"Тестирование"},
  {label:"Результаты"}
 ]);
 requestAnimationFrame(()=>screen.scrollIntoView({block:"start",behavior:"smooth"}));
}
function startMethodTestResultsChangeWatch(classId,item,knownCount){
 const key=Number(classId)+":"+Number(item.id);
 if(psyspaceMethodResultsWatchController)psyspaceMethodResultsWatchController.abort();
 psyspaceMethodResultsWatchController=null;psyspaceMethodResultsWatchKey=key;
 const controller=new AbortController();psyspaceMethodResultsWatchController=controller;
 let lastCount=Math.max(0,Number(knownCount)||0);
 const watch=async()=>{
  while(!controller.signal.aborted&&psyspaceMethodResultsWatchKey===key){
   const screen=byId("methodTestResultsScreen"),context=psyspaceExtraMethodResultContext;
   if(!screen||screen.hidden||!context||Number(context.classId)!==Number(classId)||Number(context.item?.id)!==Number(item.id))break;
   try{
    const url="api/method-test-admin.php?class_id="+encodeURIComponent(classId)+"&session_id="+encodeURIComponent(item.id)+"&action=wait_for_response&known_count="+encodeURIComponent(lastCount);
    const response=await fetch(url,{method:"GET",credentials:"same-origin",cache:"no-store",headers:{"Accept":"application/json"},signal:controller.signal});
    const data=await response.json();
    if(!response.ok||!data.ok)break;
    lastCount=Number(data.response_count)||0;
    if(data.changed){
     const fresh=await apiRequest("api/method-test-admin.php?class_id="+encodeURIComponent(classId)+"&session_id="+encodeURIComponent(item.id));
     const freshItem=Object.assign({},item,fresh.session||{});
     psyspaceExtraMethodResultContext={classId:Number(classId),item:freshItem,data:fresh};
     // После обновления ответов перестраиваем историю из актуального экрана.
     psyspaceExtraMethodResultsHistory=[];
     renderExtraMethodResultsLanding(classId,freshItem,fresh);
     if(fresh.session?.status==="open"){lastCount=Array.isArray(fresh.responses)?fresh.responses.length:lastCount;continue;}
     break;
    }
    if(data.status!=="open")break;
   }catch(error){if(error?.name!=="AbortError")console.warn("Не удалось дождаться нового ответа методики:",error);break;}
  }
  if(psyspaceMethodResultsWatchController===controller)psyspaceMethodResultsWatchController=null;
 };
 watch();
}
function renderExtraMethodResultsLanding(classId,item,data){
 const target=byId("methodTestResultsContent");target.replaceChildren();
 const restoreFolder=psyspaceExtraMethodResultsOpenFolder;
 const backButton=byId("backFromMethodTestResults");
 if(backButton)backButton.textContent=restoreFolder?"← Результаты тестирования":"← Карточка тестирования";
 const responses=Array.isArray(data.responses)?data.responses:[];
 const roster=Array.isArray(data.roster)?data.roster:[];
 const questions=Array.isArray(data.method?.questions)?data.method.questions:[];
 const total=Number(data.students_total)||roster.length;
 const answered=responses.length;
 const isRaven=String(data.method?.key||'').startsWith('raven_spm_');
 const isSpielberger=data.method?.key==='spielberger_state_anxiety';
 const isMipt=data.method?.key==='mipt_khvan_zaitseva';
 const isAndreeva=data.method?.key==='spielberger_andreeva_learning_motivation';
 const makeFolder=(icon,title,description,count,unit,handler)=>{
  const card=document.createElement("button");card.type="button";card.className="sociometry-results-folder-card";
  card.setAttribute("aria-label","Открыть раздел: "+title);
  const top=document.createElement("span");top.className="sociometry-results-folder-top";
  const symbol=document.createElement("span");symbol.className="sociometry-results-folder-icon";symbol.textContent=icon;
  const arrow=document.createElement("span");arrow.className="sociometry-results-folder-arrow";arrow.textContent="↗";top.append(symbol,arrow);
  const name=document.createElement("strong");name.textContent=title;
  const note=document.createElement("span");note.className="sociometry-results-folder-description";note.textContent=description;
  const meta=document.createElement("span");meta.className="sociometry-results-folder-count";meta.textContent=count+" "+unit;
  card.append(top,name,note,meta);card.addEventListener("click",handler);return card;
 };
 const openSection=(title,description,render)=>{
  const previousContent=document.createDocumentFragment();
  while(target.firstChild)previousContent.append(target.firstChild);
  psyspaceExtraMethodResultsHistory.push({content:previousContent,folder:psyspaceExtraMethodResultsOpenFolder});
  psyspaceExtraMethodResultsOpenFolder=title;
  const backButton=byId("backFromMethodTestResults");
  if(backButton){
   const previous=psyspaceExtraMethodResultsHistory[psyspaceExtraMethodResultsHistory.length-1];
   backButton.textContent="← "+(previous.folder||"Результаты тестирования");
  }
  target.replaceChildren();
  const page=document.createElement("section");page.className="sociometry-result-section-screen";
  const heading=document.createElement("div");heading.className="sociometry-result-section-heading";
  const h=document.createElement("h3");h.textContent=title;
  const p=document.createElement("p");p.textContent=description;heading.append(h,p);
  const body=document.createElement("div");body.className="sociometry-result-section-content";
  page.append(heading,body);target.append(page);render(body);
  requestAnimationFrame(()=>byId("methodTestResultsScreen").scrollIntoView({block:"start",behavior:"smooth"}));
 };
 if(data.method?.key==="intellectual_lability"||questions.some(question=>question.type==="answer_sheet")){
  if(isMipt){
  const scaleDefs=[
   {key:"overall",title:"Общая тревожность",items:Array.from({length:30},(_,i)=>i+1),max:90,limits:[7,14,21,28,35,42,49,56,63,90],interpretation:"Общий показатель субъективной тревожности по всем 30 ситуациям."},
   {key:"peers",title:"Отношения со сверстниками",items:[4,9,11,15,20,23,24,27],max:24,limits:[0,1,3,5,7,9,11,13,15,24],interpretation:"Высокие значения: значимость оценок сверстников и групповых норм; собственные критерии оценки могут быть недостаточно сформированы."},
   {key:"parents",title:"Отношения с родителями",items:[1,3,5,10,14,18,19],max:21,limits:[1,3,5,7,9,11,13,15,17,21],interpretation:"Высокие значения: недостаточное чувство защищённости в семье; возможны высокие требования родителей и неудовлетворённость своими возможностями."},
   {key:"future",title:"Тревожность будущего",items:[2,7,16,17,21,25,26,30],max:24,limits:[1,3,6,8,11,14,16,18,21,24],interpretation:"Высокие значения: неуверенность в завтрашнем дне и в способности адаптироваться к меняющимся условиям."},
   {key:"self",title:"Тревожность самооценки",items:[6,8,12,13,22,28,29],max:21,limits:[0,2,4,6,8,10,12,14,16,21],interpretation:"Высокие значения связаны с низкой самооценкой; низкие — с высокой или завышенной самооценкой."}
  ];
  const stenLevel=sten=>sten<=2?"Низкий":sten<=4?"Средний, ближе к низкому":sten<=6?"Средний, ближе к высокому":sten===7?"Высокий":"Очень высокий";
  const getSten=(raw,limits)=>{for(let i=0;i<limits.length;i++)if(raw<=limits[i])return i+1;return 10;};
  const calculate=response=>{
   const values=response.answers||{},rawByQuestion={};
   questions.forEach((q,index)=>{const value=Number(values[q.id]);rawByQuestion[index+1]=Number.isFinite(value)&&value>=0&&value<=3?value:0;});
   return scaleDefs.map(scale=>{
    const raw=scale.items.reduce((sum,n)=>sum+rawByQuestion[n],0),sten=getSten(raw,scale.limits);
    return {...scale,raw,sten,level:stenLevel(sten)};
   });
  };
  const grid=document.createElement("div");grid.className="sociometry-results-folder-grid";
  const makeMiptRows=()=>{
   const list=document.createElement("div");list.className="sociometry-result-individual-list";
   if(!responses.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Отправленных ответов пока нет.";list.append(empty);return list;}
   responses.forEach(response=>{
    const scores=calculate(response),overall=scores[0];
    const card=document.createElement("details");card.className="sociometry-result-individual-card method-result-individual-card";
    const summary=document.createElement("summary");summary.className="sociometry-result-individual-summary";
    const avatar=createStudentGenderIcon(response.gender||response.sex,"sociometry-result-student-icon");
    const copy=document.createElement("span");copy.className="sociometry-result-student-copy";
    const name=document.createElement("strong");name.textContent=String(response.display_name||"Ученик");
    const note=document.createElement("small");note.textContent="Общий показатель: "+overall.raw+"/90 · стен "+overall.sten+" · "+overall.level.toLocaleLowerCase("ru-RU");
    copy.append(name,note);
    const badge=document.createElement("span");badge.className="sociometry-result-student-count";badge.textContent=overall.raw+"/90";
    const chevron=document.createElement("span");chevron.className="sociometry-result-individual-chevron";chevron.textContent="⌄";
    summary.append(avatar,copy,badge,chevron);card.append(summary);
    const table=document.createElement("div");table.className="answer-processing-list";
    scores.forEach(score=>{
     const row=document.createElement("div");row.className="answer-processing-row";
     const label=document.createElement("strong");label.textContent=score.title;
     const value=document.createElement("span");value.textContent=score.raw+"/"+score.max+" баллов · стен "+score.sten+" · "+score.level;
     const meaning=document.createElement("small");meaning.textContent=score.interpretation;
     row.append(label,value,meaning);table.append(row);
    });
    const noteText=document.createElement("p");noteText.className="data-status";noteText.textContent="Уровень по стенам: 1–2 — низкий; 3–4 — средний, ближе к низкому; 5–6 — средний, ближе к высокому; 7 — высокий; 8–10 — очень высокий. Показатели требуют профессиональной интерпретации.";
    card.append(table,noteText);list.append(card);
   });
   return list;
  };
  grid.append(makeFolder("📋","Участие класса","Список учащихся и отметки о прохождении",answered,"из "+total,()=>{
   openSection("Участие класса","Кто уже отправил ответы, а кто ещё не прошёл методику.",content=>{
    const list=document.createElement("div");list.className="sociometry-result-roster";
    roster.forEach(student=>{
     const row=document.createElement("div");row.className="sociometry-result-roster-row";
     const name=document.createElement("strong");name.className="student-name-with-gender";name.append(createStudentGenderIcon(student.gender),document.createTextNode(String(student.display_name||"Ученик")));
     const done=student.responded===1||student.responded==="1";const state=document.createElement("span");state.className="sociometry-result-response-state "+(done?"is-done":"is-waiting");state.textContent=done?"Ответы отправлены":"Ожидает заполнения";
     row.append(name,state);list.append(row);
    });content.append(list);
   });
  }));
  grid.append(makeFolder("📊","Индивидуальные результаты","Общий показатель и четыре частные шкалы в стенах",answered,"участников",()=>{
   openSection("Индивидуальные результаты","Откройте карточку ученика, чтобы увидеть сырые баллы, стен и уровень по каждой шкале.",content=>content.append(makeMiptRows()));
  }));
  target.append(grid);
  if(restoreFolder){const card=Array.from(target.querySelectorAll(".sociometry-results-folder-card")).find(el=>el.querySelector("strong")?.textContent===restoreFolder);if(card)card.click();}
  return;
 }
 const grid=document.createElement("div");grid.className="sociometry-results-folder-grid";
  grid.append(makeFolder("📋","Участие класса","Список учащихся и отметки о прохождении",answered,"из "+total,()=>{
   openSection("Участие класса","Кто уже отправил бланк, а кто ещё не завершил тестирование.",content=>{
    const list=document.createElement("div");list.className="sociometry-result-roster";
    roster.forEach(student=>{
     const row=document.createElement("div");row.className="sociometry-result-roster-row";
     const name=document.createElement("strong");name.className="student-name-with-gender";name.append(createStudentGenderIcon(student.gender),document.createTextNode(String(student.display_name||"Ученик")));
     const done=student.responded===1||student.responded==="1";const state=document.createElement("span");state.className="sociometry-result-response-state "+(done?"is-done":"is-waiting");state.textContent=done?"Бланк отправлен":"Ожидает заполнения";
     row.append(name,state);list.append(row);
    });content.append(list);
   });
  }));
  grid.append(makeFolder("🧮","Обработка ответов","Проверка 20 заданий и подсчёт правильных ответов и ошибок",roster.length||responses.length,"учеников",()=>{
   openSection("Обработка ответов","Локальный анализ рисунков выполняется без внешних сервисов. Однозначные геометрические ответы проверяются автоматически, а рукописные и неоднозначные ответы остаются на подтверждение психологу.",content=>{
    const tasks=[
     {n:1,cell:1,expected:"Буквы «СЬ»"},
     {n:2,cell:2,expected:"Цифры 1, 6, 3; обведены 1 и 3"},
     {n:3,cell:4,expected:"Слово «рап»"},
     {n:4,cell:5,expected:"Прямоугольник, разделённый на 9 частей"},
     {n:5,cell:6,expected:"Четыре круга; первый зачёркнут, третий подчёркнут"},
     {n:6,cell:7,expected:"Пересекающиеся треугольник и квадрат"},
     {n:7,cell:8,expected:"«мел»: стрелки вниз под м и л, влево под е"},
     {n:8,cell:10,expected:"Не среда — буква «Г»; среда — ячейка пустая"},
     {n:9,cell:12,expected:"Прямоугольник с 7 и ромб с 3"},
     {n:10,cell:13,expected:"Три точки, образующие треугольник"},
     {n:11,cell:15,expected:"«ручка», зачёркнуты у и а"},
     {n:12,cell:17,expected:"Квадрат с диагоналями и буквой Р в точке пересечения"},
     {n:13,cell:18,expected:"Цифра 1"},
     {n:14,cell:20,expected:"Треугольник с окружностью внутри"},
     {n:15,cell:21,expected:"82365; зачёркнуты 3 и 5"},
     {n:16,cell:22,expected:"Галочка"},
     {n:17,cell:19,expected:"Число 9; запись 6+3=9 тоже верна"},
     {n:18,cell:23,expected:"Тире"},
     {n:19,cell:24,expected:"М в квадрате, К в круге, О в треугольнике"},
     {n:20,cell:25,expected:"«салют», обведены с, л и т"}
    ];
    if(!responses.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Отправленных бланков пока нет.";content.append(empty);return;}
    const list=document.createElement("div");list.className="sociometry-result-individual-list";
    const statusOptions=[["","Не проверено"],["correct","Верно"],["wrong","Ошибка"],["review","Нужно уточнить"]];
    const autoToolbar=document.createElement("div");autoToolbar.className="answer-processing-actions";
    const autoAll=document.createElement("button");autoAll.type="button";autoAll.className="primary-btn";autoAll.textContent="Запустить автообработку всех бланков";
    const autoInfo=document.createElement("span");autoInfo.className="data-status";autoInfo.textContent="Работает локально: без платных API и передачи рисунков наружу. Неоднозначные рукописные ответы отправляются на ручную проверку.";
    autoToolbar.append(autoAll,autoInfo);
    const processingUi={};
    const canGrade=hasPermission("diagnostics.manage")&&psyspaceCurrentUser?.role!=="class_teacher";
    autoAll.hidden=!canGrade;
    responses.forEach(response=>{
     const processing=response.answers?.q1?.processing||{};
     const saved=processing.grades||{};
     const timing=response.answers?.q1?.meta||{};
     const timingLabel=timing.started_at?" · "+new Date(timing.started_at).toLocaleString("ru-RU",{timeZone:"Europe/Moscow"}):"";
     const card=document.createElement("details");card.className="sociometry-result-individual-card method-result-individual-card";
     const summary=document.createElement("summary");summary.className="sociometry-result-individual-summary";
     const avatar=createStudentGenderIcon(response.gender||response.sex,"sociometry-result-student-icon");
     const copy=document.createElement("span");copy.className="sociometry-result-student-copy";
     const name=document.createElement("strong");name.textContent=String(response.display_name||"Ученик");
     const note=document.createElement("small");copy.append(name,note);
     const badge=document.createElement("span");badge.className="sociometry-result-student-count";
     const chevron=document.createElement("span");chevron.className="sociometry-result-individual-chevron";chevron.textContent="⌄";
     summary.append(avatar,copy,badge,chevron);card.append(summary);
     const controls=document.createElement("div");controls.className="answer-processing-list";
     const selects={};
     const updateSummary=()=>{
      const values=Object.values(selects).map(x=>x.value);
      const correct=values.filter(x=>x==="correct").length,wrong=values.filter(x=>x==="wrong").length,review=values.filter(x=>x==="review").length,blank=20-correct-wrong-review;
      note.textContent=correct+" из 20 верно · "+wrong+" ошибок · "+(review+blank)+" требуют проверки"+timingLabel;
      badge.textContent=correct+"/20";
     };
     tasks.forEach(task=>{
      const row=document.createElement("label");row.className="answer-processing-row";
      const taskTitle=document.createElement("strong");taskTitle.textContent="Задание "+task.n+" · ячейка "+task.cell;
      const answerSheetWeekday=String(timing.weekday_name||"").trim().toLocaleLowerCase("ru-RU")|| (timing.started_at?new Intl.DateTimeFormat("ru-RU",{weekday:"long",timeZone:"Europe/Moscow"}).format(new Date(timing.started_at)).toLocaleLowerCase("ru-RU"):"");
      const expected=document.createElement("span");expected.textContent=task.n===8?(answerSheetWeekday==="среда"?"Среда ("+(timing.date||timing.started_at||"дата не указана")+"): квадрат должен быть пустым":answerSheetWeekday?"Не среда ("+answerSheetWeekday+"): правильный ответ — буква «Г»":"День тестирования не определён: требуется дата начала тестирования для проверки"):task.expected;
      const select=document.createElement("select");select.className="field answer-processing-select";
      statusOptions.forEach(([value,label])=>select.add(new Option(label,value)));
      select.value=String(saved[String(task.n)]||"");select.disabled=!canGrade;selects[String(task.n)]=select;
      const previousDetail=processing.auto_analysis?.details?.[String(task.n)];if(previousDetail)select.title=previousDetail.reason+" Уверенность: "+Math.round((previousDetail.confidence||0)*100)+"%";
      select.addEventListener("change",updateSummary);
      row.append(taskTitle,expected,select);controls.append(row);
     });
     const actions=document.createElement("div");actions.className="answer-processing-actions";
     const autoResult=document.createElement("span");autoResult.className="data-status";autoResult.textContent=processing.auto_analysis?"Автоанализ выполнен ранее.":"Автоанализ ещё не запускался.";
     const save=document.createElement("button");save.type="button";save.className="primary-btn";save.textContent="Сохранить обработку";
     const result=document.createElement("span");result.className="data-status";
     save.hidden=!canGrade;
     if(!canGrade)result.textContent="Доступ только для просмотра. Проверку ответов выполняет пользователь с правом управления диагностикой.";
     save.addEventListener("click",async()=>{
      save.disabled=true;result.textContent="Сохраняем…";
      try{
       const grades={};Object.entries(selects).forEach(([key,select])=>grades[key]=select.value);
       const savedResult=await apiRequest("api/method-test-admin.php",{method:"PATCH",body:JSON.stringify({session_id:Number(item.id),action:"save_answer_sheet_grade",student_id:Number(response.student_id),grades})});
       result.textContent="Сохранено: "+savedResult.correct+" из 20 верно, "+savedResult.wrong+" ошибок";
       const ui=processingUi[String(response.student_id)];if(ui){Object.entries(grades).forEach(([key,value])=>ui.saved[key]=value);ui.sources=Object.fromEntries(Object.keys(grades).map(key=>[key,"manual"]));}
       updateSummary();
      }catch(error){result.textContent="Не удалось сохранить. Повторите попытку.";}
      finally{save.disabled=false;}
     });
     actions.append(save,result,autoResult);controls.append(actions);card.append(controls);list.append(card);updateSummary();
     processingUi[String(response.student_id)]={selects,updateSummary,autoResult,saved,sources:processing.sources||{},timing};
    });
    const submittedIds=new Set(responses.map(response=>Number(response.student_id)));
    roster.filter(student=>!submittedIds.has(Number(student.id))).forEach(student=>{
     const row=document.createElement("div");row.className="sociometry-result-roster-row";
     const name=document.createElement("strong");name.className="student-name-with-gender";name.append(createStudentGenderIcon(student.gender),document.createTextNode(String(student.display_name||"Ученик")));
     const state=document.createElement("span");state.className="sociometry-result-response-state is-waiting";state.textContent="—/20 · Бланк не отправлен";
     row.append(name,state);list.append(row);
    });
    autoAll.addEventListener("click",async()=>{
     if(typeof window.PsyspaceIntellectualLabilityProcessor?.analyze!=="function"){autoInfo.textContent="Модуль локального анализа не загрузился. Обновите страницу и повторите попытку.";return;}
     autoAll.disabled=true;let completed=0,failed=0;autoInfo.textContent="Анализируем рисунки…";
     for(const response of responses){
      const ui=processingUi[String(response.student_id)];if(!ui)continue;
      try{
       const analysis=window.PsyspaceIntellectualLabilityProcessor.analyze(response.answers?.q1||{},ui.timing||{});
       const savedResult=await apiRequest("api/method-test-admin.php",{method:"PATCH",body:JSON.stringify({session_id:Number(item.id),action:"save_answer_sheet_auto_grade",student_id:Number(response.student_id),analysis})});
       Object.entries(analysis.grades).forEach(([key,value])=>{if(!ui.saved?.[key]||ui.sources?.[key]==="auto")ui.selects[key].value=value;});
       ui.updateSummary();ui.autoResult.textContent="Автоанализ: "+analysis.summary.correct+" верно · "+analysis.summary.wrong+" ошибок · "+analysis.summary.review+" на уточнение. Применено "+savedResult.applied+", сохранено вручную "+savedResult.preserved_manual+".";
       Object.entries(analysis.details).forEach(([key,detail])=>{if(ui.selects[key])ui.selects[key].title=detail.reason+" Уверенность: "+Math.round((detail.confidence||0)*100)+"%";});
       completed++;
      }catch(error){failed++;ui.autoResult.textContent="Не удалось выполнить автоанализ. Повторите попытку.";
      }
     }
     autoInfo.textContent="Готово: "+completed+" бланков обработано"+(failed?"; ошибок: "+failed:"")+". Рукописные ответы без надёжного распознавания оставлены на ручную проверку.";
     autoAll.disabled=false;
    });
    content.append(autoToolbar,list);
   });
  }));
  grid.append(makeFolder("📝","Бланки ответов","Рисунки учащихся в сетке 5 × 5",answered,"участников",()=>{
   openSection("Бланки ответов","Каждый бланк показан в исходной сетке 5 × 5; рисунки доступны для визуальной проверки.",content=>{
    if(!responses.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Отправленных бланков пока нет.";content.append(empty);return;}
    const list=document.createElement("div");list.className="sociometry-result-individual-list";const ns="http://www.w3.org/2000/svg";
    responses.forEach(response=>{
     const answer=response.answers?.q1,cellData=Array.isArray(answer?.cells)?answer.cells:[];
     const filled=cellData.filter(cell=>Array.isArray(cell?.strokes)&&cell.strokes.length).length;
     const card=document.createElement("details");card.className="sociometry-result-individual-card method-result-individual-card";
     const summary=document.createElement("summary");summary.className="sociometry-result-individual-summary";
     const avatar=createStudentGenderIcon(response.gender||response.sex,"sociometry-result-student-icon");
     const copy=document.createElement("span");copy.className="sociometry-result-student-copy";
     const name=document.createElement("strong");name.textContent=String(response.display_name||"Ученик");
     const note=document.createElement("small");note.textContent=filled+" из 25 ячеек содержат рисунок";copy.append(name,note);
     const badge=document.createElement("span");badge.className="sociometry-result-student-count";badge.textContent=filled+"/25";
     const chevron=document.createElement("span");chevron.className="sociometry-result-individual-chevron";chevron.textContent="⌄";
     summary.append(avatar,copy,badge,chevron);card.append(summary);
     const sheet=document.createElement("div");sheet.className="method-answer-sheet-results";
     for(let i=0;i<25;i++){
      const cell=cellData[i]&&typeof cellData[i]==="object"?cellData[i]:{};
      const cellEl=document.createElement("div");cellEl.className="method-answer-sheet-result-cell";
      const number=document.createElement("span");number.className="method-answer-sheet-result-number";number.textContent=String(i+1);cellEl.append(number);
      const strokes=Array.isArray(cell.strokes)?cell.strokes:[];
      if(strokes.length){
       const svg=document.createElementNS(ns,"svg");svg.setAttribute("viewBox","0 0 100 70");svg.setAttribute("preserveAspectRatio","none");svg.setAttribute("aria-label","Рисунок в ячейке "+(i+1));
       strokes.forEach(stroke=>{
        const points=Array.isArray(stroke?.points)?stroke.points:[];if(!points.length)return;
        if(points.length===1){const circle=document.createElementNS(ns,"circle");circle.setAttribute("cx",String(Number(points[0][0])*100));circle.setAttribute("cy",String(Number(points[0][1])*70));circle.setAttribute("r","2.2");circle.setAttribute("fill","#20352b");svg.append(circle);return;}
        const path=document.createElementNS(ns,"path");const d=points.map((point,index)=>(index?"L":"M")+(Number(point[0])*100).toFixed(2)+" "+(Number(point[1])*70).toFixed(2)).join(" ");
        path.setAttribute("d",d);path.setAttribute("fill","none");path.setAttribute("stroke","#20352b");path.setAttribute("stroke-width","2.2");path.setAttribute("stroke-linecap","round");path.setAttribute("stroke-linejoin","round");svg.append(path);
       });cellEl.append(svg);
      }else{const empty=document.createElement("span");empty.className="method-answer-sheet-result-empty";empty.textContent="—";cellEl.append(empty);}
      sheet.append(cellEl);
     }
     card.append(sheet);list.append(card);
    });content.append(list);
   });
  }));
  target.append(grid);
  if(restoreFolder){const card=Array.from(target.querySelectorAll(".sociometry-results-folder-card")).find(el=>el.querySelector("strong")?.textContent===restoreFolder);if(card)card.click();}
  return;
 }

 const grid=document.createElement("div");grid.className="sociometry-results-folder-grid";
 if(isAndreeva){
  const scaleDefinitions=[
   {key:"ПА",title:"Познавательная активность",items:[2,6,10,14,18,22,26,30,34,38],reverse:[14,30,38]},
   {key:"МД",title:"Мотивация достижения",items:[4,8,12,16,20,24,28,32,36,40],reverse:[4,20,32]},
   {key:"ТР",title:"Тревожность",items:[1,5,9,13,17,21,25,29,33,37],reverse:[1,9,25,33]},
   {key:"ГН",title:"Гнев",items:[3,7,11,15,19,23,27,31,35,39],reverse:[]}
  ];
  const integralLevels=[
   {min:45,max:60,roman:"I",description:"Продуктивная мотивация, сильная познавательная мотивация и положительное эмоциональное отношение к учению."},
   {min:29,max:44,roman:"II",description:"Продуктивная мотивация, положительное отношение к учению и принятие школьных норм."},
   {min:13,max:28,roman:"III",description:"Средний уровень; познавательная мотивация несколько снижена."},
   {min:-2,max:12,roman:"IV",description:"Сниженная мотивация; возможны школьная скука и отрицательное эмоциональное отношение к учению."},
   {min:-60,max:-3,roman:"V",description:"Резко отрицательное отношение к школе и учению."}
  ];
  const calculateAndreeva=response=>{
   const answers=response.answers&&typeof response.answers==="object"?response.answers:{};
   const scales=scaleDefinitions.map(definition=>{
    let sum=0,missing=0;
    definition.items.forEach(number=>{
     const raw=answers["q"+number];
     if(raw===undefined||raw===null||raw===""){missing++;return;}
     const value=Number(raw);
     if(!Number.isInteger(value)||value<1||value>4){missing++;return;}
     sum+=definition.reverse.includes(number)?5-value:value;
    });
    const valid=missing<=1;
    const score=!valid?null:(missing===1?Math.ceil(sum/9*10):sum);
    return {...definition,score,missing,valid};
   });
   const integralValid=scales.every(scale=>scale.valid);
   const integral=integralValid?scales[0].score+scales[1].score-scales[2].score-scales[3].score:null;
   const level=integral===null?null:integralLevels.find(item=>integral>=item.min&&integral<=item.max)||null;
   return {scales,integral,level,integralValid};
  };
  const calculated=responses.map(response=>({response,result:calculateAndreeva(response)}));
  const renderIndicators=content=>{
   if(!responses.length){
    const empty=document.createElement("p");empty.className="data-status";empty.textContent="Отправленных ответов пока нет. Показатели появятся после прохождения методики учениками.";content.append(empty);return;
   }
   const caveat=document.createElement("p");caveat.className="data-status";
   caveat.textContent="Показаны сырые баллы по шкалам (10–40) и интегральный результат (−60…+60). Возрастно-половые нормативы для ПА, ТР и ГН требуют точного возраста ученика; возраст сейчас не передаётся в API карточки результатов, поэтому нормативные уровни шкал не присваиваются. Один пропуск в шкале пересчитывается по среднему девяти ответов с округлением вверх; при двух и более пропусках шкала не рассчитывается.";
   content.append(caveat);
   const summary=document.createElement("article");summary.className="sociometry-result-summary-card";
   const summaryTitle=document.createElement("h4");summaryTitle.textContent="Сводка по классу";summary.append(summaryTitle);
   const summaryList=document.createElement("div");summaryList.className="sociometry-result-summary-list";
   const averageRow=(label,values)=>{
    const row=document.createElement("div");row.className="sociometry-result-summary-row";
    const name=document.createElement("span");name.textContent=label;
    const value=document.createElement("strong");
    value.textContent=values.length?(values.reduce((sum,item)=>sum+item,0)/values.length).toLocaleString("ru-RU",{maximumFractionDigits:1})+" балла · "+values.length+" валидн.":"нет валидных данных";
    row.append(name,value);summaryList.append(row);
   };
   scaleDefinitions.forEach((definition,index)=>averageRow(definition.key+" — "+definition.title,calculated.map(item=>item.result.scales[index]).filter(scale=>scale.valid).map(scale=>scale.score)));
   const integralValues=calculated.map(item=>item.result.integral).filter(value=>value!==null);
   averageRow("Интегральный показатель",integralValues);
   summary.append(summaryList);
   const formula=document.createElement("p");formula.className="data-status";formula.textContent="Формула: ПА + МД − ТР − ГН. Интегральный уровень рассчитывается только при наличии всех четырёх валидных шкал.";summary.append(formula);
   content.append(summary);
   const list=document.createElement("div");list.className="sociometry-result-individual-list";
   calculated.forEach(({response,result})=>{
    const card=document.createElement("details");card.className="sociometry-result-individual-card method-result-individual-card";
    const head=document.createElement("summary");head.className="sociometry-result-individual-summary";
    const avatar=createStudentGenderIcon(response.gender||response.sex,"sociometry-result-student-icon");
    const copy=document.createElement("span");copy.className="sociometry-result-student-copy";
    const name=document.createElement("strong");name.textContent=String(response.display_name||"Ученик");
    const note=document.createElement("small");
    note.textContent=result.integralValid?"Интегральный результат: "+(result.integral>0?"+":"")+result.integral+" баллов · уровень "+result.level.roman:"Интегральный результат не рассчитан";
    copy.append(name,note);
    const badge=document.createElement("span");badge.className="sociometry-result-student-count";
    badge.textContent=result.integralValid?(result.integral>0?"+":"")+result.integral:"—";
    const chevron=document.createElement("span");chevron.className="sociometry-result-individual-chevron";chevron.textContent="⌄";
    head.append(avatar,copy,badge,chevron);card.append(head);
    const rows=document.createElement("div");rows.className="answer-processing-list";
    result.scales.forEach(scale=>{
     const row=document.createElement("div");row.className="answer-processing-row";
     const label=document.createElement("strong");label.textContent=scale.key+" — "+scale.title;
     const value=document.createElement("span");value.textContent=scale.valid?scale.score+"/40 баллов"+(scale.missing===1?" · расчёт по 9 ответам":""):"не рассчитана · пропусков: "+scale.missing;
     const meaning=document.createElement("small");meaning.textContent=scale.reverse.length?"Обратные пункты учтены при подсчёте.":"Прямое начисление баллов.";
     row.append(label,value,meaning);rows.append(row);
    });
    const overallRow=document.createElement("div");overallRow.className="answer-processing-row";
    const overallLabel=document.createElement("strong");overallLabel.textContent="Общая сумма баллов — интегральный показатель";
    const overallValue=document.createElement("span");overallValue.textContent=result.integralValid?(result.integral>0?"+":"")+result.integral+" баллов · уровень "+result.level.roman:"не рассчитан";
    const overallMeaning=document.createElement("small");overallMeaning.textContent=result.integralValid?result.level.description:"Нужно не менее девяти ответов в каждой из четырёх шкал.";
    overallRow.append(overallLabel,overallValue,overallMeaning);rows.append(overallRow);
    card.append(rows);list.append(card);
   });
   content.append(list);
  };
  grid.append(makeFolder("📈","Показатели и интегральный результат","ПА, МД, ТР, ГН и общая сумма баллов по каждому ученику и по классу",answered,"участников",()=>{
   openSection("Показатели и интегральный результат","Индивидуальные шкалы, средние значения по классу и интегральный уровень I–V.",renderIndicators);
  }));
 }
 grid.append(
  makeFolder("📋","Участие класса","Список учащихся и отметки о прохождении",answered,"из "+total,()=>{
   openSection("Участие класса","Кто уже отправил ответы, а кто ещё не прошёл тестирование.",content=>{
    const stat=document.createElement("div");stat.className="sociometry-result-stat";
    const value=document.createElement("strong");value.textContent=answered+" / "+total;
    const caption=document.createElement("span");caption.textContent="Учащихся завершили тестирование";stat.append(value,caption);content.append(stat);
    const list=document.createElement("div");list.className="sociometry-result-roster";
    if(!roster.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Список учащихся для этого класса не найден.";list.append(empty);}
    roster.forEach(student=>{
     const row=document.createElement("div");row.className="sociometry-result-roster-row";
     const name=document.createElement("strong");name.className="student-name-with-gender";name.append(createStudentGenderIcon(student.gender),document.createTextNode(String(student.display_name||"Ученик")));
     const done=student.responded===1||student.responded==="1";
     const state=document.createElement("span");state.className="sociometry-result-response-state "+(done?"is-done":"is-waiting");state.textContent=done?"Ответ отправлен":"Ожидает прохождения";
     row.append(name,state);list.append(row);
    });content.append(list);
   });
  }),
  makeFolder("📊","Сводка ответов","Распределение ответов по каждому утверждению",questions.length,"вопросов",()=>{
   openSection("Сводка ответов","Распределение вариантов ответов по каждому утверждению анкеты.",content=>{
    questions.forEach(question=>{
     const card=document.createElement("article");card.className="sociometry-result-summary-card";
     const h=document.createElement("h4");h.textContent=question.text||"Вопрос";card.append(h);
     const type=question.type||"scale",options=question.options||Object.entries(data.method?.scale||{}).map(([value,label])=>({value,label}));
     const list=document.createElement("div");list.className="sociometry-result-summary-list";
     if(type==="text"){
      const textAnswers=responses.map(r=>String(r.answers?.[question.id]||"").trim()).filter(Boolean);
      const note=document.createElement("p");note.textContent="Получено текстовых ответов: "+textAnswers.length;list.append(note);
      textAnswers.forEach(answer=>{const row=document.createElement("div");row.className="sociometry-result-summary-row";row.textContent=answer;list.append(row);});
     }else if(type==="ranking"){
      for(let position=0;position<options.length;position++){
       const positionHead=document.createElement("strong");positionHead.className="sociometry-result-summary-position";positionHead.textContent=(position+1)+". "+(position===0?"Самый приятный":position===options.length-1?"Самый неприятный":"Позиция")+" цвет";list.append(positionHead);
       const counts=new Map(options.map(option=>[String(option.value),0]));
       responses.forEach(response=>{const raw=response.answers?.[question.id];const value=Array.isArray(raw)?raw[position]:null;if(value!==undefined&&value!==null&&counts.has(String(value)))counts.set(String(value),counts.get(String(value))+1);});
       options.forEach(option=>{const countValue=counts.get(String(option.value))||0;const row=document.createElement("div");row.className="sociometry-result-summary-row";const name=document.createElement("span");name.style.display="inline-flex";name.style.alignItems="center";name.style.gap="9px";if(option.color){const swatch=document.createElement("span");swatch.style.cssText="display:inline-block;width:16px;height:16px;flex:0 0 16px;border:1px solid #00000018;border-radius:5px;background:"+option.color;name.append(swatch);}const label=document.createElement("span");label.textContent=option.label;name.append(label);const count=document.createElement("strong");count.textContent=countValue+" ("+(answered?Math.round(countValue/answered*100):0)+"%)";row.append(name,count);list.append(row);});
      }
     }else{
      const counts=new Map(options.map(o=>[String(o.value),0]));
      responses.forEach(response=>{const raw=response.answers?.[question.id],values=Array.isArray(raw)?raw:[raw];values.forEach(v=>{const key=String(v);if(counts.has(key))counts.set(key,counts.get(key)+1);});});
      options.forEach(option=>{const countValue=counts.get(String(option.value))||0;const row=document.createElement("div");row.className="sociometry-result-summary-row";const name=document.createElement("span");name.style.display="inline-flex";name.style.alignItems="center";name.style.gap="9px";if(option.color){const swatch=document.createElement("span");swatch.style.cssText="display:inline-block;width:16px;height:16px;flex:0 0 16px;border:1px solid #00000018;border-radius:5px;background:"+option.color;name.append(swatch);}const label=document.createElement("span");label.textContent=option.label;name.append(label);const count=document.createElement("strong");count.textContent=countValue+" ("+(answered?Math.round(countValue/answered*100):0)+"%)";row.append(name,count);list.append(row);});
     }
     card.append(list);content.append(card);
    });
    if(!questions.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Вопросы методики не найдены.";content.append(empty);}
   });
  }),
  makeFolder("📝","Индивидуальные ответы","Ответы каждого участника по всем утверждениям",responses.length,"участников",()=>{
   openSection("Индивидуальные ответы","Ответы учащихся по каждому утверждению выбранного тестирования.",content=>{
    if(!responses.length){const empty=document.createElement("p");empty.className="data-status";empty.textContent="Ответов пока нет.";content.append(empty);return;}
    const list=document.createElement("div");list.className="sociometry-result-individual-list";
    responses.forEach(response=>{
     const answeredCount=questions.reduce((count,question)=>{
      const raw=response.answers?.[question.id];
      return count+(raw!==undefined&&raw!==null&&raw!==""&&(!Array.isArray(raw)||raw.length>0)?1:0);
     },0);
     const card=document.createElement("details");card.className="sociometry-result-individual-card method-result-individual-card";
     const summary=document.createElement("summary");summary.className="sociometry-result-individual-summary";
     const avatar=createStudentGenderIcon(response.gender||response.sex,"sociometry-result-student-icon");
     const copy=document.createElement("span");copy.className="sociometry-result-student-copy";
     const name=document.createElement("strong");name.textContent=String(response.display_name||"Ученик");
     const note=document.createElement("small");if(isRaven){const correct=Math.round(Number(response.score||0)*questions.length);note.textContent=answeredCount+" из "+questions.length+" заданий с ответами · "+correct+" из "+questions.length+" верно · "+Math.round(Number(response.score||0)*100)+"%";}else if(isSpielberger){note.textContent=answeredCount+" из 20 ответов · "+Math.round(Number(response.score||0)*20)+" из 80 баллов";}else note.textContent=answeredCount+" из "+questions.length+" вопросов с ответами";
     copy.append(name,note);
     const countBadge=document.createElement("span");countBadge.className="sociometry-result-student-count";countBadge.textContent=answeredCount+"/"+questions.length;
     const chevron=document.createElement("span");chevron.className="sociometry-result-individual-chevron";chevron.textContent="⌄";
     summary.append(avatar,copy,countBadge,chevron);card.append(summary);
     const body=document.createElement("div");body.className="sociometry-result-individual-body";
     questions.forEach((question,index)=>{
      const row=document.createElement("section");row.className="sociometry-result-individual-question";
      const head=document.createElement("div");head.className="sociometry-result-individual-question-head";
      const questionIcon=document.createElement("span");questionIcon.className="sociometry-result-individual-question-icon";questionIcon.textContent=String(index+1);
      const label=document.createElement("strong");label.className="sociometry-result-individual-question-title";label.textContent=question.text||("Вопрос "+(index+1));
      head.append(questionIcon,label);
      const choices=document.createElement("div");choices.className="sociometry-result-individual-choices";
      const raw=response.answers?.[question.id],type=question.type||"scale",options=question.options||Object.entries(data.method?.scale||{}).map(([value,label])=>({value,label}));
      const optionLabel=v=>{const found=options.find(o=>String(o.value)===String(v));return found?found.label:String(v);};
      const values=(type==="multiple"||type==="ranking")?(Array.isArray(raw)?raw:[]):[raw];
      const hasAnswer=raw!==undefined&&raw!==null&&raw!==""&&(!Array.isArray(raw)||raw.length>0);
      if(!hasAnswer){const empty=document.createElement("span");empty.className="sociometry-result-individual-empty";empty.textContent="Нет ответа";choices.append(empty);}
      else if(type==="tree_positions"){
       [["Текущее положение",raw.current],["Желаемое положение",raw.desired]].forEach(([caption,number])=>{
        const choice=document.createElement("span");choice.className="sociometry-result-individual-choice";
        choice.textContent=caption+": человечек №"+String(number||"—");choices.append(choice);
       });
      }else{
       values.forEach(value=>{
        const choice=document.createElement("span");choice.className="sociometry-result-individual-choice";
        choice.textContent=type==="text"?String(value):optionLabel(value);const option=options.find(o=>String(o.value)===String(value));if(isSpielberger&&option&&Number.isFinite(Number(option.score)))choice.textContent+=" · "+Number(option.score)+" б.";if(option?.color)choice.style.borderLeft="7px solid "+option.color;if(type==="ranking")choice.textContent=(values.indexOf(value)+1)+". "+choice.textContent;choices.append(choice);
       });
      }
      row.append(head,choices);body.append(row);
     });
     card.append(body);list.append(card);
    });content.append(list);
   });
  })
 );
 target.append(grid);
 if(restoreFolder){
  const card=Array.from(target.querySelectorAll(".sociometry-results-folder-card")).find(el=>el.querySelector("strong")?.textContent===restoreFolder);
  if(card)card.click();
 }
}
async function copyMethodTestLink(classId,sessionId){
 if(!confirm("Выпустить новую ссылку? Старая ссылка и текущие подключения перестанут работать. Уже отправленные ответы сохранятся, а подключение класса начнётся заново."))return;
 try{
  const data=await apiRequest("api/method-test-admin.php",{method:"PATCH",body:JSON.stringify({session_id:sessionId,action:"rotate_token"})});
  const link=new URL("https://psysbor1.ru/psyspace/method-test.html");link.searchParams.set("token",data.token);
  try{await navigator.clipboard.writeText(link.href);alert("Новая ссылка скопирована. Предыдущая ссылка больше не действует.");}
  catch(clipboardError){prompt("Скопируйте новую ссылку для учеников. Предыдущая ссылка больше не действует:",link.href);}
  const all=(await apiRequest("api/method-test-admin.php?class_id="+encodeURIComponent(classId))).sessions||[];
  psyspaceMethodSessionCache=all;
  const latest=all.find(x=>Number(x.id)===Number(sessionId));
  if(latest)await openExtraMethodResult(classId,latest);
 }catch(error){
  alert(error.message==="session_unavailable"?"Тестирование закрыто или срок его действия истёк.":"Не удалось выпустить новую ссылку. Проверьте разрешения и повторите попытку.");
 }
}
async function openExtraMethodResult(classId,item){
 try{
  const d=await apiRequest("api/method-test-admin.php?class_id="+encodeURIComponent(classId)+"&session_id="+encodeURIComponent(item.id));
  const detail=byId("methodTestResultDetail"),list=byId("methodTestSessions"),overview=byId("methodTestResultOverview"),actions=byId("methodTestResultActions"),wrap=byId("methodTestResultContent");
  // При открытии карточки методики убираем оставшиеся экраны других уровней навигации.
  ["diagnosticsClassFolder","diagnosticsAggregateFolder","frontTestFolder","sociometryFolder","sociometryInsightScreen","methodTestResultsScreen"].forEach(id=>{const el=byId(id);if(el)el.hidden=true;});
  list.hidden=true;detail.hidden=false;overview.replaceChildren();actions.replaceChildren();wrap.replaceChildren();
  psyspaceSetFolderBackLabel("backFromMethodTestFolder","← Все тестирования");psyspaceSetDetailBackbarHidden("methodTestResultDetail",true);
  const session=Object.assign({},item,d.session||{}),active=session.status==="open";
  const selectedClass=psyspaceClasses.find(entry=>Number(entry.id)===Number(classId));
  byId("methodTestResultTitle").textContent=(session.title||"Тестирование")+" · "+(selectedClass?.name||"Класс");
  byId("methodTestResultStatus").textContent=active?"● Тестирование в работе":"✓ Тестирование завершено";
  byId("methodTestResultStatus").className="muted-tag "+(active?"sociometry-status-active":"sociometry-status-complete");
  renderSociometrySessionOverview({created_at:session.created_at,closed_at:session.closed_at,response_count:Number(item.response_count)||0,students_total:Number(item.students_total)||0},active,"methodTestResultOverview");
  actions.className="sociometry-actions-layout";
  const groups={};
  const getGroup=(key,titleText,subtitle)=>{
   if(groups[key])return groups[key];
   const group=document.createElement("section");group.className="sociometry-action-group";
   const head=document.createElement("div");head.className="sociometry-action-group-head";
   const h=document.createElement("h4");h.textContent=titleText;
   const p=document.createElement("p");p.textContent=subtitle;head.append(h,p);
   const grid=document.createElement("div");grid.className="sociometry-action-grid";group.append(head,grid);actions.append(group);groups[key]=grid;return grid;
  };
  const addAction=(groupKey,groupTitle,groupSubtitle,icon,label,description,handler,kind="")=>{
   const grid=getGroup(groupKey,groupTitle,groupSubtitle);
   const button=document.createElement("button");button.type="button";button.className="sociometry-action-card"+(kind==="danger"?" is-danger":"");
   const symbol=document.createElement("span");symbol.className="sociometry-action-icon";symbol.textContent=icon;
   const copy=document.createElement("span");copy.className="sociometry-action-copy";
   const strong=document.createElement("strong");strong.textContent=label;
   const small=document.createElement("small");small.textContent=description;copy.append(strong,small);
   const arrow=document.createElement("span");arrow.className="sociometry-action-arrow";arrow.textContent="›";
   button.append(symbol,copy,arrow);button.addEventListener("click",handler);grid.append(button);
  };
  const canManage=hasPermission("diagnostics.manage")&&psyspaceCurrentUser?.role!=="class_teacher";
  if(!active||canManage||psyspaceCurrentUser?.role==="class_teacher"){
   addAction("insights","Результаты и анализ","Изучение ответов и социальная картина класса","📋","Посмотреть результаты","Ответы учащихся и индивидуальные данные",()=>openExtraMethodResultsScreen(classId,item,d));
  }
  if(active&&canManage&&!item.front_test_parent){
   addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","🔢","PIN-коды учеников","Просмотр основных PIN-кодов учащихся",()=>openSociometryPins(classId,Number(item.id),item.title,"method"));
   if(item.public_token){
    const connectionsOpen=Number(item.connections_open)===1;
    addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","🛟","Резервные PIN-коды","Отдельный служебный список для восстановления незавершённых попыток",()=>openSociometryRecoveryPins(classId,Number(item.id),item.title,"method"));
    addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","▦","Показать QR-код",connectionsOpen?"Открыть QR-код · подключение открыто":"Открыть QR-код · подключение закрыто",()=>{
     const link=new URL("https://psysbor1.ru/psyspace/method-test.html");link.searchParams.set("token",item.public_token);
     openSociometryQr(link.href,item.title,Number(item.id),classId,"method");
    });
   }
   addAction("control","Управление тестированием","Ссылки и инструменты для организации участия","✓","Завершить тестирование","Закрыть сбор ответов и зафиксировать результаты",async()=>{
    if(!confirm("Завершить сбор ответов? После этого ссылка перестанет принимать ответы."))return;
    try{
     await apiRequest("api/method-test-admin.php",{method:"PATCH",body:JSON.stringify({session_id:Number(item.id),action:"close"})});
     await loadExtraMethodResults();
     const latest=psyspaceMethodSessionCache.find(x=>Number(x.id)===Number(item.id));if(latest)await openExtraMethodResult(classId,latest);
    }catch(e){alert("Не удалось завершить тестирование.");}
   },"danger");
  }
  if(psyspaceCurrentUser?.role==="admin"&&!item.front_test_parent){
   addAction("delete","Безвозвратное удаление","Удаление карточки, ответов и всех связанных результатов","🗑","Удалить тестирование безвозвратно","Удалить это тестирование из истории без возможности восстановления",()=>deleteDiagnosticSession("method_test",Number(item.id),item.title,async()=>{await loadExtraMethodResults();}),"danger");
  }
  const intro=document.createElement("p");intro.className="data-status";intro.textContent="Откройте папку результатов, чтобы посмотреть участие класса, сводку ответов и индивидуальные ответы.";wrap.append(intro);
  scrollToPageTop();
 }catch(e){alert("Не удалось открыть карточку тестирования.");}
}
byId("backFromMethodTestResult").addEventListener("click",async()=>{if(await returnToDiagnosticsAggregateFromDetail())return;byId("methodTestResultDetail").hidden=true;psyspaceSetDetailBackbarHidden("methodTestResultDetail",false);byId("methodTestSessions").hidden=false;psyspaceSetFolderBackLabel("backFromMethodTestFolder","← Назад к категории");psyspaceResultsSaveRoute();scrollToPageTop();});
byId("backFromMethodTestResults").addEventListener("click",()=>{
 // Сначала проходим вложенные папки результатов. Контекст фронтального
 // тестирования используется следующим шагом — из карточки методики к карточке комплекса.
 if(psyspaceExtraMethodResultsHistory.length){
  const previous=psyspaceExtraMethodResultsHistory.pop();
  const target=byId("methodTestResultsContent");
  target.replaceChildren();target.append(previous.content);
  psyspaceExtraMethodResultsOpenFolder=previous.folder||"";
  const backButton=byId("backFromMethodTestResults");
  if(backButton){
   const parent=psyspaceExtraMethodResultsHistory[psyspaceExtraMethodResultsHistory.length-1];
   backButton.textContent="← "+(parent?(parent.folder||"Результаты тестирования"):"Карточка тестирования");
  }
  requestAnimationFrame(()=>byId("methodTestResultsScreen").scrollIntoView({block:"start",behavior:"smooth"}));return;
 }
 const context=psyspaceExtraMethodResultContext;
 psyspaceExtraMethodResultsOpenFolder="";psyspaceExtraMethodResultsHistory=[];
 byId("methodTestResultsScreen").hidden=true;byId("methodTestFolder").hidden=false;byId("methodTestResultDetail").hidden=false;
 if(context){renderBreadcrumb([{label:"Рабочее пространство",page:"home"},{label:"Психодиагностика",page:"diagnostics"},{label:"Результаты тестирований"},{label:psyspaceClasses.find(x=>Number(x.id)===context.classId)?.name||"Класс"},{label:"Другие методики"},{label:context.item?.title||"Карточка тестирования"}]);}
 scrollToPageTop();
});
byId("backFromMethodCategory").addEventListener("click",goToMethodCatalogRoot);
byId("backOneMethodLevel").addEventListener("click",goBackOneMethodLevel);
byId("backFromMethodDetail").addEventListener("click",goToMethodCatalogRoot);
byId("backOneFromMethodDetail").addEventListener("click",goBackOneMethodLevel);
byId("methodTestCreateForm").addEventListener("submit",createExtraMethodTest);
byId("backFromMethodTestFolder").addEventListener("click",async()=>{
 if(!byId("methodTestResultDetail").hidden){
  if(psyspaceFrontTestMethodReturnContext){
   psyspaceFrontTestMethodReturnContext=null;
   byId("methodTestResultDetail").hidden=true;byId("methodTestFolder").hidden=true;
   byId("frontTestFolder").hidden=false;byId("frontTestDetail").hidden=false;byId("frontTestSessions").hidden=true;
   psyspaceSetFolderBackLabel("backFromFrontTestFolder","← Все тестирования");
   scrollToPageTop();return;
  }
  if(await returnToDiagnosticsAggregateFromDetail())return;
  byId("methodTestResultDetail").hidden=true;psyspaceSetDetailBackbarHidden("methodTestResultDetail",false);byId("methodTestSessions").hidden=false;
  psyspaceSetFolderBackLabel("backFromMethodTestFolder","← Назад к категории");psyspaceResultsSaveRoute();scrollToPageTop();return;
 }
 if(psyspaceResultsMethodKey&&psyspaceResultsGroupKey&&psyspaceResultsCategoryKey){openExtraMethodResultsCategory(psyspaceResultsGroupKey,psyspaceResultsCategoryKey);return;}
 if(psyspaceResultsCategoryKey&&psyspaceResultsGroupKey){openExtraMethodResultsGroup(psyspaceResultsGroupKey);return;}
 psyspaceResultsSociometryReturn=false;byId("methodTestFolder").hidden=true;byId("methodTestResultDetail").hidden=true;byId("diagnosticsClassFolder").hidden=false;
 savePsyspaceRoute({page:"diagnostics",view:"diagnostics-folder",classId:Number(byId("sociometryClass").value)||null});
});
// Наполняем каталог методик при запуске приложения, а не только при переходе по папкам.
(()=>{
 const byId=id=>document.getElementById(id);
 const overlay=byId('customMethodBuilder');if(!overlay)return;
 let folderRows=[],customRows=[],customFolderStack=[];
 const escapeText=s=>String(s??'');
 function folderPath(id){const byIdMap=new Map(folderRows.map(x=>[Number(x.id),x]));const parts=[];let row=byIdMap.get(Number(id)),guard=0;while(row&&guard++<30){parts.unshift(row.title);row=byIdMap.get(Number(row.parent_id));}return parts.join(' / ');}
 function renderFolders(){
  const group=byId('customMethodGroup').value,select=byId('customMethodFolder'),previous=select.value;select.replaceChildren(new Option('Выберите папку',''));
  const rows=folderRows.filter(x=>x.group_key===group);
  const depth=id=>{let n=0,row=rows.find(x=>Number(x.id)===Number(id)),seen=new Set();while(row&&row.parent_id&&!seen.has(Number(row.id))){seen.add(Number(row.id));n++;row=rows.find(x=>Number(x.id)===Number(row.parent_id));}return n;};
  rows.forEach(row=>select.add(new Option('　'.repeat(depth(row.id))+row.title+'  ·  '+folderPath(row.id),String(row.id))));
  if(previous&&Array.from(select.options).some(x=>x.value===previous))select.value=previous;
 }
 async function loadCatalog(){
  const data=await apiRequest('api/method-custom-admin.php');folderRows=data.folders||[];customRows=data.methods||[];renderFolders();
  ['author','standardized'].forEach(key=>{const group=psyspaceExtraMethodGroups.find(x=>x.key===key);if(!group)return;group.items=group.items.filter(x=>!String(x[0]).startsWith('custom_'));group.categories=(group.categories||[]).filter(x=>!String(x.key).startsWith('custom-folder-'));});
  const byFolder=new Map();
  customRows.forEach(m=>{const groupKey=m.group_key==='standardized'?'standardized':'author',group=psyspaceExtraMethodGroups.find(x=>x.key===groupKey);if(!group)return;
   const q=m.definition?.questions||[];group.items.push([m.method_key,m.title,m.description,m.age]);
   psyspaceMethodPresentation[m.method_key]={questions:q.length,description:m.description};
   if(!byFolder.has(m.folder_id))byFolder.set(m.folder_id,[]);byFolder.get(m.folder_id).push(m.method_key);
  });
  folderRows.forEach(folder=>{const groupKey=folder.group_key==='standardized'?'standardized':'author',group=psyspaceExtraMethodGroups.find(x=>x.key===groupKey);if(!group)return;
   group.categories.push({key:'custom-folder-'+folder.id,title:folderPath(folder.id),icon:'📁',description:'Папка пользовательского каталога',methodKeys:byFolder.get(folder.id)||[]});
  });
  renderExtraMethodCategories();
 }
 function addQuestion(q){
  const root=byId('customMethodQuestions'),index=root.children.length+1,card=document.createElement('section');card.className='custom-question-card';
  const top=document.createElement('div');top.className='custom-question-top';
  const heading=document.createElement('strong');heading.className='custom-question-heading';
  const number=document.createElement('span');number.className='custom-question-number';number.textContent=String(index);
  const headingText=document.createElement('span');headingText.dataset.qTitle='question';headingText.textContent='Вопрос '+index;heading.append(number,headingText);
  const remove=document.createElement('button');remove.type='button';remove.className='custom-question-remove';remove.textContent='Удалить вопрос';remove.addEventListener('click',()=>{card.remove();Array.from(root.children).forEach((x,i)=>{const label=x.querySelector('[data-q-title]');if(label)label.textContent='Вопрос '+(i+1);const badge=x.querySelector('.custom-question-number');if(badge)badge.textContent=String(i+1);});});
  top.append(heading,remove);
  const text=document.createElement('textarea');text.rows=2;text.maxLength=1000;text.required=true;text.placeholder='Сформулируйте вопрос понятным для ученика языком';text.value=q?.text||'';
  const type=document.createElement('select');[['scale','Шкала'],['single','Один вариант ответа'],['multiple','Несколько вариантов ответа'],['text','Свободный ответ']].forEach(([v,l])=>type.add(new Option(l,v)));type.value=q?.type||'scale';
  const required=document.createElement('label');required.className='custom-question-required';const req=document.createElement('input');req.type='checkbox';req.checked=q?.required!==false;required.append(req,document.createTextNode('Обязательный вопрос'));
  const options=document.createElement('textarea');options.rows=4;options.placeholder='Каждый вариант — с новой строки. Балл после |, например: Часто | 2';options.value=(q?.options||[{label:'Никогда',score:0},{label:'Редко',score:1},{label:'Часто',score:2},{label:'Почти всегда',score:3}]).map(o=>o.label+(o.score===undefined?'':' | '+o.score)).join('\n');
  const max=document.createElement('input');max.type='number';max.min='1';max.max='5000';max.value=String(q?.max_length||1000);
  const questionWrap=document.createElement('label');questionWrap.className='custom-question-field custom-question-field--wide';questionWrap.append(document.createTextNode('Текст вопроса'),text);
  const typeWrap=document.createElement('label');typeWrap.className='custom-question-field';typeWrap.append(document.createTextNode('Формат ответа'),type);
  const optionWrap=document.createElement('label');optionWrap.className='custom-question-field custom-question-field--wide';optionWrap.append(document.createTextNode('Варианты ответа'),options);
  const maxWrap=document.createElement('label');maxWrap.className='custom-question-field';maxWrap.append(document.createTextNode('Максимальная длина ответа'),max);
  const fields=document.createElement('div');fields.className='custom-question-fields';fields.append(questionWrap,typeWrap,required,optionWrap,maxWrap);
  type.addEventListener('change',()=>{optionWrap.hidden=type.value==='text';maxWrap.hidden=type.value!=='text';});
  card.append(top,fields);root.append(card);type.dispatchEvent(new Event('change'));
 }
 function collectQuestions(){
  return Array.from(byId('customMethodQuestions').children).map((card,i)=>{
   const els=card.querySelectorAll('textarea,select,input');const text=els[0].value.trim(),type=els[1].value,required=els[2].checked;
   const q={text,type,required};
   if(type==='text')q.max_length=Number(els[4].value)||1000;
   else{q.options=els[3].value.split(/\r?\n/).map((line,j)=>line.trim()).filter(Boolean).map((line,j)=>{const parts=line.split('|');const label=parts[0].trim(),score=parts.length>1?parts.slice(1).join('|').trim():'';return {value:'v'+(j+1),label,...(score!==''&&Number.isFinite(Number(score))?{score:Number(score)}:{})};});}
   if(!text)throw Error('Заполните текст вопроса №'+(i+1)+'.');if(type!=='text'&&q.options.length<2)throw Error('В вопросе №'+(i+1)+' должно быть минимум два варианта ответа.');return q;
  });
 }
 function open(){overlay.hidden=false;document.body.style.overflow='hidden';window.scrollTo(0,0);if(!byId('customMethodQuestions').children.length)addQuestion();requestAnimationFrame(()=>byId('customMethodTitle').focus());}
 function close(){overlay.hidden=true;document.body.style.overflow='';}
 byId('customMethodClose').addEventListener('click',close);byId('customMethodCancel').addEventListener('click',close);
 byId('customMethodGroup').addEventListener('change',renderFolders);
 byId('customMethodAddQuestion').addEventListener('click',()=>addQuestion());
 byId('customMethodCreateFolder').addEventListener('click',async()=>{
  const title=prompt('Название новой папки:');if(!title?.trim())return;
  const parentId=byId('customMethodFolder').value||null;
  try{const result=await apiRequest('api/method-custom-admin.php',{method:'POST',body:JSON.stringify({action:'create_folder',title:title.trim(),group_key:byId('customMethodGroup').value,parent_id:parentId})});await loadCatalog();byId('customMethodFolder').value=String(result.folder_id);byId('customMethodStatus').textContent='Папка создана. Можно создать вложенную папку или сохранить методику здесь.';}
  catch(e){byId('customMethodStatus').textContent='Не удалось создать папку. Проверьте права доступа и миграцию.';}
 });
 byId('customMethodSave').addEventListener('click',async()=>{
  const button=byId('customMethodSave');button.disabled=true;byId('customMethodStatus').textContent='Сохраняем методику…';
  try{const folderId=Number(byId('customMethodFolder').value);if(!folderId)throw Error('Выберите папку для методики.');
   const questions=collectQuestions();const title=byId('customMethodTitle').value.trim();if(!title)throw Error('Укажите название методики.');
   const result=await apiRequest('api/method-custom-admin.php',{method:'POST',body:JSON.stringify({action:'create_method',folder_id:folderId,title,description:byId('customMethodDescription').value.trim(),age:byId('customMethodAge').value.trim(),questions})});
   await loadCatalog();close();alert('Методика создана и добавлена в каталог. Теперь она доступна для создания тестирования, QR-кода, PIN-кодов и сбора результатов.');if(typeof openExtraMethodGroup==='function')openExtraMethodGroup(byId('customMethodGroup').value);
  }catch(e){byId('customMethodStatus').textContent=e.message||'Не удалось сохранить методику. Проверьте миграцию и права доступа.';}
  finally{button.disabled=false;}
 });
 const originalRender=renderExtraMethodCategories;
 const originalRenderSubfolders=renderExtraMethodSubcategoryFolders;
 const originalOpenGroup=openExtraMethodGroup;
 const originalCloseGroup=closeExtraMethodGroup;
 renderExtraMethodSubcategoryFolders=function(group){
  const customCategories=(group.categories||[]).filter(x=>String(x.key).startsWith('custom-folder-'));
  group.categories=(group.categories||[]).filter(x=>!String(x.key).startsWith('custom-folder-'));
  originalRenderSubfolders(group);
  group.categories.push(...customCategories);
  const root=byId('methodCategoryItems');
  // Не показываем пользовательскую корневую папку, если она повторяет системный раздел.
  const duplicateRootFolders=folderRows.filter(f=>
   f.group_key===(group.key==='standardized'?'standardized':'author')&&!f.parent_id&&
   String(f.title||'').trim().toLocaleLowerCase('ru-RU')===String(group.title||'').trim().toLocaleLowerCase('ru-RU')
  );
  const categoryCards=Array.from(root.children);
  // «Мир моих учебных интересов» доступен сразу в корне авторских методик.
  let directMethodCards=[];
  if(group.key==='author'){
   renderExtraMethodItems(group,group.items.filter(item=>item[0]==='school_subject_interests'&&psyspaceMethodIsVisible(item[0])));
   directMethodCards=Array.from(root.children);
  }
  root.replaceChildren(...categoryCards,...directMethodCards);
  folderRows.filter(f=>
   f.group_key===(group.key==='standardized'?'standardized':'author')&&!f.parent_id&&
   !duplicateRootFolders.some(duplicate=>Number(duplicate.id)===Number(f.id))
  ).forEach(folder=>{
   const card=document.createElement('button');card.type='button';card.className='class-card method-card method-category-folder';
   const icon=document.createElement('span');icon.className='class-card-icon';icon.textContent='📁';
   const heading=document.createElement('span');heading.className='method-category-heading';const title=document.createElement('strong');title.textContent=folder.title;heading.append(title);
   const desc=document.createElement('span');desc.className='method-category-description';desc.textContent='Вложенные папки и методики';const arrow=document.createElement('span');arrow.className='class-card-arrow';arrow.textContent='↗';
   card.append(icon,heading,desc,arrow);card.addEventListener('click',()=>openCustomFolder(folder.id,true));root.append(card);
  });
 };
 function openCustomFolder(folderId,push=false){
  const folder=folderRows.find(f=>Number(f.id)===Number(folderId));if(!folder)return;
  if(push)customFolderStack.push(Number(folderId));
  const groupKey=folder.group_key==='standardized'?'standardized':'author',group=psyspaceExtraMethodGroups.find(x=>x.key===groupKey);if(!group)return;
  psyspaceSelectedExtraGroup=groupKey;psyspaceSelectedExtraSubcategory='custom-folder-'+folder.id;
  byId('diagnosticsMethodsDropdown').hidden=true;byId('diagnosticsMethodScreen').hidden=true;byId('methodCategoryScreen').hidden=false;byId('methodDetailScreen').hidden=true;
  setMethodBackButton('backOneMethodLevel',true);
  byId('methodCategoryTitle').textContent=folder.title;byId('methodCategoryDescription').textContent='Папка каталога · '+folderPath(folder.id);
  const direct=customRows.filter(m=>Number(m.folder_id)===Number(folder.id));
  const items=direct.map(m=>group.items.find(x=>x[0]===m.method_key)).filter(Boolean);
  renderExtraMethodItems(group,items);
  const root=byId('methodCategoryItems');
  const children=folderRows.filter(f=>Number(f.parent_id)===Number(folder.id));
  children.forEach(child=>{
   const card=document.createElement('button');card.type='button';card.className='class-card method-card method-category-folder';
   const icon=document.createElement('span');icon.className='class-card-icon';icon.textContent='📁';
   const heading=document.createElement('span');heading.className='method-category-heading';const title=document.createElement('strong');title.textContent=child.title;heading.append(title);
   const desc=document.createElement('span');desc.className='method-category-description';desc.textContent='Открыть вложенную папку';const arrow=document.createElement('span');arrow.className='class-card-arrow';arrow.textContent='↗';
   card.append(icon,heading,desc,arrow);card.addEventListener('click',()=>openCustomFolder(child.id,true));root.insertBefore(card,root.firstChild);
  });
  // В корневой папке «Авторские методики» показываем также встроенные тематические подпапки каталога.
  // Они уже описаны в psyspaceExtraMethodGroups и не хранятся в таблице пользовательских папок.
  let builtInCategories=[];
  if(groupKey==='author'&&!folder.parent_id&&folder.title.trim().toLocaleLowerCase('ru-RU')==='авторские методики'){
   builtInCategories=(group.categories||[]).filter(category=>
    group.items.some(item=>category.methodKeys.includes(item[0])&&psyspaceMethodIsVisible(item[0]))
   );
   builtInCategories.forEach(category=>{
    const categoryItems=group.items.filter(item=>category.methodKeys.includes(item[0])&&psyspaceMethodIsVisible(item[0]));
    const card=document.createElement('button');card.type='button';card.className='class-card method-card method-category-folder';
    const icon=document.createElement('span');icon.className='class-card-icon';icon.textContent=category.icon||'📁';
    const heading=document.createElement('span');heading.className='method-category-heading';
    const title=document.createElement('strong');title.textContent=category.title;
    const count=document.createElement('span');count.className='method-category-count';
    const n=categoryItems.length;count.textContent=n+' '+(n===1?'методика':n>=2&&n<=4?'методики':'методик');
    heading.append(title,count);
    const desc=document.createElement('span');desc.className='method-category-description';desc.textContent=category.description||'Тематическая группа методик';
    const arrow=document.createElement('span');arrow.className='class-card-arrow';arrow.textContent='↗';
    card.append(icon,heading,desc,arrow);
    card.addEventListener('click',()=>openExtraMethodSubcategory(groupKey,category.key));
    root.append(card);
   });
  }
  if(!children.length&&!items.length&&!builtInCategories.length){const empty=document.createElement('p');empty.className='data-status';empty.textContent='Папка пока пустая. Добавьте методику или создайте вложенную папку через кнопку «Добавить методику».';root.append(empty);}
  savePsyspaceRoute({page:'diagnostics',view:'method-subcategory',category:groupKey,subcategory:'custom-folder-'+folder.id});
  const crumbs=[{label:'Рабочее пространство',page:'home'},{label:'Психодиагностика',page:'diagnostics',onClick:closeDiagnosticsCatalog},{label:'Каталог методик',onClick:closeExtraMethodGroup},{label:group.title,onClick:closeExtraMethodGroup}];
  folderPath(folder.id).split(' / ').forEach((part,i)=>crumbs.push({label:part}));
  renderBreadcrumb(crumbs);scrollToPageTop();
 }
 window.psyspaceCustomFolderStack=customFolderStack;
 window.psyspaceOpenCustomFolder=openCustomFolder;
 openExtraMethodGroup=function(key){customFolderStack=[];return originalOpenGroup(key);};
 closeExtraMethodGroup=function(){
  if(customFolderStack.length>1){customFolderStack.pop();openCustomFolder(customFolderStack[customFolderStack.length-1],false);return;}
  if(customFolderStack.length===1){customFolderStack=[];return originalCloseGroup();}
  return originalCloseGroup();
 };
 renderExtraMethodCategories=function(){
  originalRender();
  const root=byId('additionalMethodCategories');
  if(!root||!hasPermission('diagnostics.manage'))return;
  const makeCard=(id,icon,title,description,handler)=>{
   const card=document.createElement('button');card.id=id;card.type='button';card.className='class-card method-card method-category-folder';
   card.style.cssText='border:1px dashed #7eaf8c;background:#f5fbf6;cursor:pointer';
   const symbol=document.createElement('span');symbol.className='class-card-icon';symbol.textContent=icon;
   const heading=document.createElement('span');heading.className='method-category-heading';
   const name=document.createElement('strong');name.textContent=title;heading.append(name);
   const note=document.createElement('span');note.className='method-category-description';note.textContent=description;
   card.append(symbol,heading,note);card.addEventListener('click',handler);root.append(card);return card;
  };
  makeCard('addCustomMethodCard','＋','Добавить методику','Создать авторскую или стандартизированную методику и выбрать папку размещения',()=>{
   loadCatalog().then(open).catch(()=>{open();byId('customMethodStatus').textContent='Не удалось загрузить папки. Сначала примените миграцию конструктора.';});
  });
  if(psyspaceCurrentUser?.role!=='admin')return;
  const createCard=makeCard('createSociometryDemoCard','🧪','Создать демонстрационное тестирование','Отдельный вымышленный класс «1 А — демонстрация»: 23 ученика, 21 случайный ответ, 2 без ответов',async()=>{
   if(!confirm('Создать отдельную демонстрационную группу и активное социометрическое тестирование? Все данные будут явно помечены как тестовые.'))return;
   createCard.disabled=true;
   try{
    const result=await apiRequest('api/sociometry-demo-admin.php',{method:'POST',body:JSON.stringify({action:'create'})});
    alert('Демонстрационное тестирование создано.\nУчеников: '+result.students_total+'\nОтветов: '+result.responses_created+'\nБез ответов: '+result.students_without_responses+'\n\nСейчас обновим PsySpace, чтобы новый класс появился в списке.');
    location.reload();
   }catch(error){
    createCard.disabled=false;
    alert(error.message==='demo_already_exists'?'Демонстрационный набор уже существует. Обновите страницу и используйте кнопку удаления.':'Не удалось создать демотестирование. Проверьте права администратора и журнал ошибок PsySpace.');
   }
  });
  apiRequest('api/sociometry-demo-admin.php').then(state=>{
   if(!root.isConnected||!state.exists)return;
   createCard.disabled=true;
   createCard.querySelector('strong').textContent='Демонстрационное тестирование уже создано';
   createCard.querySelector('.method-category-description').textContent='Группа «'+(state.class_name||'1 А — демонстрация')+'» · ответов: '+(state.session?.response_count??0)+' · статус: '+(state.session?.status==='open'?'активно':'завершено');
   makeCard('deleteSociometryDemoCard','🗑️','Удалить демонстрационные данные','Удалить только созданную демогруппу, её 23 вымышленных профиля и тестовые ответы',async()=>{
    if(!confirm('Удалить демонстрационную группу «1 А — демонстрация», тестирование и все связанные ответы? Реальные классы не затрагиваются.'))return;
    const password=prompt('Для удаления введите пароль учётной записи администратора:');
    if(password===null)return;
    try{
     await apiRequest('api/sociometry-demo-admin.php',{method:'POST',body:JSON.stringify({action:'delete',admin_password:password})});
     alert('Демонстрационные данные удалены.');location.reload();
    }catch(error){alert('Не удалось удалить демоданные. Проверьте пароль администратора и целостность демонстрационной группы.');}
   });
  }).catch(error=>console.warn('Не удалось проверить демотестирование:',error));
 };
 loadCatalog().catch(()=>{});


  window.openPsyspaceCalendarConsultationCompletion = async function(item) {
    if (!item || !Number(item.id) || !Number(item.class_id)) {
      throw new Error("Не удалось определить консультацию или её класс.");
    }
    const temporaryFolder = document.createElement("div");
    temporaryFolder.className = "psy-calendar-consultation-modal-host";
    document.body.append(temporaryFolder);
    window.psyspaceCalendarCompletionTarget = Number(item.id);
    try {
      await loadConsultationsWorkspace(
        Number(item.class_id),
        item.class_name || "Выбранный класс",
        temporaryFolder
      );
      const modal = temporaryFolder.querySelector(".consultation-registration-modal");
      if (!modal) throw new Error("Не удалось подготовить форму оформления консультации.");
      modal.dataset.calendarStandalone = "1";
      document.body.append(modal);
      temporaryFolder.remove();
      return true;
    } catch (error) {
      window.psyspaceCalendarCompletionTarget = null;
      temporaryFolder.remove();
      throw error;
    }
  };

  let psyspaceCalendarMonth=new Date(new Date().getFullYear(),new Date().getMonth(),1);
  let psyspaceCalendarSelectedDay=new Date().getFullYear()+"-"+String(new Date().getMonth()+1).padStart(2,"0")+"-"+String(new Date().getDate()).padStart(2,"0");
  let psyspaceCalendarPayload=null;
  function calendarDateKey(value){return value?String(value).replace("T"," ").slice(0,10):"";}
  function calendarDateTimeLabel(value){if(!value)return "Время не указано";const d=new Date(String(value).replace(" ","T"));return Number.isNaN(d.getTime())?String(value):d.toLocaleTimeString("ru-RU",{hour:"2-digit",minute:"2-digit"});}
  function calendarFullDateLabel(value){const d=new Date(value+"T12:00:00");return Number.isNaN(d.getTime())?value:d.toLocaleDateString("ru-RU",{weekday:"long",day:"numeric",month:"long",year:"numeric"});}
  function monthKeyForDay(month,day){return month.getFullYear()+"-"+String(month.getMonth()+1).padStart(2,"0")+"-"+String(day).padStart(2,"0");}
  let psyspaceCalendarLoadSequence=0;
  async function loadPsyspaceCalendar(){
    const grid=byId("psyCalendarGrid");if(!grid)return;
    const requestId=++psyspaceCalendarLoadSequence;
    const monthKey=psyspaceCalendarMonth.getFullYear()+"-"+String(psyspaceCalendarMonth.getMonth()+1).padStart(2,"0");
    byId("psyCalendarMonthTitle").textContent=psyspaceCalendarMonth.toLocaleDateString("ru-RU",{month:"long",year:"numeric"});
    grid.replaceChildren(consultationElement("p","data-status","Загружаем календарь…"));
    byId("psyCalendarStatus").textContent="Загружаем записи календаря…";
    for(let attempt=0;attempt<2;attempt++){
      const controller=new AbortController();
      const timeout=setTimeout(()=>controller.abort(),12000);
      try{
        const payload=await apiRequest("api/calendar.php?month="+encodeURIComponent(monthKey),{signal:controller.signal});
        clearTimeout(timeout);
        if(requestId!==psyspaceCalendarLoadSequence)return;
        psyspaceCalendarPayload=payload;
        renderPsyspaceCalendar();
        return;
      }catch(error){
        clearTimeout(timeout);
        if(requestId!==psyspaceCalendarLoadSequence)return;
        if(attempt===0){
          byId("psyCalendarStatus").textContent="Сервер отвечает дольше обычного. Повторяем загрузку календаря…";
          await new Promise(resolve=>setTimeout(resolve,700));
          continue;
        }
        const reason=error?.name==="AbortError"?"сервер не ответил за 12 секунд":(error?.message||"неизвестная ошибка");
        grid.replaceChildren(consultationElement("p","data-status","Не удалось загрузить календарь. "+reason+". Попробуйте нажать «Сегодня» или повторить вход позже."));
        byId("psyCalendarStatus").textContent="Ошибка загрузки календаря: "+reason+".";
        return;
      }
    }
  }
  // Календарь объявлен внутри отдельного IIFE. Экспортируем загрузчик для основного сценария авторизации и реестра расширений.
  window.loadPsyspaceCalendar = loadPsyspaceCalendar;

  let psyspaceCalendarEventOverlay=null;
  function closePsyspaceCalendarEventCard(){
    if(!psyspaceCalendarEventOverlay)return;
    const overlay=psyspaceCalendarEventOverlay;
    psyspaceCalendarEventOverlay=null;
    document.removeEventListener("keydown",overlay._escapeHandler);
    document.body.style.overflow=overlay._previousOverflow||"";
    overlay.remove();
  }
  function openPsyspaceCalendarEventCard(event, options={}){
    closePsyspaceCalendarEventCard();
    const isConsultation=options.type==="consultation";
    const isCompleted=isConsultation?event.status==="completed":Number(event.is_completed)===1;
    const isAdmin=psyspaceCurrentUser?.role==="admin";
    const canManage=isConsultation?isAdmin:(isAdmin||Number(event.owner_id)===Number(psyspaceCurrentUser?.id)||(psyspaceCurrentUser?.role==="psychologist"&&event.visibility!=="private"));
    const canComplete=!isConsultation&&Number(event.can_complete)===1&&!isCompleted;
    const visibilityLabels={private:"Личная запись",shared:"Для всех пользователей",psychologists:"Только для психологов",classes:"Для психологов и выбранных классов"};
    const overlay=document.createElement("div");
    overlay.className="psy-calendar-event-overlay";
    overlay.innerHTML='<section class="psy-calendar-event-dialog" role="dialog" aria-modal="true" aria-labelledby="psyCalendarEventTitle"><div class="psy-calendar-event-top"><span class="psy-calendar-event-kicker">'+(isConsultation?'КОНСУЛЬТАЦИЯ · КАЛЕНДАРЬ':'СОБЫТИЕ · КАЛЕНДАРЬ')+'</span><button type="button" class="psy-calendar-event-close" aria-label="Закрыть окно">×</button></div><div class="psy-calendar-event-mark" aria-hidden="true">▦</div><h2 id="psyCalendarEventTitle"></h2><div class="psy-calendar-event-date"></div><div class="psy-calendar-event-badges"></div><div class="psy-calendar-event-details"></div><div class="psy-calendar-event-message" role="status" aria-live="polite"></div><div class="psy-calendar-event-actions"></div></section>';
    const dialog=overlay.querySelector(".psy-calendar-event-dialog");
    const title=overlay.querySelector("h2");
    title.textContent=isConsultation?(event.participant_label||"Консультация"):(event.title||"Мероприятие");
    const date=overlay.querySelector(".psy-calendar-event-date");
    const dateValue=isConsultation?(event.consultation_date||event.desired_datetime):event.start_at;
    const dateKey=calendarDateKey(dateValue);
    const startTime=isConsultation?calendarDateTimeLabel(dateValue):(Number(event.all_day)===1?"Весь день":calendarDateTimeLabel(event.start_at));
    const endTime=!isConsultation&&event.end_at?calendarDateTimeLabel(event.end_at):"";
    date.textContent=calendarFullDateLabel(dateKey)+(isConsultation?" · "+startTime:(Number(event.all_day)===1?" · Весь день":" · "+startTime+(endTime?" — "+endTime:"")));
    const badges=overlay.querySelector(".psy-calendar-event-badges");
    const visibility=document.createElement("span");
    visibility.className="psy-calendar-event-badge";
    visibility.textContent=isConsultation?"Индивидуальная консультация":(visibilityLabels[event.visibility]||"Запись календаря");
    badges.append(visibility);
    if(isCompleted){
      const completed=document.createElement("span");
      completed.className="psy-calendar-event-badge is-completed";
      completed.textContent="✓ Завершено";
      badges.append(completed);
    }else{
      const planned=document.createElement("span");
      planned.className="psy-calendar-event-badge is-planned";
      planned.textContent=isConsultation?(event.status==="pending"?"Ожидает подтверждения":event.status==="scheduled"?"Назначена":event.status==="cancelled"?"Отменена":"Консультация"):"Запланировано";
      badges.append(planned);
    }
    const details=overlay.querySelector(".psy-calendar-event-details");
    const addDetail=(label,value)=>{
      if(value===undefined||value===null||String(value).trim()==="")return;
      const row=document.createElement("div");
      row.className="psy-calendar-event-detail";
      const caption=document.createElement("span");
      caption.textContent=label;
      const valueNode=document.createElement("strong");
      valueNode.textContent=String(value);
      row.append(caption,valueNode);
      details.append(row);
    };
    if(isConsultation){
      addDetail("Участник",event.participant_label||"Не указан");
      addDetail("Психолог",event.provider_name||"Не назначен");
      addDetail("Класс",event.class_name||"");
      addDetail("Формат",event.consultation_mode==="online"?"Онлайн через MAX":"Очная");
      if(event.consultation_mode==="online"&&event.meeting_url){
        const join=document.createElement("a");join.className="consultation-record-protocol";
        join.href=event.meeting_url;join.target="_blank";join.rel="noopener noreferrer";
        join.textContent="Подключиться к комнате MAX";details.append(join);
      }
    }else addDetail("Организатор",event.owner_name||"Не указан");
    const classNames=Array.isArray(event.class_names)&&event.class_names.length?event.class_names:(event.class_ids||[]).map(id=>(psyspaceCalendarPayload?.classes||[]).find(item=>Number(item.id)===Number(id))?.name).filter(Boolean);
    if(event.visibility==="classes")addDetail("Классы",classNames.join(", ")||"Не указаны");
    if(event.details){
      const description=document.createElement("div");
      description.className="psy-calendar-event-description";
      const label=document.createElement("span");
      label.textContent="Описание";
      const text=document.createElement("p");
      text.textContent=event.details;
      description.append(label,text);
      details.append(description);
    }
    const actions=overlay.querySelector(".psy-calendar-event-actions");
    const makeAction=(label,kind,handler)=>{
      const button=document.createElement("button");
      button.type="button";
      button.className="psy-calendar-event-action "+kind;
      button.textContent=label;
      button.addEventListener("click",()=>handler(button));
      actions.append(button);
      return button;
    };
    if(canManage){
      if(!isConsultation){
        makeAction("Изменить","is-primary",()=>{
          closePsyspaceCalendarEventCard();
          openPsyspaceCalendarEditor(event);
        });
      }
      makeAction("Удалить","is-danger",async button=>{
        const recordTitle=isConsultation?(event.participant_label||"консультацию"):(event.title||"Без названия");
        const recordType=isConsultation?"консультацию":"мероприятие";
        if(!window.confirm("Удалить "+recordType+" «"+recordTitle+"»? Это действие нельзя отменить."))return;
        button.disabled=true;
        button.textContent="Удаляем…";
        try{
          if(isConsultation){
            const formData=new FormData();
            formData.append("action","delete");
            formData.append("id",String(event.id));
            await consultationPost(formData);
          }else{
            await apiRequest("api/calendar.php",{method:"POST",body:JSON.stringify({action:"delete",id:Number(event.id)})});
          }
          closePsyspaceCalendarEventCard();
          await loadPsyspaceCalendar();
        }catch(error){
          button.disabled=false;
          button.textContent="Удалить";
          overlay.querySelector(".psy-calendar-event-message").textContent="Не удалось удалить "+recordType+". "+(error.message||"Повторите попытку.");
        }
      });
    }
    if(canComplete){
      makeAction("Отметить завершённым","is-secondary",async button=>{
        button.disabled=true;
        try{
          await apiRequest("api/calendar.php",{method:"POST",body:JSON.stringify({action:"complete",id:Number(event.id)})});
          closePsyspaceCalendarEventCard();
          await loadPsyspaceCalendar();
        }catch(error){
          button.disabled=false;
          overlay.querySelector(".psy-calendar-event-message").textContent=error.message==="event_already_completed"?"Это мероприятие уже завершено.":"Не удалось изменить статус мероприятия.";
        }
      });
    }
    overlay._previousOverflow=document.body.style.overflow;
    overlay._escapeHandler=e=>{if(e.key==="Escape")closePsyspaceCalendarEventCard();};
    overlay.addEventListener("click",e=>{if(e.target===overlay)closePsyspaceCalendarEventCard();});
    overlay.querySelector(".psy-calendar-event-close").addEventListener("click",closePsyspaceCalendarEventCard);
    document.addEventListener("keydown",overlay._escapeHandler);
    document.body.style.overflow="hidden";
    document.body.append(overlay);
    psyspaceCalendarEventOverlay=overlay;
    overlay.querySelector(".psy-calendar-event-close").focus();
  }
  (function installPsyspaceCalendarEventModalStyles(){
    if(document.getElementById("psyCalendarEventModalStyles"))return;
    const style=document.createElement("style");
    style.id="psyCalendarEventModalStyles";
    style.textContent=`
      .psy-calendar-item.is-clickable{cursor:pointer;transition:transform .16s ease,box-shadow .16s ease,border-color .16s ease}
      .psy-calendar-item.is-clickable:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(35,75,48,.10);border-color:#b9d5c0}
      .psy-calendar-item.is-clickable:focus-visible{outline:3px solid rgba(63,137,84,.35);outline-offset:3px}
      .psy-calendar-event-overlay{position:fixed;inset:0;z-index:10050;display:flex;align-items:center;justify-content:center;padding:18px;background:rgba(17,31,23,.56);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);animation:psyCalendarEventFade .18s ease}
      .psy-calendar-event-dialog{position:relative;width:min(100%,590px);max-height:min(88dvh,820px);overflow:auto;padding:28px;border:1px solid rgba(255,255,255,.8);border-radius:25px;background:linear-gradient(150deg,#fff 0%,#f8fcf8 100%);box-shadow:0 28px 90px rgba(8,28,15,.28);animation:psyCalendarEventRise .22s ease}
      .psy-calendar-event-top{display:flex;align-items:center;justify-content:space-between;gap:12px}
      .psy-calendar-event-kicker{color:#72927b;font-size:10px;font-weight:900;letter-spacing:.16em}
      .psy-calendar-event-close{display:grid;place-items:center;width:38px;height:38px;border:1px solid #e1ebe3;border-radius:12px;background:#f7fbf7;color:#486653;font-size:25px;line-height:1;cursor:pointer}
      .psy-calendar-event-mark{display:grid;place-items:center;width:52px;height:52px;margin:18px 0 13px;border-radius:17px;background:linear-gradient(145deg,#e8f5eb,#d6ebdc);color:#32764a;font-size:25px;box-shadow:inset 0 0 0 1px #cfe5d4}
      .psy-calendar-event-dialog h2{margin:0;color:#234b35;font-size:clamp(21px,4vw,28px);line-height:1.25;letter-spacing:-.5px;overflow-wrap:anywhere}
      .psy-calendar-event-date{margin-top:9px;color:#5f7565;font-size:14px;font-weight:700;line-height:1.5}
      .psy-calendar-event-badges{display:flex;flex-wrap:wrap;gap:8px;margin-top:16px}
      .psy-calendar-event-badge{display:inline-flex;align-items:center;padding:7px 11px;border:1px solid #dce9df;border-radius:999px;background:#f0f6f1;color:#526b58;font-size:11px;font-weight:800}
      .psy-calendar-event-badge.is-planned{border-color:#f0dfbb;background:#fff8e9;color:#956b2c}
      .psy-calendar-event-badge.is-completed{border-color:#cce4d1;background:#eaf6ed;color:#2e7545}
      .psy-calendar-event-details{display:grid;gap:10px;margin-top:20px}
      .psy-calendar-event-detail,.psy-calendar-event-description{padding:13px 15px;border:1px solid #e4eee6;border-radius:13px;background:rgba(255,255,255,.78)}
      .psy-calendar-event-detail span,.psy-calendar-event-description>span{display:block;margin-bottom:5px;color:#829287;font-size:10px;font-weight:850;letter-spacing:.06em;text-transform:uppercase}
      .psy-calendar-event-detail strong{display:block;color:#344f3c;font-size:13px;line-height:1.5;overflow-wrap:anywhere}
      .psy-calendar-event-description p{margin:0;color:#52665a;font-size:13px;line-height:1.65;white-space:pre-wrap;overflow-wrap:anywhere}
      .psy-calendar-event-actions{display:flex;flex-wrap:wrap;gap:9px;margin-top:22px}
      .psy-calendar-event-action{min-height:43px;padding:0 17px;border:1px solid #dce8df;border-radius:12px;background:#fff;color:#47614e;font-size:12px;font-weight:800;cursor:pointer;transition:transform .15s ease,box-shadow .15s ease}
      .psy-calendar-event-action:hover{transform:translateY(-1px);box-shadow:0 5px 13px rgba(33,75,45,.09)}
      .psy-calendar-event-action:disabled{opacity:.55;cursor:wait}
      .psy-calendar-event-action.is-primary{border-color:#2f7748;background:linear-gradient(135deg,#398b55,#286c40);color:#fff}
      .psy-calendar-event-action.is-danger{border-color:#f0d5d2;background:#fff5f4;color:#a7463e}
      .psy-calendar-event-action.is-secondary{background:#f3f8f4}
      .psy-calendar-event-readonly{margin:0;color:#78887c;font-size:12px}
      .psy-calendar-event-message{margin-top:10px;color:#a7463e;font-size:12px;line-height:1.5}
      @keyframes psyCalendarEventFade{from{opacity:0}to{opacity:1}}
      @keyframes psyCalendarEventRise{from{opacity:0;transform:translateY(12px) scale(.985)}to{opacity:1;transform:translateY(0) scale(1)}}
      @media(max-width:600px){.psy-calendar-event-overlay{align-items:flex-end;padding:0}.psy-calendar-event-dialog{width:100%;max-height:90dvh;padding:22px 18px calc(22px + env(safe-area-inset-bottom));border-radius:24px 24px 0 0}.psy-calendar-event-actions{display:grid;grid-template-columns:1fr}.psy-calendar-event-action{width:100%}}
      @media(prefers-reduced-motion:reduce){.psy-calendar-event-overlay,.psy-calendar-event-dialog{animation:none}.psy-calendar-item.is-clickable{transition:none}}
    `;
    document.head.append(style);
  })();

  function renderPsyspaceCalendar(){
    if(!psyspaceCalendarPayload)return;const grid=byId("psyCalendarGrid");grid.replaceChildren();
    byId("psyCalendarMonthTitle").textContent=psyspaceCalendarMonth.toLocaleDateString("ru-RU",{month:"long",year:"numeric"});
    const first=new Date(psyspaceCalendarMonth.getFullYear(),psyspaceCalendarMonth.getMonth(),1),offset=(first.getDay()+6)%7;
    const days=new Date(psyspaceCalendarMonth.getFullYear(),psyspaceCalendarMonth.getMonth()+1,0).getDate();
    const now=new Date(),today=now.getFullYear()+"-"+String(now.getMonth()+1).padStart(2,"0")+"-"+String(now.getDate()).padStart(2,"0");
    const events=psyspaceCalendarPayload.events||[],consultations=psyspaceCalendarPayload.consultations||[],availability=psyspaceCalendarPayload.availability||{};
    for(let i=0;i<offset;i++){const blank=document.createElement("div");blank.className="psy-calendar-day";blank.style.visibility="hidden";grid.append(blank);}
    for(let day=1;day<=days;day++){
      const key=monthKeyForDay(psyspaceCalendarMonth,day),dayEvents=events.filter(x=>calendarDateKey(x.start_at)===key),dayConsultations=consultations.filter(x=>calendarDateKey(x.consultation_date||x.desired_datetime)===key),count=Number(availability[key]||0);
      const button=document.createElement("button");button.type="button";button.className="psy-calendar-day";
      if(key<today)button.classList.add("is-past");if(dayEvents.length+dayConsultations.length>0)button.classList.add("has-events");if(key===today)button.classList.add("is-today");if(key===psyspaceCalendarSelectedDay)button.classList.add("is-selected");if(count>=2)button.classList.add("is-full");
      const dots=consultationElement("span","psy-calendar-day-dots");
      dayEvents.forEach(event=>{const dot=document.createElement("i");if(Number(event.is_completed)===1)dot.className="completed";else if(event.visibility==="private")dot.className="private";dots.append(dot);});
      dayConsultations.forEach(item=>{const dot=document.createElement("i");dot.className=item.status==="completed"?"completed":"consult";dots.append(dot);});
      button.append(consultationElement("span","psy-calendar-day-number",String(day)),dots,consultationElement("span","psy-calendar-day-count",dayEvents.length+dayConsultations.length?String(dayEvents.length+dayConsultations.length)+" записей":(count>=2?"Запись закрыта":"")));
      button.addEventListener("click",()=>{psyspaceCalendarSelectedDay=key;renderPsyspaceCalendar();});grid.append(button);
    }
    renderPsyspaceCalendarDay();
  }
  function renderPsyspaceCalendarDay(){
    const target=byId("psyCalendarDayItems");target.replaceChildren();byId("psyCalendarSelectedTitle").textContent=calendarFullDateLabel(psyspaceCalendarSelectedDay);
    const events=(psyspaceCalendarPayload?.events||[]).filter(x=>calendarDateKey(x.start_at)===psyspaceCalendarSelectedDay);
    const consultations=(psyspaceCalendarPayload?.consultations||[]).filter(x=>calendarDateKey(x.consultation_date||x.desired_datetime)===psyspaceCalendarSelectedDay);
    if(!events.length&&!consultations.length)target.append(consultationElement("p","data-status","На этот день записей нет."));
    events.forEach(event=>{
      const isCompleted=Number(event.is_completed)===1;
      const isTestingRequest=String(event.title||"").startsWith("Тестирование для");
      const card=consultationElement("article","psy-calendar-item"+(event.visibility==="private"?" is-private":"")+(isCompleted?" is-completed":"")+(isTestingRequest?" is-testing-request":""));
      card.dataset.eventId=String(event.id);
      const visibilityLabel=event.visibility==="shared"?"Для всех пользователей":event.visibility==="psychologists"?"Только психологам":event.visibility==="classes"?"Психологам и выбранным классам":"Личная запись";
      const classNames=Array.isArray(event.class_names)&&event.class_names.length?event.class_names:(event.class_ids||[]).map(id=>(psyspaceCalendarPayload?.classes||[]).find(item=>Number(item.id)===Number(id))?.name).filter(Boolean);
      const audienceLabel=event.visibility==="classes"&&classNames.length?" · "+classNames.join(", "):"";
      const titleNode=consultationElement("strong","",event.title);
      if(isTestingRequest)titleNode.prepend(consultationElement("span","psy-calendar-testing-mark","🧠"));
      card.append(titleNode,consultationElement("small","",visibilityLabel+audienceLabel+(event.all_day?" · весь день":" · "+calendarDateTimeLabel(event.start_at))+(event.owner_name?" · "+event.owner_name:"")));
      if(isCompleted)card.append(consultationElement("span","psy-calendar-completion-badge","Завершено"));
      if(event.details)card.append(consultationElement("p","",event.details));
      const canManageEvent=psyspaceCurrentUser?.role==="admin"||Number(event.owner_id)===Number(psyspaceCurrentUser?.id)||(psyspaceCurrentUser?.role==="psychologist"&&event.visibility!=="private");
      const canCompleteEvent=Number(event.can_complete)===1&&!isCompleted;
      card.tabIndex=0;
      card.setAttribute("role","button");
      card.setAttribute("aria-label","Открыть карточку мероприятия: "+String(event.title||"Запись календаря"));
      card.classList.add("is-clickable");
      card.addEventListener("keydown",e=>{
        if(e.target!==card)return;
        if(e.key==="Enter"||e.key===" "){e.preventDefault();openPsyspaceCalendarEventCard(event);}
      });
      target.append(card);
    });
    consultations.forEach(item=>{
      const dateValue=item.consultation_date||item.desired_datetime,status=item.status==="pending"?"Ожидает подтверждения":item.status==="scheduled"?"Назначена":item.status==="completed"?"Проведена":"Отменена";
      const isConsultationCompleted=item.status==="completed";
      const card=consultationElement("article","psy-calendar-item is-consult"+(isConsultationCompleted?" is-completed":""));
      card.dataset.consultationId=String(item.id);
      card.append(consultationElement("strong","",item.participant_label||"Консультация"),consultationElement("small","",calendarDateTimeLabel(dateValue)+" · "+status+" · "+(item.provider_name||"Психолог не назначен")+(item.class_name?" · "+item.class_name:"")));
      if(item.consultation_mode==="online")card.append(consultationElement("span","consultation-status consultation-online-status","Онлайн · MAX"));
      if(isConsultationCompleted)card.append(consultationElement("span","psy-calendar-completion-badge","Консультация проведена"));
      if(item.consultation_mode==="online"&&item.meeting_url)card.append(consultationButton("Подключиться к MAX",()=>window.open(item.meeting_url,"_blank","noopener,noreferrer"),true));
      card.tabIndex=0;
      card.setAttribute("role","button");
      card.setAttribute("aria-label","Открыть карточку консультации: "+String(item.participant_label||"Консультация"));
      card.classList.add("is-clickable");
      card.addEventListener("keydown",e=>{if(e.target===card&&(e.key==="Enter"||e.key===" ")){e.preventDefault();openPsyspaceCalendarEventCard(item,{type:"consultation"});}});
      if(["admin","psychologist"].includes(psyspaceCurrentUser?.role)&&["pending","scheduled"].includes(item.status)){
        const actions=consultationElement("div","psy-calendar-item-actions");
        actions.append(consultationButton("Оформить проведённой",async()=>{
          try{
            await window.openPsyspaceCalendarConsultationCompletion(item);
          }catch(error){
            alert("Не удалось открыть форму оформления консультации: "+error.message);
          }
        }));
        actions.append(consultationButton("Перенести",async()=>{
          const current=String(item.desired_datetime||item.consultation_date||"").replace(" ","T").slice(0,16),next=prompt("Новая дата и время (ГГГГ-ММ-ДД ЧЧ:ММ):",current);if(!next)return;
          const fd=new FormData();fd.append("action","move");fd.append("id",String(item.id));fd.append("desired_datetime",next.replace(" ","T"));
          try{await consultationPost(fd);await loadPsyspaceCalendar();}catch(error){alert(error.message==="day_full"?"На выбранный день уже записаны два человека. Выберите другую дату.":"Не удалось перенести консультацию: "+error.message);}
        },true));card.append(actions);
      }
      target.append(card);
    });
    if(!target._psyCalendarCardClickBound){
      target._psyCalendarCardClickBound=true;
      target.addEventListener("click",e=>{
        if(e.target.closest("button"))return;
        const card=e.target.closest(".psy-calendar-item");
        if(!card||!target.contains(card))return;
        if(card.dataset.eventId){
          const event=(psyspaceCalendarPayload?.events||[]).find(item=>String(item.id)===card.dataset.eventId);
          if(event)openPsyspaceCalendarEventCard(event);
        }else if(card.dataset.consultationId){
          const item=(psyspaceCalendarPayload?.consultations||[]).find(item=>String(item.id)===card.dataset.consultationId);
          if(item)openPsyspaceCalendarEventCard(item,{type:"consultation"});
        }
      });
    }
    byId("psyCalendarStatus").textContent="Записей на консультацию: "+Number(psyspaceCalendarPayload?.availability?.[psyspaceCalendarSelectedDay]||0)+" из 2. Лимит общий для всех психологов.";
  }
  // Открытие календаря из уведомления: сразу выбираем месяц и конкретный день,
  // затем прокручиваем к карточке мероприятия, если она ещё существует и доступна пользователю.
  window.openPsyspaceCalendarNotification = async function(date, eventId){
    if(typeof date!=="string"||!/^\d{4}-\d{2}-\d{2}$/.test(date))return;
    const parts=date.split("-").map(Number);
    const targetDate=new Date(parts[0],parts[1]-1,parts[2]);
    if(targetDate.getFullYear()!==parts[0]||targetDate.getMonth()!==parts[1]-1||targetDate.getDate()!==parts[2])return;
    psyspaceCalendarMonth=new Date(parts[0],parts[1]-1,1);
    psyspaceCalendarSelectedDay=date;
    await loadPsyspaceCalendar();
    renderPsyspaceCalendar();
    const target=eventId?document.querySelector('.psy-calendar-item[data-event-id="'+String(Number(eventId))+'"],.psy-calendar-item[data-consultation-id="'+String(Number(eventId))+'"]'):null;
    if(target){
      target.style.outline="2px solid #3b8b5b";
      target.style.boxShadow="0 0 0 4px rgba(59,139,91,.13)";
      target.scrollIntoView({behavior:"smooth",block:"center"});
      target.setAttribute("tabindex","-1");
      target.focus({preventScroll:true});
    }else{
      byId("psyCalendarSelectedTitle")?.scrollIntoView({behavior:"smooth",block:"start"});
    }
  };

  function openPsyspaceCalendarEditor(event=null){
    const editor=byId("psyCalendarEditor");
    editor.hidden=false;editor.replaceChildren();
    const staff=["admin","psychologist"].includes(psyspaceCurrentUser?.role);
    const form=document.createElement("form");form.className="psy-calendar-editor-grid";
    const field=(label,control,wide=false)=>{
      const wrap=document.createElement("label");
      if(wide)wrap.className="wide";
      wrap.append(document.createTextNode(label),control);
      return wrap;
    };
    const heading=consultationElement("h4","",event?"Редактировать запись":"Новая запись в календаре");
    const id=document.createElement("input");id.type="hidden";id.name="id";id.value=event?String(event.id):"";
    const type=document.createElement("select");
    type.add(new Option("Обычная запись","event"));
    if(staff&&!event){
      type.add(new Option("Запланировать консультацию","consultation"));
      type.add(new Option("Информационное тестирование","testing"));
    }
    const typeField=field("Тип записи",type,true);
    if(event)type.disabled=true;

    const title=document.createElement("input");title.name="title";title.maxLength=190;title.required=true;
    title.placeholder="Например: Подготовка к родительскому собранию";title.value=event?.title||"";
    const date=document.createElement("input");date.type="date";date.required=true;
    date.value=event?calendarDateKey(event.start_at):psyspaceCalendarSelectedDay;
    const startTime=document.createElement("input");startTime.type="time";
    startTime.value=event?calendarDateTimeLabel(event.start_at):"09:00";
    const endTime=document.createElement("input");endTime.type="time";
    endTime.value=event?.end_at?calendarDateTimeLabel(event.end_at):"";

    const visibility=document.createElement("select");
    visibility.add(new Option("Личная запись — только автору","private"));
    if(staff){
      visibility.add(new Option("Для всех пользователей календаря","shared"));
      visibility.add(new Option("Только для психологов","psychologists"));
      visibility.add(new Option("Для психологов и классных руководителей выбранных классов","classes"));
    }
    visibility.value=event?.visibility||"private";
    const classPicker=document.createElement("div");classPicker.className="psy-calendar-class-picker";
    const availableClasses=psyspaceCalendarPayload?.classes||[];
    const selectedClassIds=new Set((event?.class_ids||[]).map(Number));
    availableClasses.forEach(item=>{
      const label=document.createElement("label"),check=document.createElement("input");
      check.type="checkbox";check.value=String(item.id);check.checked=selectedClassIds.has(Number(item.id));
      label.append(check,document.createTextNode(item.name));classPicker.append(label);
    });
    if(!availableClasses.length)classPicker.append(consultationElement("p","psy-calendar-class-hint","Список активных классов не загружен. Обновите календарь и попробуйте снова."));
    const classField=field("Классные руководители каких классов получат доступ",classPicker,true);
    const visibilityHint=consultationElement("p","psy-calendar-visibility-hint");
    const updateClassField=()=>{
      classField.style.display=visibility.value==="classes"?"grid":"none";
      visibilityHint.textContent=visibility.value==="shared"?"Запись видна всем пользователям календаря."
        :visibility.value==="psychologists"?"Запись видна всем психологам и администратору."
        :visibility.value==="classes"?"Все психологи и администратор видят запись. Классные руководители — только если им назначен один из выбранных классов."
        :"Личная запись видна только её автору.";
    };
    updateClassField();visibility.addEventListener("change",updateClassField);
    const details=document.createElement("textarea");details.maxLength=4000;
    details.placeholder="Описание или заметка (необязательно)";details.value=event?.details||"";
    const allDay=document.createElement("input");allDay.type="checkbox";allDay.checked=!!Number(event?.all_day||0);
    const allDayLabel=document.createElement("label");allDayLabel.style.display="flex";allDayLabel.style.alignItems="center";allDayLabel.style.gap="8px";
    allDayLabel.append(allDay,document.createTextNode("На весь день"));

    // Поля консультации: запись сохраняется в consultations, а не дублируется в calendar_events.
    const consultationBox=document.createElement("div");consultationBox.className="wide psy-calendar-special-fields";
    const consultationClass=document.createElement("select");
    consultationClass.add(new Option("Выберите класс",""));
    availableClasses.forEach(item=>consultationClass.add(new Option(item.name,String(item.id))));
    const participantType=document.createElement("select");
    participantType.add(new Option("Учащийся","student"));
    participantType.add(new Option("Родитель учащегося","parent"));
    participantType.add(new Option("Классный руководитель","teacher"));
    const student=document.createElement("select");student.add(new Option("Сначала выберите класс",""));
    const relation=document.createElement("select");
    [["","Не указывать"],["Мать","Мать"],["Отец","Отец"],["Бабушка","Бабушка"],["Дедушка","Дедушка"],["Опекун","Опекун"],["Другой родственник","Другой родственник"]]
      .forEach(([v,l])=>relation.add(new Option(l,v)));
    const teacherName=document.createElement("input");teacherName.placeholder="ФИО классного руководителя";teacherName.maxLength=190;
    const provider=document.createElement("select");provider.add(new Option("Выберите психолога",""));
    const request=document.createElement("textarea");request.maxLength=12000;request.required=true;
    request.placeholder="Тема / запрос консультации";
    const consultationFields=[
      field("Класс",consultationClass),field("Участник",participantType),
      field("Учащийся (обязательно для ученика или родителя)",student),
      field("Кто придёт от семьи (необязательно)",relation),
      field("ФИО классного руководителя",teacherName),
      field("Психолог",provider),field("Тема / запрос",request,true)
    ];
    consultationFields.forEach(x=>consultationBox.append(x));
    const updateParticipant=()=>{
      const t=participantType.value;
      consultationFields[2].hidden=!(t==="student"||t==="parent");
      consultationFields[3].hidden=t!=="parent";
      consultationFields[4].hidden=t!=="teacher";
      student.required=type.value==="consultation"&&(t==="student"||t==="parent");
      relation.value=t==="parent"?relation.value:"";
      teacherName.required=type.value==="consultation"&&t==="teacher";
    };
    participantType.addEventListener("change",updateParticipant);updateParticipant();
    consultationClass.addEventListener("change",async()=>{
      student.replaceChildren(new Option("Загрузка учащихся…",""));
      provider.replaceChildren(new Option("Загрузка психологов…",""));
      const classId=consultationClass.value;
      if(!classId){student.replaceChildren(new Option("Сначала выберите класс",""));provider.replaceChildren(new Option("Выберите психолог",""));return;}
      const [studentsData,consultationData]=await Promise.all([
        apiRequest("api/students-list.php?class_id="+encodeURIComponent(classId)).catch(()=>({students:[]})),
        apiRequest("api/consultations.php?class_id="+encodeURIComponent(classId)).catch(()=>({providers:[]}))
      ]);
      student.replaceChildren(new Option("Выберите учащегося",""));
      (studentsData.students||[]).forEach(x=>student.add(new Option(x.display_name,String(x.id))));
      provider.replaceChildren(new Option("Выберите психолог",""));
      (consultationData.providers||[]).forEach(x=>provider.add(new Option(x.full_name,String(x.id))));
      if(psyspaceCurrentUser?.role==="psychologist")provider.value=String(psyspaceCurrentUser.id);
    });

    // Информационное тестирование: только объявление выбранным классам, без запуска методики.
    const testingBox=document.createElement("div");testingBox.className="wide psy-calendar-special-fields";
    const testingClasses=document.createElement("div");testingClasses.className="psy-calendar-class-picker";
    const testingChecks=[];
    availableClasses.forEach(item=>{
      const label=document.createElement("label"),check=document.createElement("input");
      check.type="checkbox";check.value=String(item.id);
      label.append(check,document.createTextNode(item.name));testingClasses.append(label);testingChecks.push(check);
    });
    const methodology=document.createElement("input");methodology.maxLength=190;methodology.required=true;
    methodology.placeholder="Название методики";
    const testingNote=document.createElement("textarea");testingNote.maxLength=4000;
    testingNote.placeholder="Дополнительная информация для классных руководителей (необязательно)";
    testingBox.append(field("Классы, для которых проводится тестирование",testingClasses,true),field("Методика",methodology,true),field("Примечание",testingNote,true));

    const sharedDateFields=[field("Дата",date),field("Начало",startTime),field("Окончание (необязательно)",endTime)];
    sharedDateFields.forEach(x=>form.append(x));
    const ordinaryFields=[field("Название записи",title,true),field("Видимость",visibility),visibilityHint,classField,field("Описание",details,true),allDayLabel];
    ordinaryFields.forEach(x=>form.append(x));
    if(staff&&!event)form.prepend(typeField);
    form.append(consultationBox,testingBox);
    const updateType=()=>{
      const mode=type.value;
      consultationBox.hidden=mode!=="consultation";
      testingBox.hidden=mode!=="testing";
      ordinaryFields.forEach(x=>x.hidden=mode!=="event");
      typeField.hidden=!!event;
      title.required=mode==="event";
      if(mode==="consultation"){
        consultationClass.required=true;provider.required=true;
        request.required=true;
      }else{
        consultationClass.required=false;provider.required=false;request.required=false;
      }
      student.required=mode==="consultation"&&(participantType.value==="student"||participantType.value==="parent");
      teacherName.required=mode==="consultation"&&participantType.value==="teacher";
      methodology.required=mode==="testing";
    };
    type.addEventListener("change",updateType);updateType();

    const actions=consultationElement("div","psy-calendar-editor-actions");
    const save=consultationButton(event?"Сохранить изменения":"Добавить запись",async()=>{
      if(!form.reportValidity())return;
      save.disabled=true;
      try{
        if(type.value==="consultation"){
          const fd=new FormData();
          fd.append("action","create_schedule");
          fd.append("class_id",consultationClass.value);
          fd.append("subject_type",participantType.value);
          fd.append("student_id",student.value);
          fd.append("subject_name",participantType.value==="parent"?relation.value:participantType.value==="teacher"?teacherName.value:"");
          fd.append("provider_id",provider.value);
          fd.append("desired_datetime",date.value+"T"+(startTime.value||"09:00"));
          fd.append("request_text",request.value.trim());
          await consultationPost(fd);
          alert("Консультация запланирована. Она появится в календаре и в списке запланированных консультаций.");
        }else if(type.value==="testing"){
          const classIds=testingChecks.filter(x=>x.checked).map(x=>Number(x.value));
          if(!classIds.length)throw new Error("Выберите хотя бы один класс.");
          const note=testingNote.value.trim();
          const eventDetails="Информационное тестирование\nМетодика: "+methodology.value.trim()+(note?"\nПримечание: "+note:"");
          await apiRequest("api/calendar.php",{method:"POST",body:JSON.stringify({
            action:"create",title:"Тестирование: "+methodology.value.trim(),details:eventDetails,
            visibility:"classes",class_ids:classIds,start_at:date.value+"T"+(startTime.value||"09:00"),
            end_at:endTime.value?date.value+"T"+endTime.value:null,all_day:false
          })});
          alert("Информационная запись о тестировании добавлена в календарь выбранных классов. Активное тестирование не запускалось.");
        }else{
          const classIds=visibility.value==="classes"?Array.from(classPicker.querySelectorAll('input[type="checkbox"]:checked')).map(input=>Number(input.value)):[];
          if(visibility.value==="classes"&&!classIds.length)throw new Error("Выберите хотя бы один класс для доступа классного руководителя.");
          const payload={action:event?"update":"create",id:event?Number(id.value):undefined,title:title.value.trim(),details:details.value.trim(),visibility:visibility.value,class_ids:classIds,start_at:date.value+"T"+(allDay.checked?"00:00":(startTime.value||"09:00")),end_at:endTime.value?date.value+"T"+endTime.value:null,all_day:allDay.checked};
          await apiRequest("api/calendar.php",{method:"POST",body:JSON.stringify(payload)});
        }
        editor.hidden=true;await loadPsyspaceCalendar();
      }catch(error){
        const message=error.message==="day_full"?"На выбранную дату уже запланировано две консультации. Выберите другой день.":error.message;
        alert("Не удалось сохранить запись: "+message);
      }finally{save.disabled=false;}
    });
    const cancel=consultationButton("Отмена",()=>{editor.hidden=true;},true);
    actions.append(cancel,save);form.append(actions);
    editor.append(heading,form);editor.scrollIntoView({behavior:"smooth",block:"nearest"});
  }
  byId("psyCalendarPrev")?.addEventListener("click",()=>{psyspaceCalendarMonth=new Date(psyspaceCalendarMonth.getFullYear(),psyspaceCalendarMonth.getMonth()-1,1);loadPsyspaceCalendar();});
  byId("psyCalendarNext")?.addEventListener("click",()=>{psyspaceCalendarMonth=new Date(psyspaceCalendarMonth.getFullYear(),psyspaceCalendarMonth.getMonth()+1,1);loadPsyspaceCalendar();});
  byId("psyCalendarToday")?.addEventListener("click",()=>{const now=new Date();psyspaceCalendarMonth=new Date(now.getFullYear(),now.getMonth(),1);psyspaceCalendarSelectedDay=now.getFullYear()+"-"+String(now.getMonth()+1).padStart(2,"0")+"-"+String(now.getDate()).padStart(2,"0");loadPsyspaceCalendar();});
  byId("psyCalendarAdd")?.addEventListener("click",()=>openPsyspaceCalendarEditor());

})();
renderExtraMethodCategories();
activatePsyspaceHistoryGuard();
  initializePsyspaceAuth();

/* ===== Методическая библиотека: упражнения, диагностика, материалы и источники ===== */
(()=>{
 const $=id=>document.getElementById(id);
 const screens=["libraryExercisesScreen","libraryDiagnosticsScreen","libraryPamphletsScreen","librarySourcesScreen"];
 const libraryExercises=[
  {id:"breath-46",icon:"🌬️",title:"Спокойное дыхание 4–6",category:"Дыхательная практика",duration:180,summary:"Мягкий ритм дыхания с более длинным выдохом.",instructions:"Устройтесь удобно и не форсируйте дыхание.\n\nСпокойно вдохните через нос примерно на 4 счёта, затем мягко выдохните примерно на 6 счётов. Не задерживайте дыхание и не стремитесь вдохнуть как можно глубже.\n\nЕсли появляется дискомфорт, головокружение или нехватка воздуха — прекратите упражнение и вернитесь к обычному дыханию. Практику можно выполнять с открытыми глазами.",phases:[["Вдох",4],["Выдох",6]]},
  {id:"square-breath",icon:"▦",title:"Дыхание по квадрату",category:"Дыхательная практика",duration:120,summary:"Ровный ритм из четырёх одинаковых этапов.",instructions:"Следуйте четырём мягким этапам: вдох, пауза после вдоха, выдох, пауза после выдоха. Каждый этап — около 3 секунд.\n\nНе задерживайте дыхание через усилие. Если паузы неприятны, пропускайте их и просто наблюдайте за естественным дыханием. Упражнение подходит только при комфортном самочувствии.",phases:[["Вдох",3],["Пауза",3],["Выдох",3],["Пауза",3]]},
  {id:"grounding-54321",icon:"🌱",title:"Заземление 5–4–3–2–1",category:"Ориентация в настоящем",duration:180,summary:"Переключение внимания на окружающую обстановку через органы чувств.",instructions:"Спокойно осмотритесь вокруг и последовательно отметьте:\n\n5 предметов, которые вы видите.\n4 ощущения от прикосновения или опоры.\n3 звука, которые слышите.\n2 запаха, которые можете заметить.\n1 вкус или одно доброе слово, которое хочется сказать себе.\n\nНе нужно торопиться или обязательно находить все пункты. Можно адаптировать последовательность под ситуацию.",phases:[["Заметьте 5 предметов",36],["Отметьте 4 ощущения",36],["Прислушайтесь к 3 звукам",36],["Заметьте 2 запаха",36],["Выберите 1 вкус или слово",36]]},
  {id:"body-scan",icon:"🧘",title:"Мягкое сканирование тела",category:"Осознанность",duration:240,summary:"Наблюдение за телесными ощущениями без оценки и попытки их изменить.",instructions:"Сядьте или встаньте так, чтобы вам было удобно. Переводите внимание от стоп к голеням, коленям, животу, плечам, рукам и лицу.\n\nВ каждом участке просто замечайте ощущения: тепло, прохладу, напряжение, расслабление или отсутствие заметных ощущений. Ничего не нужно исправлять. Если внимание отвлеклось, спокойно вернитесь к следующему участку тела.\n\nМожно пропускать любые зоны, если это некомфортно.",phases:[["Стопы и ноги",60],["Живот и спина",60],["Плечи и руки",60],["Лицо и общее ощущение",60]]},
  {id:"emotion-weather",icon:"☀️",title:"Погода моего настроения",category:"Эмоциональная рефлексия",duration:180,summary:"Короткая практика распознавания и бережного называния эмоций.",instructions:"Представьте, что ваше настроение сегодня — это погода. Какая она: солнечная, облачная, ветреная, дождливая или переменчивая?\n\nНазовите чувство одним или двумя словами. Затем спросите себя: где в теле я его замечаю? Что могло повлиять на него? Что сейчас помогло бы мне почувствовать себя немного устойчивее?\n\nНе нужно оценивать эмоцию как хорошую или плохую. Любое чувство можно заметить и назвать.",phases:[["Назовите погоду настроения",60],["Заметьте чувство",60],["Подумайте о поддержке",60]]},
  {id:"attention-pause",icon:"🎯",title:"Пауза внимания",category:"Концентрация и переключение",duration:120,summary:"Короткая практика возвращения внимания к одной выбранной задаче.",instructions:"Выберите один нейтральный предмет перед собой. В течение минуты спокойно рассматривайте его: форму, цвет, линии, фактуру и детали.\n\nЗатем переведите взгляд на более широкий план и отметьте три предмета вокруг. В завершение назовите одно небольшое действие, с которого удобно продолжить работу.\n\nЕсли внимание отвлекается — это нормально. Просто возвращайтесь к выбранному предмету.",phases:[["Рассматривайте один предмет",60],["Отметьте три предмета",30],["Выберите следующий шаг",30]]}
 ];
 const librarySources=[
  {category:"Научные журналы",icon:"🔬",title:"Психологическая наука и образование",description:"Научные публикации по общей, возрастной, педагогической и социальной психологии, вопросам развития и образования.",url:"https://psyjournals.ru/",domain:"psyjournals.ru",type:"Научный журнал"},
  {category:"Научные журналы",icon:"📖",title:"Культурно-историческая психология",description:"Исследования развития, обучения, деятельности и культурно-исторического подхода в психологии.",url:"https://psyjournals.ru/journals/chp",domain:"psyjournals.ru",type:"Научный журнал"},
  {category:"Электронные библиотеки",icon:"📚",title:"КиберЛенинка",description:"Открытая научная электронная библиотека с публикациями по психологии, педагогике и смежным дисциплинам.",url:"https://cyberleninka.ru/",domain:"cyberleninka.ru",type:"Открытая библиотека"},
  {category:"Электронные библиотеки",icon:"🗂️",title:"Научная электронная библиотека eLIBRARY.RU",description:"Каталог научных публикаций, журналов и библиографических сведений. Доступность полных текстов зависит от правообладателя.",url:"https://elibrary.ru/",domain:"elibrary.ru",type:"Научная библиотека"},
  {category:"Профессиональные организации",icon:"🏛️",title:"Российская академия образования",description:"Научные материалы, экспертные публикации и информация о проектах в сфере образования и психолого-педагогических исследований.",url:"https://pirao.ru/",domain:"pirao.ru",type:"Научная организация"},
  {category:"Профессиональные организации",icon:"🧠",title:"Психологический институт РАО",description:"Научные направления, исследования и профессиональные материалы по психологии развития и образования.",url:"https://pi-rao.ru/",domain:"pi-rao.ru",type:"Научный институт"},
  {category:"Официальные ресурсы",icon:"⚖️",title:"Министерство просвещения Российской Федерации",description:"Официальные документы, приказы, разъяснения и новости государственной политики в сфере общего образования.",url:"https://edu.gov.ru/",domain:"edu.gov.ru",type:"Официальный ресурс"},
  {category:"Официальные ресурсы",icon:"📑",title:"Официальный интернет-портал правовой информации",description:"Проверка актуальных редакций федеральных законов, постановлений и иных нормативных правовых актов.",url:"https://pravo.gov.ru/",domain:"pravo.gov.ru",type:"Нормативная база"},
  {category:"Официальные ресурсы",icon:"🎓",title:"Федеральный институт педагогических измерений",description:"Демонстрационные материалы, спецификации и документы по оценочным процедурам. Полезен для понимания образовательного контекста и требований к оцениванию.",url:"https://fipi.ru/",domain:"fipi.ru",type:"Образовательный ресурс"},
  {category:"Профессиональные организации",icon:"🤝",title:"Федерация психологов образования России",description:"Профессиональное сообщество, информация о мероприятиях, экспертных инициативах и развитии психологической службы образования.",url:"https://rospsy.ru/",domain:"rospsy.ru",type:"Профессиональное сообщество"}
 ];
 const sourceCategories=["Все источники",...new Set(librarySources.map(x=>x.category))];
 let activeSourceCategory="Все источники",activeExercise=null,exerciseTimer=null,exerciseRemaining=0,exerciseRunning=false,exercisePhaseIndex=0,exercisePhaseRemaining=0;
 let currentMethod=null;
 const escapeHtml=value=>String(value??"").replace(/[&<>"']/g,ch=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[ch]));
 function showLibraryScreen(name){
  $("libraryHomeIntro").hidden=name!=="home";$("libraryHomeGrid").hidden=name!=="home";
  screens.forEach(id=>$(id).hidden=id!=="library"+name[0].toUpperCase()+name.slice(1)+"Screen");
  if(name==="home"){screens.forEach(id=>$(id).hidden=true);}
  if(name==="exercises")renderExercises();
  if(name==="diagnostics")renderDiagnosticMethods();
  if(name==="pamphlets")loadPamphlets();
  if(name==="sources")renderSources();
  window.scrollTo({top:0,behavior:"smooth"});
 }
 function renderExercises(){
  const root=$("libraryExerciseGrid");if(!root)return;root.replaceChildren();
  libraryExercises.forEach(item=>{
   const card=document.createElement("article");card.className="library-exercise-card";
   card.innerHTML='<div class="library-card-top"><span class="library-card-icon">'+item.icon+'</span><div><div class="library-card-meta">'+escapeHtml(item.category)+' · '+Math.round(item.duration/60)+' мин</div><h3>'+escapeHtml(item.title)+'</h3></div></div><p>'+escapeHtml(item.summary)+'</p><div class="library-card-action"><span class="library-card-meta">Инструкция и таймер</span><button type="button">Открыть практику ↗</button></div>';
   card.querySelector("button").addEventListener("click",()=>openExercise(item));root.append(card);
  });
 }
 function openExercise(item){
  stopExerciseTimer();activeExercise=item;exerciseRemaining=item.duration;exercisePhaseIndex=0;exercisePhaseRemaining=item.phases[0]?.[1]||item.duration;exerciseRunning=false;
  const root=$("libraryExerciseWorkspace");root.hidden=false;
  root.innerHTML='<div class="library-kicker">'+escapeHtml(item.category.toUpperCase())+'</div><h3>'+escapeHtml(item.icon)+' '+escapeHtml(item.title)+'</h3><p class="library-instruction">'+escapeHtml(item.instructions)+'</p><div class="library-timer-wrap"><div class="library-timer-ring" id="libraryTimerRing"><span class="library-timer-value" id="libraryTimerValue"></span></div></div><div class="library-timer-phase" id="libraryTimerPhase"></div><div class="library-controls"><button type="button" class="is-primary" id="libraryTimerStart">Начать</button><button type="button" class="is-secondary" id="libraryTimerPause" disabled>Пауза</button><button type="button" class="is-secondary" id="libraryTimerReset">Завершить</button></div><p class="library-card-meta" style="text-align:center;margin-top:15px">Можно остановиться раньше, если упражнение стало некомфортным.</p>';
  $("libraryTimerStart").addEventListener("click",startExerciseTimer);$("libraryTimerPause").addEventListener("click",pauseExerciseTimer);$("libraryTimerReset").addEventListener("click",()=>{stopExerciseTimer();root.hidden=true;activeExercise=null;});
  updateExerciseTimer();root.scrollIntoView({behavior:"smooth",block:"start"});
 }
 function startExerciseTimer(){if(!activeExercise||exerciseRunning)return;if(exerciseRemaining<=0){exerciseRemaining=activeExercise.duration;exercisePhaseIndex=0;exercisePhaseRemaining=activeExercise.phases[0]?.[1]||exerciseRemaining;}exerciseRunning=true;$("libraryTimerStart").textContent="Продолжить";$("libraryTimerStart").disabled=true;$("libraryTimerPause").disabled=false;exerciseTimer=setInterval(tickExerciseTimer,1000);}
 function pauseExerciseTimer(){if(!exerciseRunning)return;exerciseRunning=false;clearInterval(exerciseTimer);exerciseTimer=null;$("libraryTimerStart").disabled=false;$("libraryTimerPause").disabled=true;}
 function stopExerciseTimer(){if(exerciseTimer)clearInterval(exerciseTimer);exerciseTimer=null;exerciseRunning=false;}
 function tickExerciseTimer(){
  if(exerciseRemaining>0)exerciseRemaining--;
  exercisePhaseRemaining--;
  if(exercisePhaseRemaining<=0&&activeExercise?.phases?.length){exercisePhaseIndex=(exercisePhaseIndex+1)%activeExercise.phases.length;exercisePhaseRemaining=activeExercise.phases[exercisePhaseIndex][1];}
  updateExerciseTimer();
  if(exerciseRemaining<=0){stopExerciseTimer();$("libraryTimerStart").disabled=true;$("libraryTimerPause").disabled=true;$("libraryTimerPhase").textContent="Практика завершена. Поблагодарите себя за это время.";}
 }
 function updateExerciseTimer(){
  if(!$("libraryTimerValue"))return;
  const m=Math.floor(exerciseRemaining/60),sec=exerciseRemaining%60;$("libraryTimerValue").textContent=String(m).padStart(2,"0")+":"+String(sec).padStart(2,"0");
  const phase=activeExercise?.phases?.[exercisePhaseIndex]?.[0]||"Спокойный темп";
  $("libraryTimerPhase").textContent=phase+(exerciseRunning?" · выполняйте в комфортном ритме":"");
  const progress=activeExercise?1-exerciseRemaining/activeExercise.duration:0;$("libraryTimerRing").style.background="conic-gradient(#3d9561 "+(progress*360)+"deg,#dcebe0 "+(progress*360)+"deg)";
 }
 function getAllDiagnosticMethods(){
  const groups=Array.isArray(window.psyspaceExtraMethodGroups)?window.psyspaceExtraMethodGroups:(typeof psyspaceExtraMethodGroups!=="undefined"?psyspaceExtraMethodGroups:[]);
  const result=[],seen=new Set();
  groups.forEach(group=>(group.items||[]).forEach(item=>{if(!seen.has(item[0])&&(!window.psyspaceMethodIsVisible||psyspaceMethodIsVisible(item[0]))){seen.add(item[0]);result.push({key:item[0],title:item[1],summary:item[2],age:item[3],group:group.title});}}));
  return result;
 }
 function renderDiagnosticMethods(){
  const root=$("libraryDiagnosticGrid");if(!root)return;root.replaceChildren();
  const q=($("libraryDiagnosticSearch")?.value||"").trim().toLocaleLowerCase("ru");
  const methods=getAllDiagnosticMethods().filter(m=>(m.title+" "+m.summary+" "+m.group).toLocaleLowerCase("ru").includes(q));
  $("libraryDiagnosticCount").textContent=methods.length+" методик";
  methods.forEach(method=>{
   const card=document.createElement("article");card.className="library-diagnostic-card";
   card.innerHTML='<div class="library-card-top"><span class="library-card-icon">🧠</span><div><div class="library-card-meta">'+escapeHtml(method.group)+'</div><h3>'+escapeHtml(method.title)+'</h3></div></div><p>'+escapeHtml(method.summary)+'</p><div class="library-card-action"><span class="library-card-meta">'+escapeHtml(method.age||"Возраст по решению психолога")+'</span><button type="button">Описание ↗</button></div>';
   card.addEventListener("click",()=>openLibraryMethod(method));root.append(card);
  });
  if(!methods.length){root.innerHTML='<div class="library-material-card"><p>По вашему запросу методики не найдены.</p></div>';}
 }
 function openLibraryMethod(method){
  currentMethod=method;const info=psyspaceMethodPresentation?.[method.key]||null;
  const description=info?.description||method.summary;
  const detail=$("libraryMethodDetail");detail.hidden=false;
  detail.innerHTML='<div class="library-kicker">ОПИСАНИЕ МЕТОДИКИ</div><h3>'+escapeHtml(method.title)+'</h3><span class="library-method-age">Возрастная группа: '+escapeHtml(method.age||"определяется специалистом")+'</span><p class="library-method-description">'+escapeHtml(description)+'</p><button class="library-method-request library-request-button" type="button">Запросить тестирование ↗</button>';
  detail.querySelector("button").addEventListener("click",()=>requestLibraryMethod(method));detail.scrollIntoView({behavior:"smooth",block:"start"});
 }
 async function requestLibraryMethod(method){
  if(typeof showPage==="function")showPage("diagnostics");
  try{
   if(typeof closeDiagnosticsCatalog==="function")closeDiagnosticsCatalog();
   await openTestingRequestPanel();
   const select=$("testingRequestMethod");
   if(select&&Array.from(select.options).some(option=>option.value===method.key)){
    select.value=method.key;select.dispatchEvent(new Event("change",{bubbles:true}));
    $("testingRequestStatus").textContent="Методика «"+method.title+"» уже выбрана. Укажите класс, дату и время.";
   }else{
    $("testingRequestStatus").textContent="Эта методика сейчас недоступна для отправки запроса. Обновите каталог или выберите другую.";
    $("testingRequestStatus").classList.add("is-error");
   }
   $("testingRequestPanel")?.scrollIntoView({behavior:"smooth",block:"center"});
  }catch(error){console.warn("Не удалось открыть запрос тестирования из библиотеки",error);}
 }
 const storageKey="psyspace_library_materials_v1";
 let pamphletItems=[],legacyPamphlets=[];
 function readLegacyPamphlets(){try{const v=JSON.parse(localStorage.getItem(storageKey)||"[]");return Array.isArray(v)?v:[];}catch(e){return[];}}
 function saveLegacyPamphlets(items){try{if(items.length)localStorage.setItem(storageKey,JSON.stringify(items));else localStorage.removeItem(storageKey);return true;}catch(e){return false;}}
 function setPamphletStatus(message,isError=false){const status=$("libraryMaterialStatus");if(status){status.textContent=message;status.classList.toggle("is-error",!!isError);}}
 async function loadPamphlets(){
  const root=$("libraryMaterialList");if(root)root.innerHTML='<div class="library-material-card"><p>Загружаем общую библиотеку материалов…</p></div>';
  try{
   const data=await apiRequest("api/library-materials.php");
   pamphletItems=Array.isArray(data.materials)?data.materials:[];
   legacyPamphlets=readLegacyPamphlets();
   renderPamphlets();
   if(legacyPamphlets.length)setPamphletStatus("На этом устройстве найдены материалы из прежней версии. Их можно отдельно перенести в общую библиотеку.");
   else setPamphletStatus("Материалы сохраняются в общей базе PsySpace и доступны с разных устройств.");
  }catch(error){
   console.error("[PsySpace library] Не удалось загрузить материалы",error);
   if(root)root.innerHTML='<div class="library-material-card"><h3>Не удалось загрузить общую библиотеку</h3><p>Проверьте подключение и попробуйте ещё раз.</p><button type="button" class="library-request-button" id="libraryRetryPamphlets">Повторить загрузку</button></div>';
   $("libraryRetryPamphlets")?.addEventListener("click",loadPamphlets);
   setPamphletStatus("Ошибка загрузки общей библиотеки: "+(error.message||"ошибка сервера"),true);
  }
 }
 function renderPamphlets(){
  const root=$("libraryMaterialList");if(!root)return;root.replaceChildren();
  if(legacyPamphlets.length){
   const legacy=document.createElement("section");legacy.className="library-material-card";
   legacy.innerHTML='<div class="library-kicker">ПРЕЖНЯЯ ВЕРСИЯ</div><h3>Найдены материалы на этом устройстве</h3><p>Можно перенести их в общую библиотеку. Исходные записи будут удаляться из памяти браузера только после успешного сохранения каждой памятки.</p><button type="button" class="library-request-button" id="libraryImportLegacy">Перенести '+legacyPamphlets.length+' '+(legacyPamphlets.length===1?'материал':'материала')+' в общую библиотеку</button>';
   root.append(legacy);
   $("libraryImportLegacy")?.addEventListener("click",migrateLegacyPamphlets);
  }
  const items=pamphletItems.slice().sort((a,b)=>String(b.created_at||"").localeCompare(String(a.created_at||""))||Number(b.id)-Number(a.id));
  if(!items.length&&!legacyPamphlets.length){root.innerHTML='<div class="library-material-card"><div class="library-kicker">ОБЩАЯ БИБЛИОТЕКА</div><h3>Здесь пока нет материалов</h3><p>Добавьте первую памятку или рекомендацию — она станет доступна другим сотрудникам PsySpace.</p></div>';return;}
  items.forEach(item=>{
   const card=document.createElement("article");card.className="library-material-card";
   const date=item.created_at?new Date(String(item.created_at).replace(" ","T")):null;
   const dateLabel=date&&!Number.isNaN(date.getTime())?new Intl.DateTimeFormat("ru-RU",{day:"2-digit",month:"long",year:"numeric"}).format(date):"";
   card.innerHTML=(item.can_delete?'<button type="button" class="library-material-delete" aria-label="Удалить материал" title="Удалить">×</button>':"")+
    '<span class="library-material-tag">'+escapeHtml(item.type)+' · '+escapeHtml(item.audience)+'</span><h3>'+escapeHtml(item.title)+'</h3>'+
    (item.summary?'<p>'+escapeHtml(item.summary)+'</p>':"")+
    '<p class="library-material-body">'+escapeHtml(item.body)+'</p>'+
    '<div class="library-card-meta">Автор: '+escapeHtml(item.author_name||"Сотрудник PsySpace")+(dateLabel?' · '+escapeHtml(dateLabel):"")+'</div>';
   const remove=card.querySelector(".library-material-delete");
   if(remove)remove.addEventListener("click",async()=>{
    if(!confirm("Удалить материал «"+item.title+"» из общей библиотеки?"))return;
    remove.disabled=true;
    try{
     await apiRequest("api/library-materials.php",{method:"POST",body:JSON.stringify({action:"delete",id:item.id})});
     pamphletItems=pamphletItems.filter(x=>Number(x.id)!==Number(item.id));renderPamphlets();
     setPamphletStatus("Материал удалён из общей библиотеки.");
    }catch(error){remove.disabled=false;setPamphletStatus("Не удалось удалить материал: "+(error.message||"ошибка сервера"),true);}
   });
   root.append(card);
  });
 }
 async function migrateLegacyPamphlets(){
  if(!legacyPamphlets.length)return;
  if(!confirm("Перенести "+legacyPamphlets.length+" старых материалов в общую библиотеку? Они станут доступны другим сотрудникам."))return;
  const button=$("libraryImportLegacy");if(button)button.disabled=true;
  let moved=0;
  while(legacyPamphlets.length){
   const old=legacyPamphlets[0];
   try{
    await apiRequest("api/library-materials.php",{method:"POST",body:JSON.stringify({
     action:"create",title:String(old.title||"").trim(),audience:old.audience||"Все аудитории",
     type:old.type||"Памятка",summary:String(old.summary||""),body:String(old.body||"").trim()
    })});
    legacyPamphlets.shift();moved++;
    if(!saveLegacyPamphlets(legacyPamphlets))throw new Error("Не удалось обновить локальный список после переноса.");
   }catch(error){
    setPamphletStatus("Перенесено: "+moved+". Остальные материалы пока оставлены на этом устройстве. "+(error.message||"Ошибка сохранения."),true);
    if(button)button.disabled=false;
    return;
   }
  }
  await loadPamphlets();
  setPamphletStatus("Перенос завершён. В общей библиотеке сохранено материалов: "+moved+".");
 }

 function renderSources(){
  const filters=$("librarySourceFilters"),root=$("librarySourceGrid");if(!filters||!root)return;
  filters.replaceChildren();
  sourceCategories.forEach(category=>{const b=document.createElement("button");b.type="button";b.textContent=category;b.classList.toggle("active",category===activeSourceCategory);b.addEventListener("click",()=>{activeSourceCategory=category;renderSources();});filters.append(b);});
  root.replaceChildren();
  librarySources.filter(item=>activeSourceCategory==="Все источники"||item.category===activeSourceCategory).forEach(item=>{
   const card=document.createElement("article");card.className="library-source-card";
   card.innerHTML='<div class="library-card-top"><span class="library-card-icon">'+item.icon+'</span><div><div class="library-source-type">'+escapeHtml(item.category)+'</div><h3>'+escapeHtml(item.title)+'</h3></div></div><p>'+escapeHtml(item.description)+'</p><div class="library-card-meta">'+escapeHtml(item.type)+' · '+escapeHtml(item.domain)+'</div><a href="'+escapeHtml(item.url)+'" target="_blank" rel="noopener noreferrer">Открыть ресурс ↗</a>';
   root.append(card);
  });
 }
 document.querySelectorAll("[data-library-open]").forEach(button=>button.addEventListener("click",()=>showLibraryScreen(button.dataset.libraryOpen)));
 document.querySelectorAll("[data-library-back]").forEach(button=>button.addEventListener("click",()=>showLibraryScreen("home")));
 $("libraryDiagnosticSearch")?.addEventListener("input",renderDiagnosticMethods);
 $("libraryAddPamphlet")?.addEventListener("click",()=>{$("libraryMaterialForm").hidden=false;$("libraryAddPamphlet").hidden=true;$("libraryMaterialTitle").focus();});
 $("libraryCancelPamphlet")?.addEventListener("click",()=>{$("libraryMaterialForm").hidden=true;$("libraryAddPamphlet").hidden=false;});
 $("libraryMaterialForm")?.addEventListener("submit",async event=>{
  event.preventDefault();
  const form=$("libraryMaterialForm"),submit=form.querySelector('button[type="submit"]');
  const item={title:$("libraryMaterialTitle").value.trim(),audience:$("libraryMaterialAudience").value,type:$("libraryMaterialType").value,summary:$("libraryMaterialSummary").value.trim(),body:$("libraryMaterialBody").value.trim()};
  if(!item.title||!item.body)return;
  if(submit)submit.disabled=true;
  setPamphletStatus("Сохраняем материал в общей библиотеке…");
  try{
   const data=await apiRequest("api/library-materials.php",{method:"POST",body:JSON.stringify(Object.assign({action:"create"},item))});
   if(data.material)pamphletItems.unshift(data.material);
   form.reset();form.hidden=true;$("libraryAddPamphlet").hidden=false;
   renderPamphlets();setPamphletStatus("Материал сохранён в общей библиотеке PsySpace.");
  }catch(error){
   setPamphletStatus("Не удалось сохранить материал: "+(error.message||"ошибка сервера"),true);
  }finally{if(submit)submit.disabled=false;}
 });
})();



/* Единое поведение раскрывающихся блоков: один открытый блок на текущем экране. */
(function initScreenAccordionExclusivity(){
  if(window.__psyspaceScreenAccordionExclusivity) return;
  window.__psyspaceScreenAccordionExclusivity = true;

  function getScreenRoot(element){
    return element.closest(".folder-screen") || element.closest(".page-view") || element.closest("main") || document;
  }

  function closeCustomBlock(button){
    if(!button) return;
    button.setAttribute("aria-expanded","false");
    const controlledId=button.getAttribute("aria-controls");
    const controlled=controlledId ? document.getElementById(controlledId) : null;
    if(controlled) controlled.hidden=true;

    if(button.classList.contains("socio-report-section-toggle")){
      const section=button.closest(".socio-report-section");
      if(section) section.classList.add("is-collapsed");
    }
  }

  function closeOtherBlocks(root, keep){
    root.querySelectorAll("details[open]").forEach(details=>{
      if(details!==keep && !details.contains(keep)) details.open=false;
    });

    root.querySelectorAll(
      "#homeUpcomingToggle[aria-expanded='true'], " +
      "#frontMethodSetupToggle[aria-expanded='true'], " +
      ".socio-report-section-toggle[aria-expanded='true']"
    ).forEach(button=>{
      if(button!==keep && !button.contains(keep)) closeCustomBlock(button);
    });

    root.querySelectorAll(".socio-report-section:not(.is-collapsed)").forEach(section=>{
      const button=section.querySelector(".socio-report-section-toggle");
      if(section!==keep && !section.contains(keep) && button) closeCustomBlock(button);
    });
  }

  document.addEventListener("click",event=>{
    const summary=event.target.closest("details > summary");
    const customToggle=event.target.closest(
      "#homeUpcomingToggle, #frontMethodSetupToggle, .socio-report-section-toggle"
    );
    if(!summary && !customToggle) return;

    const details=summary ? summary.parentElement : null;
    const isOpening=details ? !details.open : customToggle.getAttribute("aria-expanded")!=="true";
    if(!isOpening) return;

    const root=getScreenRoot(summary || customToggle);
    closeOtherBlocks(root,details || customToggle);
  },true);
})();

