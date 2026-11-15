const { app, BrowserWindow, shell, dialog, Tray, Menu, nativeImage } = require("electron");
const path = require("node:path");
const fs = require("node:fs");

const APP_TITLE = "PsySpace — Психологический кабинет";
const START_URL = "https://psysbor1.ru";
const ALLOWED_ORIGIN = new URL(START_URL).origin;
const APP_ID = "ru.psysbor1.psyspace.desktop";
const SETTINGS_FILE = "desktop-settings.json";

let mainWindow = null;
let tray = null;
let isQuitting = false;
let hasEnteredCabinet = false;
let settings = { launchAtLogin: false };

app.setName(APP_TITLE);
app.setAppUserModelId(APP_ID);

function iconPath() {
  return path.join(__dirname, "assets", "app-icon.ico");
}
function windowIconPath() {
  return path.join(__dirname, "assets", "app-icon.png");
}
function hasAppIcon() {
  return fs.existsSync(iconPath());
}
function hasWindowIcon() {
  return fs.existsSync(windowIconPath());
}
function setWindowIcon(window) {
  if (!window || window.isDestroyed() || !hasWindowIcon()) return;
  const image = nativeImage.createFromPath(windowIconPath());
  if (!image.isEmpty()) window.setIcon(image);
}
function isLoginPageUrl(rawUrl) {
  try {
    const url = new URL(rawUrl);
    // /psyspace и /psyspace/ — штатная страница входа в кабинет.
    // После авторизованной работы переход на любой из этих адресов
    // означает выход и должен вернуть пользователя на публичную главную.
    return url.origin === ALLOWED_ORIGIN && [
      "/psyspace",
      "/psyspace/",
      "/psyspace/login.html",
      "/psyspace/login",
      "/psyspace/login/"
    ].includes(url.pathname.toLowerCase());
  } catch {
    return false;
  }
}
function rememberCabinetVisit(rawUrl) {
  try {
    const url = new URL(rawUrl);
    const isCabinetPath = url.pathname === "/psyspace" || url.pathname.startsWith("/psyspace/");
    if (url.origin === ALLOWED_ORIGIN && isCabinetPath && !isLoginPageUrl(rawUrl)) {
      hasEnteredCabinet = true;
    }
  } catch {}
}
function returnToPublicHome() {
  hasEnteredCabinet = false;
  if (mainWindow && !mainWindow.isDestroyed()) mainWindow.loadURL(START_URL).catch(showOfflinePage);
}
function settingsPath() {
  return path.join(app.getPath("userData"), SETTINGS_FILE);
}
function loadSettings() {
  try {
    const saved = JSON.parse(fs.readFileSync(settingsPath(), "utf8"));
    settings = { launchAtLogin: saved.launchAtLogin === true };
  } catch {
    settings = { launchAtLogin: false };
  }
}
function saveSettings() {
  try {
    fs.mkdirSync(app.getPath("userData"), { recursive: true });
    fs.writeFileSync(settingsPath(), JSON.stringify(settings, null, 2), "utf8");
  } catch (error) {
    console.error("[PsySpace] Не удалось сохранить настройки:", error);
  }
}
function isAllowedAppUrl(rawUrl) {
  try { return new URL(rawUrl).origin === ALLOWED_ORIGIN; }
  catch { return false; }
}
function openExternal(rawUrl) {
  try {
    const url = new URL(rawUrl);
    if (["http:", "https:", "mailto:"].includes(url.protocol)) shell.openExternal(url.href);
  } catch {}
}
async function showOfflinePage() {
  if (!mainWindow || mainWindow.isDestroyed()) return;
  const offlineFile = path.join(__dirname, "offline.html");
  if (fs.existsSync(offlineFile)) {
    await mainWindow.loadFile(offlineFile);
    return;
  }
  dialog.showMessageBox(mainWindow, {
    type: "warning", title: APP_TITLE,
    message: "Нет подключения к интернету",
    detail: "Для работы PsySpace требуется подключение к интернету."
  });
}
function showMainWindow() {
  if (!mainWindow || mainWindow.isDestroyed()) createWindow();
  if (!mainWindow || mainWindow.isDestroyed()) return;
  if (mainWindow.isMinimized()) mainWindow.restore();
  mainWindow.show();
  mainWindow.focus();
}
function updateTrayMenu() {
  if (!tray) return;
  tray.setContextMenu(Menu.buildFromTemplate([
    { label: "Открыть PsySpace", click: showMainWindow },
    { type: "separator" },
    {
      label: "Запускать вместе с Windows",
      type: "checkbox",
      checked: settings.launchAtLogin,
      click: (item) => {
        settings.launchAtLogin = item.checked;
        if (process.platform === "win32") app.setLoginItemSettings({ openAtLogin: item.checked, path: process.execPath });
        saveSettings();
        updateTrayMenu();
      }
    },
    { type: "separator" },
    { label: "Выход", click: () => { isQuitting = true; app.quit(); } }
  ]));
}
function createTray() {
  if (tray || !hasAppIcon()) return;
  tray = new Tray(iconPath());
  tray.setToolTip(APP_TITLE);
  tray.on("click", showMainWindow);
  updateTrayMenu();
}

function ensureWindowsShortcut(shortcutPath) {
  if (process.platform !== "win32") return;
  try {
    const directory = path.dirname(shortcutPath);
    fs.mkdirSync(directory, { recursive: true });
    const details = {
      target: process.execPath,
      args: [],
      cwd: path.dirname(process.execPath),
      description: APP_TITLE,
      icon: hasAppIcon() ? iconPath() : process.execPath,
      iconIndex: 0
    };
    const operation = fs.existsSync(shortcutPath) ? "update" : "create";
    const written = shell.writeShortcutLink(shortcutPath, operation, details);
    if (!written) console.error("[PsySpace] Не удалось создать ярлык:", shortcutPath);
  } catch (error) {
    console.error("[PsySpace] Ошибка создания ярлыка:", shortcutPath, error);
  }
}

function ensureWindowsShortcuts() {
  if (process.platform !== "win32" || !app.isPackaged) return;
  const shortcutName = "PsySpace — Психологический кабинет.lnk";
  // Ярлык рабочего стола восстанавливается, если его удалил или переместил Windows.
  ensureWindowsShortcut(path.join(app.getPath("desktop"), shortcutName));
  // Дублируем ярлык в стандартной папке меню «Пуск» с явным путём к ICO.
  ensureWindowsShortcut(path.join(
    app.getPath("appData"),
    "Microsoft", "Windows", "Start Menu", "Programs",
    shortcutName
  ));
}
function createWindow() {
  if (mainWindow && !mainWindow.isDestroyed()) {
    showMainWindow();
    return;
  }
  const options = {
    width: 1360, height: 900, minWidth: 900, minHeight: 640,
    show: false, title: APP_TITLE, autoHideMenuBar: true,
    backgroundColor: "#f4faf6",
    webPreferences: {
      contextIsolation: true, nodeIntegration: false,
      sandbox: true, spellcheck: true
    }
  };
  if (hasWindowIcon()) options.icon = windowIconPath();
  else if (hasAppIcon()) options.icon = iconPath();
  mainWindow = new BrowserWindow(options);
  setWindowIcon(mainWindow);
  mainWindow.once("ready-to-show", () => {
    if (!mainWindow || mainWindow.isDestroyed()) return;
    setWindowIcon(mainWindow);
    mainWindow.show();
  });
  mainWindow.on("page-title-updated", (event) => {
    event.preventDefault();
    if (mainWindow && !mainWindow.isDestroyed()) mainWindow.setTitle(APP_TITLE);
  });
  mainWindow.webContents.setWindowOpenHandler(({ url }) => {
    // Ссылки на страницы самого кабинета (например, кнопка входа
    // из презентации с target="_blank") открываем в текущем окне приложения.
    if (isAllowedAppUrl(url)) {
      if (mainWindow && !mainWindow.isDestroyed()) {
        mainWindow.loadURL(url).catch(showOfflinePage);
      }
    } else {
      // Внешние сайты по-прежнему открываются в браузере Windows.
      openExternal(url);
    }
    return { action: "deny" };
  });
  mainWindow.webContents.on("will-navigate", (event, url) => {
    // После выхода из профиля возвращаем приложение на публичную главную,
    // а не оставляем пользователя на форме авторизации.
    if (hasEnteredCabinet && isLoginPageUrl(url)) {
      event.preventDefault();
      returnToPublicHome();
      return;
    }
    if (!isAllowedAppUrl(url)) {
      event.preventDefault();
      openExternal(url);
    }
  });
  mainWindow.webContents.on("did-navigate", (_event, url) => {
    rememberCabinetVisit(url);
  });
  mainWindow.webContents.on("did-navigate-in-page", (_event, url) => {
    if (hasEnteredCabinet && isLoginPageUrl(url)) {
      returnToPublicHome();
      return;
    }
    rememberCabinetVisit(url);
  });
  mainWindow.webContents.on("did-fail-load", (_event, code, _description, url, isMainFrame) => {
    if (isMainFrame && code !== -3 && isAllowedAppUrl(url)) showOfflinePage();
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

const hasSingleInstanceLock = app.requestSingleInstanceLock();
if (!hasSingleInstanceLock) {
  app.quit();
} else {
  app.on("second-instance", showMainWindow);
  app.whenReady().then(() => {
    loadSettings();
    if (process.platform === "win32") {
      app.setAppUserModelId(APP_ID);
      app.setLoginItemSettings({ openAtLogin: settings.launchAtLogin, path: process.execPath });
      ensureWindowsShortcuts();
    }
    createTray();
    createWindow();
    app.on("activate", showMainWindow);
  });
}
app.on("before-quit", () => { isQuitting = true; });
app.on("window-all-closed", () => {
  // На Windows приложение остаётся в системном трее, пока пользователь не выберет «Выход».
});
