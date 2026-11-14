/*
 * PsySpace Extensions
 * Отдельный модуль для нового функционала, чтобы не увеличивать index.html.
 *
 * Добавление нового кода:
 *   window.PsySpaceExtensions.register("имя-модуля", function (app) {
 *     // app.byId(id), app.apiRequest(url, options), app.hasPermission(code),
 *     // app.showPage(name), app.getCurrentUser(), app.getAccess()
 *   });
 *
 * Модули запускаются после успешной авторизации и восстановления экрана.
 * Существующий функционал в index.html не переносится автоматически.
 */
(function (window, document) {
  "use strict";

  if (window.PsySpaceExtensions) return;

  var modules = new Map();
  var started = false;
  var appContext = null;

  function runModule(name, initializer) {
    try {
      initializer(appContext);
    } catch (error) {
      console.error("[PsySpace extension: " + name + "]", error);
    }
  }

  var extensions = {
    version: "1.0.0",

    register: function (name, initializer) {
      if (typeof name !== "string" || !name.trim()) {
        throw new TypeError("Укажите имя модуля PsySpace.");
      }
      if (typeof initializer !== "function") {
        throw new TypeError("Инициализатор модуля должен быть функцией.");
      }
      if (modules.has(name)) {
        console.warn("[PsySpace extensions] Модуль уже зарегистрирован:", name);
        return false;
      }

      modules.set(name, initializer);
      if (started) runModule(name, initializer);
      return true;
    },

    start: function (context) {
      if (started) return;
      appContext = Object.freeze(Object.assign({}, context || {}));
      started = true;
      modules.forEach(function (initializer, name) {
        runModule(name, initializer);
      });
      window.dispatchEvent(new CustomEvent("psyspace:extensions-ready"));
    },

    isStarted: function () {
      return started;
    },

    emit: function (eventName, detail) {
      if (typeof eventName !== "string" || !eventName.trim()) return;
      window.dispatchEvent(new CustomEvent("psyspace:" + eventName, {
        detail: detail === undefined ? null : detail
      }));
    }
  };

  window.PsySpaceExtensions = extensions;
})(window, document);


/* Личные уведомления о новых мероприятиях и консультациях. */
window.PsySpaceExtensions.register("notifications", function (app) {
  "use strict";

  var API = "/psyspace/api/notifications.php";
  var root = null;
  var panel = null;
  var allPanel = null;
  var badge = null;
  var list = null;
  var allList = null;
  var allErrorBox = null;
  var notificationItems = [];
  var count = 0;
  var opened = false;
  var loading = false;
  var refreshTimer = null;
  var searchToggle = null;
  var errorBox = null;

  function parseApiResponse(response) {
    return response.text().then(function (raw) {
      var data;
      try {
        data = raw ? JSON.parse(raw) : null;
      } catch (error) {
        var parseError = new Error("Ответ сервера не является JSON (HTTP " + response.status + ")");
        parseError.status = response.status;
        throw parseError;
      }
      if (!response.ok || !data || data.ok === false) {
        var apiError = new Error((data && data.error) || ("HTTP " + response.status));
        apiError.status = response.status;
        apiError.code = data && data.error ? data.error : "";
        throw apiError;
      }
      return data;
    });
  }

  function request(method, payload) {
    var fetchOptions = {
      method: method,
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Accept": "application/json" }
    };

    if (method === "GET") {
      return fetch(API + "?_=" + Date.now(), fetchOptions).then(parseApiResponse);
    }

    // Берём актуальный токен непосредственно из текущей PHP-сессии.
    return fetch("/psyspace/api/auth/me.php?_=" + Date.now(), {
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Accept": "application/json" }
    }).then(parseApiResponse).then(function (sessionData) {
      if (!sessionData.csrf_token) throw new Error("csrf_token_missing");
      var token = String(sessionData.csrf_token);
      var body = Object.assign({}, payload || {}, { csrf_token: token });
      return fetch(API, {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store",
        headers: {
          "Accept": "application/json",
          "Content-Type": "application/json",
          "X-CSRF-TOKEN": token
        },
        body: JSON.stringify(body)
      }).then(parseApiResponse);
    });
  }

  function showRequestError(error) {
    console.error("[PsySpace notifications]", error);
    var detail = error && (error.code || error.message) ? (error.code || error.message) : "неизвестная ошибка";
    var status = error && error.status ? "HTTP " + error.status + " · " : "";
    [errorBox, allErrorBox].forEach(function (box) {
      if (!box) return;
      box.textContent = "Не удалось сохранить статус уведомления: " + status + detail;
      box.hidden = false;
    });
  }

  function escapeHtml(value) {
    return String(value == null ? "" : value).replace(/[&<>"']/g, function (char) {
      return ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char];
    });
  }

  function formatDate(value) {
    if (!value) return "";
    var date = new Date(String(value).replace(" ", "T"));
    if (Number.isNaN(date.getTime())) return String(value);
    return new Intl.DateTimeFormat("ru-RU", {
      day: "2-digit", month: "short", year: "numeric",
      hour: "2-digit", minute: "2-digit"
    }).format(date);
  }

  function updateBadge(value) {
    count = Math.max(0, Number(value) || 0);
    badge.textContent = count > 99 ? "99+" : String(count);
    badge.hidden = count < 1;
    root.setAttribute("aria-label", count ? "Уведомления, непросмотренных: " + count : "Уведомления");
  }

  function closePanel() {
    opened = false;
    panel.hidden = true;
    root.setAttribute("aria-expanded", "false");
  }

  function openTarget(page, targetDate, relatedId) {
    var target = page === "consultations" ? "consultations" : "calendar";
    if (!app || typeof app.showPage !== "function") {
      window.location.href = "/psyspace/index.html#" + target +
        (target === "calendar" && targetDate ? "?date=" + encodeURIComponent(targetDate) : "");
      return Promise.resolve();
    }

    return Promise.resolve(app.showPage(target)).then(function () {
      if (target !== "calendar" || !targetDate) return;
      return new Promise(function (resolve) {
        var attempts = 0;
        function openExactDate() {
          attempts += 1;
          if (typeof window.openPsyspaceCalendarNotification === "function") {
            Promise.resolve(window.openPsyspaceCalendarNotification(targetDate, relatedId))
              .then(resolve)
              .catch(function (error) {
                console.error("[PsySpace notifications] Не удалось открыть дату мероприятия:", error);
                resolve();
              });
            return;
          }
          if (attempts < 20) window.setTimeout(openExactDate, 100);
          else {
            console.error("[PsySpace notifications] Функция перехода к дате календаря не найдена.");
            resolve();
          }
        }
        // Экран календаря должен успеть отрисоваться после переключения раздела.
        window.setTimeout(openExactDate, 80);
      });
    });
  }

  function render(items, targetList, limit) {
    if (!targetList) return;
    var visibleItems = Number.isInteger(limit) ? items.slice(0, limit) : items;
    if (!items.length) {
      targetList.innerHTML = '<div class="ps-notice-empty"><span>✓</span><strong>Уведомлений пока нет</strong><small>Здесь будут появляться новые мероприятия и консультации</small></div>';
      return;
    }
    targetList.innerHTML = visibleItems.map(function (item) {
      var unread = !item.is_read;
      return '<button type="button" class="ps-notice-item' + (unread ? ' is-unread' : '') + '" data-notice-id="' + Number(item.id) + '" data-target-page="' + escapeHtml(item.target_page) + '" data-target-date="' + escapeHtml(item.target_date || '') + '" data-related-id="' + Number(item.related_id || 0) + '">' +
        '<span class="ps-notice-dot" aria-hidden="true"></span>' +
        '<span class="ps-notice-copy"><strong>' + escapeHtml(item.title) + '</strong>' +
        '<span>' + escapeHtml(item.message) + '</span><small>' + escapeHtml(formatDate(item.created_at)) + '</small></span>' +
        '<span class="ps-notice-chevron" aria-hidden="true">›</span></button>';
    }).join("");
  }

  function applyData(data) {
    if (!data || !data.ok) throw new Error("invalid_notifications_response");
    updateBadge(data.unread_count);
    notificationItems = Array.isArray(data.notifications) ? data.notifications : [];
    render(notificationItems, list, 5);
    render(notificationItems, allList, null);
    var clearButton = panel && panel.querySelector(".ps-notice-clear");
    if (clearButton) clearButton.disabled = notificationItems.length === 0;
  }

  function load() {
    if (loading) return Promise.resolve();
    loading = true;
    return request("GET").then(applyData).catch(function (error) {
      showRequestError(error);
    }).finally(function () {
      loading = false;
    });
  }

  function markRead(id) {
    return request("POST", { action: "mark_read", id: Number(id) }).then(function (data) {
      if (!data || !data.ok || data.notification_read !== true) {
        throw new Error((data && data.error) || "notification_read_not_confirmed");
      }
      if (errorBox) errorBox.hidden = true;
      updateBadge(data.unread_count);
      return data;
    });
  }

  function handleNotificationClick(event) {
    var item = event.target.closest("[data-notice-id]");
    if (!item || item.disabled) return;
    var id = item.getAttribute("data-notice-id");
    var page = item.getAttribute("data-target-page");
    var targetDate = item.getAttribute("data-target-date");
    var relatedId = item.getAttribute("data-related-id");
    item.disabled = true;
    markRead(id).then(function () {
      item.classList.remove("is-unread");
      closePanel();
      closeAllNotifications();
      return openTarget(page, targetDate, relatedId).then(function () {
        // Повторно читаем счётчик с сервера после завершения перехода.
        return request("GET").then(applyData);
      });
    }).catch(function (error) {
      showRequestError(error);
      item.disabled = false;
    });
  }

  function markAllRead() {
    var button = panel.querySelector(".ps-notice-read-all");
    if (button) button.disabled = true;
    request("POST", { action: "mark_all_read" }).then(function (data) {
      if (!data || !data.ok) throw new Error((data && data.error) || "mark_all_read_failed");
      if (errorBox) errorBox.hidden = true;
      updateBadge(data.unread_count);
      // Сразу убираем красные точки локально, затем подтверждаем состояние сервером.
      list.querySelectorAll(".ps-notice-item.is-unread").forEach(function (item) {
        item.classList.remove("is-unread");
      });
      return request("GET").then(applyData);
    }).catch(function (error) {
      showRequestError(error);
    }).finally(function () {
      if (button) button.disabled = false;
    });
  }

  function clearAllNotifications() {
    var button = panel.querySelector(".ps-notice-clear");
    if (!button || button.disabled) return;
    if (!window.confirm("Очистить все уведомления? Это действие нельзя отменить.")) return;
    button.disabled = true;
    request("POST", { action: "clear_all" }).then(function (data) {
      if (!data || !data.ok || data.notifications_cleared !== true) {
        throw new Error((data && data.error) || "clear_notifications_failed");
      }
      if (errorBox) errorBox.hidden = true;
      updateBadge(data.unread_count);
      notificationItems = [];
      render([], list, 5);
      render([], allList, null);
      return request("GET").then(applyData);
    }).catch(function (error) {
      showRequestError(error);
      return request("GET").then(applyData).catch(function () {});
    }).finally(function () {
      if (button) button.disabled = !list.querySelector(".ps-notice-item");
    });
  }

  function openAllNotifications() {
    closePanel();
    if (!allPanel) return;
    allPanel.hidden = false;
    document.body.classList.add("ps-notice-view-open");
    load();
  }

  function closeAllNotifications() {
    if (!allPanel) return;
    allPanel.hidden = true;
    document.body.classList.remove("ps-notice-view-open");
  }

  function togglePanel() {
    opened = !opened;
    panel.hidden = !opened;
    root.setAttribute("aria-expanded", opened ? "true" : "false");
    if (opened) load();
  }

  function installStyles() {
    if (document.getElementById("psyspace-notifications-style")) return;
    var style = document.createElement("style");
    style.id = "psyspace-notifications-style";
    style.textContent = [
      ".ps-notice-root{position:relative;display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;margin:0 10px 0 0;z-index:10020}",
      ".ps-notice-root,.ps-notice-root *{box-sizing:border-box}",
      ".ps-notice-root{flex-shrink:0}",
      ".ps-search-toggle{width:40px;height:40px;flex:0 0 40px;display:inline-flex;align-items:center;justify-content:center;border:1px solid #e1e9e4;border-radius:13px;background:#fff;color:#315c45;cursor:pointer;z-index:10021}",
      ".ps-search-toggle:hover{background:#f0f7f2;border-color:#b9d6c3}",
      ".ps-search-toggle svg{width:20px;height:20px;stroke:currentColor;fill:none;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}",
      ".top-actions{position:relative}",
      "#globalSearchBox.ps-search-overlay{display:none!important}",
      ".topbar.ps-search-open #globalSearchBox.ps-search-overlay{display:flex!important;position:fixed!important;left:12px;right:auto;top:50%;transform:translateY(-50%);width:min(460px,calc(100vw - 24px));max-width:none!important;z-index:10060!important;margin:0!important;padding:8px!important;background:#fff;border:1px solid #dce8df;border-radius:15px;box-shadow:0 10px 34px rgba(24,54,37,.2)}",
      ".topbar.ps-search-open #globalSearchBox.ps-search-overlay input{width:100%!important;min-width:0!important}",
      ".ps-notice-root{margin:0 8px!important}",
      "@media(max-width:600px){.ps-search-toggle{width:38px;height:38px;flex-basis:38px}.topbar.ps-search-open #globalSearchBox.ps-search-overlay{width:auto!important}.ps-notice-root{margin:0 6px!important}}",
      ".ps-notice-search-shrink{flex:1 1 0%!important;min-width:0!important;width:auto!important;max-width:100%!important}",
      ".ps-notice-search-shrink input,.ps-notice-search-shrink input[type=search]{min-width:0!important;width:100%!important;max-width:100%!important}",
      ".ps-notice-search-parent{min-width:0!important}",
      ".ps-notice-root.is-floating{position:fixed;top:calc(env(safe-area-inset-top,0px) + 8px);right:12px;margin:0;z-index:10050}",
      ".ps-notice-bell{position:relative;width:40px;height:40px;border:1px solid #e1e9e4;border-radius:13px;background:#fff;color:#315c45;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;transition:background .18s,border-color .18s,transform .18s}",
      ".ps-notice-bell:hover{background:#f0f7f2;border-color:#b9d6c3;transform:translateY(-1px)}",
      ".ps-notice-bell svg{width:21px;height:21px;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}",
      ".ps-notice-badge{position:absolute;right:-6px;top:-6px;min-width:19px;height:19px;padding:0 5px;border:2px solid #fff;border-radius:20px;background:#e53935;color:#fff;font:700 10px/15px system-ui,sans-serif;text-align:center;box-sizing:border-box}",
      ".ps-notice-badge[hidden]{display:none}",
      ".ps-notice-panel{position:fixed;z-index:10030;top:68px;right:18px;width:min(410px,calc(100vw - 24px));max-height:min(72vh,620px);display:flex;flex-direction:column;background:#fff;border:1px solid #e2eae5;border-radius:18px;box-shadow:0 16px 48px rgba(25,55,38,.18);overflow:hidden;color:#20352a}",
      ".ps-notice-panel[hidden]{display:none}",
      ".ps-notice-head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:17px 18px;border-bottom:1px solid #edf1ee}",
      ".ps-notice-head strong{font-size:16px;font-weight:750}",
      ".ps-notice-head-actions{display:flex;align-items:flex-end;flex-direction:column;justify-content:center;gap:2px;flex:0 0 auto}",
      ".ps-notice-read-all,.ps-notice-clear{border:0;background:transparent;font:600 12px system-ui,sans-serif;cursor:pointer;padding:5px 7px}",
      ".ps-notice-read-all{color:#387451}",
      ".ps-notice-clear{color:#a34a43}",
      ".ps-notice-read-all:disabled,.ps-notice-clear:disabled{opacity:.4;cursor:default}",
      ".ps-notice-footer{padding:11px 14px;border-top:1px solid #edf1ee;background:#fbfdfb}",
      ".ps-notice-open-all{width:100%;padding:10px 12px;border:1px solid #d6e6da;border-radius:11px;background:#f2f8f3;color:#2f7048;font:650 13px system-ui,sans-serif;cursor:pointer}",
      ".ps-notice-open-all:hover{background:#e8f3eb}",
      ".ps-notice-all-view{position:fixed;inset:0;z-index:10080;display:flex;align-items:center;justify-content:center;padding:24px;background:rgba(14,29,20,.48);backdrop-filter:blur(3px)}",
      ".ps-notice-all-view[hidden]{display:none}",
      ".ps-notice-all-card{width:min(820px,100%);height:min(820px,88vh);display:flex;flex-direction:column;overflow:hidden;background:#fff;border:1px solid #dfe9e2;border-radius:20px;box-shadow:0 24px 80px rgba(0,0,0,.24);color:#20352a}",
      ".ps-notice-all-head{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:20px 24px;border-bottom:1px solid #edf1ee}",
      ".ps-notice-all-head strong{font-size:19px;font-weight:750}",
      ".ps-notice-all-close{border:0;border-radius:10px;background:#f0f5f1;color:#365d43;padding:9px 13px;font:650 13px system-ui,sans-serif;cursor:pointer}",
      ".ps-notice-all-list{flex:1;min-height:0}",
      "body.ps-notice-view-open{overflow:hidden}",
      "@media(max-width:600px){.ps-notice-all-view{padding:0}.ps-notice-all-card{width:100%;height:100%;max-height:none;border:0;border-radius:0}.ps-notice-all-head{padding:16px}.ps-notice-head{padding:14px 15px}.ps-notice-head strong{font-size:15px}}",
      ".ps-notice-read-all:disabled,.ps-notice-clear:disabled{opacity:.4;cursor:default}",
      ".ps-notice-error{padding:10px 14px;background:#fff1ef;color:#96372f;border-bottom:1px solid #f2d5d1;font:12px/1.45 system-ui,sans-serif;overflow-wrap:anywhere}",
      ".ps-notice-error[hidden]{display:none}",
      ".ps-notice-list{overflow:auto;overscroll-behavior:contain}",
      ".ps-notice-item{width:100%;display:flex;align-items:flex-start;gap:11px;padding:14px 16px;border:0;border-bottom:1px solid #f0f3f1;background:#fff;text-align:left;color:inherit;cursor:pointer}",
      ".ps-notice-item:hover{background:#f7faf8}",
      ".ps-notice-item.is-unread{background:#f2f8f4}",
      ".ps-notice-dot{width:8px;height:8px;flex:0 0 8px;margin-top:6px;border-radius:50%;background:transparent}",
      ".ps-notice-item.is-unread .ps-notice-dot{background:#df3d3d;box-shadow:0 0 0 3px rgba(223,61,61,.10)}",
      ".ps-notice-copy{min-width:0;display:flex;flex-direction:column;gap:5px}",
      ".ps-notice-copy strong{font-size:13px;line-height:1.35;font-weight:750}",
      ".ps-notice-copy>span{font-size:12px;line-height:1.45;color:#52645a;overflow-wrap:anywhere}",
      ".ps-notice-copy small{font-size:11px;color:#87958c}",
      ".ps-notice-chevron{margin-left:auto;color:#91a198;font-size:24px;line-height:20px}",
      ".ps-notice-empty{padding:36px 20px;display:flex;align-items:center;flex-direction:column;gap:8px;text-align:center;color:#52645a}",
      ".ps-notice-empty>span{width:38px;height:38px;border-radius:50%;display:grid;place-items:center;background:#edf6ef;color:#398254;font-size:20px}",
      ".ps-notice-empty strong{font-size:14px;color:#294536}",
      ".ps-notice-empty small{font-size:12px;line-height:1.45;color:#829087}",
      "@media(max-width:600px){.ps-notice-panel{top:calc(env(safe-area-inset-top,0px) + 58px);right:10px;width:calc(100vw - 20px);max-height:75vh}.ps-notice-root{margin-right:7px}.ps-notice-bell{width:38px;height:38px}.ps-notice-root.is-floating{margin:0;right:12px}}"
    ].join("");
    document.head.appendChild(style);
  }

  function isVisible(element) {
    if (!element || !element.isConnected) return false;
    var style;
    try {
      style = window.getComputedStyle(element);
    } catch (error) {
      return false;
    }
    return style.display !== "none" &&
      style.visibility !== "hidden" &&
      Number(style.opacity || 1) !== 0 &&
      element.getClientRects().length > 0;
  }

  function findSearch() {
    var exact = document.querySelector("#globalSearchInput") ||
      document.querySelector('#globalSearchBox input[type="search"]');
    if (exact) return exact;
    var selectors = [
      'header input[type="search"]',
      'header input[placeholder*="Поиск"]',
      'header input[aria-label*="Поиск"]',
      '.app-header input[type="search"]',
      '.app-header input[placeholder*="Поиск"]',
      '.topbar input[type="search"]',
      '.topbar input[placeholder*="Поиск"]',
      '[role="banner"] input[type="search"]',
      'input[type="search"]',
      'input[placeholder*="Поиск"]',
      'input[aria-label*="Поиск"]'
    ];
    var candidates = [];
    selectors.forEach(function (selector) {
      document.querySelectorAll(selector).forEach(function (element) {
        if (candidates.indexOf(element) === -1) candidates.push(element);
      });
    });
    return candidates.find(isVisible) || null;
  }

  function setupCompactSearch() {
    var box = document.getElementById("globalSearchBox");
    var topbar = box && box.closest(".topbar");
    var actions = box && box.parentElement;
    if (!box || !actions || !topbar) return;

    box.classList.add("ps-search-overlay");

    // Кнопка «Психология» должна находиться рядом с кнопкой бокового меню,
    // а не в ряду поиска и профиля.
    var homeIcon = topbar.querySelector(".topbar-home") || document.querySelector(".topbar-home");
    var menuButton = topbar.querySelector(".mobile-menu");
    if (homeIcon && menuButton && homeIcon.previousElementSibling !== menuButton) {
      menuButton.insertAdjacentElement("afterend", homeIcon);
    }

    box.style.setProperty("display", "none", "important");

    // Не даём кликам и касаниям внутри поискового окна всплывать к обработчикам шапки.
    if (!box.dataset.psSearchInsideBound) {
      box.dataset.psSearchInsideBound = "1";
      box.addEventListener("click", function (event) {
        event.stopPropagation();
      });
      box.addEventListener("pointerdown", function (event) {
        event.stopPropagation();
      });
      box.addEventListener("touchstart", function (event) {
        event.stopPropagation();
      }, { passive: true });
    }

    function positionSearch() {
      if (!topbar.classList.contains("ps-search-open")) return;
      var profile = document.getElementById("profileMenuWrap");
      var profileRect = profile && profile.getBoundingClientRect();
      var topbarRect = topbar.getBoundingClientRect();
      var rightEdge = profileRect && profileRect.width > 0
        ? profileRect.left - 10
        : window.innerWidth - 14;
      var maxWidth = Math.min(460, Math.max(220, window.innerWidth - 24));
      var width = Math.min(maxWidth, Math.max(180, rightEdge - 12));
      var left = Math.max(12, rightEdge - width);
      box.style.setProperty("position", "fixed", "important");
      box.style.setProperty("left", left + "px", "important");
      box.style.setProperty("right", "auto", "important");
      box.style.setProperty("top", (topbarRect.top + topbarRect.height / 2) + "px", "important");
      box.style.setProperty("width", width + "px", "important");
      box.style.setProperty("max-width", width + "px", "important");
      box.style.setProperty("transform", "translateY(-50%)", "important");
    }

    function setSearchOpen(open) {
      topbar.classList.toggle("ps-search-open", open);
      if (open) {
        box.style.setProperty("display", "flex", "important");
        positionSearch();
      } else {
        box.style.setProperty("display", "none", "important");
        ["position", "left", "right", "top", "width", "max-width", "transform"].forEach(function (name) {
          box.style.removeProperty(name);
        });
      }
      if (searchToggle) {
        searchToggle.setAttribute("aria-expanded", open ? "true" : "false");
        searchToggle.setAttribute("aria-label", open ? "Поиск открыт" : "Открыть поиск");
      }
    }

    if (!searchToggle) {
      searchToggle = document.createElement("button");
      searchToggle.type = "button";
      searchToggle.className = "ps-search-toggle";
      searchToggle.setAttribute("aria-label", "Открыть поиск");
      searchToggle.setAttribute("aria-expanded", "false");
      searchToggle.title = "Поиск";
      searchToggle.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>';
      searchToggle.addEventListener("click", function (event) {
        event.preventDefault();
        event.stopPropagation();
        var opening = !topbar.classList.contains("ps-search-open");
        setSearchOpen(opening);
        if (opening) {
          var input = document.getElementById("globalSearchInput") || box.querySelector("input");
          if (input) {
            // На iOS Safari отложенный focus через requestAnimationFrame
            // часто не вызывает экранную клавиатуру. Фокусируем сразу в жесте.
            try {
              input.focus({ preventScroll: true });
            } catch (focusError) {
              input.focus();
            }
          }
        }
      });
    }

    if (searchToggle.parentElement !== actions) {
      actions.insertBefore(searchToggle, box);
    }

    // Обработчик один на документ, но каждый раз проверяет актуальные DOM-узлы.
    // Нажатия внутри формы поиска (включая input) никогда не закрывают окно.
    if (!document.documentElement.dataset.psSearchOutsideBound) {
      document.documentElement.dataset.psSearchOutsideBound = "1";
      document.addEventListener("click", function (event) {
        var currentBox = document.getElementById("globalSearchBox");
        var currentToggle = document.querySelector(".ps-search-toggle");
        var currentTopbar = currentBox && currentBox.closest(".topbar");
        if (!currentTopbar || !currentTopbar.classList.contains("ps-search-open")) return;
        var path = typeof event.composedPath === "function" ? event.composedPath() : [];
        var target = event.target;
        var clickedInsideSearch = !!(target && (
          (currentBox && (currentBox.contains(target) || path.indexOf(currentBox) !== -1)) ||
          (target.closest && target.closest("#globalSearchBox")) ||
          (currentToggle && (currentToggle.contains(target) || path.indexOf(currentToggle) !== -1))
        ));
        if (clickedInsideSearch) return;

        // Нажатие по виртуальной клавиатуре на мобильных браузерах иногда
        // сопровождается внешним click-событием. Пока поле поиска сохраняет
        // фокус, не считаем такое событие нажатием за пределами окна.
        var activeSearchInput = currentBox && currentBox.querySelector("#globalSearchInput");
        if (activeSearchInput && document.activeElement === activeSearchInput) return;

        currentTopbar.classList.remove("ps-search-open");
        currentBox.style.setProperty("display", "none", "important");
        ["position", "left", "right", "top", "width", "max-width", "transform"].forEach(function (name) {
          currentBox.style.removeProperty(name);
        });
        if (currentToggle) {
          currentToggle.setAttribute("aria-expanded", "false");
          currentToggle.setAttribute("aria-label", "Открыть поиск");
        }
      });
      document.addEventListener("keydown", function (event) {
        if (event.key !== "Escape") return;
        var currentBox = document.getElementById("globalSearchBox");
        var currentTopbar = currentBox && currentBox.closest(".topbar");
        if (!currentTopbar || !currentTopbar.classList.contains("ps-search-open")) return;
        currentTopbar.classList.remove("ps-search-open");
        currentBox.style.setProperty("display", "none", "important");
        ["position", "left", "right", "top", "width", "max-width", "transform"].forEach(function (name) {
          currentBox.style.removeProperty(name);
        });
        var currentToggle = document.querySelector(".ps-search-toggle");
        if (currentToggle) currentToggle.setAttribute("aria-expanded", "false");
      });
      window.addEventListener("resize", function () {
        var currentBox = document.getElementById("globalSearchBox");
        var currentTopbar = currentBox && currentBox.closest(".topbar");
        if (currentTopbar && currentTopbar.classList.contains("ps-search-open")) {
          // Переоценка размеров после поворота телефона/изменения ширины окна.
          var profile = document.getElementById("profileMenuWrap");
          var profileRect = profile && profile.getBoundingClientRect();
          var barRect = currentTopbar.getBoundingClientRect();
          var rightEdge = profileRect && profileRect.width > 0 ? profileRect.left - 10 : window.innerWidth - 14;
          var width = Math.min(460, Math.max(180, rightEdge - 12));
          currentBox.style.setProperty("left", Math.max(12, rightEdge - width) + "px", "important");
          currentBox.style.setProperty("width", width + "px", "important");
          currentBox.style.setProperty("max-width", width + "px", "important");
          currentBox.style.setProperty("top", (barRect.top + barRect.height / 2) + "px", "important");
        }
      });
    }
  }
  function makeSearchShrinkable(anchor, search) {
    if (!anchor) return;
    anchor.classList.add("ps-notice-search-shrink");
    anchor.style.flex = "1 1 0%";
    anchor.style.minWidth = "0";
    anchor.style.width = "auto";
    anchor.style.maxWidth = "100%";

    if (search) {
      search.style.minWidth = "0";
      search.style.width = "100%";
      search.style.maxWidth = "100%";
      var inner = search.parentElement;
      if (inner && inner !== anchor && inner !== document.body) {
        inner.style.minWidth = "0";
      }
    }

    if (anchor.parentElement && anchor.parentElement !== document.body) {
      anchor.parentElement.classList.add("ps-notice-search-parent");
      anchor.parentElement.style.minWidth = "0";
    }
  }

  function findHeaderHost() {
    var selectors = [
      "header .header-actions",
      "header .topbar-actions",
      ".app-header .header-actions",
      ".app-header .topbar-actions",
      ".topbar .header-actions",
      ".topbar .topbar-actions",
      "header",
      '[role="banner"]',
      ".app-header",
      ".topbar",
      ".main-header",
      ".navbar",
      ".top-nav"
    ];
    for (var i = 0; i < selectors.length; i++) {
      var candidates = document.querySelectorAll(selectors[i]);
      for (var j = 0; j < candidates.length; j++) {
        if (isVisible(candidates[j])) return candidates[j];
      }
    }
    return null;
  }

  function ensureAllNotificationsPanel() {
    if (allPanel && allPanel.isConnected) return;
    allPanel = document.createElement("div");
    allPanel.className = "ps-notice-all-view";
    allPanel.hidden = true;
    allPanel.innerHTML = '<section class="ps-notice-all-card" role="dialog" aria-modal="true" aria-label="Все уведомления"><div class="ps-notice-all-head"><strong>Все уведомления</strong><button type="button" class="ps-notice-all-close">Закрыть</button></div><div class="ps-notice-error" role="alert" hidden></div><div class="ps-notice-list ps-notice-all-list"></div></section>';
    allList = allPanel.querySelector(".ps-notice-all-list");
    allErrorBox = allPanel.querySelector(".ps-notice-error");
    allPanel.querySelector(".ps-notice-all-close").addEventListener("click", closeAllNotifications);
    allPanel.addEventListener("click", function (event) {
      if (event.target === allPanel) closeAllNotifications();
      else handleNotificationClick(event);
    });
    document.body.appendChild(allPanel);
  }

  function mount() {
    if (!document.body) return false;

    installStyles();
    setupCompactSearch();

    var search = findSearch();
    var anchor = search
      ? (search.closest("#globalSearchBox,.global-search,.header-search,.search-box,.search-wrap,.search-container,.topbar-search") || search)
      : null;
    var host = findHeaderHost();
    var homeIcon = document.querySelector(".topbar-home");
    var actions = document.getElementById("globalSearchBox")
      ? document.getElementById("globalSearchBox").parentElement
      : null;
    var destination = actions || (homeIcon && homeIcon.parentElement)
      || (anchor && anchor.parentElement) || host;

    if (!destination) {
      if (!root) {
        root = document.createElement("span");
        root.className = "ps-notice-root is-floating";
        root.innerHTML = '<button type="button" class="ps-notice-bell" aria-label="Уведомления" aria-expanded="false" title="Уведомления"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path><path d="M10 21h4"></path></svg><span class="ps-notice-badge" hidden>0</span></button>';
        badge = root.querySelector(".ps-notice-badge");
        root.querySelector("button").addEventListener("click", togglePanel);

        panel = document.createElement("section");
        panel.className = "ps-notice-panel";
        panel.hidden = true;
        panel.setAttribute("aria-label", "Уведомления");
        panel.innerHTML = '<div class="ps-notice-head"><strong>Уведомления</strong><div class="ps-notice-head-actions"><button type="button" class="ps-notice-read-all">Прочитать все</button><button type="button" class="ps-notice-clear" disabled>Очистить</button></div></div><div class="ps-notice-error" role="alert" hidden></div><div class="ps-notice-list"></div><div class="ps-notice-footer"><button type="button" class="ps-notice-open-all">Открыть все уведомления</button></div>';
        errorBox = panel.querySelector(".ps-notice-error");
        list = panel.querySelector(".ps-notice-list");
        panel.querySelector(".ps-notice-read-all").addEventListener("click", markAllRead);
        panel.querySelector(".ps-notice-clear").addEventListener("click", clearAllNotifications);
        panel.querySelector(".ps-notice-open-all").addEventListener("click", openAllNotifications);
        panel.addEventListener("click", handleNotificationClick);

        document.body.appendChild(root);
        document.body.appendChild(panel);
        ensureAllNotificationsPanel();

        document.addEventListener("click", function (event) {
          if (opened && !panel.contains(event.target) && !root.contains(event.target)) closePanel();
        });
        document.addEventListener("keydown", function (event) {
          if (event.key === "Escape" && opened) closePanel();
          if (event.key === "Escape" && allPanel && !allPanel.hidden) closeAllNotifications();
        });
        document.addEventListener("visibilitychange", function () {
          if (!document.hidden) load();
        });

        load();
        refreshTimer = window.setInterval(load, 45000);
      }
      root.classList.add("is-floating");
      root.style.display = "inline-flex";
      root.style.visibility = "visible";
      if (root.parentElement !== document.body) document.body.appendChild(root);
      if (panel && panel.parentElement !== document.body) document.body.appendChild(panel);
      ensureAllNotificationsPanel();
      return true;
    }

    if (!root) {
      root = document.createElement("span");
      root.className = "ps-notice-root";
      root.innerHTML = '<button type="button" class="ps-notice-bell" aria-label="Уведомления" aria-expanded="false" title="Уведомления"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path><path d="M10 21h4"></path></svg><span class="ps-notice-badge" hidden>0</span></button>';
      badge = root.querySelector(".ps-notice-badge");
      root.querySelector("button").addEventListener("click", togglePanel);

      panel = document.createElement("section");
      panel.className = "ps-notice-panel";
      panel.hidden = true;
      panel.setAttribute("aria-label", "Уведомления");
      panel.innerHTML = '<div class="ps-notice-head"><strong>Уведомления</strong><div class="ps-notice-head-actions"><button type="button" class="ps-notice-read-all">Прочитать все</button><button type="button" class="ps-notice-clear" disabled>Очистить</button></div></div><div class="ps-notice-error" role="alert" hidden></div><div class="ps-notice-list"></div><div class="ps-notice-footer"><button type="button" class="ps-notice-open-all">Открыть все уведомления</button></div>';
      errorBox = panel.querySelector(".ps-notice-error");
        list = panel.querySelector(".ps-notice-list");
      panel.querySelector(".ps-notice-read-all").addEventListener("click", markAllRead);
        panel.querySelector(".ps-notice-clear").addEventListener("click", clearAllNotifications);
        panel.querySelector(".ps-notice-open-all").addEventListener("click", openAllNotifications);
      panel.addEventListener("click", handleNotificationClick);

      document.body.appendChild(panel);
      document.addEventListener("click", function (event) {
        if (opened && !panel.contains(event.target) && !root.contains(event.target)) closePanel();
      });
      document.addEventListener("keydown", function (event) {
        if (event.key === "Escape" && opened) closePanel();
          if (event.key === "Escape" && allPanel && !allPanel.hidden) closeAllNotifications();
      });
      document.addEventListener("visibilitychange", function () {
        if (!document.hidden) load();
      });
      load();
      refreshTimer = window.setInterval(load, 45000);
    }

    root.classList.remove("is-floating");
    root.style.display = "inline-flex";
    root.style.visibility = "visible";

    var searchBox = document.getElementById("globalSearchBox");
    if (searchBox && searchBox.parentElement === destination) {
      // Ряд: лупа → уведомления → скрываемая форма поиска → дата (если есть)
      // → «Психология» → аватар. Форма поиска при открытии располагается поверх ряда.
      if (root.parentElement !== destination || searchToggle.nextElementSibling !== root) {
        destination.insertBefore(root, searchBox);
      }
    } else if (homeIcon && homeIcon.parentElement === destination) {
      if (root.parentElement !== destination || root.nextElementSibling !== homeIcon) {
        destination.insertBefore(root, homeIcon);
      }
    } else if (root.parentElement !== destination) {
      destination.insertBefore(root, destination.firstChild);
    }

    if (panel.parentElement !== document.body) document.body.appendChild(panel);
    // Окно полного списка создаётся для любого типа шапки и любой роли.
    ensureAllNotificationsPanel();
    return true;
  }

  mount();

  // Шапка PsySpace может перестраиваться после загрузки и при смене мобильной ориентации.
  // Повторно размещаем колокольчик рядом с видимым поиском, не создавая дубликаты.
  var mountObserver = new MutationObserver(function () {
    mount();
  });
  mountObserver.observe(document.documentElement, { childList: true, subtree: true });
  window.addEventListener("resize", mount);
  window.addEventListener("orientationchange", function () {
    window.setTimeout(mount, 100);
  });
  window.setTimeout(mount, 500);
  window.setTimeout(mount, 1800);
});

/* Временное подключение психолога из профиля классного руководителя. */
window.PsySpaceExtensions.register("profile-access", function (app) {
  "use strict";

  var user = typeof app.getCurrentUser === "function" ? app.getCurrentUser() : null;
  var dropdown = document.getElementById("profileDropdown");
  var settingsButton = document.getElementById("profileSettingsAction");
  var logoutButton = document.getElementById("logoutAction");
  if (!user || !dropdown || !logoutButton) return;

  var divider = dropdown.querySelector(".dropdown-divider");
  if (!divider) return;

  var isConnected = !!user.acting_as;
  if (settingsButton) settingsButton.hidden = user.role !== "admin";
  logoutButton.hidden = isConnected;

  var connectButton = document.createElement("button");
  connectButton.type = "button";
  connectButton.className = "dropdown-item ps-profile-switch-action";
  connectButton.innerHTML = '<span aria-hidden="true">⇄</span> Подключить психолога';
  connectButton.hidden = !["admin", "class_teacher"].includes(user.role) || isConnected;

  var disconnectButton = document.createElement("button");
  disconnectButton.type = "button";
  disconnectButton.className = "dropdown-item ps-profile-switch-action";
  disconnectButton.innerHTML = '<span aria-hidden="true">↩</span> Отключить психолога';
  disconnectButton.hidden = !isConnected;

  dropdown.insertBefore(connectButton, divider);
  dropdown.insertBefore(disconnectButton, divider);

  var style = document.createElement("style");
  style.id = "psyspaceProfileSwitchStyles";
  style.textContent = [
    ".dropdown-item[hidden]{display:none!important}",
    ".ps-profile-switch-action{color:#236b48;font-weight:750}",
    ".ps-profile-switch-action span{width:17px;text-align:center;color:#2c8a59}",
    ".ps-profile-switch-overlay{position:fixed;inset:0;z-index:2200;display:grid;place-items:center;padding:18px;background:radial-gradient(circle at 18% 10%,rgba(90,164,116,.2),transparent 36%),rgba(11,31,22,.66);backdrop-filter:blur(7px);overflow:auto}",
    ".ps-profile-switch-overlay[hidden]{display:none!important}",
    ".ps-profile-switch-dialog{width:min(460px,100%);padding:25px;border:1px solid #dcebe0;border-radius:22px;background:linear-gradient(160deg,#fff 0%,#f5faf6 100%);box-shadow:0 28px 90px rgba(7,30,19,.34)}",
    ".ps-profile-switch-mark{display:grid;place-items:center;width:48px;height:48px;margin-bottom:16px;border:1px solid #cce5d2;border-radius:15px;background:linear-gradient(145deg,#e7f6eb,#cfe9d6);color:#28764c;font-size:23px;box-shadow:0 6px 16px rgba(38,112,68,.12)}",
    ".ps-profile-switch-dialog h2{margin:0;color:#1f4933;font-size:21px;letter-spacing:-.35px}",
    ".ps-profile-switch-dialog>p{margin:7px 0 19px;color:#718078;font-size:12px;line-height:1.6}",
    ".ps-profile-switch-field{display:grid;gap:7px;margin:13px 0}",
    ".ps-profile-switch-field label{color:#3d5948;font-size:11px;font-weight:800}",
    ".ps-profile-switch-field input{width:100%;min-height:45px;padding:11px 13px;border:1px solid #d7e5da;border-radius:11px;background:#fff;color:#243a2d;font:inherit;font-size:13px;outline:none;transition:border-color .18s,box-shadow .18s}",
    ".ps-profile-switch-field input:focus{border-color:#65a77a;box-shadow:0 0 0 3px rgba(72,151,94,.13)}",
    ".ps-profile-switch-status{min-height:20px;margin:8px 0;color:#a34a40;font-size:11px;line-height:1.45}",
    ".ps-profile-switch-footer{display:flex;justify-content:flex-end;gap:9px;margin-top:16px}",
    ".ps-profile-switch-footer button{min-height:42px;padding:10px 15px;border-radius:10px;font-size:12px;font-weight:750}",
    ".ps-profile-switch-cancel{border:1px solid #dce7de;background:#fff;color:#53675a}",
    ".ps-profile-switch-submit{border:1px solid #236d48;background:linear-gradient(135deg,#2e8959,#1d6544);color:#fff;box-shadow:0 5px 14px rgba(35,112,69,.2)}",
    ".ps-profile-switch-submit:disabled{opacity:.6;cursor:wait}"
  ].join("\n");

  style.textContent += `
    #openFrontTestCreate{position:relative;isolation:isolate;overflow:hidden;min-height:166px;padding:21px 22px;border:1px solid #286b4b;background:radial-gradient(circle at 90% 8%,rgba(145,213,165,.22),transparent 31%),linear-gradient(132deg,#173d30 0%,#205b40 54%,#28764d 100%);box-shadow:0 12px 28px rgba(24,79,49,.17),inset 0 1px 0 rgba(255,255,255,.13);transition:transform .2s,border-color .2s,box-shadow .2s,filter .2s}
    #openFrontTestCreate:before{content:"";position:absolute;z-index:-1;width:230px;height:230px;right:-72px;bottom:-155px;border:1px solid rgba(221,255,229,.17);border-radius:50%;box-shadow:0 0 0 22px rgba(221,255,229,.045),0 0 0 48px rgba(221,255,229,.035),0 0 0 76px rgba(221,255,229,.025);pointer-events:none}
    #openFrontTestCreate:after{content:"ЕДИНЫЙ ЗАПУСК";position:absolute;top:18px;right:58px;padding:6px 9px;border:1px solid rgba(218,249,225,.24);border-radius:999px;background:rgba(230,255,237,.09);color:#d9f4df;font-size:8px;font-weight:850;letter-spacing:1.15px}
    #openFrontTestCreate:hover{border-color:#7dc697;transform:translateY(-3px);filter:saturate(1.08);box-shadow:0 18px 36px rgba(24,79,49,.23),inset 0 1px 0 rgba(255,255,255,.17)}
    #openFrontTestCreate:focus-visible{outline:3px solid #a9e2b8;outline-offset:3px}
    #openFrontTestCreate .class-card-icon{width:45px;height:45px;border:1px solid rgba(225,255,231,.2);border-radius:14px;background:linear-gradient(145deg,rgba(233,255,238,.2),rgba(233,255,238,.08));color:#e8ffed;font-size:21px;box-shadow:inset 0 1px 0 rgba(255,255,255,.13),0 5px 13px rgba(8,34,21,.13)}
    #openFrontTestCreate .class-card-icon svg{width:24px;height:24px}
    #openFrontTestCreate strong{position:relative;z-index:1;max-width:calc(100% - 24px);color:#fff;font-size:clamp(17px,2vw,21px);font-weight:850;letter-spacing:-.3px;line-height:1.25}
    #openFrontTestCreate>span:nth-of-type(2){position:relative;z-index:1;max-width:470px;color:#d7eee0;font-size:11px;line-height:1.55}
    #openFrontTestCreate .class-card-arrow{top:16px;right:17px;display:grid;place-items:center;width:31px;height:31px;border:1px solid rgba(228,255,234,.22);border-radius:10px;background:rgba(235,255,240,.1);color:#f1fff3;font-size:18px}
    #openFrontTestCreate:hover .class-card-arrow{border-color:rgba(235,255,240,.5);background:rgba(235,255,240,.2);color:#fff}
    @media(max-width:600px){#openFrontTestCreate{min-height:154px;padding:18px}#openFrontTestCreate:after{top:16px;right:54px;font-size:7px;letter-spacing:.8px}#openFrontTestCreate strong{max-width:100%;font-size:17px}#openFrontTestCreate>span:nth-of-type(2){max-width:100%;font-size:10px}}
  `;
  document.head.appendChild(style);

  var overlay = document.createElement("div");
  overlay.className = "ps-profile-switch-overlay";
  overlay.hidden = true;
  var canConnectOwnAdmin = user.role === "class_teacher";
  var credentialsDescription = canConnectOwnAdmin
    ? "Введите данные своей активной учётной записи администратора. Также можно подключить отдельную учётную запись психолога. Исходный профиль классного руководителя сохранится — после работы вы сможете вернуться к нему."
    : "Введите данные активной учётной записи психолога. После подключения вы временно перейдёте в его рабочее пространство. Исходная сессия сохранится, и вы сможете вернуться в свой аккаунт.";
  var credentialsLabel = canConnectOwnAdmin ? "Логин администратора / психолога" : "Логин психолога";
  var passwordLabel = canConnectOwnAdmin ? "Пароль администратора / психолога" : "Пароль психолога";

  overlay.innerHTML = '<section class="ps-profile-switch-dialog" role="dialog" aria-modal="true" aria-labelledby="psProfileSwitchTitle">' +
    '<div class="ps-profile-switch-mark" aria-hidden="true">⇄</div>' +
    '<h2 id="psProfileSwitchTitle">Подключить психолога</h2>' +
    '<p>' + credentialsDescription + '</p>' +
    '<form class="ps-profile-switch-form">' +
    '<div class="ps-profile-switch-field"><label for="psProfileSwitchLogin">' + credentialsLabel + '</label><input id="psProfileSwitchLogin" name="login" type="text" autocomplete="username" maxlength="190" required></div>' +
    '<div class="ps-profile-switch-field"><label for="psProfileSwitchPassword">' + passwordLabel + '</label><input id="psProfileSwitchPassword" name="password" type="password" autocomplete="current-password" maxlength="4096" required></div>' +
    '<div class="ps-profile-switch-status" role="status" aria-live="polite"></div>' +
    '<div class="ps-profile-switch-footer"><button class="ps-profile-switch-cancel" type="button">Отмена</button><button class="ps-profile-switch-submit" type="submit">Подключиться</button></div>' +
    '</form></section>';
  document.body.appendChild(overlay);

  var form = overlay.querySelector("form");
  var status = overlay.querySelector(".ps-profile-switch-status");
  var submit = overlay.querySelector(".ps-profile-switch-submit");
  var loginInput = overlay.querySelector('[name="login"]');
  var passwordInput = overlay.querySelector('[name="password"]');

  function closeDialog() {
    overlay.hidden = true;
    form.reset();
    status.textContent = "";
  }
  function openDialog() {
    var menu = document.getElementById("profileDropdown");
    var trigger = document.getElementById("profileAction");
    if (menu) menu.hidden = true;
    if (trigger) trigger.setAttribute("aria-expanded", "false");
    overlay.hidden = false;
    window.setTimeout(function () { loginInput.focus(); }, 30);
  }

  connectButton.addEventListener("click", openDialog);
  overlay.querySelector(".ps-profile-switch-cancel").addEventListener("click", closeDialog);
  overlay.addEventListener("click", function (event) {
    if (event.target === overlay) closeDialog();
  });
  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && !overlay.hidden) closeDialog();
  });

  form.addEventListener("submit", async function (event) {
    event.preventDefault();
    var login = loginInput.value.trim();
    var password = passwordInput.value;
    if (!login || !password) return;
    submit.disabled = true;
    status.style.color = "#718078";
    status.textContent = "Проверяем учётную запись психолога…";
    try {
      await app.apiRequest("api/auth/switch-psychologist.php", {
        method: "POST",
        body: JSON.stringify({ action: "connect", login: login, password: password })
      });
      passwordInput.value = "";
      status.textContent = "Подключение выполнено. Открываем рабочее пространство…";
      window.location.reload();
    } catch (error) {
      status.style.color = "#a34a40";
      status.textContent = error && error.message === "invalid_credentials"
        ? (canConnectOwnAdmin
          ? "Не удалось подключиться. Проверьте логин и пароль активной учётной записи администратора или психолога."
          : "Не удалось подключиться. Проверьте логин и пароль активной учётной записи психолога.")
        : error && error.message === "forbidden"
          ? "Подключение доступно только из исходного аккаунта администратора или классного руководителя."
          : "Не удалось подключить психолога. Проверьте соединение и повторите попытку.";
      submit.disabled = false;
    }
  });

  disconnectButton.addEventListener("click", async function () {
    var menu = document.getElementById("profileDropdown");
    var trigger = document.getElementById("profileAction");
    if (menu) menu.hidden = true;
    if (trigger) trigger.setAttribute("aria-expanded", "false");
    disconnectButton.disabled = true;
    try {
      await app.apiRequest("api/auth/switch-psychologist.php", {
        method: "POST",
        body: JSON.stringify({ action: "disconnect" })
      });
      window.location.reload();
    } catch (error) {
      disconnectButton.disabled = false;
      if (error && error.message === "teacher_account_unavailable") {
        window.location.replace("login.html?reason=session");
        return;
      }
      window.alert("Не удалось отключить психолога и вернуться в исходный аккаунт. Повторите попытку.");
    }
  });
});

