import { isLocale } from "@homi/config";
import { notFound } from "next/navigation";

import { getOwnerEnabled } from "../cached-landing-data";

export async function ownerRoute({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();

  // Part C will render an owners' page here when the switch is on.
  await getOwnerEnabled(locale);
  notFound();
}
