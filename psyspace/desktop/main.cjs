const { app, BrowserWindow, shell, dialog, Tray, Menu, Notification, ipcMain } = require("electron");
const path = require("node:path");
const fs = require("node:fs");

const APP_TITLE = "МБОУ «СОШ № 1» — Психологический кабинет";
const START_URL = "https://psysbor1.ru";
const ALLOWED_ORIGIN = new URL(START_URL).origin;
const APP_ID = "ru.psysbor1.psyspace.desktop";
const SETTINGS_FILE = "desktop-settings.json";

let mainWindow = null;
let tray = null;
let isQuitting = false;
let settings = {
  notificationsEnabled: true,
  categories: { calendar: true, consultations: true, other: true },
  launchAtLogin: false,
  notificationBaselineReady: false,
  lastSeenNotificationId: 0
};

app.setName(APP_TITLE);
app.setAppUserModelId(APP_ID);

function iconPath() {
  return path.join(__dirname, "assets", "app-icon.ico");
}

function settingsPath() {
  return path.join(app.getPath("userData"), SETTINGS_FILE);
}

function loadSettings() {
  try {
    const saved = JSON.parse(fs.readFileSync(settingsPath(), "utf8"));
    settings = {
      ...settings,
      ...saved,
      categories: { ...settings.categories, ...(saved.categories || {}) }
    };
  } catch {
    // При первом запуске используем безопасные значения по умолчанию.
  }
}

function saveSettings() {
  try {
    fs.mkdirSync(app.getPath("userData"), { recursive: true });
    fs.writeFileSync(settingsPath(), JSON.stringify(settings, null, 2), "utf8");
  } catch (error) {
    console.error("[PsySpace desktop] Не удалось сохранить настройки:", error);
  }
}

function isAllowedAppUrl(rawUrl) {
  try {
    return new URL(rawUrl).origin === ALLOWED_ORIGIN;
  } catch {
    return false;
  }
}

function openExternal(rawUrl) {
  try {
    const url = new URL(rawUrl);
    if (url.protocol === "http:" || url.protocol === "https:" || url.protocol === "mailto:") {
      shell.openExternal(url.href);
    }
  } catch {
    // Некорректные и неизвестные схемы не открываем.
  }
}

async function showOfflinePage() {
  if (!mainWindow || mainWindow.isDestroyed()) return;
  const offlineFile = path.join(__dirname, "offline.html");
  if (fs.existsSync(offlineFile)) {
    await mainWindow.loadFile(offlineFile);
  } else {
    dialog.showMessageBox(mainWindow, {
      type: "warning",
      title: APP_TITLE,
      message: "Нет подключения к интернету",
      detail: "Для работы психологического кабинета требуется подключение к интернету."
    });
  }
}

function showMainWindow() {
  if (!mainWindow || mainWindow.isDestroyed()) createWindow();
  if (!mainWindow) return;
  if (mainWindow.isMinimized()) mainWindow.restore();
  mainWindow.show();
  mainWindow.focus();
}

function notificationCategory(item) {
  const type = String(item.event_type || "");
  if (type === "calendar_event_created" || type === "testing_request_created") return "calendar";
  if (type.startsWith("consultation_")) return "consultations";
  return "other";
}

function showSystemNotification(item) {
  if (!settings.notificationsEnabled) {
    console.info("[PsySpace desktop] Системные уведомления отключены в меню приложения.");
    return;
  }
  if (!Notification.isSupported()) {
    console.warn("[PsySpace desktop] Electron Notification API недоступен в этой среде.");
    return;
  }
  const category = notificationCategory(item);
  if (!settings.categories[category]) return;

  const title = String(item.title || "Новое уведомление PsySpace").slice(0, 180);
  const body = String(item.message || "").slice(0, 500);
  const notification = new Notification({
    title,
    body,
    icon: fs.existsSync(iconPath()) ? iconPath() : undefined,
    silent: false
  });

  notification.on("click", () => {
    showMainWindow();
    if (mainWindow && !mainWindow.isDestroyed()) {
      mainWindow.webContents.send("psyspace:notification-click", Number(item.id));
    }
  });
  notification.on("failed", (_event, error) => {
    console.error("[PsySpace desktop] Windows не смогла показать системное уведомление:", error);
  });
  notification.on("show", () => {
    console.info("[PsySpace desktop] Системное уведомление показано:", title);
  });
  notification.show();
}

function showTestSystemNotification() {
  if (!Notification.isSupported()) {
    dialog.showMessageBox(mainWindow || undefined, {
      type: "warning",
      title: APP_TITLE,
      message: "Windows не поддерживает системные уведомления в текущем запуске приложения.",
      detail: "Проверьте, что используется новая сборка PsySpace для Windows."
    });
    return;
  }
  const test = new Notification({
    title: "PsySpace — проверка уведомлений",
    body: "Системные уведомления Windows работают. Новые события PsySpace будут появляться здесь.",
    icon: fs.existsSync(iconPath()) ? iconPath() : undefined,
    silent: false
  });
  test.on("failed", (_event, error) => {
    console.error("[PsySpace desktop] Ошибка тестового уведомления:", error);
  });
  test.show();
}

function processNotifications(items) {
  if (!Array.isArray(items)) return;
  const normalized = items
    .filter((item) => item && Number.isSafeInteger(Number(item.id)) && Number(item.id) > 0)
    .map((item) => ({ ...item, id: Number(item.id) }));

  const maxId = normalized.reduce((max, item) => Math.max(max, item.id), 0);
  if (!settings.notificationBaselineReady) {
    settings.lastSeenNotificationId = maxId;
    settings.notificationBaselineReady = true;
    saveSettings();
    if (settings.notificationsEnabled) {
      normalized
        .filter((item) => item.is_read !== true && item.is_read !== 1 && item.is_read !== "1")
        .sort((a, b) => b.id - a.id)
        .slice(0, 3)
        .reverse()
        .forEach(showSystemNotification);
    }
    return;
  }

  const fresh = normalized
    .filter((item) => item.id > settings.lastSeenNotificationId)
    .sort((a, b) => a.id - b.id);

  // Фиксируем максимум даже при выключенных уведомлениях, чтобы старые события
  // не появлялись внезапно после повторного включения.
  if (maxId > settings.lastSeenNotificationId) {
    settings.lastSeenNotificationId = maxId;
    saveSettings();
  }

  if (!settings.notificationsEnabled) return;
  fresh.forEach((item) => {
    if (item.is_read !== true && item.is_read !== 1 && item.is_read !== "1") {
      showSystemNotification(item);
    }
  });
}

function createStartMenuShortcut() {
  if (process.platform !== "win32") return;
  try {
    const programs = path.join(app.getPath("appData"), "Microsoft", "Windows", "Start Menu", "Programs");
    fs.mkdirSync(programs, { recursive: true });
    const shortcut = path.join(programs, "PsySpace — Психологический кабинет.lnk");
    const shortcutTarget = process.env.PORTABLE_EXECUTABLE_FILE || process.execPath;
    shell.writeShortcutLink(shortcut, "create", {
      target: shortcutTarget,
      description: APP_TITLE,
      appUserModelId: APP_ID,
      icon: iconPath(),
      iconIndex: 0
    });
  } catch (error) {
    console.warn("[PsySpace desktop] Не удалось создать ярлык меню Пуск:", error);
  }
}

function updateTrayMenu() {
  if (!tray) return;
  const categoryItems = [
    { label: "Календарь и тестирования", type: "checkbox", checked: !!settings.categories.calendar,
      click: (item) => { settings.categories.calendar = item.checked; saveSettings(); updateTrayMenu(); } },
    { label: "Консультации", type: "checkbox", checked: !!settings.categories.consultations,
      click: (item) => { settings.categories.consultations = item.checked; saveSettings(); updateTrayMenu(); } },
    { label: "Прочие уведомления", type: "checkbox", checked: !!settings.categories.other,
      click: (item) => { settings.categories.other = item.checked; saveSettings(); updateTrayMenu(); } }
  ];

  const menu = Menu.buildFromTemplate([
    { label: "Открыть PsySpace", click: showMainWindow },
    { label: "Проверить системное уведомление", click: showTestSystemNotification },
    { type: "separator" },
    {
      label: "Системные уведомления Windows",
      type: "checkbox",
      checked: !!settings.notificationsEnabled,
      click: (item) => {
        settings.notificationsEnabled = item.checked;
        saveSettings();
        updateTrayMenu();
      }
    },
    { label: "Категории уведомлений", submenu: categoryItems },
    { type: "separator" },
    {
      label: "Запускать вместе с Windows",
      type: "checkbox",
      checked: !!settings.launchAtLogin,
      click: (item) => {
        settings.launchAtLogin = item.checked;
        if (process.platform === "win32") {
          app.setLoginItemSettings({ openAtLogin: item.checked, path: process.execPath });
        }
        saveSettings();
        updateTrayMenu();
      }
    },
    { type: "separator" },
    { label: "Выход", click: () => { isQuitting = true; app.quit(); } }
  ]);
  tray.setContextMenu(menu);
}

function createTray() {
  if (tray || !fs.existsSync(iconPath())) return;
  tray = new Tray(iconPath());
  tray.setToolTip(APP_TITLE);
  tray.on("click", showMainWindow);
  updateTrayMenu();
}

function createWindow() {
  if (mainWindow && !mainWindow.isDestroyed()) {
    showMainWindow();
    return;
  }

  mainWindow = new BrowserWindow({
    width: 1360,
    height: 900,
    minWidth: 900,
    minHeight: 640,
    show: false,
    title: APP_TITLE,
    autoHideMenuBar: true,
    backgroundColor: "#f4faf6",
    icon: iconPath(),
    webPreferences: {
      preload: path.join(__dirname, "preload.cjs"),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      spellcheck: true
    }
  });

  mainWindow.setIcon(iconPath());
  mainWindow.once("ready-to-show", () => {
    mainWindow.setIcon(iconPath());
    mainWindow.show();
  });
  mainWindow.on("page-title-updated", (event) => {
    event.preventDefault();
    if (mainWindow && !mainWindow.isDestroyed()) mainWindow.setTitle(APP_TITLE);
  });

  mainWindow.webContents.setWindowOpenHandler(({ url }) => {
    if (!isAllowedAppUrl(url)) openExternal(url);
    return { action: "deny" };
  });

  mainWindow.webContents.on("will-navigate", (event, url) => {
    if (!isAllowedAppUrl(url)) {
      event.preventDefault();
      openExternal(url);
    }
  });

  mainWindow.webContents.on("did-fail-load", (_event, errorCode, _description, validatedURL, isMainFrame) => {
    if (isMainFrame && errorCode !== -3 && isAllowedAppUrl(validatedURL)) showOfflinePage();
  });

  mainWindow.on("close", (event) => {
    if (!isQuitting && process.platform === "win32") {
      event.preventDefault();
      mainWindow.hide();
    }
  });

  mainWindow.on("closed", () => { mainWindow = null; });
  mainWindow.loadURL(START_URL).catch(showOfflinePage);
}

ipcMain.on("psyspace:sync-notifications", (event, items) => {
  const senderUrl = event.senderFrame && event.senderFrame.url;
  if (!isAllowedAppUrl(senderUrl)) return;
  processNotifications(items);
});

app.on("second-instance", showMainWindow);

app.whenReady().then(() => {
  loadSettings();
  if (process.platform === "win32") {
    app.setLoginItemSettings({ openAtLogin: !!settings.launchAtLogin, path: process.execPath });
    createStartMenuShortcut();
  }
  createTray();
  createWindow();

  app.on("activate", showMainWindow);
});

app.on("before-quit", () => { isQuitting = true; });
app.on("window-all-closed", () => {
  // На Windows приложение продолжает работать в системном трее.
});
