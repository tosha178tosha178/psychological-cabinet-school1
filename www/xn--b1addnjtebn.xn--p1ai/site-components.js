
(function () {
  "use strict";

  const VERSION = "ARBR-SITE-COMPONENTS-2026-10-25-F";
  const STYLE_ID = "arbr-global-styles";

  const navLinks = [
    { text: "Главная", href: "/index.html" },
    { text: "Карта деревьев", href: "/map_tree.html" },
    { text: "Задания", href: "/arbr-tasks.html" },
    { text: "Команда", href: "/team.html" },
    { text: "Дорожная карта", href: "/roadmap-short.html" },
    { text: "О проекте", href: "/roadmap.html" },
    { text: "Контакты", href: "/contacts.html" }
  ];

  const legalLinks = [
    { text: "Условия использования", href: "/terms.html" },
    { text: "Политика конфиденциальности", href: "/privacy.html" },
    { text: "Персональные данные", href: "/personal-data.html" },
    { text: "Файлы cookie", href: "/cookies.html" },
    { text: "Правила добавления деревьев", href: "/tree-rules.html" },
    { text: "Политика токена", href: "/token-policy.html" }
  ];

  function reportError(stage, error) {
    try {
      console.error(
        "[АРБР] " + stage + ":",
        error && error.message ? error.message : error
      );
    } catch (_) {}
  }

  function configureFavicon() {
    try {
      if (!document.head) return;

      if (!document.querySelector('link[rel~="icon"]')) {
        const icon = document.createElement("link");
        icon.rel = "icon";
        icon.href = "/favicon.ico";
        document.head.appendChild(icon);
      }
    } catch (error) {
      reportError("Favicon", error);
    }
  }

  function configureViewport() {
    try {
      if (!document.head) return;

      let viewport = document.querySelector(
        'meta[name="viewport"]'
      );

      if (!viewport) {
        viewport = document.createElement("meta");
        viewport.name = "viewport";
        document.head.appendChild(viewport);
      }

      viewport.content = "width=device-width, initial-scale=1";
    } catch (error) {
      reportError("Viewport", error);
    }
  }

  function configureScroll() {
    try {
      if ("scrollRestoration" in window.history) {
        window.history.scrollRestoration = "manual";
      }

      window.addEventListener("pageshow", function (event) {
        if (event.persisted) {
          window.scrollTo(0, 0);
        }
      });
    } catch (error) {
      reportError("Прокрутка", error);
    }
  }

  function addStyles() {
    if (!document.head) {
      throw new Error("Не найден элемент head");
    }

    let style = document.getElementById(STYLE_ID);

    if (!style) {
      style = document.createElement("style");
      style.id = STYLE_ID;
      document.head.appendChild(style);
    }

    style.textContent = `
      .arbr-header,
      .arbr-footer {
        display: block !important;
        visibility: visible !important;
        opacity: 1 !important;
        box-sizing: border-box;
        font-family: Arial, Helvetica, sans-serif;
      }

      .arbr-header,
      .arbr-header *,
      .arbr-footer,
      .arbr-footer * {
        box-sizing: border-box;
      }

      /* Белая шапка */

      .arbr-header {
        position: sticky !important;
        top: 0 !important;
        z-index: 10000 !important;
        width: 100%;
        margin: 0;
        padding: 0;
        background: #ffffff !important;
        color: #173d29 !important;
        border-bottom: 1px solid #dce8df;
        box-shadow: 0 3px 12px rgba(20, 61, 41, 0.08);
        isolation: isolate;
      }

      .arbr-header a {
        text-decoration: none !important;
      }

      .arbr-header-inner {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 24px;
        width: 100%;
        max-width: 1440px;
        min-height: 76px;
        margin: 0 auto;
        padding: 12px 24px;
      }

      .arbr-brand {
        display: inline-flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
        flex-shrink: 0;
        color: #174b30 !important;
        font-size: 23px;
        line-height: 1.2;
        font-weight: 800;
      }

      /* Логотип и подпись формируются через CSS,
         JavaScript и структуру элементов не меняем. */

      .arbr-brand::before {
        content: "🌳";
        display: inline-flex;
        width: 44px;
        height: 44px;
        flex: 0 0 44px;
        align-items: center;
        justify-content: center;
        border-radius: 14px;
        background: #e7f3e9;
        color: #237342;
        font-size: 27px;
        line-height: 1;
      }

      .arbr-brand {
        position: relative;
      }

      .arbr-brand::after {
        content: "Живая карта природы";
        position: absolute;
        left: 56px;
        top: calc(50% + 12px);
        color: #587363;
        font-size: 11px;
        font-weight: 400;
        line-height: 1.3;
        white-space: nowrap;
      }

      .arbr-nav {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        flex-wrap: wrap;
        gap: 5px;
      }

      .arbr-nav a {
        display: inline-flex;
        min-height: 40px;
        align-items: center;
        justify-content: center;
        padding: 10px 12px;
        border-radius: 10px;
        color: #254b35 !important;
        font-size: 14px;
        line-height: 1.2;
        font-weight: 600;
        transition: background-color .18s ease, color .18s ease;
      }

      .arbr-nav a:hover,
      .arbr-nav a:focus-visible {
        background: #edf6ef;
        color: #176b39 !important;
        outline: none;
      }

      .arbr-nav a.arbr-active {
        background: #edf6ef;
        color: #176b39 !important;
        font-weight: 700;
      }

      .arbr-nav a[href="/map_tree.html"] {
        padding-right: 16px;
        padding-left: 16px;
        background: #247744;
        color: #ffffff !important;
      }

      .arbr-nav a[href="/map_tree.html"]:hover,
      .arbr-nav a[href="/map_tree.html"]:focus-visible {
        background: #185e34;
        color: #ffffff !important;
      }

      .arbr-menu-button {
        display: none;
        width: 44px;
        height: 44px;
        flex: 0 0 44px;
        align-items: center;
        justify-content: center;
        margin-left: auto;
        padding: 0;
        border: 1px solid #d6e5da;
        border-radius: 12px;
        background: #f3f8f4;
        color: #174b30;
        font: inherit;
        font-size: 15px;
        cursor: pointer;
      }

      .arbr-menu-button:focus-visible,
      .arbr-header a:focus-visible,
      .arbr-footer a:focus-visible {
        outline: 2px solid #64a978;
        outline-offset: 3px;
      }

      /* Тёмно-зелёный подвал */

      .arbr-footer {
        position: relative;
        width: 100%;
        margin: 36px 0 0;
        padding: 42px 24px 20px;
        background: #143d29 !important;
        color: #ffffff !important;
      }

      .arbr-footer-inner {
        display: grid;
        grid-template-columns: 1.35fr 1fr 1.25fr;
        gap: 36px;
        width: 100%;
        max-width: 1200px;
        margin: 0 auto;
      }

      .arbr-footer-inner > section {
        min-width: 0;
      }

      .arbr-footer h3 {
        margin: 0 0 14px;
        color: #ffffff !important;
        font-size: 17px;
        font-weight: 750;
        line-height: 1.35;
      }

      .arbr-footer p {
        margin: 0 0 14px;
        color: #d3e5d8 !important;
        font-size: 14px;
        line-height: 1.7;
      }

      .arbr-footer-links {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
      }

      .arbr-footer-links a,
      .arbr-footer-inner > section > a {
        color: #dcefe1 !important;
        font-size: 13px;
        line-height: 1.5;
        overflow-wrap: anywhere;
        text-decoration: none !important;
      }

      .arbr-footer a:hover,
      .arbr-footer a:focus-visible {
        color: #ffffff !important;
        text-decoration: underline !important;
      }

      .arbr-footer-bottom {
        width: 100%;
        max-width: 1200px;
        margin: 30px auto 0;
        padding-top: 18px;
        border-top: 1px solid rgba(255, 255, 255, .18);
        color: #c4d9ca !important;
        font-size: 12px;
        line-height: 1.6;
      }

      /* Планшеты */

      @media (max-width: 1100px) {
        .arbr-header-inner {
          gap: 12px;
          padding-right: 16px;
          padding-left: 16px;
        }

        .arbr-brand {
          gap: 10px;
          font-size: 21px;
        }

        .arbr-brand::before {
          width: 40px;
          height: 40px;
          flex-basis: 40px;
          font-size: 24px;
        }

        .arbr-brand::after {
          left: 50px;
          font-size: 10px;
        }

        .arbr-nav a {
          padding-right: 9px;
          padding-left: 9px;
          font-size: 13px;
        }
      }

      /* Мобильная шапка и выпадающее меню */

      @media (max-width: 900px) {
        .arbr-header-inner {
          position: relative;
          min-height: 68px;
          padding: 10px 16px;
          gap: 12px;
        }

        .arbr-brand {
          flex: 1 1 auto;
          font-size: 20px;
        }

        .arbr-brand::before {
          width: 40px;
          height: 40px;
          flex-basis: 40px;
          border-radius: 12px;
        }

        .arbr-brand::after {
          left: 50px;
          top: calc(50% + 11px);
          font-size: 10px;
        }

        .arbr-menu-button {
          display: inline-flex;
        }

        .arbr-nav {
          display: none !important;
          position: absolute;
          top: 100%;
          left: 0;
          right: 0;
          z-index: 10001;
          max-height: calc(100vh - 68px);
          overflow-y: auto;
          padding: 10px 16px 16px;
          background: #ffffff;
          border-top: 1px solid #e1ebe4;
          border-bottom: 1px solid #dce8df;
          box-shadow: 0 8px 16px rgba(20, 61, 41, .12);
          flex-direction: column;
          align-items: stretch;
          gap: 4px;
        }

        .arbr-nav.open {
          display: flex !important;
        }

        .arbr-nav a {
          width: 100%;
          min-height: 44px;
          justify-content: flex-start;
          padding: 12px 14px;
          font-size: 15px;
        }

        .arbr-nav a[href="/map_tree.html"] {
          justify-content: center;
          margin-top: 5px;
        }

        .arbr-footer {
          padding: 32px 18px 18px;
        }

        .arbr-footer-inner {
          grid-template-columns: repeat(2, minmax(0, 1fr));
          gap: 28px 22px;
        }

        .arbr-footer-inner > section:last-child {
          grid-column: 1 / -1;
        }
      }

      @media (max-width: 520px) {
        .arbr-header-inner {
          padding-right: 12px;
          padding-left: 12px;
        }

        .arbr-brand {
          gap: 9px;
          font-size: 19px;
        }

        .arbr-brand::before {
          width: 38px;
          height: 38px;
          flex-basis: 38px;
          font-size: 23px;
        }

        .arbr-brand::after {
          left: 47px;
          top: calc(50% + 10px);
          font-size: 9px;
        }

        .arbr-menu-button {
          width: 42px;
          height: 42px;
          flex-basis: 42px;
          font-size: 14px;
        }

        .arbr-footer-inner {
          grid-template-columns: minmax(0, 1fr);
          gap: 25px;
        }

        .arbr-footer-inner > section:last-child {
          grid-column: auto;
        }

        .arbr-footer {
          padding: 28px 16px 18px;
        }
      }

      @media (prefers-reduced-motion: reduce) {
        .arbr-header *,
        .arbr-footer * {
          scroll-behavior: auto !important;
          transition: none !important;
        }
      }

      /* ДОБАВЛЕНО: уведомление о технических работах.
         Существующие стили шапки и подвала не изменяются. */

      .arbr-maintenance-notice {
        display: none;
        width: 100%;
        margin: 0;
        padding: 12px 18px;
        box-sizing: border-box;
        background: #fff4d6;
        border-bottom: 1px solid #ead49b;
        color: #59400b;
        font-family: Arial, Helvetica, sans-serif;
        font-size: 14px;
        line-height: 1.5;
        text-align: center;
        overflow-wrap: anywhere;
      }

      .arbr-maintenance-notice.arbr-maintenance-visible {
        display: block;
      }

      .arbr-maintenance-notice-inner {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        max-width: 1200px;
        margin: 0 auto;
      }

      .arbr-maintenance-notice-icon {
        flex: 0 0 auto;
        font-size: 18px;
      }

      .arbr-maintenance-notice-text {
        margin: 0;
        color: inherit;
        font: inherit;
      }

      @media (max-width: 520px) {
        .arbr-maintenance-notice {
          padding: 10px 12px;
          font-size: 13px;
        }
      }
    `;
  }

  function isCurrentPage(href) {
    const current =
      window.location.pathname.replace(/\/+$/, "") || "/";
    const target = href.replace(/\/+$/, "") || "/";

    return (
      current === target ||
      (current === "/" && target === "/index.html") ||
      (current === "/index.html" && target === "/")
    );
  }

  function createHeader() {
    if (!document.body) {
      throw new Error("Не найден элемент body");
    }

    if (document.body.hasAttribute("data-arbr-no-header")) {
      return;
    }

    let header = document.querySelector(".arbr-header");

    if (header) {
      header.style.setProperty("display", "block", "important");
      header.style.setProperty("visibility", "visible", "important");
      header.style.setProperty("opacity", "1", "important");
      header.style.setProperty("position", "sticky", "important");
      header.style.setProperty("top", "0", "important");
      header.style.setProperty("z-index", "10000", "important");
      return;
    }

    header = document.createElement("header");
    header.className = "arbr-header";
    header.setAttribute("data-arbr-generated", "header");

    const inner = document.createElement("div");
    inner.className = "arbr-header-inner";

    const brand = document.createElement("a");
    brand.className = "arbr-brand";
    brand.href = "/index.html";
    brand.textContent = "АРБР";
    brand.setAttribute("aria-label", "АРБР — главная страница");

    const menuButton = document.createElement("button");
    menuButton.className = "arbr-menu-button";
    menuButton.type = "button";
    menuButton.textContent = "☰";
    menuButton.setAttribute("aria-expanded", "false");
    menuButton.setAttribute("aria-controls", "arbr-main-nav");
    menuButton.setAttribute("aria-label", "Открыть меню");

    const nav = document.createElement("nav");
    nav.className = "arbr-nav";
    nav.id = "arbr-main-nav";
    nav.setAttribute("aria-label", "Главная навигация");

    navLinks.forEach(function (item) {
      const link = document.createElement("a");
      link.href = item.href;
      link.textContent = item.text;

      if (isCurrentPage(item.href)) {
        link.classList.add("arbr-active");
        link.setAttribute("aria-current", "page");
      }

      nav.appendChild(link);
    });

    menuButton.addEventListener("click", function () {
      const opened = nav.classList.toggle("open");

      menuButton.setAttribute("aria-expanded", String(opened));
      menuButton.setAttribute(
        "aria-label",
        opened ? "Закрыть меню" : "Открыть меню"
      );
      menuButton.textContent = opened ? "×" : "☰";
    });

    nav.addEventListener("click", function (event) {
      if (event.target.closest("a")) {
        nav.classList.remove("open");
        menuButton.setAttribute("aria-expanded", "false");
        menuButton.setAttribute("aria-label", "Открыть меню");
        menuButton.textContent = "☰";
      }
    });

    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape" && nav.classList.contains("open")) {
        nav.classList.remove("open");
        menuButton.setAttribute("aria-expanded", "false");
        menuButton.setAttribute("aria-label", "Открыть меню");
        menuButton.textContent = "☰";
      }
    });

    inner.appendChild(brand);
    inner.appendChild(menuButton);
    inner.appendChild(nav);
    header.appendChild(inner);

    document.body.insertBefore(header, document.body.firstChild);
  }

  function createFooter() {
    if (!document.body) {
      throw new Error("Не найден элемент body");
    }

    if (document.body.hasAttribute("data-arbr-no-footer")) {
      return;
    }

    let footer = document.querySelector(".arbr-footer");

    if (footer) {
      footer.style.setProperty("display", "block", "important");
      footer.style.setProperty("visibility", "visible", "important");
      footer.style.setProperty("opacity", "1", "important");
      return;
    }

    footer = document.createElement("footer");
    footer.className = "arbr-footer";
    footer.setAttribute("data-arbr-generated", "footer");

    const inner = document.createElement("div");
    inner.className = "arbr-footer-inner";

    function makeColumn(title, links) {
      const section = document.createElement("section");
      const heading = document.createElement("h3");
      heading.textContent = title;

      const list = document.createElement("div");
      list.className = "arbr-footer-links";

      links.forEach(function (item) {
        const link = document.createElement("a");
        link.href = item.href;
        link.textContent = item.text;
        list.appendChild(link);
      });

      section.appendChild(heading);
      section.appendChild(list);

      return section;
    }

    inner.appendChild(makeColumn("Проект АРБР", navLinks));
    inner.appendChild(makeColumn("Документы", legalLinks));

    const about = document.createElement("section");

    const heading = document.createElement("h3");
    heading.textContent = "Деревья объединяют";

    const paragraph = document.createElement("p");
    paragraph.textContent =
      "Добавляйте городские деревья на карту, рассказывайте их истории и участвуйте в экологических инициативах.";

    const contact = document.createElement("a");
    contact.href = "mailto:info@древокоин.рф";
    contact.textContent = "info@древокоин.рф";

    about.appendChild(heading);
    about.appendChild(paragraph);
    about.appendChild(contact);
    inner.appendChild(about);

    const bottom = document.createElement("div");
    bottom.className = "arbr-footer-bottom";
    bottom.textContent =
      "© " +
      new Date().getFullYear() +
      " АРБР · Карта городских деревьев";

    footer.appendChild(inner);
    footer.appendChild(bottom);
    document.body.appendChild(footer);
  }

  /*
   * ДОБАВЛЕНО: управление уведомлением о технических работах.
   * Получает только состояние из API. Модерацию деревьев,
   * навигацию и остальные компоненты не затрагивает.
   */

  function createMaintenanceNotice() {
    let notice = document.getElementById("arbr-maintenance-notice");

    if (notice) {
      return notice;
    }

    notice = document.createElement("aside");
    notice.id = "arbr-maintenance-notice";
    notice.className = "arbr-maintenance-notice";
    notice.setAttribute("role", "status");
    notice.setAttribute("aria-live", "polite");

    const inner = document.createElement("div");
    inner.className = "arbr-maintenance-notice-inner";

    const icon = document.createElement("span");
    icon.className = "arbr-maintenance-notice-icon";
    icon.setAttribute("aria-hidden", "true");
    icon.textContent = "🛠️";

    const text = document.createElement("p");
    text.className = "arbr-maintenance-notice-text";
    text.textContent =
      "На сайте проводятся технические работы. Попробуйте зайти немного позже.";

    inner.appendChild(icon);
    inner.appendChild(text);
    notice.appendChild(inner);

    const header = document.querySelector(".arbr-header");

    if (header && header.parentNode) {
      header.parentNode.insertBefore(notice, header);
    } else {
      document.body.insertBefore(notice, document.body.firstChild);
    }

    return notice;
  }

  function updateMaintenanceNotice() {
    fetch("/api/maintenance.php", {
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
      headers: {
        "Accept": "application/json"
      }
    })
      .then(function (response) {
        if (!response.ok) {
          throw new Error("HTTP " + response.status);
        }

        return response.json();
      })
      .then(function (data) {
        if (
          !data ||
          data.success !== true ||
          typeof data.enabled !== "boolean"
        ) {
          throw new Error("Некорректный ответ API технических работ");
        }

        const notice = createMaintenanceNotice();
        const text = notice.querySelector(
          ".arbr-maintenance-notice-text"
        );

        if (data.enabled) {
          if (
            text &&
            typeof data.message === "string" &&
            data.message.trim()
          ) {
            text.textContent = data.message.trim();
          } else if (text) {
            text.textContent =
              "На сайте проводятся технические работы. Попробуйте зайти немного позже.";
          }

          notice.classList.add("arbr-maintenance-visible");
        } else {
          notice.classList.remove("arbr-maintenance-visible");
        }
      })
      .catch(function (error) {
        // При ошибке API не показываем ложное сообщение.
        reportError("Проверка технических работ", error);
      });
  }

  function startMaintenanceNotice() {
    try {
      createMaintenanceNotice();
      updateMaintenanceNotice();

      window.setInterval(function () {
        updateMaintenanceNotice();
      }, 60000);

      window.addEventListener("focus", updateMaintenanceNotice);

      document.addEventListener("visibilitychange", function () {
        if (!document.hidden) {
          updateMaintenanceNotice();
        }
      });
    } catch (error) {
      reportError("Уведомление о технических работах", error);
    }
  }

  function runStage(name, action) {
    try {
      action();
    } catch (error) {
      reportError(name, error);
    }
  }

  function init() {
    if (!document.body || !document.head) {
      return;
    }

    runStage("Favicon", configureFavicon);
    runStage("Viewport", configureViewport);
    runStage("Прокрутка", configureScroll);
    runStage("Стили", addStyles);
    runStage("Шапка", createHeader);
    runStage("Подвал", createFooter);

    // Единственный новый этап инициализации.
    runStage("Технические работы", startMaintenanceNotice);

    try {
      document.documentElement.setAttribute(
        "data-arbr-components",
        VERSION
      );
    } catch (error) {
      reportError("Версия компонентов", error);
    }
  }

  function start() {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", init, {
        once: true
      });
    } else {
      init();
    }
  }

  window.addEventListener("error", function (event) {
    reportError(
      "JavaScript страницы",
      event.message || "Неизвестная ошибка"
    );
  });

  window.addEventListener("unhandledrejection", function (event) {
    reportError("Асинхронная ошибка", event.reason);
  });

  start();
})();
