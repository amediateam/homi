import { getMessages } from "@homi/i18n";
import { defaultFilters, normalizeFilters, pickRooms, type SearchFilters } from "@homi/search";
import { fakeTelegram, type FakeTelegram } from "@homi/testing";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { Activity, type ReactNode, Suspense } from "react";
import { renderToString } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { LiveFlow, LiveStats } from "@/features/filters/useLiveStats";
import type { Radar } from "@/features/radars/normalize";
import type { SubscribeOptions, SubscribeResult } from "@/features/radars/subscribe";
import type { ToastScope } from "@/lib/ui/toast";
import type { RadarList } from "@/features/radars/useRadars";
import type { ActionResult } from "@/lib/actions/run";

type Subscribe = (filters: SearchFilters, entry: string, relaxed?: string | null, options?: SubscribeOptions) => Promise<SubscribeResult>;
type SaveEdit = (id: string, filters: SearchFilters, relaxed?: string | null, options?: SubscribeOptions) => Promise<SubscribeResult>;

const state = vi.hoisted(() => ({
  search: "",
  pathname: "/radars/new",
  /** What `currentAddress()` answers: the tests move it to show that the user left the sheet. */
  address: "/ru/radars/new",
  bfcacheId: "open-1",
  back: vi.fn(),
  replace: vi.fn(),
  patchMe: vi.fn(),
  updateSettings: vi.fn<(input: unknown) => Promise<ActionResult<unknown>>>(),
  live: { count: null, flow: null } as LiveStats,
  subscribe: vi.fn<Subscribe>(),
  saveEdit: vi.fn<SaveEdit>(),
  refetch: vi.fn(() => Promise.resolve()),
  list: { radars: undefined, status: "loading", error: null } as Pick<RadarList, "radars" | "status" | "error">,
  listOptions: [] as unknown[],
  /** The noisy check's `readFlow` (WP-65): its calls and its answer, `null` (no flow) by default. */
  reads: [] as SearchFilters[],
  readFlow: (): Promise<LiveFlow | null> => Promise.resolve(null),
}));

/**
 * The layers of `useLayerState` by key, as a tiny store: `open`, `close` and `drop` re-render the form as the address
 * change would, and write the parameter into `window.location`, which the form reads in its handlers.
 */
const layers = vi.hoisted(() => {
  const values = new Map<string, string | null>();
  const listeners = new Set<() => void>();
  const set = (key: string, value: string | null) => {
    values.set(key, value);
    const search = new URLSearchParams(window.location.search);
    if (value === null) {
      search.delete(key);
    } else {
      search.set(key, value);
    }
    window.history.replaceState(null, "", `${window.location.pathname}${search.size > 0 ? `?${search}` : ""}`);
    for (const listener of listeners) {
      listener();
    }
  };
  return {
    get: (key: string) => values.get(key) ?? null,
    set,
    subscribe: (listener: () => void) => {
      listeners.add(listener);
      return () => void listeners.delete(listener);
    },
    reset: () => {
      values.clear();
      window.history.replaceState(null, "", window.location.pathname);
    },
    calls: [] as string[],
  };
});

vi.mock("next/navigation", () => ({
  usePathname: () => "/ru/radars/new",
  useSearchParams: () => new URLSearchParams(state.search),
  useRouter: () => ({ bfcacheId: state.bfcacheId }),
}));
vi.mock("@/i18n/navigation", () => ({ usePathname: () => state.pathname }));
vi.mock("@/lib/navigation/address", () => ({ currentAddress: () => state.address }));
vi.mock("@/lib/navigation/useBack", () => ({ useBack: () => ({ canGoBack: true, back: state.back }) }));
vi.mock("@/lib/navigation/nav", () => ({ nav: { replace: (href: string) => state.replace(href) } }));
vi.mock("@/lib/navigation/useLayerState", async () => {
  const { useSyncExternalStore } = await import("react");
  return {
    useLayerState: (key: string) => ({
      value: useSyncExternalStore(layers.subscribe, () => layers.get(key), () => layers.get(key)),
      open: (value: string) => {
        layers.calls.push(`open ${key}=${value}`);
        layers.set(key, value);
      },
      close: () => {
        layers.calls.push(`close ${key}`);
        layers.set(key, null);
      },
      drop: () => {
        layers.calls.push(`drop ${key}`);
        layers.set(key, null);
      },
    }),
  };
});
vi.mock("@/features/filters/readFlow", () => ({
  readFlow: (filters: SearchFilters) => {
    state.reads.push(filters);
    return state.readFlow();
  },
}));
vi.mock("@/lib/session/SessionProvider", () => ({ useSession: () => ({ me: null, status: "ready", patchMe: state.patchMe }) }));
vi.mock("@/lib/actions/settings", () => ({ updateSettings: state.updateSettings }));
vi.mock("@/features/filters/useLiveStats", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/features/filters/useLiveStats")>()),
  useLiveStats: () => state.live,
}));
/** The flow is `useSubscribe()`'s (tested in `tests/radars/subscribe.test.ts`); the forms only call it. */
vi.mock("@/features/radars/subscribe", () => ({
  useSubscribe: () => ({ subscribe: state.subscribe, saveEdit: state.saveEdit, relax: vi.fn() }),
}));
vi.mock("@/features/radars/match", () => ({ useHasActiveRadar: () => false }));
/** The tab's list (tested in `tests/radars/useRadars.test.tsx`): the editor only looks its radar up in it. */
vi.mock("@/features/radars/useRadars", () => ({
  useRadars: (options: unknown) => {
    state.listOptions.push(options);
    return { ...state.list, refreshing: false, refetch: state.refetch, replace: vi.fn(), remove: vi.fn() };
  },
}));

import { RadarCreateSheet } from "@/features/radars/RadarCreateSheet";
import { clearTracked, recentTracked } from "@/lib/analytics/events";
import { RadarEditSheet } from "@/features/radars/RadarEditSheet";
import { resetReference } from "@/lib/reference/useReference";
import { rememberHref } from "@/lib/ui/shellState";

import { cityOf, feedReference } from "../helpers/reference";
import { shownText } from "../helpers/shown";

const ID = "01JD0000000000000000000001";
const OTHER = "01JD0000000000000000000002";
const TASHKENT = cityOf();
const SAMARKAND = cityOf({ code: "samarkand", name: "Самарканд", zones: [], districts: [], has_metro: false, has_median: false });

function radarOf(overrides: Partial<Radar> = {}): Radar {
  return {
    id: ID,
    active: true,
    mode: "instant",
    hidden: 0,
    filters: normalizeFilters({ ...defaultFilters("rent_long", "tashkent"), rooms_min: 2, price_max: 600 }),
    createdAt: null,
    ...overrides,
  };
}

const intl = (children: ReactNode) => (
  <NextIntlClientProvider locale="ru" messages={getMessages("ru")} timeZone="Asia/Tashkent">
    {children}
  </NextIntlClientProvider>
);

function create(presentation: "layer" | "standalone" = "layer") {
  return render(intl(<RadarCreateSheet presentation={presentation} />));
}

const editor = (params: Promise<{ id: string }>, presentation: "layer" | "standalone") =>
  intl(
    <Suspense fallback={null}>
      <RadarEditSheet params={params} presentation={presentation} />
    </Suspense>,
  );

/**
 * The editor reads its id with `use(params)`: the page passes one promise, here already marked fulfilled as React
 * marks a promise it has read (as `tests/listing/ListingLayer.test.tsx` does). `again()` re-renders the same copy.
 * Both renders are awaited: a synchronous `act` around a component that calls `use()` can drop the work left in its
 * queue, and the root then never renders again.
 */
async function edit(id = ID, presentation: "layer" | "standalone" = "layer") {
  const params = Object.assign(Promise.resolve({ id }), { status: "fulfilled", value: { id } });
  const view = await act(async () => render(editor(params, presentation)));
  return { again: () => act(async () => view.rerender(editor(params, presentation))) };
}

/** The toast scope a failure would use, read as `present()` reads it when the answer arrives. */
function scopeOf(options: SubscribeOptions | undefined): ToastScope {
  const scope = options?.scope ?? "app";
  return typeof scope === "function" ? scope() : scope;
}

/** A copy that `<Activity>` can hide and show again with its state, as Next keeps a cached route. */
const cached = (node: ReactNode, hidden: boolean) => <Activity mode={hidden ? "hidden" : "visible"}>{node}</Activity>;

/** The pending request of a form: resolve it later with `answer`. */
function pending(spy: typeof state.subscribe | typeof state.saveEdit) {
  let answer: (result: SubscribeResult) => void = () => undefined;
  spy.mockReturnValue(new Promise((done) => (answer = done)));
  return { answer: (result: SubscribeResult) => act(async () => answer(result)) };
}

const sheet = () => screen.getByRole("dialog");
const footer = () => sheet().querySelector<HTMLElement>('[data-slot="filters-footer"]')!;
const actions = () => [...footer().querySelectorAll("[data-action]")].map((node) => node.getAttribute("data-action"));
const action = (name: string) => footer().querySelector<HTMLButtonElement>(`[data-action="${name}"]`)!;
const sections = (route: string) =>
  [...sheet().querySelectorAll(`[data-route="${route}"] > [data-section]`)].map((node) => node.getAttribute("data-section"));
const settle = () => act(async () => undefined);
/** The filters and the entry of the one subscribe the sheet asked for. */
function subscribed(): { filters: SearchFilters; entry: string } {
  expect(state.subscribe).toHaveBeenCalledTimes(1);
  const [filters, entry] = state.subscribe.mock.calls[0];
  return { filters, entry };
}

let fake: FakeTelegram | null = null;
const impacts = () => (fake?.calls ?? []).filter((entry) => entry.member === "HapticFeedback.impactOccurred").map((entry) => entry.args[0]);

beforeEach(() => {
  state.search = "city=tashkent";
  state.pathname = "/radars/new";
  state.address = "/ru/radars/new?city=tashkent";
  state.bfcacheId = "open-1";
  state.live = { count: null, flow: null };
  state.list = { radars: [radarOf()], status: "success", error: null };
  state.listOptions.length = 0;
  for (const spy of [state.back, state.replace, state.patchMe, state.updateSettings, state.subscribe, state.saveEdit, state.refetch]) {
    spy.mockClear();
  }
  state.subscribe.mockResolvedValue({ ok: true });
  state.saveEdit.mockResolvedValue({ ok: true });
  state.reads.length = 0;
  state.readFlow = () => Promise.resolve(null);
  layers.reset();
  layers.calls.length = 0;
  clearTracked();
  feedReference({ cities: [TASHKENT, SAMARKAND], stats: [], reference: { radars_enabled: true } });
  rememberHref("/", "");
  window.localStorage.clear();
  fake = fakeTelegram({ version: "8.0" });
});

afterEach(() => {
  cleanup();
  resetReference();
  rememberHref("/", "");
  fake?.uninstall();
  fake = null;
  vi.restoreAllMocks();
});

describe("RadarForms: titles and buttons per mode (SCR-029, SCR-030)", () => {
  it("new radar: «Новый радар», only «Включить радар», no «Опубликовано»", () => {
    create();

    expect(screen.getByRole("dialog", { name: "Новый радар" }).getAttribute("data-variant")).toBe("full");
    expect(actions()).toEqual(["subscribe"]);
    expect(action("subscribe").textContent).toBe("Включить радар");
    expect(sections("radars/new")).not.toContain("posted");
    expect(sections("radars/new")).toContain("price");
    expect(within(sheet()).queryByRole("button", { name: /Показать/ })).toBeNull();
  });

  it("editor: «Условия радара», only «Сохранить», no «Опубликовано»", async () => {
    await edit();

    expect(screen.getByRole("dialog", { name: "Условия радара" }).getAttribute("data-variant")).toBe("full");
    expect(actions()).toEqual(["save"]);
    expect(action("save").textContent).toBe("Сохранить");
    expect(sections("radar/edit")).not.toContain("posted");
    expect(within(sheet()).queryByRole("button", { name: /Показать/ })).toBeNull();
  });

  it("the copies carry their data-route, with data-layer in @sheet only; the direct load's server HTML holds the new sheet", async () => {
    create("layer");
    expect(sheet().querySelector('[data-route="radars/new"]')?.getAttribute("data-layer")).toBe("sheet");
    cleanup();

    create("standalone");
    expect(sheet().querySelector('[data-route="radars/new"]')?.hasAttribute("data-layer")).toBe(false);
    cleanup();

    const html = renderToString(intl(<RadarCreateSheet presentation="standalone" />));
    expect(html).toContain('data-route="radars/new"');

    await edit(ID, "layer");
    expect(sheet().querySelector('[data-route="radar/edit"]')?.getAttribute("data-layer")).toBe("sheet");
  });

  it.each([
    ["new", null, ""],
    ["new", 14, "Сейчас подходит: 14"],
    ["edit", null, ""],
    ["edit", 3, "Сейчас подходит: 3"],
  ] as const)("%s: the count line with count %s reads «%s»", async (mode, count, text) => {
    state.live = { count, flow: null };
    if (mode === "new") {
      create();
    } else {
      await edit();
    }

    expect(shownText(footer().querySelector('[data-slot="matching-now"]'))).toBe(text);
  });
});

describe("RadarForms: the new radar", () => {
  it("starts from the address's search, city included, and subscribes the draft from the `empty` entry", async () => {
    state.search = "city=samarkand&deal=sale&rooms_min=2";
    const request = pending(state.subscribe);
    create();

    fireEvent.click(action("subscribe"));
    // The noisy check reads the flow first (WP-65), then the create runs.
    await settle();
    // A failure shows in the sheet while the user is still on it (read when the answer arrives).
    expect(scopeOf(state.subscribe.mock.calls[0][3])).toBe("sheet");
    await request.answer({ ok: true });
    const { filters, entry } = subscribed();
    expect(filters).toEqual(normalizeFilters({ ...defaultFilters("sale", "samarkand"), rooms_min: 2 }));
    expect(entry).toBe("empty");
    expect(state.subscribe.mock.calls[0][2]).toBeNull();
  });

  it("a bare address starts from the shell's last search", async () => {
    rememberHref("/", "city=samarkand&price_max=500&sort=cheap");
    state.search = "";
    create();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(subscribed().filters).toEqual(normalizeFilters({ ...defaultFilters("rent_long", "samarkand"), price_max: 500 }));
  });

  it.each([
    ["entry=return", "return"],
    ["entry=feed", "feed"],
    ["", "empty"],
    ["entry=filters", "empty"],
    ["entry=prompt", "prompt"],
    ["entry=", "empty"],
  ])("the address «%s» creates with the entry %s (BR-APP-073)", async (query, expected) => {
    state.search = `city=tashkent&${query}`;
    create();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(subscribed().entry).toBe(expected);
  });

  it("a medium impact, the button disabled while the request runs, one request for two taps; `ok` closes the sheet", async () => {
    let resolve: (result: SubscribeResult) => void = () => undefined;
    state.subscribe.mockReturnValue(new Promise((done) => (resolve = done)));
    create();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(impacts()).toEqual(["medium"]);
    expect(action("subscribe").disabled).toBe(true);
    fireEvent.click(action("subscribe"));
    expect(state.subscribe).toHaveBeenCalledTimes(1);
    expect(state.back).not.toHaveBeenCalled();

    await act(async () => resolve({ ok: true }));
    expect(state.back).toHaveBeenCalledTimes(1);
  });

  it("a failure keeps the sheet with its draft and gives the button back", async () => {
    state.subscribe.mockResolvedValue({ ok: false });
    state.search = "city=tashkent&rooms_min=3";
    create();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(state.back).not.toHaveBeenCalled();
    expect(screen.getByRole("dialog", { name: "Новый радар" })).toBeTruthy();
    expect(action("subscribe").disabled).toBe(false);

    fireEvent.click(action("subscribe"));
    await settle();
    expect(state.subscribe).toHaveBeenCalledTimes(2);
    expect(state.subscribe.mock.calls[1][0]).toEqual(expect.objectContaining({ rooms_min: 3 }));
  });

  it("a sheet left while the request runs (Back, ×) is not closed again by its `ok`; its failure toast goes to the app's host", async () => {
    const request = pending(state.subscribe);
    create();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(scopeOf(state.subscribe.mock.calls[0][3])).toBe("sheet");
    state.address = "/ru";
    expect(scopeOf(state.subscribe.mock.calls[0][3])).toBe("app");
    await request.answer({ ok: true });
    expect(state.back).not.toHaveBeenCalled();
    expect(action("subscribe").disabled).toBe(false);
  });

  it("a copy hidden while the request runs and shown again is not closed by the old answer", async () => {
    const request = pending(state.subscribe);
    const view = render(cached(intl(<RadarCreateSheet presentation="layer" />), false));

    fireEvent.click(action("subscribe"));
    await settle();
    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), true));
    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    expect(action("subscribe").disabled).toBe(false);
    expect(scopeOf(state.subscribe.mock.calls[0][3])).toBe("app");
    await request.answer({ ok: true });
    expect(state.back).not.toHaveBeenCalled();
  });

  it("the standalone copy yields while a @sheet copy shows (a directly loaded picker closed at depth 0) and comes back after it", () => {
    const both = (hidden: boolean) => (
      <>
        {intl(<RadarCreateSheet presentation="standalone" />)}
        {cached(intl(<RadarCreateSheet presentation="layer" />), hidden)}
      </>
    );
    const standalone = () => document.querySelectorAll('[data-route="radars/new"]:not([data-layer])');
    const view = render(intl(<RadarCreateSheet presentation="standalone" />));
    expect(standalone()).toHaveLength(1);

    view.rerender(both(false));
    expect(standalone()).toHaveLength(0);
    expect(document.querySelectorAll('[data-route="radars/new"][data-layer="sheet"]')).toHaveLength(1);

    view.rerender(both(true));
    expect(standalone()).toHaveLength(1);
  });

  it("a relax chip's code goes with the subscribe", async () => {
    state.live = {
      count: 2,
      flow: { week: 1, days: 7, options: [{ code: "price_up", label: "Цена до $700", rate: "≈5 в день", count: 35, filters: { city: "tashkent", price_max: 700 } }] },
    };
    create();

    fireEvent.click(footer().querySelector('[data-relax="price_up"]')!);
    fireEvent.click(action("subscribe"));
    await settle();
    expect(state.subscribe.mock.calls[0][0]).toEqual(expect.objectContaining({ price_max: 700 }));
    expect(state.subscribe.mock.calls[0][2]).toBe("price_up");
  });
});

describe("RadarForms: the editor", () => {
  it("starts from the radar's filters and saves the draft under the radar's id; `ok` closes the editor", async () => {
    await edit();

    fireEvent.click(action("save"));
    expect(impacts()).toEqual(["medium"]);
    expect(scopeOf(state.saveEdit.mock.calls[0][3])).toBe("sheet");
    await settle();
    expect(state.saveEdit).toHaveBeenCalledExactlyOnceWith(ID, radarOf().filters, null, { scope: expect.any(Function), confirm: expect.any(Function) });
    expect(state.back).toHaveBeenCalledTimes(1);
    expect(state.listOptions[0]).toEqual(expect.objectContaining({ previews: true }));
  });

  it("finds its radar in either case of the id", async () => {
    await edit(ID.toLowerCase());

    fireEvent.click(action("save"));
    await settle();
    expect(state.saveEdit.mock.calls[0][0]).toBe(ID);
  });

  it("the button is disabled while saving; a failure keeps the editor open", async () => {
    let resolve: (result: SubscribeResult) => void = () => undefined;
    state.saveEdit.mockReturnValue(new Promise((done) => (resolve = done)));
    await edit();

    fireEvent.click(action("save"));
    expect(action("save").disabled).toBe(true);
    fireEvent.click(action("save"));
    expect(state.saveEdit).toHaveBeenCalledTimes(1);

    await act(async () => resolve({ ok: false }));
    expect(state.back).not.toHaveBeenCalled();
    expect(action("save").disabled).toBe(false);
    expect(screen.getByRole("dialog", { name: "Условия радара" })).toBeTruthy();
  });

  it("an editor left while saving (Back to the radar sheet) is not closed again by its `ok`; its failure toast goes to the app's host", async () => {
    const request = pending(state.saveEdit);
    state.address = `/ru/radars/${ID}/edit`;
    await edit();

    fireEvent.click(action("save"));
    expect(scopeOf(state.saveEdit.mock.calls[0][3])).toBe("sheet");
    state.address = `/ru/radars/${ID}`;
    expect(scopeOf(state.saveEdit.mock.calls[0][3])).toBe("app");
    await request.answer({ ok: true });
    expect(state.back).not.toHaveBeenCalled();
    expect(action("save").disabled).toBe(false);
  });

  it("an editor hidden while saving and shown again is not closed by the old answer", async () => {
    const request = pending(state.saveEdit);
    const params = Object.assign(Promise.resolve({ id: ID }), { status: "fulfilled", value: { id: ID } });
    const view = render(cached(editor(params, "layer"), false));
    await settle();

    fireEvent.click(action("save"));
    view.rerender(cached(editor(params, "layer"), true));
    view.rerender(cached(editor(params, "layer"), false));
    expect(action("save").disabled).toBe(false);
    await request.answer({ ok: true });
    expect(state.back).not.toHaveBeenCalled();
  });

  it("the standalone copy renders only on its own address (Back from a direct load leaves it in `children`)", async () => {
    state.pathname = `/radars/${ID}`;
    state.list = { radars: [radarOf({ id: OTHER })], status: "success", error: null };
    await edit(ID, "standalone");
    expect(document.querySelector('[data-route="radar/edit"]')).toBeNull();
    expect(state.replace).not.toHaveBeenCalled();
    expect(state.listOptions.at(-1)).toEqual(expect.objectContaining({ enabled: false }));
    cleanup();

    state.pathname = `/radars/${ID.toLowerCase()}/edit`;
    state.list = { radars: [radarOf()], status: "success", error: null };
    await edit(ID, "standalone");
    expect(sheet().querySelector('[data-route="radar/edit"]')?.hasAttribute("data-layer")).toBe(false);
  });

  it("before the list is there: the title, a spinner and data-route, no request of its own", async () => {
    state.list = { radars: undefined, status: "loading", error: null };
    await edit();

    const frame = screen.getByRole("dialog", { name: "Условия радара" }).querySelector<HTMLElement>('[data-route="radar/edit"]')!;
    expect(frame.getAttribute("data-state")).toBe("loading");
    expect(within(frame).getByRole("status", { name: "Загрузка…" }).getAttribute("data-slot")).toBe("spinner");
    expect(state.replace).not.toHaveBeenCalled();
    expect(state.refetch).not.toHaveBeenCalled();
  });

  it("a failed list shows its error; «Повторить» reads it again", async () => {
    state.list = { radars: undefined, status: "error", error: { ok: false, error: "offline", status: 0, method: "GET", path: "radars" } };
    await edit();

    expect(sheet().querySelector('[data-route="radar/edit"]')?.getAttribute("data-state")).toBe("error");
    expect(within(sheet()).getByText("Нет связи")).toBeTruthy();
    fireEvent.click(within(sheet()).getByRole("button", { name: /Повторить/ }));
    expect(state.refetch).toHaveBeenCalledTimes(1);
  });

  it.each([
    ["a radar the loaded list does not hold", OTHER],
    ["an id that is no ULID", "nope"],
  ])("%s: one replace to the tab", async (_case, id) => {
    const view = await edit(id);
    await view.again();

    expect(state.replace).toHaveBeenCalledExactlyOnceWith("/radars");
    expect(state.saveEdit).not.toHaveBeenCalled();
  });

  it("a radar that leaves the list while the editor is open sends it to the tab", async () => {
    const view = await edit();
    expect(state.replace).not.toHaveBeenCalled();

    state.list = { radars: [radarOf({ id: OTHER })], status: "success", error: null };
    await view.again();
    expect(state.replace).toHaveBeenCalledExactlyOnceWith("/radars");
  });
});

describe("RadarForms: radars switched off (DEC-51)", () => {
  it("the new-radar sheet renders nothing and gives way to the tab once", () => {
    feedReference({ cities: [TASHKENT], stats: [], reference: { radars_enabled: false } });
    create();

    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.querySelector('[data-route="radars/new"]')).toBeNull();
    expect(state.replace).toHaveBeenCalledExactlyOnceWith("/radars");
  });

  it("the editor renders nothing and gives way to the tab once", async () => {
    feedReference({ cities: [TASHKENT], stats: [], reference: { radars_enabled: false } });
    await edit();

    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.querySelector('[data-route="radar/edit"]')).toBeNull();
    expect(state.replace).toHaveBeenCalledExactlyOnceWith("/radars");
  });

  it("before the reference data is there both still render (the server HTML of a direct load)", async () => {
    feedReference({ cities: [TASHKENT], stats: [], reference: null });
    create();
    expect(document.querySelector('[data-route="radars/new"]')).toBeTruthy();
    cleanup();

    state.list = { radars: undefined, status: "idle", error: null };
    await edit();
    expect(document.querySelector('[data-route="radar/edit"]')).toBeTruthy();
    expect(state.replace).not.toHaveBeenCalled();
  });
});

describe("RadarForms: the save phases of the button (WP-39, BR-APP-114)", () => {
  const phase = (name: string) => action(name).getAttribute("data-phase");
  const spinner = (name: string) => action(name).querySelector('[data-slot="save-spinner"]');
  const tick = (name: string) => action(name).querySelector('[data-slot="save-tick"]');

  /** The flow as `useSubscribe` runs it: the answer, then the button's tick, then the result. */
  function confirming(spy: typeof state.subscribe | typeof state.saveEdit) {
    let answer: () => void = () => undefined;
    const arrived = new Promise<void>((done) => (answer = done));
    spy.mockImplementation(async (...args: unknown[]) => {
      await arrived;
      await (args.at(-1) as SubscribeOptions).confirm?.();
      return { ok: true };
    });
    return { answer: () => act(async () => answer()) };
  }

  beforeEach(() => {
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it("new radar: idle → the spinner while the request runs → the tick for 900 ms → the sheet closes", async () => {
    const flow = confirming(state.subscribe);
    create();
    expect(phase("subscribe")).toBe("idle");
    expect(action("subscribe").hasAttribute("data-save")).toBe(true);

    fireEvent.click(action("subscribe"));
    expect(phase("subscribe")).toBe("busy");
    expect(spinner("subscribe")).not.toBeNull();
    expect(action("subscribe").disabled).toBe(true);
    // The label still holds the button's width.
    expect(action("subscribe").textContent).toBe("Включить радар");

    await flow.answer();
    expect(phase("subscribe")).toBe("done");
    expect(tick("subscribe")).not.toBeNull();
    expect(spinner("subscribe")).toBeNull();
    expect(state.back).not.toHaveBeenCalled();

    await act(() => vi.advanceTimersByTimeAsync(899));
    expect(state.back).not.toHaveBeenCalled();
    await act(() => vi.advanceTimersByTimeAsync(1));
    expect(state.back).toHaveBeenCalledTimes(1);
  });

  it("the editor: «Сохранить» goes the same way", async () => {
    const flow = confirming(state.saveEdit);
    await edit();

    fireEvent.click(action("save"));
    expect(phase("save")).toBe("busy");
    await flow.answer();
    expect(phase("save")).toBe("done");
    expect(tick("save")).not.toBeNull();

    await act(() => vi.advanceTimersByTimeAsync(900));
    expect(state.back).toHaveBeenCalledTimes(1);
  });

  it("a failure gives the button back: idle, enabled, no tick, the sheet open", async () => {
    state.subscribe.mockResolvedValue({ ok: false });
    create();

    fireEvent.click(action("subscribe"));
    expect(phase("subscribe")).toBe("busy");
    await act(() => vi.advanceTimersByTimeAsync(0));

    expect(phase("subscribe")).toBe("idle");
    expect(tick("subscribe")).toBeNull();
    expect(action("subscribe").disabled).toBe(false);
    expect(state.back).not.toHaveBeenCalled();
  });

  it("a rejected request gives the button back too", async () => {
    state.saveEdit.mockRejectedValue(new Error("network"));
    await edit();

    fireEvent.click(action("save"));
    await act(() => vi.advanceTimersByTimeAsync(0));

    expect(phase("save")).toBe("idle");
    expect(action("save").disabled).toBe(false);
  });

  it("a radar that was already on closes at once: the flow awaits no tick", async () => {
    state.subscribe.mockResolvedValue({ ok: true });
    create();

    fireEvent.click(action("subscribe"));
    await act(() => vi.advanceTimersByTimeAsync(0));

    expect(state.back).toHaveBeenCalledTimes(1);
    expect(tick("subscribe")).toBeNull();
    // No tick was awaited: the button is still busy as the sheet goes, and idle when the sheet is shown again (below).
    expect(phase("subscribe")).toBe("busy");
  });

  it("a sheet hidden with its route after a save starts idle when it is shown again", async () => {
    const flow = confirming(state.subscribe);
    const view = render(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    fireEvent.click(action("subscribe"));
    await flow.answer();
    await act(() => vi.advanceTimersByTimeAsync(900));
    expect(phase("subscribe")).toBe("done");

    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), true));
    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), false));

    expect(phase("subscribe")).toBe("idle");
    expect(tick("subscribe")).toBeNull();
    expect(action("subscribe").disabled).toBe(false);
  });
});

describe("RadarForms: the step «Уточним радар» of a noisy radar (WP-65, BR-APP-130)", () => {
  const NOISY: LiveFlow = { week: 140, days: 7, options: [] };
  const QUIET: LiveFlow = { week: 35, days: 7, options: [] };
  const names = () => recentTracked().map((event) => event.name);
  const narrowBody = () => sheet().querySelector('[data-slot="narrow-step"]');
  const subtitle = () => sheet().querySelector('[data-slot="narrow-sub"]')?.textContent ?? null;
  const backArrow = () => within(sheet()).queryByRole("button", { name: "Назад" });
  /** The button's label without the rate line under it. */
  const label = () => action("subscribe").querySelector('[data-slot="save-two"]')?.firstChild?.textContent;
  const room = (label: string) =>
    within(sheet().querySelector<HTMLElement>('[data-section="narrow-rooms"]')!).getByRole("button", { name: label });
  /** The first «Включить радар» with a check answered `flow`. */
  async function stepIn(flow: LiveFlow | null = NOISY) {
    state.readFlow = () => Promise.resolve(flow);
    fireEvent.click(action("subscribe"));
    await settle();
  }
  /** Records the journal events sent before each create. */
  const eventsAtCreate: string[][] = [];
  beforeEach(() => {
    eventsAtCreate.length = 0;
    state.subscribe.mockImplementation(() => {
      eventsAtCreate.push(names());
      return Promise.resolve({ ok: false });
    });
  });

  it("the first tap reads the flow afresh with the button busy; noisy: the step, a light impact, narrow_step_shown, nothing created", async () => {
    let answer: (flow: LiveFlow | null) => void = () => undefined;
    state.readFlow = () => new Promise((done) => (answer = done));
    state.search = "city=tashkent&rooms_min=2";
    create();

    fireEvent.click(action("subscribe"));
    expect(action("subscribe").getAttribute("data-phase")).toBe("busy");
    expect(action("subscribe").disabled).toBe(true);
    fireEvent.click(action("subscribe"));
    expect(state.reads).toEqual([normalizeFilters({ ...defaultFilters("rent_long", "tashkent"), rooms_min: 2 })]);

    await act(async () => answer(NOISY));
    expect(state.subscribe).not.toHaveBeenCalled();
    expect(screen.getByRole("dialog", { name: "Уточним радар" })).toBeTruthy();
    expect(narrowBody()).not.toBeNull();
    expect(sheet().querySelector('[data-section="deal"]')).toBeNull();
    expect(sheet().querySelector('[data-action="reset"]')).toBeNull();
    expect(sheet().querySelector('[data-slot="bottom-sheet-close"]')).toBeNull();
    expect(backArrow()).not.toBeNull();
    expect(impacts()).toEqual(["light"]);
    expect(layers.calls).toEqual(["open step=narrow"]);
    expect(names()).toEqual(["narrow_step_shown"]);
    expect(action("subscribe").getAttribute("data-phase")).toBe("idle");
    expect(label()).toBe("Включить как есть");
  });

  it("a quiet flow creates at once with the entry: no step, no event, the medium impact", async () => {
    state.search = "city=tashkent&entry=feed";
    create();

    await stepIn(QUIET);
    expect(subscribed().entry).toBe("feed");
    expect(narrowBody()).toBeNull();
    expect(names()).toEqual([]);
    expect(impacts()).toEqual(["medium"]);
    expect(state.reads).toHaveLength(1);
  });

  it.each([
    ["noisy", NOISY, true],
    ["quiet", QUIET, false],
  ] as const)("a failed read takes the live flow: %s", async (_name, live, noisy) => {
    state.live = { count: 45, flow: live };
    create();

    await stepIn(null);
    expect(narrowBody() !== null).toBe(noisy);
    expect(state.subscribe).toHaveBeenCalledTimes(noisy ? 0 : 1);
  });

  it("«Включить как есть»: narrow_step_skipped before the create, with the step's filters and entry, and no second check", async () => {
    state.search = "city=tashkent&rooms_min=2&entry=return";
    create();
    await stepIn();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(eventsAtCreate).toEqual([["narrow_step_shown", "narrow_step_skipped"]]);
    const { filters, entry } = subscribed();
    expect(filters).toEqual(normalizeFilters({ ...defaultFilters("rent_long", "tashkent"), rooms_min: 2 }));
    expect(entry).toBe("return");
    expect(state.reads).toHaveLength(1);
    expect(impacts()).toEqual(["light", "medium"]);
  });

  it("a chip makes it «Включить радар», taking it back «Включить как есть» again; the subtitle keeps its number; a narrowed create sends no event", async () => {
    feedReference({
      cities: [TASHKENT, SAMARKAND],
      stats: [],
      reference: { radars_enabled: true, price_presets: { rent_long: [400, 600], rent_daily: [30], sale: [50_000] } },
    });
    state.live = { count: 45, flow: NOISY };
    create();
    await stepIn();
    expect(subtitle()).toBe("≈20 объявлений в день — много. Советуем указать бюджет и комнаты, но можно и без этого");
    expect(within(sheet()).getByRole("heading", { name: "Бюджет в месяц" })).toBeTruthy();

    fireEvent.click(within(sheet()).getByRole("button", { name: "до $600" }));
    expect(label()).toBe("Включить радар");
    fireEvent.click(within(sheet()).getByRole("button", { name: "до $600" }));
    expect(label()).toBe("Включить как есть");
    fireEvent.click(room("3"));
    expect(label()).toBe("Включить радар");
    fireEvent.click(room("Любые"));
    expect(label()).toBe("Включить как есть");

    fireEvent.click(within(sheet()).getByRole("button", { name: "до $600" }));
    fireEvent.click(room("2"));
    state.live = { count: 9, flow: { week: 7, days: 7, options: [] } };
    fireEvent.click(room("4+"));
    expect(subtitle()?.startsWith("≈20 ")).toBe(true);
    expect(label()).toBe("Включить радар");

    fireEvent.click(action("subscribe"));
    await settle();
    expect(subscribed().filters).toEqual(expect.objectContaining({ rooms_min: 2, rooms_max: null, price_min: null, price_max: 600 }));
    expect(eventsAtCreate).toEqual([["narrow_step_shown"]]);
    expect(state.reads).toHaveLength(1);
  });

  it.each([
    ["the header arrow", () => fireEvent.click(backArrow()!), ["open step=narrow", "close step"]],
    ["Telegram's Back (the layer closed)", () => act(() => layers.set("step", null)), ["open step=narrow"]],
  ] as const)("%s on a tapped step: the full sheet with its draft; the next tap creates at once, no check, no event", async (_name, leave, calls) => {
    state.search = "city=tashkent&rooms_min=2";
    create();
    await stepIn();
    fireEvent.click(room("3"));

    await leave();
    expect(screen.getByRole("dialog", { name: "Новый радар" })).toBeTruthy();
    expect(narrowBody()).toBeNull();
    expect(layers.calls).toEqual(calls);
    expect(label()).toBe("Включить радар");

    fireEvent.click(action("subscribe"));
    await settle();
    const { rooms_min, rooms_max } = pickRooms(normalizeFilters({ ...defaultFilters("rent_long", "tashkent"), rooms_min: 2 }), 3);
    expect(subscribed().filters).toEqual(expect.objectContaining({ rooms_min, rooms_max }));
    expect(state.reads).toHaveLength(1);
    expect(eventsAtCreate).toEqual([["narrow_step_shown"]]);
  });

  it("a sheet opened on the step: the step at once, narrow_step_shown once per mount, the subtitle once the live flow answers", () => {
    layers.set("step", "narrow");
    state.search = "city=tashkent&entry=feed&step=narrow";
    const view = render(cached(intl(<RadarCreateSheet presentation="layer" />), false));

    expect(screen.getByRole("dialog", { name: "Уточним радар" })).toBeTruthy();
    expect(names()).toEqual(["narrow_step_shown"]);
    expect(subtitle()).toBeNull();
    expect(label()).toBe("Включить как есть");
    expect(sheet().querySelector('[data-slot="matching-now"]')).toBeNull();

    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), true));
    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    expect(names()).toEqual(["narrow_step_shown"]);

    state.live = { count: 45, flow: NOISY };
    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    expect(subtitle()?.startsWith("≈20 ")).toBe(true);
  });

  it("a sheet opened on the step sends narrow_step_shown only once radars are known to be on: none before the reference data, none while they are off (DEC-51)", () => {
    layers.set("step", "narrow");
    state.search = "city=tashkent&entry=feed&step=narrow";
    feedReference({ cities: [TASHKENT], stats: [], reference: null });
    const view = render(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    // The server HTML of a direct load: the sheet renders, whether radars are on is not known yet.
    expect(screen.getByRole("dialog", { name: "Уточним радар" })).toBeTruthy();
    expect(names()).toEqual([]);

    act(() => feedReference({ cities: [TASHKENT], stats: [], reference: { radars_enabled: true } }));
    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    expect(names()).toEqual(["narrow_step_shown"]);
    cleanup();
    clearTracked();

    feedReference({ cities: [TASHKENT], stats: [], reference: null });
    const off = render(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    act(() => feedReference({ cities: [TASHKENT], stats: [], reference: { radars_enabled: false } }));
    off.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(names()).toEqual([]);
  });

  it("a sheet opened on the step: the arrow drops the parameter in place (Back still closes the sheet); then «Включить радар» creates without a check", async () => {
    layers.set("step", "narrow");
    state.search = "city=tashkent&entry=prompt&step=narrow";
    create();

    fireEvent.click(backArrow()!);
    expect(layers.calls).toEqual(["drop step"]);
    expect(state.back).not.toHaveBeenCalled();
    expect(screen.getByRole("dialog", { name: "Новый радар" })).toBeTruthy();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(subscribed().entry).toBe("prompt");
    expect(state.reads).toEqual([]);
    expect(eventsAtCreate).toEqual([["narrow_step_shown"]]);
  });

  it("a sheet opened on the step: «Включить как есть» sends narrow_step_skipped, then the create with its entry", async () => {
    layers.set("step", "narrow");
    state.search = "city=tashkent&rooms_min=2&entry=prompt&step=narrow";
    create();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(eventsAtCreate).toEqual([["narrow_step_shown", "narrow_step_skipped"]]);
    expect(subscribed().entry).toBe("prompt");
    expect(subscribed().filters).toEqual(normalizeFilters({ ...defaultFilters("rent_long", "tashkent"), rooms_min: 2 }));
    expect(state.reads).toEqual([]);
  });

  it.each([
    ["noisy", NOISY],
    ["quiet", QUIET],
  ] as const)("a %s answer after the user left the sheet does nothing: no step, no event, no create", async (_name, flow) => {
    let answer: (value: LiveFlow | null) => void = () => undefined;
    state.readFlow = () => new Promise((done) => (answer = done));
    create();

    fireEvent.click(action("subscribe"));
    state.address = "/ru";
    await act(async () => answer(flow));
    expect(layers.calls).toEqual([]);
    expect(names()).toEqual([]);
    expect(state.subscribe).not.toHaveBeenCalled();
    expect(impacts()).toEqual([]);
  });

  it("an answer after the address changed under the sheet (pick=city) leaves the button idle: no step, no create, and a new tap checks again", async () => {
    let answer: (value: LiveFlow | null) => void = () => undefined;
    state.readFlow = () => new Promise((done) => (answer = done));
    create();

    fireEvent.click(action("subscribe"));
    expect(action("subscribe").getAttribute("data-phase")).toBe("busy");
    state.address = "/ru/radars/new?city=tashkent&pick=city";
    await act(async () => answer(NOISY));
    state.address = "/ru/radars/new?city=tashkent";
    expect(layers.calls).toEqual([]);
    expect(state.subscribe).not.toHaveBeenCalled();
    expect(action("subscribe").getAttribute("data-phase")).toBe("idle");
    expect(action("subscribe").disabled).toBe(false);

    await stepIn(QUIET);
    expect(state.reads).toHaveLength(2);
    expect(state.subscribe).toHaveBeenCalledTimes(1);
  });

  it("a copy hidden while the check runs ignores its answer: no step, no create, no event", async () => {
    let answer: (value: LiveFlow | null) => void = () => undefined;
    state.readFlow = () => new Promise((done) => (answer = done));
    const view = render(cached(intl(<RadarCreateSheet presentation="layer" />), false));

    fireEvent.click(action("subscribe"));
    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), true));
    await act(async () => answer(NOISY));
    view.rerender(cached(intl(<RadarCreateSheet presentation="layer" />), false));
    expect(layers.calls).toEqual([]);
    expect(names()).toEqual([]);
    expect(state.subscribe).not.toHaveBeenCalled();
    expect(action("subscribe").getAttribute("data-phase")).toBe("idle");
  });

  it("a chip tapped while the check runs counts: a quiet answer creates with it (the lead's decision of 2026-12-10, not legacy's stale closure)", async () => {
    let answer: (value: LiveFlow | null) => void = () => undefined;
    state.readFlow = () => new Promise((done) => (answer = done));
    create();

    fireEvent.click(action("subscribe"));
    fireEvent.click(within(sheet().querySelector<HTMLElement>('[data-section="rooms"]')!).getByRole("button", { name: "2" }));
    await act(async () => answer(QUIET));
    await settle();
    expect(subscribed().filters.rooms_min).toBe(2);
  });

  it("a chip tapped while the check runs counts: a noisy answer opens an untouched step whose «Включить как есть» sends narrow_step_skipped", async () => {
    let answer: (value: LiveFlow | null) => void = () => undefined;
    state.readFlow = () => new Promise((done) => (answer = done));
    create();

    fireEvent.click(action("subscribe"));
    fireEvent.click(within(sheet().querySelector<HTMLElement>('[data-section="rooms"]')!).getByRole("button", { name: "2" }));
    await act(async () => answer(NOISY));
    expect(narrowBody()).not.toBeNull();
    expect(label()).toBe("Включить как есть");

    fireEvent.click(action("subscribe"));
    await settle();
    expect(eventsAtCreate).toEqual([["narrow_step_shown", "narrow_step_skipped"]]);
    expect(subscribed().filters.rooms_min).toBe(2);
  });

  it("the step scrolls the sheet's body to the top", async () => {
    create();
    const body = sheet().querySelector<HTMLElement>('[data-slot="bottom-sheet-body"]')!;
    Object.defineProperty(body, "scrollTop", { value: 240, writable: true, configurable: true });

    await stepIn(NOISY);
    expect(narrowBody()).not.toBeNull();
    expect(body.scrollTop).toBe(0);
  });

  it("without the reference data (radars not known to be on, DEC-51) a tap checks nothing and sends no event: it creates as before WP-65", async () => {
    feedReference({ cities: [TASHKENT], stats: [], reference: null });
    state.live = { count: 45, flow: NOISY };
    create();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(state.reads).toEqual([]);
    expect(layers.calls).toEqual([]);
    expect(names()).toEqual([]);
    expect(state.subscribe).toHaveBeenCalledTimes(1);
  });

  it("without the reference data a tap on a sheet opened on the step sends no narrow_step_skipped", async () => {
    feedReference({ cities: [TASHKENT], stats: [], reference: null });
    layers.set("step", "narrow");
    state.search = "city=tashkent&entry=feed&step=narrow";
    create();

    fireEvent.click(action("subscribe"));
    await settle();
    expect(names()).toEqual([]);
    expect(state.reads).toEqual([]);
    expect(state.subscribe).toHaveBeenCalledTimes(1);
  });

  it("the editor saves without a check", async () => {
    state.live = { count: 45, flow: NOISY };
    await edit();

    fireEvent.click(action("save"));
    await settle();
    expect(state.saveEdit).toHaveBeenCalledTimes(1);
    expect(state.reads).toEqual([]);
    expect(names()).toEqual([]);
  });
});

describe("RadarForms: the new radar's footer (WP-65, BR-APP-131)", () => {
  const flowLine = () => footer().querySelector('[data-slot="flow-line"]');
  const rate = (name: string) => action(name).querySelector('[data-slot="save-rate"]');
  const matching = () => footer().querySelector('[data-slot="matching-now"]');

  it("from one a day: no flow line, «≈N в день» under the label of the full-width button, the count line above it", () => {
    state.live = { count: 45, flow: { week: 140, days: 7, options: [] } };
    create();

    expect(flowLine()).toBeNull();
    expect(shownText(rate("subscribe"))).toBe("≈20 в день");
    expect(shownText(action("subscribe"))).toBe("Включить радар≈20 в день");
    expect(action("subscribe").className).toContain("w-full");
    expect(shownText(matching())).toBe("Сейчас подходит: 45");
    expect(matching()!.compareDocumentPosition(action("subscribe")) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it("rounds the rate: 45 over 7 days reads ≈6", () => {
    state.live = { count: 45, flow: { week: 45, days: 7, options: [] } };
    create();

    expect(shownText(rate("subscribe"))).toBe("≈6 в день");
  });

  it.each([
    ["below one a day", { week: 3, days: 7, options: [] }],
    ["none so far", { week: 0, days: 7, options: [] }],
    ["no flow", null],
  ] as const)("%s: the flow line as before and no rate on the button", (_name, flow) => {
    state.live = { count: 2, flow };
    create();

    expect(flowLine()).not.toBeNull();
    expect(rate("subscribe")).toBeNull();
    expect(action("subscribe").textContent).toBe("Включить радар");
  });

  it("the editor keeps its flow line and a one-line «Сохранить»", async () => {
    state.live = { count: 45, flow: { week: 140, days: 7, options: [] } };
    await edit();

    expect(flowLine()).not.toBeNull();
    expect(footer().querySelector('[data-slot="save-rate"]')).toBeNull();
    expect(action("save").textContent).toBe("Сохранить");
  });
});
