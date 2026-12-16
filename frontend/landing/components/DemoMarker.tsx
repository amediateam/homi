import type { SourceDriver } from "@homi/types";
import { useTranslations } from "next-intl";
import { useId } from "react";

export function DemoMarker({ source }: { source?: SourceDriver | null }) {
  const t = useTranslations("demo");
  const hintId = useId();
  if (source !== "stub") return null;

  return (
    <span data-demo-marker="" aria-describedby={hintId}>
      {t("label")}
      <span id={hintId} hidden>
        {t("hint")}
      </span>
    </span>
  );
}
