import { isLocale } from "@homi/config";
import type { NextRequest } from "next/server";

import { getPins } from "@/lib/cached-landing-data";
import type { PhonePins } from "@/lib/landing/pins";

/** The phone's pins (D29): only what the map draws, from the page's own cached reader. */
export async function GET(request: NextRequest) {
  const deal = request.nextUrl.searchParams.get("deal");
  const locale = request.nextUrl.searchParams.get("locale") ?? "";
  if ((deal !== "rent" && deal !== "sale") || !isLocale(locale)) {
    return Response.json({ error: "bad_request" }, { status: 400, headers: { "Cache-Control": "no-store" } });
  }

  const answer = await getPins(locale, deal);
  if (!answer) {
    return Response.json({ error: "unavailable" }, { status: 503, headers: { "Cache-Control": "no-store" } });
  }

  const pins: PhonePins = {
    source: answer.source,
    pins: answer.data.pins.filter((pin) => pin.in_all)
      .map(({ number, x, y, price_usd, tone }) => ({ number, x, y, price_usd, tone })),
  };
  return Response.json(pins, { headers: { "Cache-Control": "public, max-age=60" } });
}
