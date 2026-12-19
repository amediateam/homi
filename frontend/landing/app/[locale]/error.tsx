"use client";

import { useTranslations } from "next-intl";
import { startTransition } from "react";

import { sitePaths } from "@/lib/links/site";

export default function ErrorPage({ retry }: { retry: () => void }) {
  const t = useTranslations("errors");
  return (
    <main className="landing-message">
      <h1>{t("error")}</h1>
      <button type="button" className="landing-cta" onClick={() => startTransition(retry)}>
        {t("retry")}
      </button>
      <a href={sitePaths.home.ru}>{t("home")}</a>
    </main>
  );
}
