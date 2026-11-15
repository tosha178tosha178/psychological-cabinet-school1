const { contextBridge, ipcRenderer } = require("electron");

contextBridge.exposeInMainWorld("psyspaceDesktop", {
  syncNotifications(items) {
    if (!Array.isArray(items)) return;
    const safeItems = items.slice(0, 1000).map((item) => ({
      id: Number(item && item.id) || 0,
      event_type: String(item && item.event_type || ""),
      title: String(item && item.title || ""),
      message: String(item && item.message || ""),
      is_read: item && item.is_read === true,
      target_page: String(item && item.target_page || ""),
      target_date: String(item && item.target_date || ""),
      related_id: Number(item && item.related_id) || 0
    }));
    ipcRenderer.send("psyspace:sync-notifications", safeItems);
  },
  onNotificationClick(callback) {
    if (typeof callback !== "function") return;
    ipcRenderer.removeAllListeners("psyspace:notification-click");
    ipcRenderer.on("psyspace:notification-click", (_event, id) => {
      callback(Number(id) || 0);
    });
  }
});
