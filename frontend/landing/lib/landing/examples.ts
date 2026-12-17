import type { TashkentDistrict } from "./districts";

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

export type ExampleCard = {
  photo: number;
  price: number;
  rooms: number;
  area: number;
  floor: number;
  floors_total: number;
  district: TashkentDistrict;
  minutes: number;
  delta_pct: number | null;
  tone: "good" | "high" | "same" | null;
  is_owner: boolean;
};

/** The cards the phone shows before it has data. The first one is the flat of the posts above. */
export const exampleCards: readonly ExampleCard[] = [
  { photo: 0, price: 550, rooms: 2, area: 55, floor: 1, floors_total: 4, district: "chilonzor", minutes: 3, delta_pct: -8, tone: "same", is_owner: false },
  { photo: 1, price: 600, rooms: 2, area: 63, floor: 4, floors_total: 9, district: "mirobod", minutes: 12, delta_pct: -13, tone: "good", is_owner: false },
  { photo: 3, price: 650, rooms: 2, area: 60, floor: 3, floors_total: 7, district: "chilonzor", minutes: 40, delta_pct: null, tone: null, is_owner: true },
];

/** Where the example flat stands on the map image, in per cent as the pins are. */
export const examplePin = { x: 43.5, y: 55 } as const;

/** The conditions the demo chooses in the filter sheet (BR-LND-015, BR-LND-016). */
export const exampleDistricts: readonly TashkentDistrict[] = ["chilonzor", "mirobod"];
