import { getMessages } from "@homi/i18n";
import { fakeTelegram, type FakeTelegram } from "@homi/testing";
import { act, cleanup, fireEvent, render } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { Activity, type ReactElement } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const state = vi.hoisted(() => ({ pathname: "/listing/100001" }));
vi.mock("@/i18n/navigation", () => ({ usePathname: () => state.pathname }));

import { resetSharePromptMemory, type SharePromptState } from "@/features/listing/share/sharePrompt";
import { SharePromptStrip } from "@/features/listing/share/SharePromptStrip";
import { type SharePromptControl, type SharePromptOptions, useSharePrompt } from "@/features/listing/share/useSharePrompt";
import { clearTracked, recentTracked } from "@/lib/analytics/events";
import { toastPlacement } from "@/lib/ui/shellState";
import { dismissToast, showToast } from "@/lib/ui/toast";

const DAY = 24 * 60 * 60 * 1000;
const NOW = new Date("2026-12-24T10:00:00Z").getTime();

let fake: FakeTelegram | null = null;
let control!: SharePromptControl;
const share = vi.fn<SharePromptOptions["share"]>();

function Probe({ options }: { options: Partial<SharePromptOptions> }) {
  const value = useSharePrompt(100001, { shareable: true, mine: false, share, ...options });
  // The test drives the hook as the title row and the contact do.
  // eslint-disable-next-line react-hooks/globals
  control = value;
  return <SharePromptStrip prompt={value.prompt} raised={false} onShare={value.onShare} onClose={value.onClose} />;
}

const tree = (options: Partial<SharePromptOptions> = {}, mode: "visible" | "hidden" = "visible") => (
  <NextIntlClientProvider locale="ru" messages={getMessages("ru")} timeZone="Asia/Tashkent">
    <Activity mode={mode}>
      <Probe options={options} />
    </Activity>
  </NextIntlClientProvider>
);

const strip = () => document.querySelector<HTMLElement>("[data-share-strip]");
const live = () => document.querySelector("[data-share-strip-live]")?.textContent;
const names = () => recentTracked().map((event) => event.name);
const stored = () => JSON.parse(window.localStorage.getItem("homi-share") ?? "null") as SharePromptState | null;
const haptics = () => (fake?.calls ?? []).filter((entry) => entry.member.startsWith("HapticFeedback")).map((entry) => entry.args[0]);
const wait = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));
const favorite = (on = true, restored = false) => act(() => control.onFavorite(on, restored));
const contacted = () => act(() => control.onContacted());

function setHidden(hidden: boolean): void {
  Object.defineProperty(document, "visibilityState", { value: hidden ? "hidden" : "visible", configurable: true });
  act(() => void document.dispatchEvent(new Event("visibilitychange")));
}

beforeEach(() => {
  vi.useFakeTimers({ now: NOW });
  state.pathname = "/listing/100001";
  share.mockReset();
  share.mockReturnValue(true);
  fake = fakeTelegram({ version: "8.0" });
});

afterEach(() => {
  cleanup();
  dismissToast();
  clearTracked();
  resetSharePromptMemory();
  window.localStorage.clear();
  Reflect.deleteProperty(document, "visibilityState");
  fake?.uninstall();
  fake = null;
  vi.useRealTimers();
});

describe("the share strip of the listing (WP-93, BR-APP-133, BR-APP-134)", () => {
  it.each([
    ["fav", "В избранном", 6_000, () => favorite()],
    ["contact", "Выбираете вместе?", 10_000, () => contacted()],
  ] as const)("%s: shows, announces itself once, marks the show and hides after its time", async (src, hint, ms, trigger) => {
    render(tree());
    expect(strip()).toBeNull();
    expect(live()).toBe("");

    trigger();

    expect(strip()?.getAttribute("data-share-strip")).toBe(src);
    expect(strip()?.textContent).toBe(`${hint} Поделиться объявлением`);
    expect(strip()?.getAttribute("aria-live")).toBe("off");
    expect(live()).toBe(`${hint} Поделиться объявлением`);
    expect(toastPlacement()).toBe("share");
    expect(stored()).toEqual({ shown: NOW, ignored: 1, closed: 0, quietUntil: 0 });
    expect(recentTracked()).toEqual([{ name: "share_prompt_shown", props: { listing_id: 100001, src } }]);

    await wait(ms - 1);
    expect(strip()).not.toBeNull();
    await wait(1);
    expect(strip()).toBeNull();
    expect(live()).toBe("");
    expect(toastPlacement()).toBe("tabbar");
    expect(recentTracked()[1]).toEqual({ name: "share_prompt_expired", props: { listing_id: 100001, src } });
  });

  it("the time runs on screen only and starts anew on the return: a call leaves the app", async () => {
    render(tree());
    contacted();
    await wait(9_000);
    setHidden(true);
    await wait(60_000);
    expect(strip()).not.toBeNull();

    setHidden(false);
    await wait(9_999);
    expect(strip()).not.toBeNull();
    await wait(1);
    expect(strip()).toBeNull();
    expect(names()).toEqual(["share_prompt_shown", "share_prompt_expired"]);
  });

  it("shown while the document is already hidden, it waits for the return", async () => {
    render(tree());
    setHidden(true);
    contacted();
    await wait(60_000);
    expect(strip()).not.toBeNull();
  });

  it("«Поделиться объявлением» shares with the strip's src, hides it and forgets the refusals", () => {
    window.localStorage.setItem("homi-share", JSON.stringify({ shown: 0, ignored: 0, closed: 1, quietUntil: 0 }));
    render(tree());
    favorite();
    fireEvent.click(document.querySelector('button[data-action="share-strip"]')!);

    expect(share.mock.calls).toEqual([["fav"]]);
    expect(strip()).toBeNull();
    expect(stored()).toEqual({ shown: NOW, ignored: 0, closed: 0, quietUntil: 0 });
    expect(names()).toEqual(["share_prompt_shown"]);
  });

  it("a share that is not taken (the lock) leaves the strip and its state", () => {
    share.mockReturnValue(false);
    render(tree());
    favorite();
    fireEvent.click(document.querySelector('button[data-action="share-strip"]')!);

    expect(strip()).not.toBeNull();
    expect(stored()?.ignored).toBe(1);
  });

  it("× plays the light haptic, reports the close and starts the silence", () => {
    render(tree());
    contacted();
    fireEvent.click(document.querySelector('button[data-action="close-strip"]')!);

    expect(document.querySelector('button[data-action="close-strip"]')).toBeNull();
    expect(haptics()).toEqual(["light"]);
    expect(recentTracked()[1]).toEqual({ name: "share_prompt_closed", props: { listing_id: 100001, src: "contact" } });
    expect(stored()).toEqual({ shown: NOW, ignored: 0, closed: 1, quietUntil: NOW + 30 * DAY });
  });

  it("the title row's share hides the strip and starts the silence; one not taken changes nothing", () => {
    render(tree());
    favorite();
    share.mockReturnValueOnce(false);
    act(() => control.onHeaderShare());
    expect(strip()).not.toBeNull();
    expect(stored()?.quietUntil).toBe(0);

    act(() => control.onHeaderShare());
    expect(share.mock.calls).toEqual([["header"], ["header"]]);
    expect(strip()).toBeNull();
    expect(stored()).toEqual({ shown: NOW, ignored: 1, closed: 0, quietUntil: NOW + 30 * DAY });
    expect(names()).toEqual(["share_prompt_shown"]);
  });

  it("the heart turned off takes away its own strip without an event, not the contact's", () => {
    render(tree());
    favorite();
    favorite(false);
    expect(strip()).toBeNull();
    expect(names()).toEqual(["share_prompt_shown"]);

    cleanup();
    window.localStorage.clear();
    render(tree());
    contacted();
    favorite(false);
    expect(strip()?.getAttribute("data-share-strip")).toBe("contact");
  });

  it("a heart put back by a failed save offers nothing", () => {
    render(tree());
    favorite(true, true);
    expect(strip()).toBeNull();
    expect(stored()).toBeNull();
  });

  it("one strip at a time: a contact while the heart's strip shows changes nothing", () => {
    render(tree());
    favorite();
    contacted();
    expect(strip()?.getAttribute("data-share-strip")).toBe("fav");
    expect(names()).toEqual(["share_prompt_shown"]);
  });

  it.each<[string, () => void]>([
    ["no share link", () => render(tree({ shareable: false }))],
    ["the user's own listing", () => render(tree({ mine: true }))],
    ["the details are not there yet", () => render(tree({ mine: null }))],
    [
      "a sheet over the listing",
      () => {
        state.pathname = "/listing/100001/actions";
        render(tree());
      },
    ],
    [
      "another listing on top",
      () => {
        state.pathname = "/listing/100002";
        render(tree());
      },
    ],
    [
      "a toast on screen",
      () => {
        showToast("Скрыто");
        render(tree());
      },
    ],
    [
      "shown yesterday",
      () => {
        window.localStorage.setItem("homi-share", JSON.stringify({ shown: NOW - DAY }));
        render(tree());
      },
    ],
  ])("is neither shown nor counted: %s", (_, mount) => {
    mount();
    const before = window.localStorage.getItem("homi-share");
    favorite();
    contacted();

    expect(strip()).toBeNull();
    expect(recentTracked()).toEqual([]);
    expect(window.localStorage.getItem("homi-share")).toBe(before);
  });

  it.each<[string, (rerender: (ui: ReactElement) => void) => void]>([
    ["the listing was left", (rerender) => rerender(tree({}, "hidden"))],
    [
      "a sheet opened over it",
      (rerender) => {
        state.pathname = "/listing/100001/actions";
        rerender(tree());
      },
    ],
  ])("a contact that opens after its tap reads the screen of now, not the tap's: %s", (_, change) => {
    const { rerender } = render(tree());
    const { onContacted } = control;
    change(rerender);
    act(() => onContacted());

    expect(strip()).toBeNull();
    expect(recentTracked()).toEqual([]);
    expect(stored()).toBeNull();
  });

  it("a sheet over the listing keeps the strip and its time: it is still there after a short visit", async () => {
    const { rerender } = render(tree());
    contacted();
    state.pathname = "/listing/100001/actions";
    rerender(tree());
    await wait(4_000);
    state.pathname = "/listing/100001";
    rerender(tree());
    expect(strip()).not.toBeNull();

    await wait(6_000);
    expect(strip()).toBeNull();
  });

  it("leaves as a copy that no longer answers to the strip's name (L8)", async () => {
    vi.stubGlobal("matchMedia", (query: string) => ({ matches: false, media: query }));
    Element.prototype.animate = (() => ({ finished: new Promise(() => {}) })) as unknown as typeof Element.prototype.animate;
    try {
      render(tree());
      favorite();
      favorite(false);
      await wait(0);

      expect(document.querySelector('[data-leave="toast"]')?.textContent).toBe("В избранном Поделиться объявлением");
      expect(strip()).toBeNull();
    } finally {
      Reflect.deleteProperty(Element.prototype, "animate");
      vi.unstubAllGlobals();
    }
  });

  it("a listing hidden with its cached route loses the strip without an event, and it does not come back", async () => {
    const { rerender } = render(tree());
    contacted();
    rerender(tree({}, "hidden"));
    contacted();
    await wait(60_000);
    rerender(tree());

    expect(strip()).toBeNull();
    expect(names()).toEqual(["share_prompt_shown"]);
    expect(toastPlacement()).toBe("tabbar");
  });
});
