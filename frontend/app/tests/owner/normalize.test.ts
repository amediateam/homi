import { describe, expect, it } from "vitest";

import { normalizeForm, normalizeOwnerListing } from "@/features/owner/normalize";

const LISTING = {
  id: "01JF0000000000000000000003",
  number: 10000008,
  status: "active",
  withdrawn: false,
  held: false,
  hold_reason: null,
  published_at: "2026-11-18T09:00:00+05:00",
  photos: [
    { id: "01JF0000000000000000000101", url: "https://cdn.test/1.jpg" },
    { id: "01JF0000000000000000000102", url: "https://cdn.test/2.jpg" },
  ],
  form: {
    city: "tashkent",
    district_code: "yunusobod",
    landmark: "Мегапланет",
    lat: 41.36512,
    lon: 69.28431,
    room: false,
    rooms: 2,
    area_m2: 54,
    floor: 4,
    floors_total: 9,
    price: 600,
    currency: "USD",
    renovation: "euro",
    furniture: true,
    tenants: ["family"],
    pets: false,
    description: "Светлая",
  },
  stats: {},
  contact_mode: "request",
  phone_set: true,
  phone_display: "+998 90 *** ** 67",
  phone_error: null,
  reject_reason: null,
  shown_point: { lat: 41.36671, lon: 69.28602, radius_m: 500 },
};

describe("normalizeOwnerListing (WP-81, LB-APP-064)", () => {
  it("reads every field of the WP-80 listing", () => {
    expect(normalizeOwnerListing(LISTING)).toEqual({
      id: LISTING.id,
      number: 10000008,
      status: "active",
      held: false,
      withdrawn: false,
      holdReason: null,
      publishedAt: LISTING.published_at,
      photos: LISTING.photos,
      form: LISTING.form,
      contactMode: "request",
      phoneSet: true,
      phoneDisplay: "+998 90 *** ** 67",
      phoneError: null,
      rejectReason: null,
      shownPoint: LISTING.shown_point,
      locked: false,
      review: false,
      reviewCode: null,
      refused: false,
      reviewPhotos: false,
      // An empty counters object reads as zeros, seven days of them (WP-82).
      stats: { pending: 0, requests: 0, given: 0, sent: 0, opened: 0, favorites: 0, daysListed: null, daily: [0, 0, 0, 0, 0, 0, 0], priceDelta: null, priceTone: null },
    });
  });

  it("reads the counters: the last seven days, padded on the left; no counters for a draft (WP-82)", () => {
    const stats = normalizeOwnerListing({ ...LISTING, stats: { pending: 2, requests: 5, given: 1, sent: 40, opened: 12, favorites: -1, days_listed: 9, daily: [9, 1, 2, 3], price_delta: -12, price_tone: "good" } })?.stats;
    expect(stats).toEqual({ pending: 2, requests: 5, given: 1, sent: 40, opened: 12, favorites: 0, daysListed: 9, daily: [0, 0, 0, 9, 1, 2, 3], priceDelta: -12, priceTone: "good" });
    expect(normalizeOwnerListing({ ...LISTING, stats: null })?.stats).toBeNull();
  });

  it("reads an unknown status as unknown, an unknown reason or error as null, a rejected listing's unknown reason as denied", () => {
    expect(normalizeOwnerListing({ ...LISTING, status: "archived", contact_mode: "fax", phone_error: "busy" })).toMatchObject({
      status: "unknown",
      contactMode: null,
      phoneError: null,
    });
    expect(normalizeOwnerListing({ ...LISTING, status: "rejected", reject_reason: "agent" })?.rejectReason).toBe("denied");
    expect(normalizeOwnerListing({ ...LISTING, status: "rejected", reject_reason: "limit" })?.rejectReason).toBe("limit");
  });

  it("reads the review and its code; an empty code or one of the wrong type is none (WP-94)", () => {
    expect(normalizeOwnerListing({ ...LISTING, review: true, review_code: "4821" })).toMatchObject({ review: true, reviewCode: "4821" });
    expect(normalizeOwnerListing({ ...LISTING, review: true, review_code: "" })).toMatchObject({ review: true, reviewCode: null });
    expect(normalizeOwnerListing({ ...LISTING, review: "yes", review_code: 4821 })).toMatchObject({ review: false, reviewCode: null });
  });

  it("reads the refusal of the review; another type is none (WP-95)", () => {
    expect(normalizeOwnerListing({ ...LISTING, refused: true })).toMatchObject({ refused: true, review: false, locked: true });
    expect(normalizeOwnerListing({ ...LISTING, refused: "yes" })).toMatchObject({ refused: false, locked: false });
  });

  it("reads a photo request only from a boolean and leaves the lock independent of it (WP-113)", () => {
    expect(normalizeOwnerListing({ ...LISTING, review_photos: true })).toMatchObject({ reviewPhotos: true, locked: false });
    expect(normalizeOwnerListing({ ...LISTING, review: true, review_photos: 1 })).toMatchObject({ reviewPhotos: false, locked: true });
  });

  it("is locked when held, withdrawn, in review, refused, let or removed, as the server's locked() says", () => {
    expect(normalizeOwnerListing({ ...LISTING, held: true })?.locked).toBe(true);
    expect(normalizeOwnerListing({ ...LISTING, withdrawn: true })?.locked).toBe(true);
    expect(normalizeOwnerListing({ ...LISTING, review: true })?.locked).toBe(true);
    expect(normalizeOwnerListing({ ...LISTING, status: "rented" })?.locked).toBe(true);
    expect(normalizeOwnerListing({ ...LISTING, status: "removed" })?.locked).toBe(true);
    expect(normalizeOwnerListing({ ...LISTING, status: "paused" })?.locked).toBe(false);
  });

  it("never throws: without an id it is null; fields of the wrong type read as null or neutral", () => {
    for (const value of [null, undefined, 42, "x", [], {}, { id: "" }]) {
      expect(normalizeOwnerListing(value)).toBeNull();
    }
    const odd = normalizeOwnerListing({ id: "x", number: "10000008", photos: [{ id: 1 }, "x", { id: "p", url: "u" }], shown_point: { lat: 1 }, form: "?" });
    expect(odd).toMatchObject({ number: null, photos: [{ id: "p", url: "u" }], shownPoint: null, status: "unknown", locked: false });
    expect(odd?.form).toEqual(normalizeForm(undefined));
  });
});

describe("normalizeForm", () => {
  it("defaults the empty form: a flat, dollars, no tenants", () => {
    expect(normalizeForm({})).toMatchObject({ room: false, currency: "USD", tenants: [], rooms: null, price: null });
  });

  it("keeps known tenants once each, and reads an unknown currency or renovation as the default or null", () => {
    expect(normalizeForm({ tenants: ["family", "cats", "family", "girls"], currency: "EUR", renovation: "luxury" })).toMatchObject({
      tenants: ["family", "girls"],
      currency: "USD",
      renovation: null,
    });
  });
});
