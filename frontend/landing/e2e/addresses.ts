export const homes = [["/", "ru"], ["/uz/", "uz"], ["/en/", "en"]] as const;

export const pages = {
  privacy: { ru: "/privacy/", uz: "/uz/privacy/", en: "/en/privacy/" },
  owners: { ru: "/sdat-kvartiru/", uz: "/uz/kvartira-ijaraga-berish/", en: "/en/list-your-apartment/" },
} as const;

export const missingPages = [
  ["/kvartira-ijaraga-berish/", "ru"],
  ["/list-your-apartment/", "ru"],
  ["/uz/sdat-kvartiru/", "uz"],
  ["/uz/list-your-apartment/", "uz"],
  ["/en/sdat-kvartiru/", "en"],
  ["/en/kvartira-ijaraga-berish/", "en"],
  ["/missing/deep/", "ru"],
  ["/uz/missing/", "uz"],
  ["/en/missing/", "en"],
  ["/foo.bar", "ru"],
  ["/en/foo.bar", "en"],
] as const;

export const permanentRedirects = [
  ["/uz", "/uz/"],
  ["/en", "/en/"],
  ["/ru/", "/"],
  ["/ru/privacy/", "/privacy/"],
  ["/ru/foo.bar", "/foo.bar"],
  ["/index.html", "/"],
  ["/privacy", "/privacy/"],
  ["/privacy.html", "/privacy/"],
  ["/uz/privacy", "/uz/privacy/"],
  ["/uz/privacy.html", "/uz/privacy/"],
  ["/en/privacy", "/en/privacy/"],
  ["/en/privacy.html", "/en/privacy/"],
] as const;

export const metadataRoutes = ["/robots.txt", "/sitemap.xml", "/manifest.webmanifest"] as const;
