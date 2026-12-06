// config.js
const DEFAULT_SUPABASE_URL = "https://hnzlgdwrdmyetbttmigh.supabase.co";
const DEFAULT_SUPABASE_KEY = "sb_publishable_gJI4hfyi3Lixqmu9EsjTA_NrEDV6kY";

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
    const saved = readStorage("SB_URL");
    return (saved || DEFAULT_SUPABASE_URL).replace(/\/+$/, "");
  },
  get key() {
    const saved = readStorage("SB_KEY");
    return (saved || DEFAULT_SUPABASE_KEY).trim();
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
