"use client";

import { isLocale, locales, type Locale } from "@homi/config";
import { useLocale } from "next-intl";
import { useEffect, useLayoutEffect } from "react";

import { isLayerAddress } from "@/features/shell/shellVariant";
import { usePathname, useRouter } from "@/i18n/navigation";
import { LOCALE_COOKIE } from "@/i18n/routing";
import { depth } from "@/lib/navigation/history";
import { matchRoute } from "@/lib/navigation/routes";
import { detectLocale, restoreDocumentAttributes, tg } from "@/lib/telegram";

import { loadInLocale, storeLocale } from "./localeLoad";
import { useSession } from "./SessionProvider";

/** A leading locale segment of an address, of any supported locale. */
const LOCALE_PREFIX = new RegExp(`^/(?:${locales.join("|")})(?=/|$)`);

function storedLocale(): string | null {
  const match = document.cookie.split("; ").find((part) => part.startsWith(`${LOCALE_COOKIE}=`));
  const value = match?.slice(LOCALE_COOKIE.length + 1) ?? "";
  return value !== "" ? value : null;
}

/** The locale of the `<html>` this document shows; another one means that it was rendered anew. */
let shownLocale: string | null = null;
/** A page was opened from the first address of this document: since then a new document loses something. */
let leftFirst = false;

/** Tests only. */
export function resetLocaleGuard(): void {
  shownLocale = null;
  leftFirst = false;
}

/**
 * Keeps the locale segment right (BR-APP-050, `25` §3.4 step 5). Before sign-in, while next-intl has no stored
 * locale, the Telegram language picks it (`detectLocale`, LB-APP-032); after sign-in `me.locale` wins and is checked
 * on every navigation, so Back cannot land on an old segment. next-intl's router stores the switched locale in its
 * cookie. It waits until the launch is prepared, because the fragment scrub would undo a pending navigation. The
 * first-launch choice itself is WP-23. On a gate route it does nothing: `GateRedirector` owns every navigation into
 * and out of the gates, with the locale it wants (WP-23, D-S-6), so a pick there navigates once.
 *
 * The address of a layer (`isLayerAddress`) cannot be moved softly: it is an intercepted route, so the page below stays
 * with its own locale and only the address changes; next to the refresh of a new sign-in the router even loads the
 * document by itself, launch data or not. Such an address waits for `me.locale` — the Telegram language is a guess, not
 * worth a document — and is then loaded anew in it (`loadInLocale`), when the document was opened at it and nothing was
 * opened since. Later (Back onto a layer after a language change) a new document would lose the pages below, a draft or
 * a header-mode session that cannot be repeated: there, and where no load is allowed, the layer stays as it is, page and address in the old language, until it closes onto an address that can move (KI-92).
 * When the page is right and only the address has another locale, a soft move puts the address right.
 *
 * A switch, whoever made it, renders `<html>` anew with the attributes of the server: before the paint the guard sets
 * those of the boot script and of the Telegram layer again (`restoreDocumentAttributes`, KI-44). The first render
 * leaves them to their owners.
 */
export function LocaleGuard(): null {
  const { status, prepared, me } = useSession();
  const locale = useLocale();
  const pathname = usePathname();
  const router = useRouter();

  useLayoutEffect(() => {
    const switched = shownLocale !== null && shownLocale !== locale;
    shownLocale = locale;
    if (switched) {
      restoreDocumentAttributes();
    }
  }, [locale]);

  useEffect(() => {
    leftFirst ||= depth() > 0;
    if (!prepared || matchRoute(pathname).route === "gate") {
      return;
    }
    // next-intl strips only the page's own locale: another one left here is the address's, and the page has not followed.
    const path = pathname.replace(LOCALE_PREFIX, "") || "/";
    const layer = isLayerAddress(path);
    let wanted: Locale | null = null;
    if (status === "ready" && me !== null && isLocale(me.locale)) {
      wanted = me.locale;
    } else if (status === "booting" && !layer && tg.hasInitData() && storedLocale() === null) {
      wanted = detectLocale(tg.languageCode());
    }
    if (wanted === null) {
      return;
    }
    const href = `${path}${window.location.search}`;
    if (wanted === locale) {
      if (LOCALE_PREFIX.test(pathname)) {
        // next-intl stores a locale only when it differs from the page's.
        storeLocale(wanted);
        router.replace(href, { locale: wanted });
      }
      return;
    }
    if (layer) {
      if (!leftFirst) {
        loadInLocale(wanted, href);
      }
      return;
    }
    // A move is underway when the address already has the wanted locale but the page's locale has not caught up yet
    // (a move before sign-in, then `me.locale` after it). The pathname then still holds that locale's segment, which
    // next-intl strips only for the page's own locale: replacing again gave `/en/en/…` and the not-found screen (WP-33,
    // the brand pass on CI). So no second move, and never a locale segment in the path handed to the router.
    if (window.location.pathname.split("/")[1] === wanted) {
      return;
    }
    router.replace(href, { locale: wanted });
  }, [status, prepared, me, locale, pathname, router]);

  return null;
}
