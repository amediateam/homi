import { afterEach, describe, expect, it, vi } from "vitest";

import {
  emptySharePromptState,
  maySharePromptShow,
  readSharePromptState,
  resetSharePromptMemory,
  sharedFromHeader,
  SHARE_PROMPT_INTERVAL_MS,
  SHARE_PROMPT_QUIET_MS,
  SHARE_PROMPT_SHOW_MS,
  sharePromptAccepted,
  sharePromptClosed,
  sharePromptShown,
  type SharePromptState,
  updateSharePromptState,
} from "@/features/listing/share/sharePrompt";

const DAY = 24 * 60 * 60 * 1000;
const NOW = new Date("2026-12-24T10:00:00Z").getTime();
const state = (fields: Partial<SharePromptState> = {}): SharePromptState => ({ ...emptySharePromptState(), ...fields });

afterEach(() => {
  vi.restoreAllMocks();
  resetSharePromptMemory();
  window.localStorage.clear();
});

describe("the share strip's frequency (BR-APP-133)", () => {
  it("the legacy limits: 3 days between shows, 30 days of silence, 6 s after the heart, 10 s after a contact", () => {
    expect([SHARE_PROMPT_INTERVAL_MS, SHARE_PROMPT_QUIET_MS]).toEqual([3 * DAY, 30 * DAY]);
    expect(SHARE_PROMPT_SHOW_MS).toEqual({ fav: 6_000, contact: 10_000 });
  });

  it.each<[string, Partial<SharePromptState>, boolean]>([
    ["nothing stored", {}, true],
    ["shown 3 days ago to the millisecond", { shown: NOW - 3 * DAY }, true],
    ["shown a millisecond later than that", { shown: NOW - 3 * DAY + 1 }, false],
    ["the silence ends now", { quietUntil: NOW }, true],
    ["the silence ends in a millisecond", { quietUntil: NOW + 1 }, false],
    ["closed once", { closed: 1 }, true],
    ["closed twice, for good", { closed: 2 }, false],
  ])("may show: %s", (_, fields, allowed) => {
    expect(maySharePromptShow(state(fields), NOW)).toBe(allowed);
  });

  it("a show counts as ignored; the second in a row starts 30 days of silence and the count anew", () => {
    const first = sharePromptShown(state({ closed: 1 }), NOW);
    expect(first).toEqual({ shown: NOW, ignored: 1, closed: 1, quietUntil: 0 });

    const later = NOW + 3 * DAY;
    expect(sharePromptShown(first, later)).toEqual({ shown: later, ignored: 0, closed: 1, quietUntil: later + 30 * DAY });
  });

  it("a share from the strip forgets the refusals and keeps the time of the show", () => {
    expect(sharePromptAccepted(state({ shown: NOW, ignored: 1, closed: 1, quietUntil: NOW + DAY }))).toEqual(state({ shown: NOW }));
  });

  it("× counts a close and starts 30 days of silence", () => {
    expect(sharePromptClosed(state({ shown: NOW, ignored: 1 }), NOW)).toEqual({ shown: NOW, ignored: 0, closed: 1, quietUntil: NOW + 30 * DAY });
  });

  it("a share from the title row only starts 30 days of silence", () => {
    expect(sharedFromHeader(state({ shown: 5, ignored: 1, closed: 1 }), NOW)).toEqual({ shown: 5, ignored: 1, closed: 1, quietUntil: NOW + 30 * DAY });
  });
});

describe("homi-share", () => {
  it("is written as JSON and read back", () => {
    updateSharePromptState((value) => sharePromptShown(value, NOW));

    expect(JSON.parse(window.localStorage.getItem("homi-share")!)).toEqual({ shown: NOW, ignored: 1, closed: 0, quietUntil: 0 });
    expect(readSharePromptState()).toEqual(state({ shown: NOW, ignored: 1 }));
  });

  it.each([
    ["not JSON", "{", {}],
    ["null", "null", {}],
    ["a number", "7", {}],
    ["a list", "[1]", {}],
    ["fields of other types", '{"shown":"1","ignored":null,"closed":true,"quietUntil":{}}', {}],
    ["negative and fractional counts", '{"shown":5,"ignored":-2,"closed":1.9}', { shown: 5, closed: 1 }],
  ])("a broken value reads as the default, field by field: %s", (_, raw, fields) => {
    window.localStorage.setItem("homi-share", raw);

    expect(readSharePromptState()).toEqual(state(fields));
  });

  it("a store that refuses writes still counts for this launch", () => {
    vi.spyOn(Storage.prototype, "setItem").mockImplementation(() => {
      throw new Error("QuotaExceededError");
    });
    updateSharePromptState((value) => sharePromptShown(value, NOW));

    expect(window.localStorage.getItem("homi-share")).toBeNull();
    expect(maySharePromptShow(readSharePromptState(), NOW + DAY)).toBe(false);
  });
});
