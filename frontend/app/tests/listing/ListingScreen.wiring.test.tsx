import { getMessages } from "@homi/i18n";
import { fakeTelegram, type FakeTelegram } from "@homi/testing";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { type ReactNode, Suspense } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { ContactData, ListingDetails, ListingInitial } from "@/features/listing/listingData";
import type { ActionResult } from "@/lib/actions/run";

type Call = (input: { number: number }, auth?: unknown, locale?: string) => Promise<ActionResult<unknown>>;

const state = vi.hoisted(() => ({
  /** The bot's username of the brand layer: empty hides the share button. */
  bot: "",
  pathname: "/listing/100001",
  push: vi.fn(),
  back: vi.fn(),
  getContact: vi.fn<(input: { number: number }, auth?: unknown, locale?: string) => Promise<ActionResult<ContactData>>>(),
  translate: vi.fn<Call>(),
  prepareShare: vi.fn<Call>(),
}));
vi.mock("@/lib/api/browser", () => ({ bffFetch: () => new Promise(() => {}) }));
/** `useMoney` (history prices, the market block and sheet) without a profile currency prints dollars. */
vi.mock("@/lib/session/SessionProvider", () => ({ useSession: () => ({ status: "ready", me: null }) }));
vi.mock("@/lib/session/bootstrap", () => ({ onForbidden: vi.fn(), reauthenticate: vi.fn() }));
vi.mock("@/lib/actions/favorites", () => ({ setFavorite: vi.fn(() => new Promise(() => {})) }));
vi.mock("@/lib/actions/listing", () => ({ getContact: state.getContact, translate: state.translate, prepareShare: state.prepareShare }));
vi.mock("@/lib/actions/hidden", () => ({ hideListing: vi.fn(), unhideListing: vi.fn(), blockAuthor: vi.fn(), unblockAuthor: vi.fn() }));
vi.mock("@/lib/actions/reports", () => ({ reportListing: vi.fn(), unreportListing: vi.fn() }));
/** Without it the owner footer's chunk fails to load here and its skeleton stays. */
vi.mock("@/lib/actions/owner", () => ({ setOwnerStatus: vi.fn(), deleteOwnerListing: vi.fn() }));
vi.mock("@/lib/navigation/useBack", () => ({ useBack: () => ({ canGoBack: true, back: state.back }) }));
vi.mock("@/i18n/navigation", () => ({ usePathname: () => state.pathname, useRouter: () => ({ push: state.push, replace: vi.fn() }) }));
/** The child routes read the document's address (`?i=`, `?step=`). */
vi.mock("next/navigation", () => ({
  usePathname: () => window.location.pathname,
  useSearchParams: () => new URLSearchParams(window.location.search),
}));
/** The brand layer with a bot name per test; the link hosts read the same object. */
vi.mock("@/lib/brand", async (importOriginal) => {
  const { brand } = await importOriginal<typeof import("@/lib/brand")>();
  return {
    brand: {
      ...brand,
      get botUsername() {
        return state.bot;
      },
    },
  };
});

import { resetPendingFavorites } from "@/features/feed/FavButton";
import { ListingActionsRoute } from "@/features/listing/actions/ListingActionsRoute";
import { listingKey } from "@/features/listing/listingData";
import { ListingLayer } from "@/features/listing/ListingLayer";
import { ListingScreen } from "@/features/listing/ListingScreen";
import { MarketSheetRoute } from "@/features/listing/market/MarketSheetRoute";
import { resetSharePromptMemory } from "@/features/listing/share/sharePrompt";
import { resetMarkerShows } from "@/features/listing/sections/MarketBlock";
import { resetTranslations } from "@/features/listing/translation/translationCache";
import { useListingRecord } from "@/features/listing/useListing";
import { ownerListingKey } from "@/features/owner/store";
import { resetViewStates } from "@/features/listing/viewState";
import { PhotoViewerRoute } from "@/features/listing/viewer/PhotoViewerRoute";
import { clearTracked, recentTracked } from "@/lib/analytics/events";
import { getPreview, resetPreviews, setPreview } from "@/lib/data/previewCache";
import { resetSessionMaps } from "@/lib/data/sessionMaps";
import { resetSources } from "@/lib/data/sources";
import { resetResources, seedResource } from "@/lib/data/useResource";
import { clearRecentErrors, recentErrors } from "@/lib/errors/report";
import { EMPTY_REFERENCE } from "@/lib/reference/empty";
import { ReferenceProvider } from "@/lib/reference/ReferenceProvider";
import { resetReference } from "@/lib/reference/useReference";
import { dismissToast } from "@/lib/ui/toast";

import { contactOf, detailsOf } from "../helpers/details";
import { previewOf } from "../helpers/listing";

/** The concrete forms of the stub number +998 00 000 00 67 (D-10): none may be in the document before a tap. */
const DIGIT_FORMS = ["+998000000067", "000000067", "000 00 67", "000-00-67", "+998 00 000-00-67", "+998 00 000 00 67"];
const DISPLAY = "+998 00 000-00-67";
/** The post's text as the API answers it: the author's number and another one, both masked by the server. */
const TWO_NUMBERS = "Сдаётся квартира. Звоните: +998 ** *** ** 67, запасной: +998 ** *** ** 99";

const initialOk = (details: ListingDetails = detailsOf()): ListingInitial => ({
  ok: true,
  data: { listing: details, source: "stub" },
  meta: { source: "stub" },
});

/** The layout's `params`, already settled the way React marks a promise it has read (as `ListingLayer.test.tsx`). */
const PARAMS = Object.assign(Promise.resolve({ number: "100001" }), { status: "fulfilled", value: { number: "100001" } });

/** The listing layer of the `@overlay` tree with the resolved screen (`fallback`: the one shown while it streams) and one child route, as the layout renders them. */
async function mount({ initial = initialOk(), child = null, fallback = false, locale = "ru" }: { initial?: ListingInitial | null; child?: ReactNode; fallback?: boolean; locale?: "ru" | "uz" } = {}) {
  const view = render(
    <NextIntlClientProvider locale={locale} messages={getMessages(locale)} timeZone="Asia/Tashkent">
      <Suspense fallback={null}>
        <ListingLayer params={PARAMS} presentation="layer" screen={<ListingScreen key={100001} number={100001} initial={fallback ? undefined : initial} />}>
          {child}
        </ListingLayer>
      </Suspense>
    </NextIntlClientProvider>,
  );
  await act(async () => {});
  return view;
}

/** Lets the `next/dynamic` chunk of a child route load and render. */
async function settleChild() {
  await act(() => vi.dynamicImportSettled());
}

const layer = () => document.querySelector<HTMLElement>('[data-route="listing"][data-layer="overlay"]')!;
const overlay = () => document.querySelector<HTMLElement>('[data-slot="route-overlay"]')!;
const classes = (element: Element | null) => (element?.className ?? "").split(/\s+/);
const openOriginal = () => fireEvent.click(document.querySelector("button[data-original-toggle]")!);

/** The blocks of the screen in document order, by their test ids. */
function blockOrder(): string[] {
  const names: [string, string][] = [
    ["[data-hero]", "hero"],
    ["[data-status-banner]", "banner"],
    ["[data-title-row]", "title"],
    ["[data-key-facts]", "keyFacts"],
    ["[data-section-skeleton]", "skeleton"],
    ["[data-cta]", "cta"],
  ];
  const selector = [...names.map(([css]) => css), "[data-section]"].join(", ");
  return [...layer().querySelectorAll(selector)].map((element) => {
    const known = names.find(([css]) => element.matches(css));
    return known ? known[1] : element.getAttribute("data-section")!;
  });
}

let fake: FakeTelegram | null = null;
const haptics = () =>
  (fake?.calls ?? []).filter((entry) => entry.member.startsWith("HapticFeedback")).map((entry) => `${entry.member}(${String(entry.args[0])})`);

beforeEach(() => {
  state.bot = "";
  state.pathname = "/listing/100001";
  state.push.mockReset();
  state.back.mockReset();
  state.getContact.mockReset();
  state.getContact.mockImplementation(() => new Promise(() => {}));
  state.translate.mockReset();
  state.prepareShare.mockReset();
  state.prepareShare.mockImplementation(() => new Promise(() => {}));
  window.history.replaceState(null, "", "/ru/listing/100001");
  fake = fakeTelegram({ version: "8.0" });
});

afterEach(() => {
  cleanup();
  dismissToast();
  resetResources();
  resetPreviews();
  resetSessionMaps();
  resetSources();
  resetViewStates();
  resetPendingFavorites();
  resetTranslations();
  resetReference();
  resetMarkerShows();
  resetSharePromptMemory();
  window.localStorage.removeItem("homi-share");
  clearTracked();
  clearRecentErrors();
  vi.unstubAllEnvs();
  window.history.replaceState(null, "", "/");
  fake?.uninstall();
  fake = null;
});

describe("ListingScreen wiring (WP-26, SCR-018)", () => {
  it("the blocks in legacy's order, the CTA last; «Рядом» inside the location and the original text inside the source", async () => {
    await mount({ initial: initialOk(detailsOf({ status_text: "Снято с публикации" })) });

    expect(blockOrder()).toEqual([
      "hero",
      "banner",
      "title",
      "keyFacts",
      "market",
      "facts",
      "stats",
      "history",
      "location",
      "nearby",
      // The fixture's owner is claimed (`tests/helpers/details.ts`): its section stands before «Кто размещает» (WP-83).
      "claimed-owner",
      "author",
      "description",
      "sources",
      "cta",
    ]);
    expect(document.querySelector('[data-section="location"] [data-section="nearby"]')).not.toBeNull();
    expect(document.querySelector('[data-section="history"]')?.getAttribute("data-history")).toBe("timeline");
    expect(document.querySelector("[data-original]")).toBeNull();

    openOriginal();

    expect(document.querySelector('[data-section="sources"] [data-original] pre[data-original-text]')?.textContent).toBe(detailsOf().original.text);
    // ru: no translation is offered (BR-APP-034).
    expect(document.querySelector("button[data-translate]")).toBeNull();
  });

  it.each([
    [true, 1],
    [false, 0],
  ])("a translation is offered in uz only when the server has one: %s (WP-111)", async (enabled, buttons) => {
    render(<ReferenceProvider reference={{ loaded: true, data: { ...EMPTY_REFERENCE, translation_enabled: enabled } }} cities={{ loaded: true, data: [] }} />);
    await mount({ locale: "uz" });

    openOriginal();

    expect(document.querySelectorAll("button[data-translate]")).toHaveLength(buttons);
  });

  it("the sections bring their own gutter: their container adds none", async () => {
    await mount();

    const sections = document.querySelector<HTMLElement>('[data-slot="listing-sections"]')!;
    expect(classes(sections).some((name) => /^p[xlr]?-/.test(name))).toBe(false);
    expect(classes(sections.parentElement).some((name) => /^p[xlr]?-/.test(name))).toBe(false);
    expect(classes(document.querySelector('[data-section="facts"]'))).toContain("px-(--gutter)");
  });

  it("preview: the section skeletons of 3 and 4 lines and the pending CTA with the card's price", async () => {
    setPreview(100001, previewOf({ photos: { preview: detailsOf().photos.preview, count: 8, cover: null } }));
    await mount({ initial: null });

    expect(layer().querySelector("[data-listing-state]")?.getAttribute("data-listing-state")).toBe("preview");
    expect(blockOrder()).toEqual(["hero", "title", "keyFacts", "skeleton", "skeleton", "cta"]);
    expect([...document.querySelectorAll("[data-section-skeleton]")].map((block) => block.getAttribute("data-section-skeleton"))).toEqual(["3", "4"]);
    expect(document.querySelector('[data-cta] [data-cta-action="pending"]')).not.toBeNull();
    expect(document.querySelector("[data-cta] button[data-cta-action]")).toBeNull();
    expect(document.querySelector("[data-cta] [data-cta-price]")?.textContent).toBe("$600/мес");
    expect(document.querySelector("[data-section]")).toBeNull();
  });

  it.each([
    ["review without a request", { review: true }, true, null],
    ["running", { status: "active" }, true, '[data-action="edit"]'],
    ["review asking for photos", { review: true, held: true, review_photos: true }, true, '[data-action="photos"]'],
    ["review asking for photos, cabinet off", { review: true, held: true, review_photos: true }, false, null],
    ["let, cabinet off", { status: "rented" }, false, "[data-mine-bar]"],
    ["held, no support", { held: true }, true, "[data-mine-bar]"],
  ] as const)("the user's own rent has no deposit line and keeps room for its bar (WP-94, WP-113): %s", async (_, fields, cabinetOn, bar) => {
    const id = "01JF0000000000000000000003";
    const details = detailsOf();
    render(<ReferenceProvider reference={{ loaded: true, data: { ...EMPTY_REFERENCE, owner_enabled: cabinetOn } }} cities={{ loaded: true, data: [] }} />);
    seedResource(ownerListingKey(id), { id, status: "paused", ...fields });
    await mount({ initial: initialOk({ ...details, owner: { ...details.owner!, tier: "self", mine: true, listing_id: id } }) });
    await settleChild();

    const room = bar === null ? "pb-[calc(16px+var(--bottom-inset))]" : "pb-[calc(88px+var(--bottom-inset))]";
    expect(classes(document.querySelector("[data-title-row]")!.closest('[class*="pb-[calc("]'))).toContain(room);
    expect(document.querySelectorAll("[data-cta]")).toHaveLength(bar === null ? 0 : 1);
    if (bar !== null) {
      expect(document.querySelector(bar)).not.toBeNull();
    }
    expect(document.querySelector("[data-cta-deposit]")).toBeNull();
  });

  describe("share", () => {
    it("is hidden without a bot name", async () => {
      await mount();

      expect(document.querySelector('button[data-action="share"]')).toBeNull();
      expect(document.querySelector('button[data-action="menu"]')).not.toBeNull();
    });

    it("is shown with one, before the heart: a tap plays the light haptic, logs the share and prepares the message", async () => {
      state.bot = "homi_test_bot";
      await mount();

      const buttons = [...document.querySelectorAll("[data-title-row] button")];
      expect(buttons.map((button) => button.getAttribute("data-action") ?? button.getAttribute("data-fav"))).toEqual(["share", "plain", "menu"]);
      expect(buttons[0].getAttribute("aria-label")).toBe("Поделиться");

      fireEvent.click(buttons[0]);

      expect(haptics()).toEqual(["HapticFeedback.impactOccurred(light)"]);
      expect(recentTracked()).toEqual([{ name: "listing_shared", props: { listing_id: 100001, src: "header" } }]);
      await act(async () => {});
      expect(state.prepareShare).toHaveBeenCalledWith({ number: 100001 }, undefined, "ru");
    });

    it.each([
      ["a sale", "sale", "88px", "84px", "164px"],
      ["a rent, whose bar carries the deposit line (WP-94)", "rent_long", "120px", "108px", "188px"],
    ] as const)("the heart brings the share strip over the CTA bar and gives the page room for it (WP-93): %s", async (_, deal, bar, bottom, both) => {
      state.bot = "homi_test_bot";
      await mount({ initial: initialOk(detailsOf({ deal })) });
      expect(document.querySelector("[data-cta-deposit]") !== null).toBe(deal === "rent_long");
      const page = document.querySelector("[data-title-row]")!.closest('[class*="pb-[calc("]')!;
      expect(classes(page)).toContain(`pb-[calc(${bar}+var(--bottom-inset))]`);

      fireEvent.click(document.querySelector('button[data-fav="plain"]')!);

      expect(document.querySelector("[data-share-strip]")?.getAttribute("data-share-strip")).toBe("fav");
      expect(classes(page)).toContain(`pb-[calc(${both}+var(--bottom-inset))]`);
      expect(classes(document.querySelector("[data-share-strip]"))).toContain(`bottom-[calc(${bottom}+var(--bottom-inset))]`);

      fireEvent.click(document.querySelector('button[data-action="share-strip"]')!);

      expect(document.querySelector("[data-share-strip]")).toBeNull();
      expect(recentTracked().map(({ name, props }) => [name, (props as { src?: string }).src])).toEqual([
        ["share_prompt_shown", "fav"],
        ["listing_shared", "fav"],
      ]);
    });

    it("a call brings the strip, and the title row's share takes it away for 30 days (WP-93)", async () => {
      state.bot = "homi_test_bot";
      // The call page's host is allowed by the API's address.
      vi.stubEnv("NEXT_PUBLIC_API_URL", "https://api.homi.loc/api/v1");
      state.getContact.mockResolvedValue({ ok: true, data: contactOf(), meta: { source: "stub" } });
      await mount();

      fireEvent.click(document.querySelector('button[data-cta-action="call"]')!);
      await act(async () => {});
      expect(document.querySelector("[data-share-strip]")?.getAttribute("data-share-strip")).toBe("contact");

      const before = Date.now();
      fireEvent.click(document.querySelector('button[data-action="share"]')!);
      expect(document.querySelector("[data-share-strip]")).toBeNull();
      const { quietUntil } = JSON.parse(window.localStorage.getItem("homi-share")!) as { quietUntil: number };
      expect(quietUntil - before).toBeGreaterThanOrEqual(30 * 24 * 60 * 60 * 1000);
    });

    it("a heart on the preview neither shows nor counts a strip: the resolved screen would drop it (WP-93)", async () => {
      state.bot = "homi_test_bot";
      setPreview(100001, previewOf());
      await mount({ initial: null });
      fireEvent.click(document.querySelector('button[data-fav="plain"]')!);

      expect(document.querySelector("[data-share-strip]")).toBeNull();
      expect(recentTracked()).toEqual([]);
      expect(window.localStorage.getItem("homi-share")).toBeNull();
    });

    it("neither does a heart on the fallback of a listing opened again, whose details are still held (WP-93)", async () => {
      state.bot = "homi_test_bot";
      seedResource(listingKey(100001), { listing: detailsOf(), source: "stub" });
      await mount({ fallback: true });
      expect(layer().querySelector("[data-listing-state]")?.getAttribute("data-listing-state")).toBe("loaded");
      fireEvent.click(document.querySelector('button[data-fav="plain"]')!);

      expect(document.querySelector("[data-share-strip]")).toBeNull();
      expect(recentTracked()).toEqual([]);
      expect(window.localStorage.getItem("homi-share")).toBeNull();
    });

    it("no bot name, no strip", async () => {
      await mount();
      fireEvent.click(document.querySelector('button[data-fav="plain"]')!);

      expect(document.querySelector("[data-share-strip]")).toBeNull();
      expect(window.localStorage.getItem("homi-share")).toBeNull();
    });

    it("is offered in the preview too", async () => {
      state.bot = "homi_test_bot";
      setPreview(100001, previewOf());
      await mount({ initial: null });

      expect(document.querySelector('button[data-action="share"]')).not.toBeNull();
    });
  });

  describe("layers and the z ladder (`03` §3.6)", () => {
    it("the CTA bar stays inside the listing layer at --z-cta; the layer is at --z-overlay", async () => {
      await mount();

      const cta = document.querySelector<HTMLElement>("[data-cta]")!;
      expect(layer().contains(cta)).toBe(true);
      expect(classes(cta)).toEqual(expect.arrayContaining(["fixed", "bottom-0", "z-(--z-cta)"]));
      expect(classes(overlay())).toContain("z-(--z-overlay)");
      expect(document.body.classList.contains("listing-open")).toBe(true);
    });

    it("the viewer is portalled to the body at --z-viewer, over the listing that stays mounted, and locks the body", async () => {
      window.history.replaceState(null, "", "/ru/listing/100001/photos?i=2");
      state.pathname = "/listing/100001/photos";
      await mount({ child: <PhotoViewerRoute /> });
      await settleChild();

      const viewer = await screen.findByRole("dialog", { name: "Фото" });
      expect(viewer.getAttribute("data-route")).toBe("listing/photos");
      expect(viewer.parentElement).toBe(document.body);
      expect(layer().contains(viewer)).toBe(false);
      expect(classes(viewer)).toEqual(expect.arrayContaining(["fixed", "inset-0", "z-(--z-viewer)"]));
      expect(viewer.querySelector("[data-viewer-counter]")?.textContent).toBe("3 / 8");
      expect(layer().querySelector('[data-listing-state="loaded"]')).not.toBeNull();
      expect(document.body.classList.contains("locked")).toBe(true);
    });

    it("the viewer closes once per address: ×, Escape and × again before it has left step back once", async () => {
      window.history.replaceState(null, "", "/ru/listing/100001/photos?i=2");
      state.pathname = "/listing/100001/photos";
      await mount({ child: <PhotoViewerRoute /> });
      await settleChild();
      const viewer = await screen.findByRole("dialog", { name: "Фото" });
      const close = () => fireEvent.click(viewer.querySelector("button[data-viewer-close]")!);

      act(() => {
        close();
        fireEvent.keyDown(viewer, { key: "Escape" });
        close();
      });
      expect(state.back).toHaveBeenCalledTimes(1);

      // Another address (paging replaces `i`) closes again.
      window.history.replaceState(null, "", "/ru/listing/100001/photos?i=3");
      close();
      expect(state.back).toHaveBeenCalledTimes(2);
    });

    it("the market sheet is portalled to the body at the backdrop level and reads the layer's listing", async () => {
      window.history.replaceState(null, "", "/ru/listing/100001/market");
      state.pathname = "/listing/100001/market";
      await mount({ child: <MarketSheetRoute /> });
      await settleChild();

      await screen.findByRole("dialog", { name: "Откуда эта цифра" });
      const sheet = document.querySelector<HTMLElement>('[data-slot="bottom-sheet"]')!;
      expect(sheet.querySelector('[data-route="listing/market"]')).not.toBeNull();
      expect(sheet.querySelector('[data-route="listing/market"]')?.hasAttribute("data-layer")).toBe(false);
      expect(overlay().contains(sheet)).toBe(false);
      expect(document.body.contains(sheet)).toBe(true);
      expect(classes(sheet)).toContain("z-(--z-backdrop)");
      expect(classes(document.querySelector('[data-slot="bottom-sheet-overlay"]'))).toContain("z-(--z-backdrop)");
      expect(sheet.querySelector('[data-market-paragraph="median"]')).not.toBeNull();
    });

    it("the actions sheet is portalled to the body at the backdrop level with the listing's masked block hint", async () => {
      window.history.replaceState(null, "", "/ru/listing/100001/actions");
      state.pathname = "/listing/100001/actions";
      await mount({ child: <ListingActionsRoute /> });
      await settleChild();

      await screen.findByRole("dialog", { name: "Объявление" });
      const sheet = document.querySelector<HTMLElement>('[data-slot="bottom-sheet"]')!;
      const menu = sheet.querySelector('[data-route="listing/actions"]');
      expect(menu?.getAttribute("data-step")).toBe("menu");
      expect(menu?.hasAttribute("data-layer")).toBe(false);
      expect(overlay().contains(sheet)).toBe(false);
      expect(classes(sheet)).toContain("z-(--z-backdrop)");
      expect(sheet.querySelector('button[data-action-row="block"]')?.textContent).toContain("+998 ** *** ** 67");
    });
  });

  describe("the author's number (DEC-52)", () => {
    it("no digit of it anywhere in the document before a tap, the original text open, and no request", async () => {
      await mount({ initial: initialOk(detailsOf({ original: { ...detailsOf().original, text: TWO_NUMBERS } })) });
      openOriginal();

      const html = document.documentElement.outerHTML;
      for (const form of DIGIT_FORMS) {
        expect(html).not.toContain(form);
      }
      expect(document.querySelector('button[data-phone="reveal"]')?.textContent).toBe("Показать номер");
      expect([...document.querySelectorAll("button[data-masked-phone]")].map((button) => button.getAttribute("data-masked-phone"))).toEqual(["67", "99"]);
      expect(document.querySelector("button[data-own-phone]")).toBeNull();
      expect(document.querySelector('[data-cta] button[data-cta-action="call"]')).not.toBeNull();
      expect(state.getContact).not.toHaveBeenCalled();
      expect(recentTracked()).toEqual([]);
    });

    it("«Показать номер» → one request; the digits show in the author row and on the matching number of the text only", async () => {
      state.getContact.mockImplementation(async () => ({ ok: true, data: contactOf(), meta: { source: "stub" } }));
      let record: ReturnType<typeof useListingRecord> | null = null;
      function RecordProbe() {
        record = useListingRecord(100001);
        return null;
      }
      setPreview(100001, previewOf());
      await mount({ initial: initialOk(detailsOf({ original: { ...detailsOf().original, text: TWO_NUMBERS } })), child: <RecordProbe /> });
      openOriginal();

      await act(async () => {
        fireEvent.click(document.querySelector('button[data-phone="reveal"]')!);
      });

      expect(state.getContact).toHaveBeenCalledTimes(1);
      expect(state.getContact).toHaveBeenCalledWith({ number: 100001 }, undefined, "ru");
      expect(haptics()).toEqual(["HapticFeedback.impactOccurred(light)", "HapticFeedback.impactOccurred(medium)"]);
      const number = document.querySelector('[data-section="author"] button[data-phone="number"]');
      expect(number?.textContent).toBe(DISPLAY);
      expect(classes(number)).toContain("ph-mask");
      expect(document.querySelector('button[data-phone="reveal"]')).toBeNull();
      expect(document.querySelector("[data-original] button[data-own-phone]")?.textContent).toBe(DISPLAY);
      expect(document.querySelector("button[data-masked-phone]")).toBeNull();
      expect([...document.querySelectorAll("[data-masked-phone-text]")].map((part) => part.textContent)).toEqual(["+998 ** *** ** 99"]);
      expect(document.querySelector("pre[data-original-text]")?.textContent).toBe(`Сдаётся квартира. Звоните: ${DISPLAY}, запасной: +998 ** *** ** 99`);

      // The digits live in the screen's contact only: not in the resource, the preview, the events or the errors.
      const elsewhere = JSON.stringify([record, getPreview(100001), recentTracked(), recentErrors().map((entry) => entry.context)]);
      for (const form of DIGIT_FORMS) {
        expect(elsewhere).not.toContain(form);
      }
    });
  });
});
