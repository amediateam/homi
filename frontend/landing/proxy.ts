import createMiddleware from "next-intl/middleware";
import { type NextRequest, NextResponse } from "next/server";

import { routing } from "./i18n/routing";
import { isLandingAsset } from "./lib/brand";
import { readLandingLanguage, resolveLandingLanguage } from "./lib/landing/langHint";
import { sitePaths } from "./lib/links/site";

const routeLocale = createMiddleware(routing);

export function proxy(request: NextRequest) {
  const url = new URL(request.url);
  const { pathname } = url;
  if (isLandingAsset(pathname) || pathname === "/robots.txt" || pathname === "/sitemap.xml" ||
      pathname === "/manifest.webmanifest" || /^\/api\/(pins|showcase)\/?$/.test(pathname)) {
    return NextResponse.next();
  }

  if (pathname === "/uz" || pathname === "/en" || pathname === "/index.html") {
    url.pathname = pathname === "/index.html" ? "/" : pathname + "/";
    return NextResponse.redirect(url, 308);
  }

  if (pathname === "/ru" || pathname.startsWith("/ru/")) {
    url.pathname = pathname.slice(3) || "/";
    if (!readLandingLanguage(url.searchParams.get("lang"))) url.searchParams.set("lang", "ru");
    return NextResponse.redirect(url, 308);
  }

  const privacyAlias = routing.locales.find((locale) =>
    pathname === sitePaths.privacy[locale].slice(0, -1) || pathname === sitePaths.home[locale] + "privacy.html",
  );
  if (privacyAlias) {
    url.pathname = sitePaths.privacy[privacyAlias];
    return NextResponse.redirect(url, 308);
  }

  for (const paths of [sitePaths.home, sitePaths.privacy]) {
    const prefix = routing.locales.find((locale) => paths[locale] === pathname);
    if (!prefix) continue;
    const query = readLandingLanguage(url.searchParams.get("lang"));
    const locale = resolveLandingLanguage(query, prefix, null);
    if (locale !== prefix) {
      url.pathname = paths[locale];
      // A Russian override must still suppress the stored choice when the root loads.
      if (locale !== "ru") url.searchParams.delete("lang");
      return NextResponse.redirect(url);
    }
  }

  return routeLocale(request);
}

export const config = {
  // Dotted paths go through locale routing unless they name an asset served by the app.
  matcher: ["/((?!_next/).*)"],
};
