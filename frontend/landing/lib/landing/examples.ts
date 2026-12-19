import { landingAssets } from "../brand";
import { devFlags } from "../flags";
import type { TashkentDistrict } from "./districts";
import type { Flat } from "./pins";

/** The no-JS push of #live and the single fallback during an outage (WP-61, DEV-039). */
export function examplePush(mirobod: string, now = "1970-01-01T00:00:00Z") {
  if (devFlags.dev039NoPlaceholderNumbers) return null;
  return {
    number: 0, rooms: 2, price_usd: 600, tone: "good", delta_pct: -23,
    district: mirobod, seen_at: now,
  };
}

/** The posts of the first scene: example texts, the same in every language, as channels write them (LND-005). */
export const examplePosts: readonly { text: string; photo?: number }[] = [
  { text: "🔥 СРОЧНО! 2-х комн, Чиланзар · 600$", photo: 0 },
  { text: "Ijaraga 2 xonali, Chilonzor · 550$", photo: 1 },
  { text: "Сдаётся 2-комн. на Чиланзаре, 600 у.е." },
  { text: "Аренда, 2 комнаты, метро рядом. 550$ ‼️", photo: 2 },
  { text: "2xona 55kv 1/4 Chilonzor ‼️ 600$ ‼️" },
  { text: "Kvartira ijaraga 🔑 2 xona · 550$", photo: 3 },
  { text: "Срочно 2к Чиланзар 550$ 🔥" },
];

/** An example has no listing behind it: its number is not a listing's, and a tap leads to the bot (BR-LND-017). */
function example(index: number, code: TashkentDistrict, flat: Pick<Flat, "price_usd" | "area" | "floor" | "floors_total" | "age_min" | "delta_pct" | "tone" | "is_owner">): Flat {
  return {
    ...flat,
    number: 0 - index,
    deal: "rent",
    rooms: 2,
    // Where the first flat stands on the map image. The others are in the feed only.
    x: 43.5,
    y: 55,
    district: { code, name: code },
    point: null,
    photo_url: landingAssets.rooms[index],
    in_all: true,
    in_rooms: true,
  };
}

/** The cards the phone shows before it has data. The first one is the flat of the posts above. */
export const exampleCards: readonly Flat[] = [
  example(0, "chilonzor", { price_usd: 550, area: 55, floor: 1, floors_total: 4, age_min: 3, delta_pct: -8, tone: "same", is_owner: null }),
  example(1, "mirobod", { price_usd: 600, area: 63, floor: 4, floors_total: 9, age_min: 12, delta_pct: -13, tone: "good", is_owner: null }),
  example(3, "chilonzor", { price_usd: 650, area: 60, floor: 3, floors_total: 7, age_min: 40, delta_pct: null, tone: null, is_owner: true }),
];

/** The conditions the demo chooses in the filter sheet (BR-LND-015, BR-LND-016). */
export const exampleDistricts: readonly TashkentDistrict[] = ["chilonzor", "mirobod"];
