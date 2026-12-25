import { fakeTelegram, syntheticInitData, type FakeTelegram } from "@homi/testing";
import { act, cleanup, render, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { GateUser } from "@/features/gates/resolveGate";
import { parseLaunch } from "@/lib/deeplinks/parse";
import { routes } from "@/lib/navigation/routes";
import { EMPTY_REFERENCE } from "@/lib/reference/empty";
import type { City } from "@/lib/reference/types";

import { cityOf } from "../helpers/reference";

const RADAR_ID = "01JD0000000000000000000001";
const FILTERS = { city: "tashkent", rooms_min: 2 };
const state = vi.hoisted(() => ({
  status: "ready",
  me: null as GateUser | null,
  push: vi.fn(),
  replace: vi.fn((href: string) => window.history.replaceState(null, "", href)),
}));

vi.mock("@/lib/session/SessionProvider", () => ({ useSession: () => ({ status: state.status, me: state.me }) }));
vi.mock("@/lib/navigation/nav", () => ({ nav: { push: state.push, replace: state.replace } }));
vi.mock("next-intl", () => ({ useLocale: () => "ru" }));
vi.mock("next/navigation", () => ({
  usePathname: () => window.location.pathname,
  useSearchParams: () => new URLSearchParams(window.location.search),
}));

const fetchMock = vi.fn<typeof fetch>();
let telegram: FakeTelegram;

beforeEach(() => {
  vi.stubGlobal("fetch", fetchMock);
});

afterEach(() => {
  cleanup();
  telegram?.uninstall();
  fetchMock.mockReset();
  state.status = "ready";
  state.me = null;
  state.push.mockClear();
  state.replace.mockClear();
  window.history.replaceState(null, "", routes.feed());
  window.sessionStorage.clear();
});

async function mount({
  address = routes.feed({ radar: RADAR_ID }),
  startParam,
  radarsEnabled = true,
  gateOpen = true,
  cities = [],
  ownerEnabled = false,
}: { address?: string; startParam?: string; radarsEnabled?: boolean | null; gateOpen?: boolean; cities?: City[]; ownerEnabled?: boolean } = {}) {
  window.history.replaceState(null, "", address);
  telegram = fakeTelegram({ initData: syntheticInitData({}, { startParam }) });
  vi.resetModules();
  const launch = await import("@/lib/deeplinks/launch");
  const { gateState } = await import("@/features/gates/gateState");
  const { setReference } = await import("@/lib/reference/useReference");
  const feedReference = (enabled: boolean | null) => setReference({
    reference: enabled === null ? { loaded: false, data: EMPTY_REFERENCE } : { loaded: true, data: { ...EMPTY_REFERENCE, radars_enabled: enabled, owner_enabled: ownerEnabled, cities } },
    cities: { loaded: false, data: [] },
  });
  if (radarsEnabled !== null) {
    feedReference(radarsEnabled);
  }
  launch.setLaunchGate(() => gateOpen);
  const { LaunchRedirector } = await import("@/features/shell/LaunchRedirector");
  const view = render(<LaunchRedirector />);
  return {
    feedReference,
    gateState,
    openGate: () => act(() => { launch.setLaunchGate(() => true); }),
    rerender: () => view.rerender(<LaunchRedirector />),
  };
}

function radarList(...ids: string[]): Response {
  return Response.json({ success: true, data: ids.map((id) => ({ id, filters: FILTERS })) });
}

describe("radar launch links (WP-57, DEC-61)", () => {
  it("reads a radar ULID from the query even when a listing is also present", () => {
    expect(parseLaunch("", `?radar=${RADAR_ID}`).radarId).toBe(RADAR_ID);
    expect(parseLaunch("", `?radar=${RADAR_ID}&listing=7`)).toMatchObject({ radarId: RADAR_ID, listingNumber: 7, entry: "link" });
  });

  it.each(["not-a-ulid", RADAR_ID.replace("J", "I"), `8${RADAR_ID.slice(1)}`])("ignores the invalid radar id %s", (id) => {
    expect(parseLaunch("", `?radar=${id}`).radarId).toBeNull();
  });

  it.each([undefined, "l_42-web"])("opens the listing before any radar lookup (start_param: %s)", async (startParam) => {
    const { rerender } = await mount({ address: routes.feed({ radar: RADAR_ID, listing: 7 }), startParam });
    rerender();

    expect(fetchMock).not.toHaveBeenCalled();
    expect(state.replace.mock.calls).toEqual([[routes.feed()]]);
    expect(state.push.mock.calls).toEqual([[routes.listing(startParam === undefined ? 7 : 42)]]);
  });

  it("keeps the radar through the gates and replaces the address once after session and reference are ready", async () => {
    fetchMock.mockResolvedValue(radarList(RADAR_ID));
    state.status = "booting";
    const { feedReference, openGate, rerender } = await mount({
      address: routes.feed({ radar: RADAR_ID.toLowerCase() }),
      gateOpen: false,
      radarsEnabled: null,
    });

    expect(fetchMock).not.toHaveBeenCalled();
    state.status = "ready";
    rerender();
    expect(fetchMock).not.toHaveBeenCalled();

    // The city picker can return to a feed address with the original launch query removed.
    window.history.replaceState(null, "", routes.feed({ city: "samarkand" }));
    openGate();
    expect(fetchMock).not.toHaveBeenCalled();
    act(() => feedReference(true));

    await waitFor(() => expect(state.replace.mock.calls).toEqual([[routes.feed(FILTERS)]]));
    rerender();
    openGate();
    expect(fetchMock).toHaveBeenCalledExactlyOnceWith("/bff/radars", expect.anything());
    expect(state.replace).toHaveBeenCalledTimes(1);
    expect(state.push).not.toHaveBeenCalled();
  });

  it("uses a single replace to remove the launch query and open the radar feed", async () => {
    fetchMock.mockResolvedValue(radarList(RADAR_ID));
    await mount();

    await waitFor(() => expect(state.replace.mock.calls).toEqual([[routes.feed(FILTERS)]]));
    expect(state.push).not.toHaveBeenCalled();
  });

  it("waits for the first-launch city choice even when the session, reference and launch gate are ready", async () => {
    state.me = { locale: "ru", locale_chosen: true, city_chosen: false };
    fetchMock.mockResolvedValue(radarList(RADAR_ID));
    const { gateState, openGate } = await mount({ cities: [cityOf(), cityOf({ code: "samarkand" })] });

    expect(fetchMock).not.toHaveBeenCalled();
    expect(state.replace).not.toHaveBeenCalled();
    expect(state.push).not.toHaveBeenCalled();

    gateState.cityPicked = true;
    openGate();

    await waitFor(() => expect(state.replace.mock.calls).toEqual([[routes.feed(FILTERS)]]));
    expect(fetchMock).toHaveBeenCalledExactlyOnceWith("/bff/radars", expect.anything());
    expect(state.push).not.toHaveBeenCalled();
  });

  it.each([
    { outcome: "a miss", respond: () => Promise.resolve(radarList()) },
    { outcome: "an error", respond: () => Promise.reject(new TypeError("offline")) },
  ])("opens the news target after $outcome", async ({ respond }) => {
    fetchMock.mockImplementation(respond);
    const { rerender } = await mount({ address: routes.feed({ radar: RADAR_ID, news: "pets" }) });

    await waitFor(() => expect(state.replace.mock.calls).toEqual([[routes.feed()]]));
    rerender();

    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(state.push.mock.calls).toEqual([[routes.filters({ focus: "pets" })]]);
  });

  it("opens the owner target after a miss", async () => {
    fetchMock.mockResolvedValue(radarList());
    const { rerender } = await mount({ address: routes.feed({ radar: RADAR_ID, owner: "new" }), ownerEnabled: true });

    await waitFor(() => expect(state.replace.mock.calls).toEqual([[routes.feed()]]));
    rerender();

    expect(state.push.mock.calls).toEqual([[routes.ownerNew()]]);
  });

  it("opens the radar feed when a hit also has a news target", async () => {
    fetchMock.mockResolvedValue(radarList(RADAR_ID));
    const { rerender } = await mount({ address: routes.feed({ radar: RADAR_ID, news: "pets" }) });

    await waitFor(() => expect(state.replace.mock.calls).toEqual([[routes.feed(FILTERS)]]));
    rerender();

    expect(state.push).not.toHaveBeenCalled();
  });

  it.each([
    { outcome: "a miss", respond: () => Promise.resolve(radarList("01JD0000000000000000000002")) },
    { outcome: "an error", respond: () => Promise.reject(new TypeError("offline")) },
    { outcome: "an unsuccessful response", respond: () => Promise.resolve(Response.json({ success: false }, { status: 503 })) },
  ])("only strips the launch key on $outcome", async ({ respond }) => {
    fetchMock.mockImplementation(respond);
    await mount({ address: routes.feed({ radar: RADAR_ID, city: "samarkand", owner: "owners" }) });

    await waitFor(() => expect(state.replace.mock.calls).toEqual([[routes.feed({ city: "samarkand", owner: "owners" })]]));
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(state.push).not.toHaveBeenCalled();
  });

  it("strips the key without a lookup when radars are disabled", async () => {
    await mount({ radarsEnabled: false });

    expect(fetchMock).not.toHaveBeenCalled();
    expect(state.replace.mock.calls).toEqual([[routes.feed()]]);
  });

  it("strips the key without a lookup once a failed reference read settles", async () => {
    const { feedReference } = await mount({ radarsEnabled: null });
    expect(state.replace).not.toHaveBeenCalled();
    act(() => feedReference(null));

    expect(fetchMock).not.toHaveBeenCalled();
    expect(state.replace.mock.calls).toEqual([[routes.feed()]]);
  });
});
