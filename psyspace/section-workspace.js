/* ORBIT redesigned section workspace. Existing section DOM is moved, not cloned, so its live IDs and handlers remain connected. */
(function(){
  const directionPages=[["students","Учащиеся"],["diagnostics","Психодиагностика"],["calendar","Календарь"],["trust-box","Ящик доверия"],["prevention","Профилактика"],["library","Библиотека"],["reports","Аналитика"],["autumn-week","Неделя психологии"]];
  const content=document.querySelector(".content");
  if(!content||document.getElementById("orbitSectionWorkspace"))return;
  const workspace=document.createElement("section");
  workspace.id="orbitSectionWorkspace";
  workspace.setAttribute("aria-live","polite");
  workspace.innerHTML='<header class="orbit-workspace-head"><div><h1 class="orbit-workspace-title"></h1><p class="orbit-workspace-description"></p></div><button type="button" class="orbit-workspace-close">← На главную</button></header><nav class="orbit-workspace-nav" aria-label="Основные направления"></nav><main class="orbit-workspace-body"></main>';
  content.appendChild(workspace);
  const title=workspace.querySelector(".orbit-workspace-title"),description=workspace.querySelector(".orbit-workspace-description"),body=workspace.querySelector(".orbit-workspace-body"),nav=workspace.querySelector(".orbit-workspace-nav");
  directionPages.forEach(([key,label])=>{const b=document.createElement("button");b.type="button";b.dataset.workspacePage=key;b.textContent=label;b.addEventListener("click",()=>openSection(key));nav.appendChild(b);});
  let current=null;
  function restoreCurrent(){
    if(!current)return;
    const page=document.getElementById("page-"+current);
    if(page){while(body.firstChild)page.appendChild(body.firstChild);page.classList.remove("active");}
    current=null;
  }
  function openSection(name){
    const page=document.getElementById("page-"+name);
    if(!page)return;
    const routeButton=document.querySelector('.orbit-nav button[data-page="'+name+'"]');
    if(!routeButton)return;
    routeButton.click(); /* preserve existing permission checks and data-load triggers */
    if(!page.classList.contains("active"))return;
    if(current&&current!==name)restoreCurrent();
    if(current===name){workspace.classList.add("is-open");return;}
    const intro=page.querySelector(".page-intro"),h=intro?.querySelector("h2"),p=intro?.querySelector("p");
    title.textContent=h?.textContent?.trim()||name;
    description.textContent=p?.textContent?.trim()||"Рабочее пространство психологической службы";
    while(page.firstChild)body.appendChild(page.firstChild);
    page.classList.remove("active");
    current=name;
    workspace.classList.add("is-open");
    nav.querySelectorAll("button").forEach(b=>b.classList.toggle("is-current",b.dataset.workspacePage===name));
    document.querySelectorAll(".page-view").forEach(v=>v.classList.remove("active"));
    document.getElementById("page-home")?.classList.remove("active");
    window.scrollTo({top:0,behavior:"smooth"});
  }
  function closeSection(){
    restoreCurrent();workspace.classList.remove("is-open");
    nav.querySelectorAll("button").forEach(b=>b.classList.remove("is-current"));
    document.querySelector('.orbit-nav button[data-page="home"]')?.click();
  }
  workspace.querySelector(".orbit-workspace-close").addEventListener("click",closeSection);
  /* Capture home direction clicks so they enter the redesigned workspace instead of legacy page display. */
  document.querySelectorAll("#page-home .tile.module-tile[data-page]").forEach(tile=>tile.addEventListener("click",event=>{event.preventDefault();event.stopImmediatePropagation();openSection(tile.dataset.page);},true));
  /* Keep in-section data-page navigation inside the redesigned workspace. */
  workspace.addEventListener("click",event=>{const control=event.target.closest("[data-page]");if(control&&control.dataset.page){event.preventDefault();event.stopPropagation();openSection(control.dataset.page);}},true);
})();