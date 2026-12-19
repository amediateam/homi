import type { Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import Image from "next/image";

import { landingAssets } from "../../lib/brand";
import { sitePaths, type SitePage } from "../../lib/links/site";
import { LangHint } from "./LangHint";
import { LanguageMenu } from "./LanguageMenu";
import { OwnerTabs } from "./OwnerTabs";

export function languageNames(): Record<Locale, string> {
  return {
    ru: getLandingMessages("ru").lang.name,
    uz: getLandingMessages("uz").lang.name,
    en: getLandingMessages("en").lang.name,
  };
}

export function Header({ locale, name, page, ownerEnabled, availableLocales }: {
  locale: Locale;
  name: string;
  page: SitePage;
  ownerEnabled: boolean;
  availableLocales?: readonly Locale[];
}) {
  return (
    <header className="landing-header">
      {locale === "ru" && page !== "owners" && <LangHint privacy={page === "privacy"} />}
      <div className="landing-width landing-header-row">
        <a href={sitePaths.home[locale]}>
          <Image src={landingAssets.logo} width={100} height={31} alt={name} unoptimized />
        </a>
        {ownerEnabled && <OwnerTabs locale={locale} page={page} />}
        <LanguageMenu page={page} locale={locale} availableLocales={availableLocales}
          names={languageNames()} label={getLandingMessages(locale).lang.aria} />
      </div>
    </header>
  );
}
