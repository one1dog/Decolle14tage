// config.js
const runtimeConfig = (typeof window !== "undefined" && window.__APP_CONFIG__)
  ? window.__APP_CONFIG__
  : {};

// تخزين احتياطي في الذاكرة إذا منع المتصفح localStorage
const memoryFallback = {
  SB_URL: "",
  SB_KEY: ""
};

function readStorage(key) {
  try {
    return localStorage.getItem(key) || memoryFallback[key] || "";
  } catch (err) {
    return memoryFallback[key] || "";
  }
}

function writeStorage(key, value) {
  const clean = (value || "").trim();
  memoryFallback[key] = clean;
  try {
    if (clean) {
      localStorage.setItem(key, clean);
    } else {
      localStorage.removeItem(key);
    }
  } catch (err) {
    // تجاهل خطأ المتصفح في وضع التصفح الخاص والاعتماد على memoryFallback
  }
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
  },
  async testConnection(url, key) {
    const cleanUrl = (url || "").trim().replace(/\/+$/, "");
    const cleanKey = (key || "").trim();
    if (!cleanUrl || !cleanKey) {
      throw new Error("يرجى ملء كل من Project URL و Publishable / anon Key.");
    }
    const res = await fetch(`${cleanUrl}/rest/v1/teams?select=id&limit=1`, {
      method: "GET",
      headers: {
        "apikey": cleanKey,
        "Authorization": `Bearer ${cleanKey}`
      }
    });
    if (!res.ok) {
      const txt = await res.text();
      throw new Error(`فشل الاتصال (${res.status}): ${txt}`);
    }
    return true;
  }
};
