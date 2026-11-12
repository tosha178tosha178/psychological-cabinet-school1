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
