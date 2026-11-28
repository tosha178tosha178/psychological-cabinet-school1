/* ORBIT live-section workspace: new shell, real section DOM and existing handlers/data. */
(function(){
  "use strict";
  const directionPages=[["students","Учащиеся"],["diagnostics","Психодиагностика"],["consultations","Консультирование"],["development","Коррекционная работа"],["calendar","Календарь"],["trust-box","Ящик доверия"],["prevention","Профилактика"],["library","Библиотека"],["reports","Аналитика"],["autumn-week","Неделя психологии"]];
  const content=document.querySelector(".content");
  if(!content||document.getElementById("orbitSectionWorkspace"))return;
  const workspace=document.createElement("section");
  workspace.id="orbitSectionWorkspace";
  workspace.setAttribute("aria-live","polite");
  workspace.innerHTML='<header class="orbit-workspace-head"><div class="orbit-workspace-heading-wrap"><span class="orbit-workspace-kicker">ПСИХОЛОГИЧЕСКАЯ СЛУЖБА</span><h1 class="orbit-workspace-title"></h1><p class="orbit-workspace-description"></p></div><button type="button" class="orbit-workspace-close"><span aria-hidden="true">←</span> Главная</button></header><nav class="orbit-workspace-nav" aria-label="Основные направления работы"></nav><main class="orbit-workspace-body"></main>';
  content.appendChild(workspace);
  const title=workspace.querySelector(".orbit-workspace-title"),description=workspace.querySelector(".orbit-workspace-description"),body=workspace.querySelector(".orbit-workspace-body"),nav=workspace.querySelector(".orbit-workspace-nav");
  directionPages.forEach(([key,label])=>{const b=document.createElement("button");b.type="button";b.dataset.workspacePage=key;b.innerHTML='<span class="orbit-workspace-nav-dot" aria-hidden="true"></span>'+label;b.addEventListener("click",()=>key==="prevention"?openPreventionHub():openSection(key));nav.appendChild(b);});
  let current=null;
  function openPreventionHub(){
    returnPageToContent();
    if(typeof showPage==="function")showPage("home");
    title.textContent="Профилактика и развитие";
    description.textContent="Два взаимосвязанных направления психологической работы школы.";
    body.innerHTML='<div class="orbit-prevention-hub"><button type="button" class="orbit-prevention-card" data-orbit-prevention-target="prevention"><span class="orbit-prevention-icon">♡</span><strong>Профилактика</strong><span>Профилактические мероприятия, программы, работа с классами и результаты.</span><span class="orbit-prevention-arrow">Открыть направление →</span></button><button type="button" class="orbit-prevention-card" data-orbit-prevention-target="development"><span class="orbit-prevention-icon">✳</span><strong>Коррекционная работа</strong><span>Коррекционно-развивающие занятия, сопровождение и результаты работы.</span><span class="orbit-prevention-arrow">Открыть направление →</span></button></div>';
    workspace.classList.add("is-open");
    nav.querySelectorAll("button").forEach(b=>b.classList.toggle("is-current",b.dataset.workspacePage==="prevention"));
    body.querySelectorAll("[data-orbit-prevention-target]").forEach(card=>card.addEventListener("click",()=>openSection(card.dataset.orbitPreventionTarget)));
    window.scrollTo({top:0,behavior:"smooth"});
  }
  function returnPageToContent(){
    if(!current)return;
    const page=document.getElementById("page-"+current);
    if(page){page.classList.remove("orbit-workspace-page");page.classList.remove("active");content.appendChild(page);}
    current=null;
  }
  function openSection(name){
    const page=document.getElementById("page-"+name);
    if(!page)return;
    if(typeof showPage!=="function")return;
    showPage(name); /* routing/permissions/data loading only; visual page is shown inside our new workspace */
    if(!page.classList.contains("active"))return;
    if(current&&current!==name)returnPageToContent();
    if(current===name){workspace.classList.add("is-open");return;}
    const intro=page.querySelector(".page-intro"),h=intro?.querySelector("h2"),p=intro?.querySelector("p");
    title.textContent=h?.textContent?.trim()||directionPages.find(x=>x[0]===name)?.[1]||name;
    description.textContent=p?.textContent?.trim()||"Рабочее пространство психологической службы";
    page.classList.add("orbit-workspace-page");
    body.appendChild(page);
    document.querySelectorAll(".page-view").forEach(v=>v.classList.remove("active"));
    document.getElementById("page-home")?.classList.remove("active");
    current=name;
    workspace.classList.add("is-open");
    nav.querySelectorAll("button").forEach(b=>b.classList.toggle("is-current",b.dataset.workspacePage===name));
    window.scrollTo({top:0,behavior:"smooth"});
  }
  window.openOrbitSection=openSection;
    function closeSection(){
    returnPageToContent();
    workspace.classList.remove("is-open");
    nav.querySelectorAll("button").forEach(b=>b.classList.remove("is-current"));
    if(typeof showPage==="function")showPage("home");
  }
  workspace.querySelector(".orbit-workspace-close").addEventListener("click",closeSection);
  /* Capture globally before legacy handlers: direction tiles are routed to the redesigned workspace. */
  document.addEventListener("click",event=>{
    const tile=event.target.closest("#page-home .tile.module-tile[data-page]");
    if(!tile)return;
    event.preventDefault();event.stopPropagation();event.stopImmediatePropagation();
    if(tile.dataset.page==="prevention")openPreventionHub();else openSection(tile.dataset.page);
  },true);
  /* Inter-section links inside the workspace keep the new shell instead of switching back to the legacy layout. */
  workspace.addEventListener("click",event=>{
    const control=event.target.closest("[data-page]");
    if(!control||!control.dataset.page||control.closest(".orbit-workspace-nav"))return;
    if(directionPages.some(([key])=>key===control.dataset.page)){
      event.preventDefault();event.stopPropagation();openSection(control.dataset.page);
    }
  },true);
})();