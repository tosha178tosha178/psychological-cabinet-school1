const { app, BrowserWindow, shell, dialog } = require("electron");
const path = require("node:path");
const fs = require("node:fs");

const APP_TITLE = "МБОУ «СОШ № 1» — Психологический кабинет";
const START_URL = "https://psysbor1.ru";
const ALLOWED_ORIGIN = new URL(START_URL).origin;
let mainWindow;

app.setName(APP_TITLE);
app.setAppUserModelId("ru.psysbor1.psyspace.desktop");

function iconPath() {
  return path.join(__dirname, "assets", "app-icon.ico");
}

function isAllowedAppUrl(rawUrl) {
  try {
    const url = new URL(rawUrl);
    return url.origin === ALLOWED_ORIGIN;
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

function createWindow() {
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
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      spellcheck: true
    }
  });

  mainWindow.once("ready-to-show", () => mainWindow.show());
  mainWindow.on("page-title-updated", (event) => {
    event.preventDefault();
    mainWindow.setTitle(APP_TITLE);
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
    if (isMainFrame && errorCode !== -3 && isAllowedAppUrl(validatedURL)) {
      showOfflinePage();
    }
  });

  mainWindow.on("closed", () => {
    mainWindow = null;
  });

  mainWindow.loadURL(START_URL).catch(showOfflinePage);
}

app.whenReady().then(() => {
  createWindow();
  app.on("activate", () => {
    if (BrowserWindow.getAllWindows().length === 0) createWindow();
  });
});

app.on("window-all-closed", () => {
  if (process.platform !== "darwin") app.quit();
});
