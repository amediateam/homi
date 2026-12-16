export const homes = [["/", "ru"], ["/uz/", "uz"], ["/en/", "en"]] as const;

export const missingPages = [
  ["/privacy", "ru"],
  ["/privacy/", "ru"],
  ["/privacy.html", "ru"],
  ["/uz/privacy", "uz"],
  ["/uz/privacy/", "uz"],
  ["/uz/privacy.html", "uz"],
  ["/en/privacy", "en"],
  ["/en/privacy/", "en"],
  ["/en/privacy.html", "en"],
  ["/sdat-kvartiru/", "ru"],
  ["/uz/kvartira-ijaraga-berish/", "uz"],
  ["/en/list-your-apartment/", "en"],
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
] as const;

export const metadataRoutes = ["/robots.txt", "/sitemap.xml", "/manifest.webmanifest"] as const;
