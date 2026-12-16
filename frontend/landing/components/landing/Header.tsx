import type { Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import Image from "next/image";

import { getPathname } from "../../i18n/navigation";
import { landingAssets } from "../../lib/brand";
import { LangHint } from "./LangHint";
import { LanguageMenu } from "./LanguageMenu";

export function languageNames(): Record<Locale, string> {
  return {
    ru: getLandingMessages("ru").lang.name,
    uz: getLandingMessages("uz").lang.name,
    en: getLandingMessages("en").lang.name,
  };
}

export function Header({ locale, name }: { locale: Locale; name: string }) {
  return (
    <header className="landing-header">
      {locale === "ru" && <LangHint />}
      <div className="landing-width landing-header-row">
        <a href={getPathname({ locale, href: "/" })}>
          <Image src={landingAssets.logo} width={100} height={31} alt={name} unoptimized />
        </a>
        <LanguageMenu locale={locale} names={languageNames()} label={getLandingMessages(locale).lang.aria} />
      </div>
    </header>
  );
}
