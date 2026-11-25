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
    if (window.psyspaceDesktop && typeof window.psyspaceDesktop.syncNotifications === "function") {
      try { window.psyspaceDesktop.syncNotifications(notificationItems); }
      catch (desktopError) { console.warn("[PsySpace desktop] Не удалось передать уведомления Windows:", desktopError); }
    }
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

  function handleDesktopNotificationClick(id) {
    function openItem(item) {
      if (!item) return;
      var markPromise = item.is_read ? Promise.resolve() : markRead(item.id);
      markPromise.then(function () {
        return openTarget(item.target_page, item.target_date, item.related_id);
      }).then(function () {
        return request("GET").then(applyData);
      }).catch(function (error) {
        console.error("[PsySpace desktop] Не удалось открыть уведомление:", error);
      });
    }
    var found = notificationItems.find(function (item) { return Number(item.id) === Number(id); });
    if (found) { openItem(found); return; }
    request("GET").then(function (data) {
      applyData(data);
      openItem(notificationItems.find(function (item) { return Number(item.id) === Number(id); }));
    }).catch(showRequestError);
  }

  if (window.psyspaceDesktop && typeof window.psyspaceDesktop.onNotificationClick === "function") {
    window.psyspaceDesktop.onNotificationClick(handleDesktopNotificationClick);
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
      ".ps-notice-root{margin:0 8px!important}",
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

    var host = findHeaderHost();
    var homeIcon = document.querySelector(".topbar-home");
    var topbar = homeIcon && homeIcon.closest(".topbar");
    var destination = topbar && topbar.querySelector(".top-actions")
      ? topbar.querySelector(".top-actions")
      : host;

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

    var profileWrap = destination.querySelector("#profileMenuWrap");
    if (profileWrap) {
      if (root.parentElement !== destination || root.nextElementSibling !== profileWrap) {
        destination.insertBefore(root, profileWrap);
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
  // Повторно размещаем колокольчик в шапке, не создавая дубликаты.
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



/* Общая папка входящих заявок на консультацию для психологов и администратора. */
window.PsySpaceExtensions.register("consultation-requests-inbox", function (app) {
  "use strict";

  var user = app.getCurrentUser && app.getCurrentUser();
  if (!user || !["admin", "psychologist"].includes(String(user.role || ""))) return;

  var page = app.byId("page-consultations");
  var landing = app.byId("consultationsLanding");
  var classFolders = app.byId("consultationsClassesDropdown");
  if (!page || !landing || !classFolders || page.querySelector("#consultationRequestsFolder")) return;

  var style = document.createElement("style");
  style.textContent = [
    ".consultation-requests-entry{position:relative;overflow:hidden;border-color:#c9dfcf;background:linear-gradient(145deg,#fff 0%,#f5fbf6 58%,#eaf5ed 100%);}",
    ".consultation-requests-entry:before{content:'';position:absolute;inset:0 auto 0 0;width:4px;background:linear-gradient(180deg,#4a9b65,#267344);}",
    ".consultation-requests-entry .class-card-icon{background:linear-gradient(145deg,#dff2e4,#c7e7d0);color:#27643c;}",
    ".consultation-requests-count{display:inline-flex;align-items:center;justify-content:center;min-width:28px;height:25px;margin-top:5px;padding:0 9px;border-radius:999px;background:#e0f1e4;color:#27643c;font-size:11px;font-weight:850;}",
    ".consultation-requests-count.is-empty{background:#eef2ee;color:#78857b;}",
    ".consultation-requests-page{margin-top:18px;}",
    ".consultation-requests-head{display:flex;align-items:center;justify-content:space-between;gap:14px;margin:18px 0 16px;}",
    ".consultation-requests-head h3{margin:0;color:#294b37;font-size:20px;}",
    ".consultation-requests-head p{margin:5px 0 0;color:#718078;font-size:12px;line-height:1.5;}",
    ".consultation-requests-list{display:grid;gap:12px;}",
    ".consultation-request-card{padding:17px;border:1px solid #dce9df;border-radius:16px;background:linear-gradient(145deg,#fff,#f8fcf8);box-shadow:0 5px 18px rgba(35,75,50,.055);}",
    ".consultation-request-card-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;}",
    ".consultation-request-card h4{margin:0;color:#294b37;font-size:15px;line-height:1.4;}",
    ".consultation-request-status{flex:0 0 auto;padding:6px 9px;border-radius:999px;background:#fff3dc;color:#95631b;font-size:10px;font-weight:850;}",
    ".consultation-request-meta{display:flex;flex-wrap:wrap;gap:7px;margin-top:11px;}",
    ".consultation-request-meta span{padding:6px 9px;border-radius:8px;background:#f0f5f1;color:#52685a;font-size:11px;}",
    ".consultation-request-note{margin:12px 0 0;padding:11px 12px;border-left:3px solid #a8cdb0;border-radius:0 9px 9px 0;background:#f4faf5;color:#53685a;font-size:12px;line-height:1.55;white-space:pre-wrap;}",
    ".consultation-request-actions{display:flex;flex-wrap:wrap;gap:9px;margin-top:14px;}",
    ".consultation-request-actions button{min-height:39px;}",
    ".consultation-requests-state{padding:24px 16px;border:1px dashed #cbdccf;border-radius:14px;background:#fbfefb;color:#718078;text-align:center;font-size:13px;line-height:1.6;}",
    "@media(max-width:620px){.consultation-requests-head{align-items:flex-start;flex-direction:column}.consultation-request-card{padding:14px}.consultation-request-card-head{flex-direction:column}.consultation-request-actions{display:grid;grid-template-columns:1fr}.consultation-request-actions button{width:100%}}"
  ].join("\n");
  document.head.appendChild(style);

  var entry = document.createElement("button");
  entry.type = "button";
  entry.className = "class-card consultation-requests-entry";
  entry.id = "openConsultationRequests";
  var icon = document.createElement("span");
  icon.className = "class-card-icon";
  icon.textContent = "📥";
  var title = document.createElement("strong");
  title.textContent = "Заявки на консультацию";
  var description = document.createElement("span");
  description.textContent = user.role === "psychologist"
    ? "Входящие запросы, адресованные вам"
    : "Все поступившие запросы на консультацию";
  var count = document.createElement("span");
  count.className = "consultation-requests-count";
  count.textContent = "Загрузка…";
  count.setAttribute("aria-live", "polite");
  var arrow = document.createElement("span");
  arrow.className = "class-card-arrow";
  arrow.textContent = "↗";
  entry.append(icon, title, description, count, arrow);
  landing.append(entry);

  var folder = document.createElement("section");
  folder.className = "work-classes-page consultation-requests-page";
  folder.id = "consultationRequestsFolder";
  folder.hidden = true;

  var backbar = document.createElement("div");
  backbar.className = "folder-backbar";
  var back = document.createElement("button");
  back.type = "button";
  back.className = "secondary-btn";
  back.textContent = "← Консультирование";
  backbar.append(back);

  var head = document.createElement("div");
  head.className = "consultation-requests-head";
  var headCopy = document.createElement("div");
  var heading = document.createElement("h3");
  heading.textContent = "Входящие заявки";
  var subtitle = document.createElement("p");
  subtitle.textContent = user.role === "psychologist"
    ? "Здесь собраны заявки, направленные вам. Подтвердите выбранное время, чтобы внести консультацию в календарь."
    : "Все новые заявки школы. После подтверждения запись появится в общем календаре.";
  headCopy.append(heading, subtitle);
  var refresh = document.createElement("button");
  refresh.type = "button";
  refresh.className = "secondary-btn";
  refresh.textContent = "↻ Обновить";
  head.append(headCopy, refresh);

  var list = document.createElement("div");
  list.className = "consultation-requests-list";
  list.setAttribute("aria-live", "polite");
  folder.append(backbar, head, list);
  landing.parentNode.insertBefore(folder, classFolders);

  (function addMaxRequestModalStyles() {
    if (document.getElementById("consultationMaxRequestModalStyles")) return;
    var style = document.createElement("style");
    style.id = "consultationMaxRequestModalStyles";
    style.textContent = ".consultation-max-request-overlay{position:fixed;inset:0;z-index:12000;display:flex;align-items:center;justify-content:center;padding:18px;background:rgba(8,27,17,.68);backdrop-filter:blur(7px);overflow:auto}.consultation-max-request-dialog{width:min(520px,100%);padding:24px;border:1px solid #d9e9dd;border-radius:22px;background:linear-gradient(155deg,#fff,#f1f9f3);box-shadow:0 26px 90px rgba(8,30,17,.38)}.consultation-max-request-eyebrow{margin:0 0 7px;color:#579069;font-size:10px;font-weight:850;letter-spacing:1.1px}.consultation-max-request-title{margin:0;color:#234b32;font-size:22px;line-height:1.3}.consultation-max-request-description{margin:11px 0 18px;color:#718078;font-size:13px;line-height:1.6}.consultation-max-request-label{display:block;color:#294b37;font-size:12px;font-weight:750}.consultation-max-request-input{display:block;width:100%;box-sizing:border-box;min-height:48px;margin-top:7px;padding:12px 13px;border:1px solid #cbded0;border-radius:12px;background:#fff;color:#1d3028;font:inherit;font-size:14px}.consultation-max-request-input:focus{outline:0;border-color:#4c9b68;box-shadow:0 0 0 3px rgba(76,155,104,.13)}.consultation-max-request-error{min-height:18px;margin-top:7px;color:#b3483f;font-size:11px}.consultation-max-request-actions{display:flex;justify-content:flex-end;gap:9px;margin-top:17px}.consultation-max-request-actions button{min-height:43px;padding:10px 16px;border-radius:11px;font-size:12px;font-weight:750}@media(max-width:520px){.consultation-max-request-dialog{padding:19px}.consultation-max-request-actions{display:grid;grid-template-columns:1fr 1fr}.consultation-max-request-actions button{padding:10px 8px}}";
    document.head.append(style);
  })();

  function stateMessage(message) {
    list.replaceChildren();
    var state = document.createElement("div");
    state.className = "consultation-requests-state";
    state.textContent = message;
    list.append(state);
  }

  function dateLabel(value) {
    if (!value) return "Дата не указана";
    var date = new Date(String(value).replace(" ", "T"));
    if (Number.isNaN(date.getTime())) return String(value);
    return new Intl.DateTimeFormat("ru-RU", {
      day: "2-digit", month: "long", year: "numeric",
      hour: "2-digit", minute: "2-digit"
    }).format(date);
  }

  function appendMeta(card, label, value) {
    if (!value) return;
    var item = document.createElement("span");
    item.textContent = label + ": " + value;
    card.append(item);
  }

  function requestMaxMeetingUrl() {
    return new Promise(function (resolve) {
      var overlay = document.createElement("div");
      overlay.className = "consultation-max-request-overlay";
      var dialog = document.createElement("section");
      dialog.className = "consultation-max-request-dialog";
      dialog.setAttribute("role", "dialog");
      dialog.setAttribute("aria-modal", "true");
      dialog.setAttribute("aria-labelledby", "consultationMaxRequestTitle");

      var eyebrow = document.createElement("div");
      eyebrow.className = "consultation-max-request-eyebrow";
      eyebrow.textContent = "ОНЛАЙН-КОНСУЛЬТАЦИЯ · MAX";
      var title = document.createElement("h3");
      title.id = "consultationMaxRequestTitle";
      title.className = "consultation-max-request-title";
      title.textContent = "Введите ссылку на комнату MAX";
      var description = document.createElement("p");
      description.className = "consultation-max-request-description";
      description.textContent = "Создайте комнату для встречи в MAX и вставьте сюда ссылку. Заявка будет подтверждена только после нажатия кнопки ниже.";
      var label = document.createElement("label");
      label.className = "consultation-max-request-label";
      label.textContent = "Ссылка на комнату";
      var input = document.createElement("input");
      input.type = "url";
      input.className = "consultation-max-request-input";
      input.placeholder = "https://max.ru/…";
      input.autocomplete = "url";
      input.inputMode = "url";
      input.maxLength = 1000;
      label.append(input);
      var errorText = document.createElement("div");
      errorText.className = "consultation-max-request-error";
      errorText.setAttribute("aria-live", "polite");
      var actions = document.createElement("div");
      actions.className = "consultation-max-request-actions";
      var cancel = document.createElement("button");
      cancel.type = "button";
      cancel.className = "secondary-btn";
      cancel.textContent = "Отмена";
      var submit = document.createElement("button");
      submit.type = "button";
      submit.className = "primary-btn";
      submit.textContent = "Подтвердить заявку";
      actions.append(cancel, submit);
      dialog.append(eyebrow, title, description, label, errorText, actions);
      overlay.append(dialog);

      var closed = false;
      function finish(value) {
        if (closed) return;
        closed = true;
        document.removeEventListener("keydown", onKey);
        overlay.remove();
        resolve(value);
      }
      function onKey(event) {
        if (event.key === "Escape") finish(null);
      }
      cancel.addEventListener("click", function () { finish(null); });
      overlay.addEventListener("click", function (event) {
        if (event.target === overlay) finish(null);
      });
      submit.addEventListener("click", function () {
        var value = input.value.trim();
        if (!value) {
          errorText.textContent = "Сначала вставьте ссылку на комнату MAX.";
          input.focus();
          return;
        }
        var parsed;
        try { parsed = new URL(value); } catch (error) {
          errorText.textContent = "Проверьте правильность ссылки.";
          input.focus();
          return;
        }
        var host = parsed.hostname.toLowerCase();
        if (parsed.protocol !== "https:" || !(host === "max.ru" || host.endsWith(".max.ru"))) {
          errorText.textContent = "Укажите HTTPS-ссылку с доменом max.ru.";
          input.focus();
          return;
        }
        finish(value);
      });
      document.addEventListener("keydown", onKey);
      document.body.append(overlay);
      window.setTimeout(function () { input.focus(); }, 40);
    });
  }

  async function postSchedule(row, button) {
    // Для MAX сначала запрашиваем ссылку. До её ввода запрос на изменение заявки не отправляем.
    var meetingUrl = "";
    if (String(row.consultation_mode || "").trim().toLowerCase() === "online") {
      meetingUrl = await requestMaxMeetingUrl();
      if (meetingUrl === null) return;
    }

    button.disabled = true;
    button.textContent = "Подтверждаем…";
    var body = new FormData();
    body.append("action", "schedule");
    body.append("id", String(row.id));
    body.append("provider_id", String(row.provider_id));
    body.append("desired_datetime", String(row.desired_datetime || ""));
    if (meetingUrl) body.append("meeting_url", meetingUrl);
    try {
      var response = await fetch("api/consultations.php", {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store",
        headers: {
          "Accept": "application/json",
          "X-CSRF-TOKEN": app.getCsrfToken ? app.getCsrfToken() : ""
        },
        body: body
      });
      var data = await response.json().catch(function () { return null; });
      if (!response.ok || !data || !data.ok) {
        var error = new Error(data && data.error ? data.error : "request_failed");
        error.status = response.status;
        throw error;
      }
      await loadRequests();
      if (typeof app.loadCalendar === "function") {
        try { await app.loadCalendar(); } catch (ignore) {}
      }
    } catch (error) {
      button.disabled = false;
      button.textContent = "Подтвердить запись";
      var messages = {
        invalid_max_link: "Укажите корректную HTTPS-ссылку на комнату MAX.",
        slot_taken: "Это время уже занято. Заявка осталась неподтверждённой.",
        day_full: "На эту дату уже назначено максимально допустимое число консультаций.",
        request_not_pending: "Эта заявка уже обработана или изменена другим сотрудником.",
        forbidden: "У вас нет права подтверждать эту заявку."
      };
      window.alert(messages[error.message] || "Не удалось подтвердить заявку. Заявка не была изменена.");
    }
  }

  function renderRequests(rows) {
    list.replaceChildren();
    if (!rows.length) {
      stateMessage("Новых заявок пока нет. Когда классный руководитель отправит запрос, он появится здесь.");
      return;
    }
    rows.forEach(function (row) {
      var card = document.createElement("article");
      card.className = "consultation-request-card";
      var cardHead = document.createElement("div");
      cardHead.className = "consultation-request-card-head";
      var participant = document.createElement("h4");
      participant.textContent = row.participant_label || "Участник консультации";
      var status = document.createElement("span");
      status.className = "consultation-request-status";
      status.textContent = "Ожидает подтверждения";
      cardHead.append(participant, status);
      card.append(cardHead);

      var meta = document.createElement("div");
      meta.className = "consultation-request-meta";
      appendMeta(meta, "Класс", row.class_name);
      appendMeta(meta, "Желаемое время", dateLabel(row.desired_datetime));
      appendMeta(meta, "Заявитель", row.requester_name);
      appendMeta(meta, "Психолог", row.provider_name || "Не назначен");
      card.append(meta);
      var format = document.createElement("span");
      format.className = "consultation-request-format" + (row.consultation_mode === "online" ? " is-online" : "");
      format.textContent = row.consultation_mode === "online" ? "Онлайн · MAX" : "Очная консультация";
      card.append(format);

      if (row.request_text) {
        var note = document.createElement("div");
        note.className = "consultation-request-note";
        note.textContent = "Тема обращения: " + row.request_text;
        card.append(note);
      }

      var actions = document.createElement("div");
      actions.className = "consultation-request-actions";
      var canConfirm = user.role === "admin" ||
        (user.role === "psychologist" && Number(row.provider_id) === Number(user.id));
      if (canConfirm) {
        var confirm = document.createElement("button");
        confirm.type = "button";
        confirm.className = "primary-btn";
        confirm.textContent = "Подтвердить запись";
        confirm.addEventListener("click", function () { postSchedule(row, confirm); });
        actions.append(confirm);
        card.append(actions);
      } else {
        var assigned = document.createElement("p");
        assigned.className = "consultation-request-note";
        assigned.textContent = row.provider_name
          ? "Заявка назначена психологу " + row.provider_name + ". Подтвердить её может только назначенный специалист или администратор."
          : "Психолог для этой заявки ещё не назначен. Подтвердить запись может администратор.";
        card.append(assigned);
      }
      list.append(card);
    });
  }

  async function loadRequests() {
    count.textContent = "…";
    count.classList.remove("is-empty");
    if (list.isConnected) stateMessage("Загружаем входящие заявки…");
    try {
      var data = await app.apiRequest("api/consultations.php?requests=1");
      var rows = Array.isArray(data.requests) ? data.requests : [];
      count.textContent = rows.length ? String(rows.length) + " новых" : "Нет новых заявок";
      count.classList.toggle("is-empty", rows.length === 0);
      renderRequests(rows);
    } catch (error) {
      count.textContent = "Ошибка загрузки";
      count.classList.add("is-empty");
      if (list.isConnected) stateMessage("Не удалось загрузить заявки. Обновите страницу или повторите попытку позже.");
    }
  }

  function openFolder() {
    landing.hidden = true;
    classFolders.hidden = true;
    folder.hidden = false;
    window.scrollTo({ top: 0, behavior: "smooth" });
    loadRequests();
  }
  function closeFolder() {
    folder.hidden = true;
    landing.hidden = false;
    classFolders.hidden = true;
    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  entry.addEventListener("click", openFolder);
  back.addEventListener("click", closeFolder);
  refresh.addEventListener("click", loadRequests);
  loadRequests();
});


/* Фирменная иконка PsySpace для вкладки браузера. */
(function (document) {
  "use strict";
  if (!document || !document.head) return;
  var icon = document.querySelector('link[rel~="icon"]');
  if (!icon) {
    icon = document.createElement("link");
    icon.rel = "icon";
    document.head.appendChild(icon);
  }
  icon.type = "image/svg+xml";
  icon.href = "/psyspace/favicon.svg?v=1";
})(document);


/* Анонимный Ящик доверия: доступ только администраторам и психологам. */
window.PsySpaceExtensions.register("trust-box", function (app) {
  "use strict";

  var user = app.getCurrentUser ? app.getCurrentUser() : null;
  if (!user || !["admin", "psychologist"].includes(user.role)) return;

  var API = "api/trust-box-admin.php";
  var list = app.byId("trustBoxList");
  var detail = app.byId("trustBoxDetail");
  var badge = app.byId("trustBoxNavBadge");
  var openCount = app.byId("trustBoxOpenCount");
  var errorBox = app.byId("trustBoxError");
  var chats = [];
  var activeChatId = 0;
  var activeChat = null;
  var refreshTimer = null;

  if (!list || !detail) return;

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = String(text);
    return node;
  }

  function dateLabel(value) {
    if (!value) return "—";
    var date = new Date(String(value).replace(" ", "T") + "Z");
    if (Number.isNaN(date.getTime())) return String(value);
    return new Intl.DateTimeFormat("ru-RU", {
      day: "2-digit", month: "long", year: "numeric",
      hour: "2-digit", minute: "2-digit"
    }).format(date);
  }

  function request(url, options) {
    var requestOptions = options || {};
    var method = String(requestOptions.method || "GET").toUpperCase();
    if (method !== "POST") return app.apiRequest(url, requestOptions);

    // Для действий психолога получаем актуальный CSRF-токен из текущей PHP-сессии
    // и отправляем его одновременно в заголовке и JSON-теле запроса.
    return fetch("/psyspace/api/auth/me.php?_=" + Date.now(), {
      method: "GET",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Accept": "application/json" }
    }).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (data) {
        if (!response.ok || !data || data.ok !== true) {
          var error = new Error((data && data.error) || ("session_http_" + response.status));
          error.status = response.status;
          throw error;
        }
        return data;
      });
    }).then(function (sessionData) {
      if (!sessionData.csrf_token) throw new Error("csrf_token_missing");
      var token = String(sessionData.csrf_token);
      var body = requestOptions.body;
      if (typeof body === "string") {
        try { body = JSON.parse(body); } catch (error) { throw new Error("invalid_request_body"); }
      }
      if (!body || typeof body !== "object" || Array.isArray(body)) body = {};
      body = Object.assign({}, body, { csrf_token: token });

      var headers = new Headers(requestOptions.headers || {});
      headers.set("Accept", "application/json");
      headers.set("Content-Type", "application/json");
      headers.set("X-CSRF-TOKEN", token);

      return fetch(url, {
        method: "POST",
        credentials: "same-origin",
        cache: "no-store",
        headers: headers,
        body: JSON.stringify(body)
      }).then(function (response) {
        return response.json().catch(function () { return null; }).then(function (data) {
          if (!response.ok || !data || data.ok !== true) {
            var error = new Error((data && data.error) || ("request_http_" + response.status));
            error.status = response.status;
            error.code = data && data.error ? data.error : "";
            throw error;
          }
          return data;
        });
      });
    });
  }

  function showError(message) {
    if (!errorBox) return;
    errorBox.textContent = message;
    errorBox.hidden = !message;
  }

  function updateBadge(count) {
    if (!badge) return;
    var value = Math.max(0, Number(count) || 0);
    badge.textContent = value > 99 ? "99+" : String(value);
    badge.hidden = value < 1;
  }

  function renderList() {
    list.replaceChildren();
    var open = chats.filter(function (chat) { return chat.status === "open"; }).length;
    if (openCount) openCount.textContent = open ? open + " активных обращений · " + chats.length + " всего" : "Активных обращений нет";
    updateBadge(open);

    if (!chats.length) {
      list.append(el("div", "trust-box-empty", "Обращений пока нет. Когда ученик отправит сообщение через QR-код, оно появится здесь."));
      return;
    }

    chats.forEach(function (chat) {
      var button = el("button", "trust-box-card");
      button.type = "button";
      var copy = el("div");
      copy.append(el("h3", "", chat.topic || "Другое"));
      copy.append(el("p", "", "Создано: " + dateLabel(chat.created_at) + (chat.closed_at ? " · Завершено: " + dateLabel(chat.closed_at) : "")));
      var meta = el("div", "trust-box-card-meta");
      var status = el("span", "trust-box-status " + (chat.status === "open" ? "is-open" : (Number(chat.saved) === 1 ? "is-saved" : "")),
        chat.status === "open" ? "Активное обращение" : (Number(chat.saved) === 1 ? "Завершено · диалог сохранён" : "Завершено · без переписки"));
      meta.append(status);
      if (Number(chat.risk_flag) === 1) meta.append(el("span", "trust-box-status", "Повышенная IP-активность"));
      copy.append(meta);
      var arrow = el("span", "", "›");
      arrow.style.cssText = "font-size:25px;color:#78a184;align-self:center";
      button.append(copy, arrow);
      button.addEventListener("click", function () { openChat(Number(chat.id)); });
      list.append(button);
    });
  }

  async function loadList() {
    try {
      var data = await request(API);
      chats = Array.isArray(data.chats) ? data.chats : [];
      showError("");
      renderList();
    } catch (error) {
      showError("Не удалось загрузить обращения. Обновите страницу или повторите попытку.");
    }
  }

  function renderTranscript(messages) {
    var transcript = app.byId("trustBoxTranscript");
    transcript.replaceChildren();
    if (!messages || !messages.length) {
      transcript.append(el("div", "trust-box-empty", "В этом обращении нет сохранённой переписки."));
      return;
    }
    messages.forEach(function (message) {
      var bubble = el("article", "trust-box-message" + (message.sender === "psychologist" ? " is-staff" : ""));
      bubble.append(el("small", "", message.sender === "psychologist" ? "Психологическая служба" : "Ученик"));
      bubble.append(el("div", "", message.message));
      bubble.append(el("time", "", dateLabel(message.created_at)));
      transcript.append(bubble);
    });
  }

  function setDetailMode(chat) {
    var isOpen = chat.status === "open";
    var deleteButton = app.byId("trustBoxDeleteHistory");
    if (deleteButton) deleteButton.hidden = user.role !== "admin";
    app.byId("trustBoxReplyForm").hidden = !isOpen;
    app.byId("trustBoxCloseActions").hidden = !isOpen;
    app.byId("trustBoxClosedNotice").hidden = isOpen;
    app.byId("trustBoxClosedNotice").textContent = Number(chat.content_deleted) === 1
      ? "Обращение завершено. Психолог выбрал не сохранять переписку: содержимое сообщений удалено из рабочей базы. Публичная ссылка и страница чата отозваны."
      : "Обращение завершено. Диалог сохранён в PsySpace и доступен только администраторам и психологам. Публичная ссылка и страница чата отозваны.";
  }

  async function openChat(id) {
    activeChatId = id;
    list.hidden = true;
    detail.hidden = false;
    showError("");
    app.byId("trustBoxDetailTitle").textContent = "Загружаем обращение…";
    app.byId("trustBoxTranscript").replaceChildren();
    try {
      var data = await request(API + "?id=" + encodeURIComponent(id));
      activeChat = data.chat;
      app.byId("trustBoxDetailTitle").textContent = activeChat.topic || "Обращение";
      app.byId("trustBoxDetailMeta").textContent = "Создано: " + dateLabel(activeChat.created_at) +
        (activeChat.closed_at ? " · Завершено: " + dateLabel(activeChat.closed_at) : "");
      var status = app.byId("trustBoxDetailStatus");
      status.textContent = activeChat.status === "open" ? "Активное" : "Завершено";
      status.className = "trust-box-status " + (activeChat.status === "open" ? "is-open" : "");
      app.byId("trustBoxRiskNotice").hidden = Number(activeChat.risk_flag) !== 1;
      renderTranscript(data.messages || []);
      setDetailMode(activeChat);
      window.scrollTo({ top: 0, behavior: "smooth" });
    } catch (error) {
      showError("Не удалось открыть обращение. Возможно, оно уже удалено.");
    }
  }

  function showList() {
    activeChatId = 0;
    activeChat = null;
    detail.hidden = true;
    list.hidden = false;
    loadList();
    window.scrollTo({ top: 0, behavior: "smooth" });
  }



  app.byId("trustBoxRefresh").addEventListener("click", loadList);
  app.byId("trustBoxBack").addEventListener("click", showList);

  var historyDeleteButton = app.byId("trustBoxDeleteHistory");
  if (historyDeleteButton) {
    historyDeleteButton.hidden = user.role !== "admin";
    historyDeleteButton.addEventListener("click", async function () {
      if (user.role !== "admin" || !activeChatId || !activeChat) return;
      var confirmed = window.confirm(
        "Удалить обращение из истории Ящика доверия навсегда?\n\n" +
        "Будут безвозвратно удалены карточка обращения и вся переписка. " +
        "Секретная ссылка ученика перестанет работать. Восстановить данные из интерфейса будет нельзя."
      );
      if (!confirmed) return;
      historyDeleteButton.disabled = true;
      historyDeleteButton.textContent = "Удаляем…";
      try {
        await request(API, {
          method: "POST",
          body: JSON.stringify({ action: "delete", chat_id: activeChatId })
        });
        activeChatId = 0;
        activeChat = null;
        detail.hidden = true;
        list.hidden = false;
        showError("");
        await loadList();
      } catch (error) {
        showError("Не удалось удалить обращение. Обновите страницу и попробуйте ещё раз.");
      } finally {
        historyDeleteButton.disabled = false;
        historyDeleteButton.textContent = "Удалить из истории";
      }
    });
  }

  app.byId("trustBoxReplyForm").addEventListener("submit", async function (event) {
    event.preventDefault();
    if (!activeChatId || !activeChat || activeChat.status !== "open") return;
    var field = app.byId("trustBoxReply");
    var button = app.byId("trustBoxReplySend");
    var message = field.value.trim();
    if (!message) return;
    button.disabled = true;
    try {
      await request(API, { method: "POST", body: JSON.stringify({ action: "reply", chat_id: activeChatId, message: message }) });
      field.value = "";
      await openChat(activeChatId);
      await loadList();
    } catch (error) {
      showError("Не удалось отправить ответ. Проверьте соединение и повторите попытку.");
    } finally {
      button.disabled = false;
    }
  });

  async function closeChat(saveDialog) {
    if (!activeChatId || !activeChat || activeChat.status !== "open") return;
    var buttons = [app.byId("trustBoxCloseSave"), app.byId("trustBoxCloseDelete")];
    buttons.forEach(function (button) { button.disabled = true; });
    try {
      await request(API, { method: "POST", body: JSON.stringify({ action: "close", chat_id: activeChatId, save_dialog: !!saveDialog }) });
      await loadList();
      await openChat(activeChatId);
    } catch (error) {
      showError("Не удалось завершить обращение. Оно осталось активным.");
    } finally {
      buttons.forEach(function (button) { button.disabled = false; });
    }
  }

  app.byId("trustBoxCloseSave").addEventListener("click", function () {
    closeChat(true);
  });
  var deleteOverlay = document.getElementById("trustBoxConfirmDelete");
  app.byId("trustBoxCloseDelete").addEventListener("click", function () {
    if (deleteOverlay) deleteOverlay.hidden = false;
  });
  app.byId("trustBoxCancelDelete").addEventListener("click", function () {
    if (deleteOverlay) deleteOverlay.hidden = true;
  });
  app.byId("trustBoxConfirmDeleteAction").addEventListener("click", function () {
    if (deleteOverlay) deleteOverlay.hidden = true;
    closeChat(false);
  });

  var observer = new MutationObserver(function () {
    var page = app.byId("page-trust-box");
    if (page && page.classList.contains("active")) loadList();
  });
  observer.observe(app.byId("page-trust-box"), { attributes: true, attributeFilter: ["class"] });

  if (window.__psyspaceTrustBoxRefreshTimer) window.clearInterval(window.__psyspaceTrustBoxRefreshTimer);
  window.__psyspaceTrustBoxRefreshTimer = window.setInterval(function () {
    if (!detail.hidden && activeChatId) openChat(activeChatId);
    else loadList();
  }, 30000);

  loadList();
});


/* Открытие плаката внутри текущего интерфейса. Обработчик глобальный и делегированный. */
(function installTrustPosterGlobally() {
  function install() {
    if (document.getElementById("trustBoxPosterOverlay")) return;

    var style = document.createElement("style");
    style.id = "trustBoxPosterModalStyles";
    style.textContent = [
      "#trustBoxPosterOpen{display:inline-flex;align-items:center;gap:9px;margin-left:10px;padding:11px 16px;border:1px solid #c8e6d4;border-radius:13px;background:linear-gradient(135deg,#e8fff1,#d9f5e7);color:#17633f;font:700 13px/1.2 inherit;cursor:pointer;box-shadow:0 4px 14px rgba(26,112,70,.08);transition:transform .18s,box-shadow .18s}",
      "#trustBoxPosterOpen:hover{transform:translateY(-1px);box-shadow:0 8px 20px rgba(26,112,70,.15)}",
      "#trustBoxPosterOverlay{position:fixed;inset:0;z-index:2147483647;display:flex;align-items:center;justify-content:center;padding:clamp(10px,2.5vw,28px);background:rgba(10,24,19,.72);backdrop-filter:blur(9px);-webkit-backdrop-filter:blur(9px)}",
      "#trustBoxPosterOverlay[hidden]{display:none!important}",
      "#trustBoxPosterDialog{position:relative;display:flex;flex-direction:column;width:min(1120px,100%);height:min(94vh,980px);overflow:hidden;border:1px solid rgba(255,255,255,.5);border-radius:22px;background:#f4f8f5;box-shadow:0 28px 90px rgba(0,0,0,.38)}",
      "#trustBoxPosterBar{position:relative;z-index:2;display:flex;align-items:center;justify-content:space-between;gap:12px;min-height:58px;padding:10px 16px 10px 20px;background:linear-gradient(100deg,#123f30,#176c4a);color:#fff}",
      "#trustBoxPosterBar strong{font-size:14px;letter-spacing:.01em}",
      "#trustBoxPosterBar span{display:block;margin-top:2px;color:#c9e9d6;font-size:11px}",
      "#trustBoxPosterClose{display:grid;place-items:center;width:38px;height:38px;flex:0 0 38px;border:1px solid rgba(255,255,255,.25);border-radius:12px;background:rgba(255,255,255,.12);color:#fff;font-size:25px;line-height:1;cursor:pointer}",
      "#trustBoxPosterClose:hover{background:rgba(255,255,255,.24)}",
      "#trustBoxPosterFrame{display:block;width:100%;height:100%;flex:1;border:0;background:#f2f7f3}",
      "@media(max-width:600px){#trustBoxPosterOverlay{padding:0}#trustBoxPosterDialog{height:100dvh;border:0;border-radius:0}#trustBoxPosterBar{min-height:54px}}"
    ].join("\n");
    document.head.appendChild(style);

    var overlay = document.createElement("div");
    overlay.id = "trustBoxPosterOverlay";
    overlay.hidden = true;
    overlay.innerHTML = '<section id="trustBoxPosterDialog" role="dialog" aria-modal="true" aria-labelledby="trustBoxPosterTitle"><header id="trustBoxPosterBar"><div><strong id="trustBoxPosterTitle">Плакат «Ящик доверия»</strong><span>Предпросмотр · плакат можно распечатать</span></div><button id="trustBoxPosterClose" type="button" aria-label="Закрыть окно">×</button></header><iframe id="trustBoxPosterFrame" title="Плакат с QR-кодом для печати" loading="lazy"></iframe></section>';
    document.body.appendChild(overlay);

    var frame = document.getElementById("trustBoxPosterFrame");
    var closeButton = document.getElementById("trustBoxPosterClose");
    var previousOverflow = "";
    function openModal() {
      previousOverflow = document.body.style.overflow;
      document.body.style.overflow = "hidden";
      overlay.hidden = false;
      frame.src = new URL("trust-box-poster.html?embedded=1", window.location.href).toString();
      closeButton.focus();
    }
    function closeModal() {
      overlay.hidden = true;
      frame.src = "about:blank";
      document.body.style.overflow = previousOverflow;
    }

    // Если старый обработчик кнопки вызывает window.open для плаката,
    // перенаправляем именно этот адрес в модальное окно вместо новой вкладки.
    if (!window.__trustBoxPosterWindowOpenPatched) {
      window.__trustBoxPosterWindowOpenPatched = true;
      var nativeWindowOpen = window.open;
      window.open = function (url) {
        var target = "";
        try { target = new URL(String(url || ""), window.location.href).pathname; } catch (error) {}
        if (/trust[-_]box[-_]poster(?:\.html)?$/i.test(target)) {
          openModal();
          return null;
        }
        return nativeWindowOpen.apply(window, arguments);
      };
    }

    function ensureOpenButton() {
      if (document.getElementById("trustBoxPosterOpen")) return;
      var refreshButton = document.getElementById("trustBoxRefresh");
      if (!refreshButton || !refreshButton.parentNode) return;
      var button = document.createElement("button");
      button.type = "button";
      button.id = "trustBoxPosterOpen";
      button.textContent = "Плакат с QR-кодом";
      button.addEventListener("click", openModal);
      refreshButton.parentNode.insertBefore(button, refreshButton.nextSibling);
    }
    ensureOpenButton();
    var observer = new MutationObserver(ensureOpenButton);
    observer.observe(document.body, { childList: true, subtree: true });

    /* Перехватываем и ссылки, и кнопки по назначению/надписи до любых обработчиков приложения. */
    document.addEventListener("click", function (event) {
      var target = event.target;
      var control = target && target.closest
        ? target.closest("a,button,[role='button'],[onclick]")
        : null;
      if (!control) return;

      var href = control.getAttribute("href") || "";
      // Перехватываем только явную ссылку на плакат Ящика доверия
      // или выделенную кнопку плаката. Не определяем назначение по словам
      // «QR-код»: такие кнопки есть и у активных тестирований.
      var posterLink = /trust[-_]box[-_]poster(?:\.html)?/i.test(href);
      if (!posterLink && control.id !== "trustBoxPosterOpen") return;

      event.preventDefault();
      event.stopPropagation();
      if (typeof event.stopImmediatePropagation === "function") event.stopImmediatePropagation();
      openModal();
    }, true);

    closeButton.addEventListener("click", closeModal);
    overlay.addEventListener("click", function (event) {
      if (event.target === overlay) closeModal();
    });
    document.addEventListener("keydown", function (event) {
      if (!overlay.hidden && event.key === "Escape") closeModal();
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", install, { once: true });
  } else {
    install();
  }
})();


/* Журнал проведённых консультаций: навигация и карточки в едином стиле кабинета. */
window.PsySpaceExtensions.register("consultation-journal", function (app) {
  "use strict";

  var user = app.getCurrentUser && app.getCurrentUser();
  if (!user || !["admin", "psychologist"].includes(String(user.role || ""))) return;

  var page = app.byId("page-consultations");
  var landing = app.byId("consultationsLanding");
  var classFolders = app.byId("consultationsClassesDropdown");
  if (!page || !landing || !classFolders || page.querySelector("#consultationJournalFolder")) return;

  var style = document.createElement("style");
  style.textContent = [
    ".consultation-journal-entry{position:relative;overflow:hidden;border-color:#c9dfcf;background:linear-gradient(145deg,#fff 0%,#f5fbf6 58%,#eaf5ed 100%)}",
    ".consultation-journal-entry:before{content:'';position:absolute;inset:0 auto 0 0;width:4px;background:linear-gradient(180deg,#4a9b65,#267344)}",
    ".consultation-journal-entry .class-card-icon{background:linear-gradient(145deg,#e3f1e8,#d1e8d9);color:#27643c}",
    ".consultation-journal-page{margin-top:18px}",
    ".consultation-journal-levels{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:14px}",
    ".consultation-journal-classes{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}",
    ".consultation-journal-page .class-card{width:100%;min-width:0;text-align:left;cursor:pointer}",
    ".consultation-journal-page .class-card:focus-visible{outline:3px solid #9ed7ad;outline-offset:3px}",
    ".consultation-journal-page .class-card-icon{display:grid;place-items:center}",
    ".consultation-journal-page .class-card-arrow{display:grid;place-items:center}",
    ".consultation-journal-head{display:flex;align-items:center;justify-content:space-between;gap:14px;margin:18px 0 16px}",
    ".consultation-journal-head h3{margin:0;color:#294b37;font-size:20px}",
    ".consultation-journal-head p{margin:5px 0 0;color:#718078;font-size:12px;line-height:1.5}",
    ".consultation-journal-list{display:grid;gap:12px}",
    ".consultation-journal-card{display:block;width:100%;text-align:left;cursor:pointer;font:inherit}",
    ".consultation-journal-card:hover{border-color:#b9d8c2;box-shadow:0 8px 22px rgba(35,75,50,.09)}",
    ".consultation-journal-detail{margin-top:18px}",
    ".consultation-journal-detail h3{margin:0 0 14px;color:#294b37;font-size:22px}",
    ".consultation-journal-card{padding:17px;border:1px solid #dce9df;border-radius:16px;background:linear-gradient(145deg,#fff,#f8fcf8);box-shadow:0 5px 18px rgba(35,75,50,.055)}",
    ".consultation-journal-card h4{margin:0;color:#294b37;font-size:15px;line-height:1.4}",
    ".consultation-journal-meta{display:flex;flex-wrap:wrap;gap:7px;margin-top:10px}",
    ".consultation-journal-meta span{padding:6px 9px;border-radius:8px;background:#f0f5f1;color:#52685a;font-size:11px}",
    ".consultation-journal-section{margin-top:13px;padding:11px 12px;border-radius:10px;background:#f4faf5;color:#53685a;font-size:12px;line-height:1.6;white-space:pre-wrap;overflow-wrap:anywhere}",
    ".consultation-journal-section strong{display:block;margin-bottom:4px;color:#315a3e;font-size:11px}",
    ".consultation-journal-state{padding:24px 16px;border:1px dashed #cbdccf;border-radius:14px;background:#fbfefb;color:#718078;text-align:center;font-size:13px;line-height:1.6}",
    "@media(max-width:620px){.consultation-journal-classes{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.consultation-journal-page .class-card{min-height:150px;padding:16px}.consultation-journal-page .class-card strong{padding-right:35px}.consultation-journal-page .class-card>span:not(.class-card-icon):not(.class-card-arrow){font-size:12px;line-height:1.4}.consultation-journal-head{align-items:flex-start;flex-direction:column}.consultation-journal-card{padding:14px}}@media(max-width:360px){.consultation-journal-classes{gap:8px}.consultation-journal-page .class-card{padding:12px;min-height:140px}}"
  ].join("\n");
  document.head.appendChild(style);

  var entry = document.createElement("button");
  entry.type = "button";
  entry.className = "class-card consultation-journal-entry";
  entry.id = "openConsultationJournal";
  var entryIcon = document.createElement("span");
  entryIcon.className = "class-card-icon";
  entryIcon.textContent = "📚";
  var entryTitle = document.createElement("strong");
  entryTitle.textContent = "Журнал консультаций";
  var entryDescription = document.createElement("span");
  entryDescription.textContent = "Карточки проведённых консультаций по классам";
  var entryArrow = document.createElement("span");
  entryArrow.className = "class-card-arrow";
  entryArrow.textContent = "↗";
  entry.append(entryIcon, entryTitle, entryDescription, entryArrow);
  landing.append(entry);

  var folder = document.createElement("section");
  folder.className = "work-classes-page consultation-journal-page";
  folder.id = "consultationJournalFolder";
  folder.hidden = true;

  var rootBackbar = document.createElement("div");
  rootBackbar.className = "folder-backbar";
  var rootBack = document.createElement("button");
  rootBack.type = "button";
  rootBack.className = "secondary-btn";
  rootBack.textContent = "← Консультирование";
  rootBackbar.append(rootBack);

  var stepBackbar = document.createElement("div");
  stepBackbar.className = "folder-backbar";
  stepBackbar.hidden = true;
  var stepBack = document.createElement("button");
  stepBack.type = "button";
  stepBack.className = "secondary-btn";
  stepBack.textContent = "← Все уровни обучения";
  stepBackbar.append(stepBack);

  var levelHead = document.createElement("div");
  levelHead.className = "consultation-journal-head";
  var levelHeadCopy = document.createElement("div");
  var levelHeading = document.createElement("h3");
  levelHeading.textContent = "Журнал консультаций";
  var levelSubtitle = document.createElement("p");
  levelSubtitle.textContent = "Сначала выберите уровень обучения, затем нужный класс.";
  levelHeadCopy.append(levelHeading, levelSubtitle);
  var refresh = document.createElement("button");
  refresh.type = "button";
  refresh.className = "secondary-btn";
  refresh.textContent = "↻ Обновить";
  levelHead.append(levelHeadCopy, refresh);

  var levels = document.createElement("div");
  levels.className = "consultation-journal-levels";

  var classesHead = document.createElement("div");
  classesHead.className = "consultation-journal-head";
  classesHead.hidden = true;
  var classesTitle = document.createElement("div");
  var classesHeading = document.createElement("h3");
  var classesSubtitle = document.createElement("p");
  classesSubtitle.textContent = "Выберите класс для просмотра проведённых консультаций.";
  classesTitle.append(classesHeading, classesSubtitle);
  classesHead.append(classesTitle);

  var classes = document.createElement("div");
  classes.className = "consultation-journal-classes";
  classes.hidden = true;

  var recordsHead = document.createElement("div");
  recordsHead.className = "consultation-journal-head";
  recordsHead.hidden = true;
  var recordsTitle = document.createElement("div");
  var recordsHeading = document.createElement("h3");
  var recordsSubtitle = document.createElement("p");
  recordsSubtitle.textContent = "Завершённые консультации";
  recordsTitle.append(recordsHeading, recordsSubtitle);
  recordsHead.append(recordsTitle);

  var list = document.createElement("div");
  list.className = "consultation-journal-list";

  var detailScreen = document.createElement("section");
  detailScreen.className = "consultation-journal-detail";
  detailScreen.hidden = true;
  var detailHeading = document.createElement("h3");
  detailHeading.textContent = "Карточка консультации";
  var detailContent = document.createElement("div");
  detailContent.className = "consultation-journal-card";
  detailScreen.append(detailHeading, detailContent);

  folder.append(rootBackbar, stepBackbar, levelHead, levels, classesHead, classes, recordsHead, list, detailScreen);
  landing.parentNode.insertBefore(folder, classFolders);

  var allClasses = [];
  var currentLevel = null;

  function showState(container, message) {
    container.replaceChildren();
    var node = document.createElement("div");
    node.className = "consultation-journal-state";
    node.textContent = message;
    container.append(node);
  }
  function makeFolderCard(iconText, titleText, descriptionText, className) {
    var button = document.createElement("button");
    button.type = "button";
    button.className = "class-card " + (className || "");
    var icon = document.createElement("span");
    icon.className = "class-card-icon";
    icon.textContent = iconText;
    var title = document.createElement("strong");
    title.textContent = titleText;
    var description = document.createElement("span");
    description.textContent = descriptionText;
    var arrow = document.createElement("span");
    arrow.className = "class-card-arrow";
    arrow.textContent = "↗";
    button.append(icon, title, description, arrow);
    return button;
  }
  function gradeOf(item) {
    var match = String(item.name || "").match(/^\s*(\d{1,2})/);
    return match ? Number(match[1]) : 0;
  }
  function levelOf(item) {
    var grade = gradeOf(item);
    if (grade >= 1 && grade <= 4) return "primary";
    if (grade >= 5 && grade <= 9) return "middle";
    if (grade >= 10 && grade <= 11) return "senior";
    return "other";
  }
  var levelDefinitions = [
    {id:"primary", title:"Начальная школа", icon:"🌱", description:"1–4 классы"},
    {id:"middle", title:"Средняя школа", icon:"📚", description:"5–9 классы"},
    {id:"senior", title:"Старшая школа", icon:"🎓", description:"10–11 классы"}
  ];

  function showLevels() {
    currentLevel = null;
    rootBackbar.hidden = false;
    stepBackbar.hidden = true;
    levelHead.hidden = false;
    levels.hidden = false;
    classesHead.hidden = true;
    classes.hidden = true;
    recordsHead.hidden = true;
    list.replaceChildren();
    levels.replaceChildren();
    levelDefinitions.forEach(function (definition) {
      var count = allClasses.filter(function (item) { return levelOf(item) === definition.id; }).length;
      var card = makeFolderCard(definition.icon, definition.title, count + (count === 1 ? " класс" : " классов"), "consultation-journal-level-card");
      card.addEventListener("click", function () { showClasses(definition); });
      levels.append(card);
    });
  }
  function showClasses(definition) {
    currentLevel = definition;
    rootBackbar.hidden = false;
    stepBackbar.hidden = false;
    stepBack.textContent = "← Все уровни обучения";
    levelHead.hidden = true;
    levels.hidden = true;
    classesHead.hidden = false;
    classes.hidden = false;
    recordsHead.hidden = true;
    list.replaceChildren();
    classesHeading.textContent = definition.title;
    classes.replaceChildren();
    var rows = allClasses.filter(function (item) { return levelOf(item) === definition.id; });
    if (!rows.length) {
      showState(classes, "В этом уровне обучения пока нет доступных классов.");
      return;
    }
    rows.forEach(function (item) {
      var card = makeFolderCard("📁", item.name, "Открыть журнал консультаций класса", "consultation-journal-class-card");
      card.addEventListener("click", function () { loadClassRecords(item); });
      classes.append(card);
    });
  }
  function dateText(value) {
    if (!value) return "Дата не указана";
    var date = new Date(String(value).replace(" ", "T"));
    if (Number.isNaN(date.getTime())) return String(value);
    return new Intl.DateTimeFormat("ru-RU", {
      day: "2-digit", month: "long", year: "numeric",
      hour: "2-digit", minute: "2-digit"
    }).format(date);
  }
  function appendMeta(container, label, value) {
    if (!value) return;
    var node = document.createElement("span");
    node.textContent = label + ": " + value;
    container.append(node);
  }
  function addSection(card, label, value) {
    if (!value) return;
    var section = document.createElement("div");
    section.className = "consultation-journal-section";
    var caption = document.createElement("strong");
    caption.textContent = label;
    var content = document.createElement("div");
    content.textContent = value;
    section.append(caption, content);
    card.append(section);
  }
  function showRecordDetail(row) {
    recordsHead.hidden = true;
    list.hidden = true;
    detailScreen.hidden = false;
    stepBackbar.hidden = false;
    stepBack.textContent = "← К списку консультаций";
    detailContent.replaceChildren();
    var participant = document.createElement("h4");
    participant.textContent = row.participant_label || row.student_name || row.subject_name || "Участник консультации";
    detailContent.append(participant);
    var metadata = document.createElement("div");
    metadata.className = "consultation-journal-meta";
    appendMeta(metadata, "Дата", dateText(row.consultation_date || row.desired_datetime));
    appendMeta(metadata, "Специалист", row.provider_name);
    appendMeta(metadata, "Формат", row.consultation_mode === "online" ? "Онлайн · MAX" : "Очная");
    detailContent.append(metadata);
    addSection(detailContent, "Запрос", row.request_text);
    addSection(detailContent, "Результаты и рекомендации", row.result_text);
  }
  function showRecordsList() {
    detailScreen.hidden = true;
    recordsHead.hidden = false;
    list.hidden = false;
    stepBackbar.hidden = false;
    stepBack.textContent = "← Все классы";
  }
  function renderRecords(rows) {
    list.replaceChildren();
    list.hidden = false;
    detailScreen.hidden = true;
    if (!rows.length) {
      showState(list, "В этом классе пока нет оформленных завершённых консультаций.");
      return;
    }
    rows.forEach(function (row) {
      var card = document.createElement("button");
      card.type = "button";
      card.className = "consultation-journal-card";
      var title = document.createElement("h4");
      title.textContent = row.participant_label || row.student_name || row.subject_name || "Участник консультации";
      card.append(title);
      var metadata = document.createElement("div");
      metadata.className = "consultation-journal-meta";
      appendMeta(metadata, "Дата", dateText(row.consultation_date || row.desired_datetime));
      appendMeta(metadata, "Специалист", row.provider_name);
      appendMeta(metadata, "Формат", row.consultation_mode === "online" ? "Онлайн · MAX" : "Очная");
      card.append(metadata);
      var hint = document.createElement("div");
      hint.className = "consultation-journal-section";
      hint.textContent = "Открыть карточку консультации ↗";
      card.append(hint);
      card.addEventListener("click", function () { showRecordDetail(row); });
      list.append(card);
    });
  }
  async function loadClassRecords(classItem) {
    rootBackbar.hidden = false;
    stepBackbar.hidden = false;
    stepBack.textContent = "← Все классы";
    levelHead.hidden = true;
    levels.hidden = true;
    classesHead.hidden = true;
    classes.hidden = true;
    recordsHead.hidden = false;
    list.hidden = false;
    detailScreen.hidden = true;
    recordsHeading.textContent = classItem.name;
    recordsSubtitle.textContent = "Завершённые консультации";
    showState(list, "Загружаем карточки консультаций…");
    try {
      var data = await app.apiRequest("api/consultations.php?class_id=" + encodeURIComponent(classItem.id));
      var rows = Array.isArray(data.consultations) ? data.consultations : [];
      renderRecords(rows.filter(function (row) { return row.status === "completed"; }));
    } catch (error) {
      showState(list, "Не удалось загрузить журнал. Попробуйте обновить страницу.");
    }
  }
  async function loadClasses() {
    showState(levels, "Загружаем уровни обучения…");
    try {
      var data = await app.apiRequest("api/classes-list.php");
      allClasses = Array.isArray(data.classes) ? data.classes : [];
      showLevels();
    } catch (error) {
      showState(levels, "Не удалось загрузить список классов. Попробуйте ещё раз.");
    }
  }
  function openFolder() {
    landing.hidden = true;
    classFolders.hidden = true;
    folder.hidden = false;
    window.scrollTo({top:0, behavior:"smooth"});
    loadClasses();
  }
  function closeFolder() {
    folder.hidden = true;
    landing.hidden = false;
    classFolders.hidden = true;
    window.scrollTo({top:0, behavior:"smooth"});
  }

  entry.addEventListener("click", openFolder);
  rootBack.addEventListener("click", closeFolder);
  stepBack.addEventListener("click", function () {
    if (!detailScreen.hidden) {
      showRecordsList();
    } else if (!recordsHead.hidden) {
      if (currentLevel) showClasses(currentLevel);
      else showLevels();
    } else {
      showLevels();
    }
  });
  refresh.addEventListener("click", loadClasses);
});

/* Новая подсистема коррекционной работы и индивидуального сопровождения. */
window.PsySpaceExtensions.register("correction-workspace", function (app) {
  "use strict";
  var user=app.getCurrentUser&&app.getCurrentUser();
  if(!user||!["psychologist","admin"].includes(user.role)) return;
  var page=app.byId("page-development"), landing=app.byId("developmentLanding");
  if(!page||!landing||page.querySelector("#correctionWorkspace")) return;
  // Сохраняем исходную точку размещения заголовка раздела: никаких дополнительных
  // оболочек/отступов перед ним, как в остальных разделах платформы.
  var originalIntro=page.querySelector(".page-intro");

  var style=document.createElement("style");
  style.textContent=[
    ".correction-workspace{margin-top:0!important}",
    "#developmentLanding[hidden],#developmentClassesDropdown[hidden]{display:none!important}",
    "#page-development #correctionWorkspace{margin-top:0!important;padding-top:0!important}",
    "#correctionWorkspace .page-intro[hidden]{display:none!important}",
    ".correction-workspace .page-intro{margin-bottom:16px}",
    ".correction-entry-grid,.correction-levels,.correction-classes{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}",
    ".correction-entry{min-height:126px;text-align:left;position:relative}",
    ".correction-workspace .folder-backbar{margin:0 0 15px}",
    ".correction-student-list{display:grid;gap:13px}",
    ".correction-student,.correction-case{min-width:0;border:1px solid var(--line);border-radius:15px;padding:16px;background:var(--surface);box-shadow:0 3px 14px #183d2808}",
    ".correction-student h4,.correction-case h4{margin:0 0 8px}",
    ".correction-meta{display:flex;flex-wrap:wrap;gap:7px;color:var(--muted);font-size:12px;margin:7px 0}",
    ".correction-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}",
    ".correction-form{display:grid;gap:14px;width:100%;max-width:760px;min-width:0;box-sizing:border-box;margin:14px 0;padding:20px;border:1px solid var(--line);border-radius:16px;background:var(--surface);box-shadow:0 3px 14px #183d2808}",
    ".correction-form h3{margin:0 0 4px;font-size:19px;color:var(--ink)}",
    ".correction-form>label{display:grid;gap:7px;min-width:0;font-size:14px;color:var(--ink);font-weight:650}",
    ".correction-form input:not([type=checkbox]),.correction-form select,.correction-form textarea{display:block;width:100%;min-width:0;box-sizing:border-box;padding:11px 13px;border:1px solid var(--line);border-radius:11px;background:var(--surface);color:var(--ink);font:inherit}",
    ".correction-form textarea{min-height:94px;resize:vertical}",
    ".correction-chips{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;min-width:0}",
    ".correction-chips label{display:flex;align-items:flex-start;gap:10px;min-width:0;min-height:54px;box-sizing:border-box;padding:12px;border:1px solid var(--line);border-radius:12px;background:var(--surface);font-size:13px;line-height:1.4;overflow-wrap:anywhere}",
    ".correction-chips input[type=checkbox]{width:20px;min-width:20px;height:20px;flex:0 0 20px;margin:1px 0 0;padding:0;accent-color:var(--green)}",
    ".correction-muted{color:var(--muted);font-size:13px}",
    ".correction-workspace .class-card{min-width:0}",
    "@media(max-width:760px){.correction-entry-grid,.correction-levels,.correction-classes{grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}.correction-entry{min-height:126px;padding:16px}.correction-form{padding:16px}.correction-student,.correction-case{padding:13px}}",
    "@media(max-width:430px){.correction-entry-grid,.correction-levels,.correction-classes,.correction-chips{grid-template-columns:minmax(0,1fr)}.folder-backbar{gap:8px;flex-wrap:wrap}.folder-backbar .secondary-btn{min-height:40px}.correction-form{padding:13px}}"
  ].join("\n");
  document.head.appendChild(style);

  var oldEntry=app.byId("openDevelopmentFolders");
  if(oldEntry) oldEntry.hidden=true;
  landing.hidden=true;
  landing.style.display="none";
  var oldDropdown=app.byId("developmentClassesDropdown");
  if(oldDropdown){oldDropdown.hidden=true;oldDropdown.style.display="none";}

  var root=document.createElement("section"); root.id="correctionWorkspace"; root.className="correction-workspace"; root.hidden=true;
  var backbar=document.createElement("div"); backbar.className="folder-backbar";
  var rootBack=document.createElement("button"); rootBack.type="button"; rootBack.className="secondary-btn"; rootBack.textContent="← Коррекционная работа";
  var stepBack=document.createElement("button"); stepBack.type="button"; stepBack.className="secondary-btn"; stepBack.textContent="← Все уровни обучения"; backbar.append(rootBack,stepBack);
  var heading=document.createElement("div"); heading.className="page-intro";
  var h=document.createElement("h2"); h.textContent="Коррекционная работа";
  var sub=document.createElement("p"); sub.textContent="Выберите направление сопровождения.";
  heading.append(h,sub);
  page.querySelectorAll(".page-intro").forEach(function(el){if(el!==heading)el.hidden=true;});
  var entries=document.createElement("div"); entries.className="correction-entry-grid";
  var levels=document.createElement("div"); levels.className="correction-levels"; levels.hidden=true;
  var classes=document.createElement("div"); classes.className="correction-classes"; classes.hidden=true;
  var students=document.createElement("div"); students.className="correction-student-list"; students.hidden=true;
  var details=document.createElement("div"); details.hidden=true;
  root.append(backbar,heading,entries,levels,classes,students,details);
  root.style.marginTop="0";
  if(originalIntro&&originalIntro.parentNode){originalIntro.parentNode.replaceChild(root,originalIntro);}
  else landing.parentNode.insertBefore(root,landing);
  page.querySelectorAll(".page-intro").forEach(function(el){if(el!==heading)el.hidden=true;});

  var currentDirection="ovz",currentLevel="",currentClass=null,currentCase=null,currentStudent=null,screen="root";
  var classRows=[];
  function node(tag,cls,txt){var el=document.createElement(tag);if(cls)el.className=cls;if(txt!==undefined)el.textContent=txt;return el;}
  function state(container,msg){container.replaceChildren(node("div","correction-muted",msg));}
  function levelOf(name){var m=String(name).match(/\d+/);var n=m?Number(m[0]):0;return n>=1&&n<=4?"Начальная школа":n>=5&&n<=9?"Средняя школа":n>=10&&n<=11?"Старшая школа":"";}
  function setScreen(next){
    screen=next; entries.hidden=next!=="root"; levels.hidden=next!=="levels"; classes.hidden=next!=="classes"; students.hidden=next!=="students"; details.hidden=next!=="detail";
    rootBack.hidden=next==="root";
    stepBack.hidden=next==="root"||next==="levels";
    heading.hidden=next!=="root";
    if(next==="classes")stepBack.textContent="← Все уровни обучения";
    else if(next==="students")stepBack.textContent="← Все классы";
    else if(next==="detail")stepBack.textContent="← К списку учащихся";
    window.scrollTo({top:0,behavior:"smooth"});
  }
  function cardButton(title,desc,icon,fn){var b=node("button","class-card correction-entry");b.type="button";b.append(node("span","class-card-icon",icon),node("strong","",title),node("span","",desc),node("span","class-card-arrow","↗"));b.addEventListener("click",fn);return b;}
  function openDirection(direction){
    currentDirection=direction; levels.replaceChildren(); classes.replaceChildren(); students.replaceChildren(); details.replaceChildren();
    heading.querySelector("h2").textContent=direction==="ovz"?"Коррекционно-развивающая работа":"Индивидуальное сопровождение";
    heading.querySelector("p").textContent="Выберите уровень обучения.";
    state(levels,"Загружаем классы…");setScreen("levels");
    app.apiRequest("api/classes-list.php").then(function(data){
      classRows=Array.isArray(data.classes)?data.classes:[];
      var names=[["Начальная школа","🌱"],["Средняя школа","📚"],["Старшая школа","🎓"]];
      levels.replaceChildren();
      names.forEach(function(item){var n=item[0],list=classRows.filter(function(c){return levelOf(c.name)===n;});if(!list.length)return;levels.append(cardButton(n,list.length+" классов",item[1],function(){openClasses(n);}));});
      if(!levels.children.length)state(levels,"Нет доступных классов.");
    }).catch(function(){state(levels,"Не удалось загрузить классы.");});
  }
  function openClasses(level){
    currentLevel=level;heading.querySelector("p").textContent="Выберите класс.";
    classes.replaceChildren();classRows.filter(function(c){return levelOf(c.name)===level;}).forEach(function(c){classes.append(cardButton(c.name,"Открыть список учащихся","📁",function(){openStudents(c);}));});
    setScreen("classes");
  }
  function openStudents(cls){
    currentClass=cls;heading.querySelector("p").textContent=cls.name+" · список учащихся";
    state(students,"Загружаем список учащихся…");setScreen("students");
    app.apiRequest("api/correction-work.php?direction="+encodeURIComponent(currentDirection)+"&class_id="+encodeURIComponent(cls.id)).then(function(data){
      students.replaceChildren();
      var grouped=new Map();(data.students||[]).forEach(function(r){if(!grouped.has(r.student_id))grouped.set(r.student_id,[]);if(r.id)grouped.get(r.student_id).push(r);else if(!grouped.has(r.student_id))grouped.set(r.student_id,[]);});
      (data.students||[]).forEach(function(r){if(!grouped.has(r.student_id))grouped.set(r.student_id,[]);});
      grouped.forEach(function(rows,id){
        var row=(data.students||[]).find(function(x){return Number(x.student_id)===Number(id);});
        var box=node("article","correction-student");box.append(node("h4","",row.display_name));
        var active=rows.filter(function(x){return x.id;});
        if(active.length)active.forEach(function(c){var line=node("div","correction-case");line.append(node("strong","",c.status==="paused"?"Приостановлено":"Сопровождение активно"),node("div","correction-meta","Ответственный: "+(c.responsible_name||"—")+" · с "+c.start_date));var open=node("button","secondary-btn","Открыть карту");open.type="button";open.addEventListener("click",function(){openCase(c.id,row.display_name);});line.append(open);box.append(line);});
        else box.append(node("div","correction-muted","Активной карты сопровождения нет."));
        var add=node("button","secondary-btn",active.length?"＋ Новая карта":"＋ Создать карту");add.type="button";add.addEventListener("click",function(){showCreateCase(Number(id),row.display_name);});box.append(add);students.append(box);
      });
      if(!students.children.length)state(students,"В классе нет учащихся.");
    }).catch(function(){state(students,"Не удалось загрузить учащихся. Проверьте доступ и применённую миграцию.");});
  }
  function field(form,label,type,name,placeholder){var wrap=node("label","",label);var input=document.createElement(type==="textarea"?"textarea":"input");if(type!=="textarea")input.type=type||"text";input.name=name;input.placeholder=placeholder||"";wrap.append(input);form.append(wrap);return input;}
  function showCreateCase(studentId,name){
    currentStudent=studentId;details.replaceChildren();heading.querySelector("p").textContent="Новая карта сопровождения · "+name;
    var form=node("form","correction-form");form.append(node("h3","", "Создание карты сопровождения"));
    var start=field(form,"Дата начала","date","start_date");start.value=new Date().toISOString().slice(0,10);
    var goal=field(form,"Цели сопровождения","textarea","goals","Опишите цель работы");
    var basis=node("div","correction-chips");
    var options=currentDirection==="ovz"?[["pmpk_recommendations","Рекомендации ПМПК"],["adaptation","Адаптация"],["cognitive","Познавательные процессы"],["emotional","Эмоциональная сфера"],["communication","Коммуникация"],["self_regulation","Саморегуляция"],["other","Другое"]]:[["school_register","Внутришкольный учёт"],["pdn","Учёт ПДН"],["behavior","Трудности поведения"],["academic","Трудности успеваемости"],["emotional","Эмоциональные трудности"],["adaptation","Проблемы адаптации"],["absences","Пропуски занятий"],["family","Семейные трудности"]];
    options.forEach(function(o){var l=node("label");var cb=document.createElement("input");cb.type="checkbox";cb.value=o[0];l.append(cb,document.createTextNode(o[1]));basis.append(l);});form.append(node("label","","Основания сопровождения"),basis);
    var save=node("button","primary-btn","Создать карту");save.type="submit";form.append(save);
    form.addEventListener("submit",function(e){e.preventDefault();save.disabled=true;var selected=[...basis.querySelectorAll("input:checked")].map(x=>x.value);app.apiRequest("api/correction-work.php",{method:"POST",body:JSON.stringify({action:"create_case",student_id:studentId,direction:currentDirection,start_date:start.value,goals:goal.value,basis:selected})}).then(function(){openStudents(currentClass);}).catch(function(){save.disabled=false;alert("Не удалось создать карту. Проверьте права доступа и миграцию базы данных.");});});
    details.append(form);setScreen("detail");
  }
  function openCase(caseId,studentName){
    currentCase=caseId;details.replaceChildren();heading.querySelector("p").textContent="Карта сопровождения · "+studentName;
    state(details,"Загружаем карту…");setScreen("detail");
    app.apiRequest("api/correction-work.php?case_id="+encodeURIComponent(caseId)).then(function(data){
      details.replaceChildren();
      var c=data.case;var intro=node("div","correction-case");intro.append(node("h3","",studentName),node("div","correction-meta","Начало: "+c.start_date+" · Ответственный: "+c.responsible_name));
      if(c.goals)intro.append(node("p","",c.goals));details.append(intro);
      var planForm=node("form","correction-form");planForm.append(node("h3","","Добавить план работы"));
      var planTitle=field(planForm,"Название плана","text","title","Например, индивидуальный план");var planGoal=field(planForm,"Цель","textarea","goal","Цель");var planTasks=field(planForm,"Задачи","textarea","tasks","Задачи");var planType=document.createElement("select");[["individual","Индивидуальный план"],["program","Общая программа"]].forEach(o=>{var op=document.createElement("option");op.value=o[0];op.textContent=o[1];planType.append(op);});planForm.append(planType);
      var planSave=node("button","primary-btn","Сохранить план");planSave.type="submit";planForm.append(planSave);planForm.addEventListener("submit",function(e){e.preventDefault();app.apiRequest("api/correction-work.php",{method:"POST",body:JSON.stringify({action:"save_plan",case_id:caseId,title:planTitle.value,goal:planGoal.value,tasks:planTasks.value,plan_type:planType.value})}).then(()=>openCase(caseId,studentName)).catch(()=>alert("Не удалось сохранить план."));});details.append(planForm);
      var entryForm=node("form","correction-form");entryForm.append(node("h3","","Зафиксировать мероприятие"));
      var entryTitle=field(entryForm,"Тема / мероприятие","text","title","Название");var entryDate=field(entryForm,"Дата и время","datetime-local","event_date");entryDate.value=new Date().toISOString().slice(0,16);
      var entryType=document.createElement("select");[["individual_session","Индивидуальное занятие"],["group_session","Групповое занятие"],["conversation","Беседа"],["observation","Наблюдение"],["parent_meeting","Встреча с родителем"],["teacher_meeting","Взаимодействие с педагогом"],["consultation","Консультация"],["council","Консилиум"],["other","Другое"]].forEach(o=>{var op=document.createElement("option");op.value=o[0];op.textContent=o[1];entryType.append(op);});entryForm.append(entryType);
      var content=field(entryForm,"Содержание работы","textarea","content","Что проводилось");var observation=field(entryForm,"Наблюдения","textarea","observation","Наблюдения");var outcome=field(entryForm,"Результат","textarea","outcome","Результат");var next=field(entryForm,"Дальнейшие действия","textarea","next_steps","Следующие шаги");
      var entrySave=node("button","primary-btn","Сохранить запись");entrySave.type="submit";entryForm.append(entrySave);entryForm.addEventListener("submit",function(e){e.preventDefault();app.apiRequest("api/correction-work.php",{method:"POST",body:JSON.stringify({action:"add_entry",case_id:caseId,title:entryTitle.value,event_date:entryDate.value.replace("T"," "),entry_type:entryType.value,content:content.value,observation:observation.value,outcome:outcome.value,next_steps:next.value})}).then(()=>openCase(caseId,studentName)).catch(()=>alert("Не удалось сохранить запись."));});details.append(entryForm);
      details.append(node("h3","","История работы"));
      (data.entries||[]).forEach(function(x){var card=node("article","correction-case");card.append(node("strong","",x.title),node("div","correction-meta",x.event_date+" · "+x.entry_type),node("p","",x.content||""),node("p","",x.observation||""),node("p","",x.outcome||""),node("p","",x.next_steps||""));details.append(card);});
      details.append(node("h3","","Планы"));(data.plans||[]).forEach(function(x){var card=node("article","correction-case");card.append(node("strong","",x.title),node("div","correction-meta",x.plan_type+" · "+x.status),node("p","",x.goal||""),node("p","",x.tasks||""));details.append(card);});
      details.append(node("h3","","Динамика"));(data.metrics||[]).forEach(function(x){var card=node("article","correction-case");card.append(node("strong","",x.criterion),node("div","correction-meta",x.assessed_at+" · "+x.assessment),node("p","",x.comment||""));details.append(card);});
    }).catch(function(){state(details,"Не удалось открыть карту. Возможно, доступ к ней не назначен.");});
  }
  function showRoot(){setScreen("root");heading.querySelector("h2").textContent="Коррекционная работа";heading.querySelector("p").textContent="Выберите направление сопровождения.";}
  entries.append(cardButton("Коррекционно-развивающая работа","Сопровождение учащихся с ОВЗ","🧩",function(){openDirection("ovz");}),cardButton("Индивидуальное сопровождение","Группа особого внимания, профилактическая работа","🛡️",function(){openDirection("individual");}));
  rootBack.addEventListener("click",function(){showRoot();});
  stepBack.addEventListener("click",function(){if(screen==="detail")openStudents(currentClass);else if(screen==="students")openClasses(currentLevel);else if(screen==="classes")openDirection(currentDirection);else showRoot();});
  /* Корневой экран раздела сразу показывает оба направления. */
  landing.hidden=true;
  root.hidden=false;
  showRoot();
});



/* Emergency assistance modal and saved cases */
window.PsySpaceExtensions.register("emergency-assistance",function(app){
"use strict";
if(window.__emergencyAssistLoaded)return;window.__emergencyAssistLoaded=true;
const api="api/emergency-assistance.php",phone="8-800-2000-122";
const scenarios=[
["distress","Сильный эмоциональный срыв","Плач, истерика, сильные эмоции","💗"],
["anxiety","Тревога или паническая реакция","Страх, дрожь, учащённое дыхание","🌬️"],
["withdrawal","Ребёнок замкнулся","Молчание, отказ от контакта","💬"],
["aggression","Агрессия или потеря контроля","Возбуждение, угрозы","⚠️"],
["bullying","Конфликт или травля","Буллинг, конфликтная ситуация","👥"],
["trauma","Горе или травмирующее событие","Потеря, потрясение","☁️"],
["safety","Угроза себе или окружающим","Самоповреждение, опасность","🛡️"],
["physical","Физическое недомогание","Слабость, головокружение","🩺"],
["other","Другая ситуация","Не подходит ни одна карточка","🧭"]];
let overlay,modal,body,selectedScenario,form={observations:[],safety:[],actions:[],outcome:{},notes:"",studentId:null,className:"",studentName:""};
const esc=s=>String(s||"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
function req(method,data){let o={method,credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}};if(method==="POST"){return fetch("/psyspace/api/auth/me.php",{credentials:"same-origin",cache:"no-store",headers:{Accept:"application/json"}}).then(r=>r.json()).then(session=>{if(!session.ok||!session.csrf_token)throw Error("Не удалось получить защитный токен");let token=session.csrf_token;o.headers["Content-Type"]="application/json";o.headers["X-CSRF-TOKEN"]=token;o.body=JSON.stringify(Object.assign({},data,{csrf_token:token}));return fetch(api,o);}).then(r=>r.json().then(d=>{if(!r.ok||!d.ok)throw Error(d.error||"Ошибка");return d;}));}return fetch(api,o).then(r=>r.json().then(d=>{if(!r.ok||!d.ok)throw Error(d.error||"Ошибка");return d;}));}
function styles(){let existing=document.getElementById("emergencyAssistCss");if(existing){document.head.append(existing);return;}let s=document.createElement("style");s.id="emergencyAssistCss";s.textContent=".ea-overlay{position:fixed;inset:0;z-index:99999;background:rgba(17,40,31,.42);backdrop-filter:blur(7px);display:flex;justify-content:center;align-items:center;padding:12px}.ea-overlay[hidden]{display:none!important}.ea-modal{background:#f5f9f6;border-radius:24px;width:min(100%,960px);height:min(92dvh,900px);display:flex;flex-direction:column;overflow:hidden;color:#21382d;box-shadow:0 25px 70px #0003}.ea-head{display:flex;gap:12px;align-items:flex-start;padding:20px 22px;border-bottom:1px solid #e2ece5;background:linear-gradient(135deg,#fff,#f3faf5)}.ea-head>div{flex:1}.ea-head h2{margin:0;font-size:22px;line-height:1.3;font-weight:800;color:#20382d}.ea-head p{margin:7px 0 0;color:#72847a;line-height:1.45}.ea-close{flex:none;border:0;background:#e9f2ec;color:#367452;border-radius:13px;width:44px;height:44px;font-size:24px;cursor:pointer}.ea-body{padding:20px;overflow:auto;flex:1}.ea-body h3{font-size:20px;line-height:1.3;margin:22px 0 12px;color:#243b30}.ea-body>p{font-size:15px;line-height:1.55;color:#718279;margin:0 0 18px}.ea-foot{padding:10px 16px calc(10px + env(safe-area-inset-bottom));display:flex;align-items:center;gap:12px;background:#fff8e7;border-top:1px solid #eee2c6}.ea-phone{flex:1;color:#86601d;font-weight:850;font-size:19px;text-decoration:none}.ea-foot small{display:block;font-size:11px;color:#6f6858}.ea-call{background:#f2d89b;color:#684b16;text-decoration:none;border-radius:13px;padding:11px 15px;font-weight:800}.ea-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.ea-card{background:#fff;border:1px solid #dce9e0;border-radius:18px;padding:16px;text-align:left;min-height:140px;cursor:pointer;display:flex;flex-direction:column;align-items:flex-start;gap:5px;box-shadow:0 3px 10px rgba(35,83,55,.035);transition:background .15s,border-color .15s,transform .15s}.ea-card span{font-size:22px}.ea-card strong{display:block!important;margin:4px 0!important;color:#2d6e4d!important;font-size:16px!important;line-height:1.35!important;font-weight:750!important}.ea-card small{color:#718279!important;font-size:13px!important;line-height:1.45!important}.ea-card:active{transform:scale(.985);background:#f1f8f3}.ea-opt{display:flex;gap:12px;align-items:flex-start;background:#fff;border:1px solid #dce9e0;border-radius:15px;padding:13px 14px;margin:9px 0;color:#2b4035;line-height:1.45;box-shadow:0 2px 8px rgba(35,83,55,.025)}.ea-opt input{flex:none;margin-top:3px;accent-color:#32845b;width:18px;height:18px}.ea-select,.ea-text{width:100%;box-sizing:border-box;border:1px solid #d6e5db;border-radius:14px;padding:13px;background:#fff;color:#253b30;font:inherit}.ea-text{min-height:100px;resize:vertical}.ea-btn{border:0;border-radius:14px;padding:12px 16px;font:inherit;font-weight:750;cursor:pointer;transition:transform .15s,opacity .15s}.ea-primary{background:linear-gradient(135deg,#4a9a6b,#27744f);color:#fff;box-shadow:0 5px 14px rgba(39,116,79,.14)}.ea-secondary{background:#e8f1eb;color:#35684c}.ea-danger{background:#fff0ed;color:#93473d;border:1px solid #f0d0c9}.ea-btn:active{transform:scale(.98)}.ea-btn:disabled{opacity:.55;cursor:wait}.ea-row{display:flex;gap:12px;align-items:center;background:#fff;border:1px solid #dce9e0;border-radius:16px;padding:14px;margin:9px 0}.ea-row>div{flex:1;min-width:0}.ea-row b{display:block;color:#2b4937;margin-bottom:4px}.ea-row small{display:block;color:#78867d;font-size:12px;line-height:1.5;margin-top:3px}.ea-empty{padding:26px;text-align:center;background:#fff;border:1px solid #e0eae3;border-radius:18px;color:#718279}.ea-alert{padding:16px 18px;border-radius:18px;background:#fff0ed;border:1px solid #f0d0c9;color:#89473d;line-height:1.55;margin:0 0 18px}.ea-detail{padding:15px;border-radius:16px;background:#fff;border:1px solid #dce9e0;margin:10px 0}.ea-focus{background:#eaf4ed;border:1px solid #cfe4d5;border-radius:18px;padding:16px 18px;margin:14px 0 20px}.ea-focus small{font-weight:800;letter-spacing:.12em;color:#42845c}.ea-focus p{margin:8px 0 0;font-size:15px;line-height:1.55;color:#2f5740}.ea-step{align-items:center!important}.ea-step input{margin-left:auto}.ea-step-num{flex:none;width:30px;height:30px;border-radius:10px;background:#e5f2e9;color:#2d7550;display:flex;align-items:center;justify-content:center;font-weight:800}.ea-detail p{white-space:pre-wrap;line-height:1.55;color:#718279;margin:8px 0 0}.ea-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:18px}.ea-actions .ea-btn{flex:1 1 auto;min-width:120px}@media(max-width:700px){.ea-overlay{padding:0}.ea-modal{width:100%;height:100dvh;border-radius:0}.ea-head{padding:18px 16px}.ea-head h2{font-size:20px}.ea-body{padding:16px}.ea-grid{gap:10px}.ea-card{min-height:126px;padding:13px;border-radius:16px}.ea-card strong{font-size:15px}.ea-card small{font-size:12px}.ea-opt{padding:12px;border-radius:14px}.ea-foot{gap:8px;padding:9px 12px calc(9px + env(safe-area-inset-bottom))}.ea-phone{font-size:17px}.ea-call{padding:10px 12px}.ea-actions{gap:8px}.ea-actions .ea-btn{min-width:calc(50% - 8px)}}";s.textContent += "#page-home .ea-bar{display:flex!important;flex-wrap:wrap!important;gap:9px!important;margin:16px 0!important;padding:14px!important;border:1px solid #dce9e0!important;border-radius:20px!important;background:#f8fbf9!important;box-shadow:0 3px 12px rgba(35,83,55,.04)!important}#page-home .ea-bar button{box-sizing:border-box!important;display:flex!important;align-items:center!important;justify-content:center!important;white-space:normal!important;text-align:center!important;border:0!important;border-radius:13px!important;padding:11px 13px!important;min-height:48px!important;font-family:inherit!important;font-weight:700!important;line-height:1.35!important;cursor:pointer!important}#page-home .ea-bar .ea-main{flex:1 1 100%!important;background:transparent!important;color:#285f43!important;text-align:left!important;display:block!important;border:0!important;padding:2px 4px 8px!important;cursor:default!important;box-shadow:none!important}#page-home .ea-bar .ea-main strong,#page-home .ea-bar .ea-main small{display:block!important}#page-home .ea-bar .ea-main strong{font-size:16px!important}#page-home .ea-bar .ea-main small{margin-top:3px!important;color:#98645f!important;font-size:13px!important;font-weight:400!important}#page-home .ea-bar .ea-arrow{flex:1!important;background:#f5e8e5!important;color:#944c45!important;font-size:14px!important}#page-home .ea-bar .ea-history{flex:1!important;background:#e9f1ec!important;color:#286447!important;font-size:14px!important}";s.textContent += ".ea-case-head{display:flex;gap:12px;align-items:flex-start;background:linear-gradient(135deg,#fff,#f0f7f2);border:1px solid #dce9e0;border-radius:20px;padding:18px;margin:0 0 16px}.ea-case-icon{flex:0 0 38px;width:38px;height:38px;border-radius:13px;background:#e0f0e5;color:#367650;display:grid;place-items:center;font-weight:900}.ea-case-head h3{margin:0 0 7px!important;font-size:19px!important}.ea-case-meta{color:#74867b;font-size:13px;line-height:1.5}.ea-status-pill{display:inline-flex;margin-top:10px;padding:6px 10px;border-radius:999px;font-size:12px;font-weight:750}.ea-status-done{background:#e5f3e9;color:#34734d}.ea-status-follow{background:#fff1d6;color:#8b651f}.ea-detail{padding:17px!important;border-radius:18px!important;margin:12px 0!important}.ea-detail-title{display:flex;gap:10px;align-items:center;font-size:16px;color:#294536}.ea-detail-mark{width:8px;height:24px;border-radius:6px;background:#6eaa82}.ea-detail-list{list-style:none;padding:0;margin:14px 0 0;display:grid;gap:10px}.ea-detail-list li{display:flex;gap:10px;align-items:flex-start;background:#f5f9f6;border:1px solid #e3eee6;border-radius:12px;padding:11px 12px;color:#354d3d;line-height:1.5}.ea-detail-check{flex:none;color:#3d855a;font-weight:900}.ea-detail-grid{display:grid;gap:10px;margin-top:12px}.ea-detail-item{padding:12px;border-radius:13px;background:#f5f9f6;border:1px solid #e3eee6}.ea-detail-item small{display:block;color:#74867b;font-size:12px;font-weight:750;margin-bottom:5px}.ea-detail-item>div{color:#334c3c;line-height:1.5}.ea-chip{display:inline-flex;background:#e5f1e8;color:#346b49;border-radius:999px;padding:5px 9px;margin:3px;font-size:13px}.ea-detail-text{white-space:pre-wrap;margin-top:12px;color:#3b5545;line-height:1.6}.ea-detail-empty{margin-top:12px;color:#89978e;background:#f7faf8;padding:12px;border-radius:12px;font-size:14px}@media(max-width:700px){.ea-case-head{padding:15px}.ea-detail{padding:15px!important}.ea-detail-list li{padding:10px}}";document.head.append(s);}
function makeModal(){styles();overlay=document.createElement("div");overlay.className="ea-overlay";overlay.hidden=true;overlay.innerHTML='<section class="ea-modal" role="dialog" aria-modal="true"><header class="ea-head"><div><h2>Экстренная психологическая помощь</h2><p>Пошаговая поддержка ребёнка в кризисной ситуации</p></div><button class="ea-close" aria-label="Закрыть">×</button></header><main class="ea-body"></main><footer class="ea-foot"><div><small>Детский телефон доверия</small><a class="ea-phone" href="tel:88002000122">'+phone+'</a></div><a class="ea-call" href="tel:88002000122">Позвонить</a></footer></section>';document.body.append(overlay);modal=overlay.querySelector(".ea-modal");body=overlay.querySelector(".ea-body");overlay.querySelector(".ea-close").onclick=close;overlay.onclick=e=>{if(e.target===overlay)close();};document.addEventListener("keydown",e=>{if(e.key==="Escape"&&!overlay.hidden)close();});}
function open(view){selectedScenario=null;if(!overlay)makeModal();overlay.hidden=false;document.body.style.overflow="hidden";form={observations:[],safety:[],actions:[],outcome:{},notes:"",studentId:null,className:"",studentName:""};if(view==="history")history();else if(view==="cards")cards();else start();}
function close(){overlay.hidden=true;document.body.style.overflow="";}
function cardMarkup(){return '<div class="ea-grid">'+scenarios.map(s=>'<button class="ea-card" data-s="'+s[0]+'"><span>'+s[3]+'</span><strong>'+esc(s[1])+'</strong><small>'+esc(s[2])+'</small></button>').join("")+'</div>';}
function cards(){body.innerHTML='<p><b>Выберите ситуацию</b> — откроется соответствующий алгоритм.</p>'+cardMarkup()+'<div class="ea-actions"><button class="ea-btn ea-secondary" data-start>Общий алгоритм</button></div>';body.querySelectorAll("[data-s]").forEach(b=>b.onclick=()=>{selectedScenario=scenarios.find(s=>s[0]===b.dataset.s);guidance();});body.querySelector("[data-start]").onclick=start;}
function start(){body.innerHTML='<div class="ea-alert"><b>Сначала безопасность.</b> При непосредственной угрозе не оставляйте ребёнка одного, подключите ответственного сотрудника и действуйте по школьному протоколу. При тяжёлых физических симптомах организуйте медицинскую помощь.</div><h3>Что наблюдаете?</h3>'+checks("observations",["Плачет","Кричит","Сильно испуган","Злится / раздражён","Подавлен","Замкнулся / молчит","Беспокойно двигается","Застыл / не реагирует","Дрожь","Учащённое дыхание","Головокружение / слабость","Тошнота / боль","Сердцебиение","Не могу определить"])+'<h3>Есть ли непосредственная опасность?</h3>'+checks("safety",["Самоповреждение / суицидальные высказывания","Травма или уже причинённый вред","Угроза окружающим / опасное поведение","Тяжёлые симптомы / спутанность","Опасность не выявлена","Пока невозможно оценить"])+'<div class="ea-actions"><button class="ea-btn ea-primary" data-next>Продолжить</button><button class="ea-btn ea-secondary" data-cards>Карточки</button></div>';bindChecks();body.querySelector("[data-next]").onclick=()=>{form.safety=read("safety");if(form.safety.some(x=>/самоповреждение|травма|угроза окружающим|тяжёлые симптомы/.test(x)))safetyScreen();else guidance();};body.querySelector("[data-cards]").onclick=cards;}
function checks(key,items){return '<div><strong>'+keyLabel(key)+'</strong>'+items.map(x=>'<label class="ea-opt"><input type="checkbox" data-k="'+key+'" value="'+esc(x)+'"><span>'+esc(x)+'</span></label>').join("")+'</div>';}
function keyLabel(k){return k==="safety"?"Проверка безопасности":"Наблюдаемые признаки";}
function bindChecks(){body.querySelectorAll("[data-k]").forEach(i=>i.onchange=()=>form[i.dataset.k]=read(i.dataset.k));}
function read(k){return Array.from(body.querySelectorAll('[data-k="'+k+'"]:checked')).map(i=>i.value);}
function safetyScreen(){body.innerHTML='<div class="ea-alert"><b>Немедленный приоритет — безопасность.</b> При непосредственном риске обеспечьте непрерывное сопровождение ребёнка, подключите ответственного сотрудника и действуйте по кризисному протоколу. При необходимости вызовите экстренные службы.</div><h3>Уточните признаки риска</h3>'+checks("safety",["Мысли / высказывания о самоубийстве или самоповреждении","Есть намерение или план причинить вред","Самоповреждение уже произошло / есть травма","Риск причинения вреда другим","Обморок, судороги, тяжёлая одышка, спутанность","Непосредственная опасность не подтверждается","Требуется дополнительная оценка"])+'<div class="ea-actions"><button class="ea-btn ea-primary" data-go>К рекомендациям</button><button class="ea-btn ea-secondary" data-back>Назад</button></div>';bindChecks();body.querySelector("[data-go]").onclick=()=>{form.safety=read("safety");guidance();};body.querySelector("[data-back]").onclick=start;}
function advice(){let id=selectedScenario?.[0]||"other";let m={
distress:["Уведите ребёнка из ситуации, где есть зрители, шум или дополнительные требования. По возможности предложите тихое, безопасное место.","Оставайтесь рядом, говорите медленно и коротко. Не требуйте прекратить плакать и не задавайте сразу много вопросов.","Признайте переживание без оценки: «Вижу, тебе сейчас очень тяжело», «Я рядом, можем не торопиться».","Предложите простую поддержку на выбор: вода, салфетки, сесть, побыть в тишине, позвать доверенного взрослого.","Когда напряжение снизится, уточните только то, что необходимо для понимания случившегося и дальнейшей безопасности. Не торопите обсуждение."],
anxiety:["Снизьте число раздражителей: шум, толпу, лишние разговоры. Предложите безопасное место и удобное положение.","Спокойно обозначьте происходящее: «Ты сейчас сильно тревожишься. Я рядом, мы будем делать по одному шагу».","Предложите ориентирование в окружающем: назвать несколько видимых предметов, почувствовать опору ног, выбрать предмет или точку для внимания. Не навязывайте упражнение.","Не требуйте глубокого дыхания или задержек дыхания. Если ребёнку комфортно, предложите просто замедлить выдох или дышать естественно вместе с вами.","Уточните, что именно пугает сейчас и какая помощь нужна в ближайшую минуту. При необычных/тяжёлых физических симптомах организуйте медицинскую оценку."],
withdrawal:["Обеспечьте спокойное пространство и присутствие взрослого; не окружайте ребёнка и не требуйте зрительного контакта.","Сократите вопросы до одного простого, с паузой на ответ. Не заполняйте молчание непрерывными словами.","Предложите альтернативы речи: кивок, жест, карточка, написать, нарисовать или выбрать из двух вариантов.","Скажите, что он может не говорить сейчас, но вы готовы вернуться к разговору. Не используйте угрозы, уговоры или давление.","Проверьте базовые потребности и безопасность; при необычном отсутствии реакции, спутанности или резком ухудшении подключите медицинскую помощь."],
aggression:["Обеспечьте безопасность: уберите других детей и опасные предметы, сохраните дистанцию и свободный выход. Не блокируйте ребёнка.","Подключите коллегу/ответственного сотрудника, если ситуация может выйти из-под контроля. Не пытайтесь физически удерживать без необходимой подготовки и протокола.","Говорите короткими нейтральными фразами, ровным голосом. Не спорьте, не провоцируйте, не угрожайте и не стыдите.","Ограничьте требования и предложите безопасный выбор: отойти в спокойное место, сесть, сделать паузу, позвать взрослого.","После снижения возбуждения кратко выясните триггер, ущерб/опасность и что поможет предотвратить повторение. Обсуждение и последствия — только в спокойном состоянии."],
bullying:["В первую очередь прекратите воздействие и обеспечьте ребёнку безопасное место; при необходимости разделите участников и подключите взрослых.","Выслушайте ребёнка индивидуально. Дайте понять, что сообщение принято всерьёз и ответственность за травлю не лежит на нём.","Уточните факты, необходимые для защиты: что произошло, где, кто участвовал, продолжается ли опасность. Не устраивайте немедленное совместное выяснение отношений.","Не обещайте абсолютную тайну: объясните, что информация будет передана только тем, кто нужен для обеспечения безопасности.","Согласуйте конкретные меры защиты и наблюдения в школе, ответственных взрослых и способ сообщить о повторении. Дальнейшую работу ведите по школьному алгоритму."],
trauma:["Обеспечьте безопасность и уменьшите число людей вокруг. Предложите ребёнку выбрать место и присутствие доверенного взрослого.","Сначала уточните текущие потребности и безопасность, а не подробности события: «Что тебе нужно прямо сейчас?», «Ты сейчас в безопасности?».","Не заставляйте рассказывать, не задавайте наводящих вопросов и не просите повторно описывать травмирующее событие.","Используйте спокойные, простые фразы, признавайте переживания и избегайте обесценивания или обещаний, которые не можете гарантировать.","Определите ближайшую поддержку: сопровождающий взрослый, связь с законными представителями в соответствии с протоколом, повторная встреча, при необходимости специализированная/медицинская помощь."],
safety:["Не оставляйте ребёнка одного при непосредственной угрозе. Организуйте непрерывное сопровождение и подключите ответственного сотрудника/администрацию по школьному протоколу.","Спокойно и прямо уточните, есть ли сейчас намерение причинить вред себе или другим, предпринимались ли действия и есть ли доступ к опасным средствам. Не избегайте прямых вопросов.","Если это безопасно, ограничьте доступ к опасным предметам/средствам и переместите ребёнка в безопасное пространство. Не используйте физическое вмешательство без соответствующей подготовки.","При непосредственном риске, травме или необходимости медицинской оценки организуйте экстренную помощь; уведомление законных представителей — по установленному протоколу.","Передавайте ребёнка только ответственному взрослому, обеспечьте согласованный план сопровождения и дальнейшей оценки. Не завершайте контакт, пока безопасность не обеспечена."],
physical:["Прекратите нагрузку, обеспечьте безопасное положение и спокойное место. Не оставляйте ребёнка без наблюдения при выраженных симптомах.","Уточните, что ощущает ребёнок, когда началось, усиливается ли симптом, были ли травма или другие обстоятельства. Не диагностируйте самостоятельно.","Не списывайте симптомы на тревогу и не назначайте дыхательные/физические упражнения до оценки состояния.","При обмороке, судорогах, сильной боли, выраженной одышке, спутанности, резком ухудшении или других тревожных признаках незамедлительно организуйте медицинскую помощь.","При отсутствии экстренных признаков действуйте по медицинскому протоколу школы, информируйте ответственных и фиксируйте только необходимые сведения."],
other:["Обеспечьте спокойное место, снизьте стимуляцию и обозначьте, что помощь доступна без давления.","Начните с простого контакта: представьтесь, коротко объясните, почему вы рядом, и предложите один понятный вопрос.","Проверьте непосредственную безопасность, физическое состояние и базовые потребности. При сомнениях подключите ответственного сотрудника.","Предложите ребёнку выбор доступных способов помощи и не требуйте немедленного подробного рассказа.","Определите ближайший конкретный шаг, ответственного взрослого и необходимость повторной встречи или дополнительной помощи."]};return m[id]||m.other;}function guidance(){let list=advice(),focus={
distress:"Сейчас главная задача — помочь эмоциям постепенно снизиться, не стыдя ребёнка и не требуя объяснений.",
anxiety:"Сейчас главная задача — снизить тревожную нагрузку, вернуть ощущение опоры и проверить, нет ли медицинских признаков опасности.",
withdrawal:"Сейчас главная задача — сохранить контакт без давления и дать ребёнку доступный способ сообщить о потребностях.",
aggression:"Сейчас главная задача — безопасность, дистанция и снижение возбуждения; обсуждение причин позже.",
bullying:"Сейчас главная задача — выслушать без обвинений и обеспечить защиту от повторного воздействия.",
trauma:"Сейчас главная задача — чувство безопасности, контроль над темпом общения и отсутствие принуждения к рассказу.",
safety:"Сейчас главная задача — немедленно оценить риск и организовать непрерывное сопровождение и помощь.",
physical:"Сейчас главная задача — не списывать симптомы на эмоции и своевременно организовать медицинскую оценку.",
other:"Сейчас главная задача — спокойный контакт, оценка безопасности и выявление ближайшей потребности ребёнка."
};body.innerHTML='<div class="ea-alert">При непосредственной угрозе жизни/здоровью, травме, потере сознания, судорогах, выраженной одышке или спутанности организуйте экстренное реагирование, не продолжая обычный алгоритм.</div><section class="ea-focus"><small>ФОКУС ПОМОЩИ</small><p>'+esc(focus[selectedScenario?.[0]]||focus.other)+'</p></section><h3>Что делать в этой ситуации</h3>'+list.map((x,i)=>'<label class="ea-opt ea-step"><span class="ea-step-num">'+(i+1)+'</span><span>'+esc(x)+'</span><input type="checkbox" data-act="'+i+'"></label>').join("")+'<h3>Оценка контакта</h3>'+checks("contact",["Отвечает свободно","Ответы короткие / контакт затруднён","Контакт нестабильный","Жесты / кивки","Постепенно устанавливается","Отказывается говорить","Контакт не удаётся","Оценить невозможно"])+'<div class="ea-actions"><button class="ea-btn ea-primary" data-re>Повторная оценка</button><button class="ea-btn ea-secondary" data-back>Назад к выбору</button></div>';bindChecks();body.querySelector("[data-re]").onclick=()=>{form.actions=list.filter((x,i)=>body.querySelector('[data-act="'+i+'"]')?.checked);form.contact=read("contact");reassess();};body.querySelector("[data-back]").onclick=cards;}function reassess(){body.innerHTML='<h3>Повторная оценка</h3><label class="ea-opt"><span>Эмоциональное состояние</span><select class="ea-select" data-out="emotion"><option value="">Выберите…</option><option>Стало спокойнее</option><option>Улучшилось частично</option><option>Без изменений</option><option>Ухудшилось</option><option>Оценить невозможно</option></select></label><label class="ea-opt"><span>Физическое состояние</span><select class="ea-select" data-out="physical"><option value="">Выберите…</option><option>Симптомы уменьшились</option><option>Улучшилось частично</option><option>Без изменений</option><option>Ухудшилось</option><option>Симптомов не было</option><option>Оценить невозможно</option></select></label>'+checks("next",["Можно возвращаться к занятиям","Спокойное безопасное место","Сопровождение взрослым","Повторная встреча психолога","Связь с родителями / законными представителями","Информировать классного руководителя","Информировать администрацию","Медицинская помощь","Кризисное сопровождение"])+'<label><b>Дополнительная заметка (необязательно)</b><textarea class="ea-text" id="eaNotes" placeholder="Кратко, только необходимое…"></textarea></label><div class="ea-actions"><button class="ea-btn ea-primary" data-student>Выбрать учащегося</button><button class="ea-btn ea-secondary" data-back>Назад</button></div>';body.querySelectorAll("[data-out]").forEach(s=>s.onchange=()=>form.outcome[s.dataset.out]=s.value);bindChecks();body.querySelector("[data-student]").onclick=()=>{form.outcome.next=read("next");form.notes=body.querySelector("#eaNotes").value;student();};body.querySelector("[data-back]").onclick=guidance;}
function student(){body.innerHTML='<h3>Выберите учащегося</h3><p>Выбор выполняется после оказания помощи. Можно сохранить запись без идентификации.</p><label>Класс</label><select class="ea-select" id="eaClass"><option>Загрузка…</option></select><label style="display:block;margin-top:10px">Учащийся</label><select class="ea-select" id="eaStudent"><option value="0">Без указания учащегося</option></select><div class="ea-actions"><button class="ea-btn ea-primary" data-save>Сохранить случай</button><button class="ea-btn ea-secondary" data-back>Назад</button></div><div id="eaStatus"></div>';let cl=body.querySelector("#eaClass"),st=body.querySelector("#eaStudent");app.apiRequest("api/classes-list.php").then(d=>cl.innerHTML='<option value="">Класс не указан</option>'+d.classes.map(c=>'<option value="'+c.id+'">'+esc(c.name)+'</option>').join("")).catch(()=>cl.innerHTML='<option>Ошибка загрузки</option>');cl.onchange=()=>{form.className=cl.selectedOptions[0]?.text||"";st.innerHTML='<option value="0">Без указания учащегося</option>';if(cl.value)app.apiRequest("api/students-list.php?class_id="+encodeURIComponent(cl.value)).then(d=>st.innerHTML='<option value="0">Без указания учащегося</option>'+d.students.map(s=>'<option value="'+s.id+'">'+esc(s.display_name)+'</option>').join("")).catch(()=>{});};st.onchange=()=>form.studentName=st.selectedOptions[0]?.text||"";body.querySelector("[data-back]").onclick=reassess;body.querySelector("[data-save]").onclick=save;}
function save(){let b=body.querySelector("[data-save]");b.disabled=true;let payload={scenario_id:selectedScenario?.[0]||"other",scenario_title:selectedScenario?.[1]||"Другая ситуация",student_id:Number(body.querySelector("#eaStudent").value)>0?Number(body.querySelector("#eaStudent").value):null,class_name:form.className,student_name:form.studentName,details:{observations:form.observations,safety:form.safety,actions:form.actions,contact:form.contact,outcome:form.outcome,notes:form.notes},status:(form.outcome.next||[]).some(x=>/повторная встреча|сопровождение|кризисное|медицинская помощь|связь с родителями|информировать/i.test(x))?"follow_up":"completed"};req("POST",payload).then(()=>{body.innerHTML='<div class="ea-empty"><h3>✓ Случай сохранён</h3>Запись добавлена в историю оказания экстренной психологической помощи.</div><div class="ea-actions"><button class="ea-btn ea-primary" data-history>История случаев</button><button class="ea-btn ea-secondary" data-new>Новый случай</button><button class="ea-btn ea-secondary" data-close>Закрыть</button></div>';body.querySelector("[data-history]").onclick=history;body.querySelector("[data-new]").onclick=cards;body.querySelector("[data-close]").onclick=close;}).catch(e=>{b.disabled=false;body.querySelector("#eaStatus").textContent="Не удалось сохранить: "+e.message;});}
function history(){body.innerHTML='<h3>История экстренной психологической помощи</h3><p>Сохранённые случаи и последующее сопровождение.</p><div id="eaList"></div>';req("GET").then(d=>{let root=body.querySelector("#eaList");if(!d.cases.length){root.innerHTML='<div class="ea-empty">Сохранённых случаев пока нет.</div>';return;}let isAdmin=app.getCurrentUser?.()?.role==="admin";d.cases.forEach(c=>{let row=document.createElement("div");row.className="ea-row";row.innerHTML='<div><b>'+esc(c.scenario_title)+'</b><small>'+esc(c.created_at)+' · '+esc(c.class_name||"Класс не указан")+' · '+esc(c.student_name||"Не указан")+'</small><small>'+esc(c.status_label)+'</small></div><button class="ea-btn ea-secondary" data-open>Открыть</button>'+(isAdmin?'<button class="ea-btn ea-danger" data-delete title="Удалить случай">Удалить</button>':'');row.querySelector("[data-open]").onclick=()=>detail(c);if(isAdmin)row.querySelector("[data-delete]").onclick=()=>deleteCase(c);root.append(row);});}).catch(e=>body.innerHTML='<div class="ea-alert">Ошибка загрузки истории: '+esc(e.message)+' <button data-retry>Повторить</button></div>');}function deleteCase(c){if(!confirm("Удалить этот случай из истории? Действие нельзя отменить."))return;req("POST",{action:"delete_case",id:c.id}).then(()=>history()).catch(e=>alert("Не удалось удалить случай: "+e.message));}
function detail(c){let d=c.details||{};body.innerHTML='<div class="ea-case-head"><div class="ea-case-icon">✓</div><div><h3>'+esc(c.scenario_title)+'</h3><div class="ea-case-meta">'+esc(c.created_at)+' · '+esc(c.class_name||"Класс не указан")+' · '+esc(c.student_name||"Учащийся не указан")+'</div><span class="ea-status-pill '+(c.status==="follow_up"?"ea-status-follow":"ea-status-done")+'">'+esc(c.status_label||"")+'</span></div></div>'+detailBlock("Наблюдения",d.observations||[])+detailBlock("Безопасность",d.safety||[])+detailBlock("Оказанная помощь",d.actions||[])+detailBlock("Контакт",d.contact||[])+detailBlock("Повторная оценка",d.outcome||{})+detailBlock("Заметка",d.notes||"Нет заметки")+'<button class="ea-btn ea-secondary" data-back>← К истории случаев</button>';body.querySelector("[data-back]").onclick=history;}
function detailBlock(title,data){let content="";if(Array.isArray(data)){content=data.length?'<ul class="ea-detail-list">'+data.map(x=>'<li><span class="ea-detail-check">✓</span><span>'+esc(x)+'</span></li>').join("")+'</ul>':'<div class="ea-detail-empty">Не отмечено</div>';}else if(data&&typeof data==="object"){let entries=Object.entries(data);content=entries.length?'<div class="ea-detail-grid">'+entries.map(([k,v])=>'<div class="ea-detail-item"><small>'+esc(({emotion:"Эмоциональное состояние",physical:"Физическое состояние",next:"Дальнейшие действия"}[k]||k))+'</small><div>'+ (Array.isArray(v)?v.map(x=>'<span class="ea-chip">'+esc(x)+'</span>').join(""):esc(v||"—"))+'</div></div>').join("")+'</div>':'<div class="ea-detail-empty">Данные не указаны</div>';}else{content=data?'<div class="ea-detail-text">'+esc(data)+'</div>':'<div class="ea-detail-empty">Нет заметки</div>';}return '<section class="ea-detail"><div class="ea-detail-title"><span class="ea-detail-mark"></span><b>'+esc(title)+'</b></div>'+content+'</section>';}
function install(){styles();let bar=document.getElementById("emergencyAssistHome");if(!bar||bar.dataset.eaBound)return;bar.dataset.eaBound="1";bar.querySelector(".ea-arrow").onclick=()=>open("cards");bar.querySelector(".ea-history").onclick=()=>open("history");}
// Устанавливаем CSS сразу при загрузке модуля, чтобы блок не появлялся без оформления.
styles();
// Надёжное подключение: главная может появиться/перестроиться после запуска расширений.
install();
let attempts=0;
const retryTimer=setInterval(function(){
  install();
  attempts++;
  if(document.querySelector("#page-home .ea-bar")||attempts>240)clearInterval(retryTimer);
},500);
if(window.MutationObserver){
  const observer=new MutationObserver(function(){
    install();
    if(document.querySelector("#page-home .ea-bar"))observer.disconnect();
  });
  observer.observe(document.body,{childList:true,subtree:true});
  setTimeout(function(){observer.disconnect();},120000);
}
// Диагностический статус для проверки подключения в консоли браузера.
window.__emergencyAssistStatus={registered:true,initialized:true,install:install};
});
