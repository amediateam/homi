"use client";

import { useTranslations } from "next-intl";
import { startTransition } from "react";

import { homePaths } from "@/i18n/routing";

export default function ErrorPage({ retry }: { retry: () => void }) {
  const t = useTranslations("errors");
  return (
    <main className="landing-message">
      <h1>{t("error")}</h1>
      <button type="button" className="landing-cta" onClick={() => startTransition(retry)}>
        {t("retry")}
      </button>
      <a href={homePaths.ru}>{t("home")}</a>
    </main>
  );
}
