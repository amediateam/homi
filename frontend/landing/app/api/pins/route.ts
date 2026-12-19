import { isLocale } from "@homi/config";
import type { NextRequest } from "next/server";

import { getPins, getShowcase } from "@/lib/cached-landing-data";
import type { PhonePins } from "@/lib/landing/pins";
import type { ShowcaseRows } from "@/lib/landing/showcase";
import { mediaOrigin } from "@/lib/security-headers";

/** The policy lets the page show photos from the media host only, so no other address is worth sending. */
function shownPhoto(url: string | null): string | null {
  const origin = mediaOrigin(process.env.NEXT_PUBLIC_CDN_URL);
  return url !== null && origin !== undefined && new URL(url).origin === origin ? url : null;
}

function pinsResponse(data: PhonePins | ShowcaseRows | null) {
  return data
    ? Response.json(data, { headers: { "Cache-Control": "public, max-age=60" } })
    : Response.json({ error: "unavailable" }, { status: 503, headers: { "Cache-Control": "no-store" } });
}

/** The phone and the showcase share the cached reader, but have different selections and card fields. */
export async function GET(request: NextRequest) {
  const params = request.nextUrl.searchParams;
  const deal = params.get("deal");
  const locale = params.get("locale") ?? "";
  const view = params.get("view");
  if ((deal !== "rent" && deal !== "sale") || !isLocale(locale)
    || params.getAll("deal").length > 1 || params.getAll("view").length > 1
    || (view !== null && (view !== "showcase" || deal !== "sale"))) {
    return Response.json({ error: "bad_request" }, { status: 400, headers: { "Cache-Control": "no-store" } });
  }

  // A card needs the snapshot time and can come from outside both map selections (BR-LND-025).
  if (view === "showcase") {
    return pinsResponse(await getShowcase(locale, deal, "route"));
  }

  const answer = await getPins(locale, deal, "route");
  if (!answer) return pinsResponse(null);
  const pins: PhonePins = {
    source: answer.source,
    pins: answer.data.pins.filter((pin) => pin.in_all || pin.in_rooms).map((pin) => ({
      number: pin.number,
      x: pin.x,
      y: pin.y,
      rooms: pin.rooms,
      price_usd: pin.price_usd,
      delta_pct: pin.delta_pct,
      tone: pin.tone,
      area: pin.area,
      floor: pin.floor,
      floors_total: pin.floors_total,
      district: pin.district && { code: pin.district.code, name: pin.district.name },
      point: pin.point,
      photo_url: shownPhoto(pin.photo_url),
      age_min: pin.age_min,
      is_owner: pin.is_owner,
      in_all: pin.in_all,
      in_rooms: pin.in_rooms,
    })),
  };
  return pinsResponse(pins);
}
