// config.js
const runtimeConfig = (typeof window !== "undefined" && window.__APP_CONFIG__) ? window.__APP_CONFIG__ : {};

function getStoredValue(key) {
  try {
    return localStorage.getItem(key) || "";
  } catch (e) {
    return "";
  }
}

function setStoredValue(key, value) {
  try {
    if (value) {
      localStorage.setItem(key, value.trim());
    } else {
      localStorage.removeItem(key);
    }
  } catch (e) {}
}

export const AppConfig = {
  get supabaseUrl() {
    return (runtimeConfig.SUPABASE_URL || getStoredValue("SB_PROJECT_URL") || "").replace(/\/+$/, "");
  },
  get supabaseKey() {
    return (runtimeConfig.SUPABASE_KEY || getStoredValue("SB_PUBLISHABLE_KEY") || "").trim();
  },
  setLocalConnection(url, key) {
    setStoredValue("SB_PROJECT_URL", url);
    setStoredValue("SB_PUBLISHABLE_KEY", key);
  },
  clearLocalConnection() {
    setStoredValue("SB_PROJECT_URL", "");
    setStoredValue("SB_PUBLISHABLE_KEY", "");
  }
};
