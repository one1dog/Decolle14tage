// config.js
// لا يحتوي هذا الملف على أي مفاتيح سرية أو كلمات مرور.

const runtimeConfig = (typeof window !== "undefined" && window.__APP_CONFIG__)
  ? window.__APP_CONFIG__
  : {};

function readStorage(key) {
  try {
    return localStorage.getItem(key) || "";
  } catch (err) {
    return "";
  }
}

function writeStorage(key, value) {
  try {
    if (value && value.trim()) {
      localStorage.setItem(key, value.trim());
    } else {
      localStorage.removeItem(key);
    }
  } catch (err) {}
}

export const AppConfig = {
  get url() {
    return (runtimeConfig.SUPABASE_URL || readStorage("SB_URL") || "").replace(/\/+$/, "");
  },
  get key() {
    return (runtimeConfig.SUPABASE_KEY || readStorage("SB_KEY") || "").trim();
  },
  save(url, key) {
    writeStorage("SB_URL", url);
    writeStorage("SB_KEY", key);
  },
  clear() {
    writeStorage("SB_URL", "");
    writeStorage("SB_KEY", "");
  },
  isConfigured() {
    return Boolean(this.url && this.key);
  }
};
