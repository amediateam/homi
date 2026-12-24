"use client";

import { locales as allLocales, type Locale } from "@homi/config";
import { useEffect, useId, useRef, useState, type KeyboardEvent, type MouseEvent } from "react";

import { LANDING_LANGUAGE_KEY, languageHref } from "../../lib/landing/langHint";
import { sitePaths, type SitePage } from "../../lib/links/site";

type LanguageProps = {
  page: SitePage;
  locale: Locale;
  availableLocales?: readonly Locale[];
  names: Record<Locale, string>;
  label: string;
};

function chooseLanguage(page: SitePage, locale: Locale) {
  try {
    localStorage.setItem(LANDING_LANGUAGE_KEY, locale);
  } catch {
    // Navigation still works when browser storage is blocked.
  }
  const hint = document.getElementById("landing-language-hint");
  if (hint) hint.hidden = true;

  const { search, hash } = window.location;
  const href = languageHref(sitePaths[page][locale], search, hash, page === "owners");
  window.location.assign(href);
}

function Globe() {
  return <span className="landing-globe" aria-hidden="true" />;
}

export function LanguageMenu({ page, locale, names, label, availableLocales: locales = allLocales }: LanguageProps) {
  const [open, setOpen] = useState(false);
  const menuId = useId();
  const trigger = useRef<HTMLButtonElement>(null);
  const container = useRef<HTMLDivElement>(null);
  const items = useRef<(HTMLButtonElement | null)[]>([]);
  const initialItem = useRef(0);

  useEffect(() => {
    if (!open) return;
    items.current[initialItem.current]?.focus();

    function closeOutside(event: PointerEvent) {
      if (event.target instanceof Node && !container.current?.contains(event.target)) setOpen(false);
    }

    document.addEventListener("pointerdown", closeOutside);
    return () => document.removeEventListener("pointerdown", closeOutside);
  }, [open]);

  function openMenu(index: number) {
    if (open) items.current[index]?.focus();
    else {
      initialItem.current = index;
      setOpen(true);
    }
  }

  function handleMenuKey(event: KeyboardEvent<HTMLDivElement>) {
    const active = items.current.indexOf(document.activeElement as HTMLButtonElement);
    const last = locales.length - 1;
    if (event.key === "Escape") {
      event.preventDefault();
      setOpen(false);
      trigger.current?.focus();
      return;
    }

    const next = {
      ArrowDown: (active + 1) % locales.length,
      ArrowUp: active <= 0 ? last : active - 1,
      Home: 0,
      End: last,
    }[event.key as "ArrowDown" | "ArrowUp" | "Home" | "End"];
    if (next !== undefined) {
      event.preventDefault();
      items.current[next]?.focus();
    }
  }

  return (
    <div
      className="landing-language-menu"
      ref={container}
      onBlur={(event) => {
        if (!event.currentTarget.contains(event.relatedTarget)) setOpen(false);
      }}
    >
      <button
        className="landing-language-trigger"
        ref={trigger}
        type="button"
        aria-label={`${locale.toUpperCase()} — ${label}: ${names[locale]}`}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-controls={menuId}
        onClick={() => open ? setOpen(false) : openMenu(0)}
        onKeyDown={(event) => {
          if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            openMenu(event.key === "ArrowUp" ? locales.length - 1 : 0);
          }
          if (event.key === "Escape" && open) setOpen(false);
        }}
      >
        <Globe />
        {locale.toUpperCase()}
      </button>
      <div id={menuId} className="landing-language-items" role="menu" aria-label={label} hidden={!open} onKeyDown={handleMenuKey}>
        {locales.map((choice, index) => (
          <button
            key={choice}
            ref={(node) => { items.current[index] = node; }}
            type="button"
            role="menuitemradio"
            aria-checked={choice === locale}
            tabIndex={-1}
            lang={choice}
            onClick={() => chooseLanguage(page, choice)}
          >
            {names[choice]}
          </button>
        ))}
      </div>
    </div>
  );
}

/** `?lang=ru` keeps the Russian page open for a visitor whose stored language is another one (`languageBootScript`). */
function plainHref(page: SitePage, locale: Locale) {
  const path = sitePaths[page][locale];
  return locale === "ru" && page !== "owners" ? `${path}?lang=ru` : path;
}

/** Links, so that a tap before the scripts have loaded is not lost; the handler adds the visitor's query and hash. */
export function FooterLanguages({ page, locale, names, label, availableLocales: locales = allLocales }: LanguageProps) {
  return (
    <div className="landing-footer-languages" role="group" aria-label={label}>
      <Globe />
      {locales.map((choice) => (
        <a
          key={choice}
          href={plainHref(page, choice)}
          lang={choice}
          hrefLang={choice}
          aria-current={choice === locale ? "true" : undefined}
          onClick={(event: MouseEvent<HTMLAnchorElement>) => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            chooseLanguage(page, choice);
          }}
        >
          {names[choice]}
        </a>
      ))}
    </div>
  );
}
