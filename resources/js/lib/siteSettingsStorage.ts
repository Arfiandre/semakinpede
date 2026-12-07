import { SiteSettings } from "@/types/settings";
import { saveSettingsDB } from "@/lib/db";

export const SETTINGS_STORAGE_KEY = "kfi_site_settings";
export const SETTINGS_UPDATE_EVENT = "kfi_settings_updated";

export const DEFAULT_SITE_SETTINGS: SiteSettings = {
  logoUrl: "", // Jika kosong, menggunakan logo default bawaan website
  projectTitle: "Semakin Pede",
  projectTagline: "Komunitas Trader Futures Indonesia",
  projectDescription:
    "Komunitas edukasi trading kontrak berjangka komoditi (Gold, Oil, CPO) Indonesia. Berfokus pada manajemen risiko, kepatuhan regulasi BAPPEBTI, dan analisis data pasar secara rasional.",
  socialMedia: {
    whatsapp: "https://wa.me/628176792110?text=Halo%20Admin%20Semakin%20Pede",
    telegram: "https://t.me/semakinpede",
    instagram: "https://instagram.com/semakinpede",
    youtube: "https://youtube.com/@semakinpede",
  },
  updatedAt: "2026-10-16T13:30:00.000Z",
};

/**
 * Memperbarui favicon dan icon browser tab bar sesuai logo proyek yang aktif.
 */
export function updateFavicon(url?: string | null): void {
  if (typeof window === "undefined" || typeof document === "undefined") return;
  const targetUrl = url && url.trim().length > 0 ? url.trim() : "/favicon.ico";

  const iconSelectors = [
    "link[rel='icon']",
    "link[rel='shortcut icon']",
    "link[rel='apple-touch-icon']",
  ];
  let found = false;

  iconSelectors.forEach((selector) => {
    const links = document.querySelectorAll<HTMLLinkElement>(selector);
    links.forEach((link) => {
      link.href = targetUrl;
      found = true;
    });
  });

  if (!found) {
    const link = document.createElement("link");
    link.id = "app-favicon";
    link.rel = "icon";
    link.href = targetUrl;
    document.head.appendChild(link);
  }
}

/**
 * Konversi data server (snake_case / camelCase) ke format antarmuka SiteSettings.
 */
export function mapServerSettingsToSiteSettings(serverData: any): SiteSettings {
  if (!serverData) return DEFAULT_SITE_SETTINGS;
  return {
    logoUrl: serverData.logoUrl ?? serverData.logo_url ?? "",
    projectTitle:
      serverData.projectTitle ??
      serverData.project_title ??
      DEFAULT_SITE_SETTINGS.projectTitle,
    projectTagline:
      serverData.projectTagline ??
      serverData.project_tagline ??
      DEFAULT_SITE_SETTINGS.projectTagline,
    projectDescription:
      serverData.projectDescription ??
      serverData.project_description ??
      DEFAULT_SITE_SETTINGS.projectDescription,
    socialMedia: {
      ...DEFAULT_SITE_SETTINGS.socialMedia,
      ...(serverData.socialMedia ?? serverData.social_media ?? {}),
    },
    updatedAt:
      serverData.updatedAt ?? serverData.updated_at ?? new Date().toISOString(),
  };
}

/**
 * Sinkronisasi data server ke browser localStorage dan favicon tab bar.
 */
export function syncSiteSettingsFromServer(serverData: any): SiteSettings {
  if (!serverData) return getSiteSettings();
  const mapped = mapServerSettingsToSiteSettings(serverData);
  if (typeof window !== "undefined") {
    try {
      localStorage.setItem(SETTINGS_STORAGE_KEY, JSON.stringify(mapped));
      updateFavicon(mapped.logoUrl);
      window.dispatchEvent(
        new CustomEvent(SETTINGS_UPDATE_EVENT, { detail: mapped })
      );
    } catch {
      // Abaikan error kuota browser
    }
  }
  return mapped;
}

export function getSiteSettings(): SiteSettings {
  if (typeof window === "undefined") {
    return DEFAULT_SITE_SETTINGS;
  }
  try {
    const raw = localStorage.getItem(SETTINGS_STORAGE_KEY);
    if (!raw) {
      localStorage.setItem(
        SETTINGS_STORAGE_KEY,
        JSON.stringify(DEFAULT_SITE_SETTINGS)
      );
      updateFavicon(DEFAULT_SITE_SETTINGS.logoUrl);
      return DEFAULT_SITE_SETTINGS;
    }
    const parsed = JSON.parse(raw);
    const result: SiteSettings = {
      ...DEFAULT_SITE_SETTINGS,
      ...parsed,
      socialMedia: {
        ...DEFAULT_SITE_SETTINGS.socialMedia,
        ...(parsed.socialMedia || {}),
      },
    };
    if (result.socialMedia?.whatsapp?.includes("6281211119999")) {
      result.socialMedia.whatsapp = result.socialMedia.whatsapp.replace(
        "6281211119999",
        "628176792110"
      );
      localStorage.setItem(SETTINGS_STORAGE_KEY, JSON.stringify(result));
    }
    updateFavicon(result.logoUrl);
    return result;
  } catch (err) {
    console.error("Gagal membaca site settings dari localStorage:", err);
    return DEFAULT_SITE_SETTINGS;
  }
}

async function postSiteSettingsToServer(settings: SiteSettings): Promise<void> {
  if (typeof window === "undefined") return;
  const payload = {
    projectTitle: settings.projectTitle,
    projectTagline: settings.projectTagline,
    projectDescription: settings.projectDescription,
    logoUrl: settings.logoUrl || "",
    socialMedia: settings.socialMedia,
  };

  try {
    if ((window as any).axios) {
      await (window as any).axios.post("/api/settings", payload);
    } else {
      const csrfToken =
        document.querySelector('meta[name="csrf-token"]')?.getAttribute("content") || "";
      await fetch("/api/settings", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-Requested-With": "XMLHttpRequest",
          ...(csrfToken ? { "X-CSRF-TOKEN": csrfToken } : {}),
        },
        body: JSON.stringify(payload),
      });
    }
  } catch (err) {
    console.warn("Gagal sinkronisasi pengaturan ke server Laravel:", err);
  }
}

export async function saveSiteSettings(settings: SiteSettings): Promise<void> {
  if (typeof window === "undefined") return;
  try {
    const dataToSave = {
      ...settings,
      updatedAt: new Date().toISOString(),
    };
    localStorage.setItem(SETTINGS_STORAGE_KEY, JSON.stringify(dataToSave));
    updateFavicon(dataToSave.logoUrl);
    window.dispatchEvent(
      new CustomEvent(SETTINGS_UPDATE_EVENT, { detail: dataToSave })
    );

    // Simpan ke database IndexedDB
    saveSettingsDB(dataToSave).catch(() => {});

    // Simpan ke database server Laravel
    await postSiteSettingsToServer(dataToSave);
  } catch (err) {
    console.error("Gagal menyimpan site settings:", err);
  }
}

export async function resetSiteSettings(): Promise<SiteSettings> {
  await saveSiteSettings(DEFAULT_SITE_SETTINGS);
  updateFavicon("/favicon.ico");
  return DEFAULT_SITE_SETTINGS;
}
