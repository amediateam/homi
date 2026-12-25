import { fakeTelegram, type FakeTelegram } from "@homi/testing";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { Activity } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { resetEngineForTests } from "@/features/map/engine";
import { loadLeaflet } from "@/features/map/leaflet/library";
import { resetBasemapForTests } from "@/features/map/useBasemap";
import { PLACE_ZOOM, PlacePicker } from "@/features/owner/place/PlacePicker";
import type { GeoPoint, PickEngine, PickInstance, UserPosition } from "@/features/owner/place/usePickerMap";

import { withIntl } from "../settings/harness";

const loaders = vi.hoisted(() => ({
  gl: vi.fn<() => Promise<PickEngine>>(),
  leaflet: vi.fn<() => Promise<PickEngine>>(),
}));
vi.mock("@/features/owner/place/pickGL", () => ({ loadPickEngine: loaders.gl }));
vi.mock("@/features/owner/place/pickLeaflet", () => ({ loadPickEngine: loaders.leaflet }));
vi.mock("@/lib/deeplinks/launch", () => ({ launchMapOptions: () => ({ override: "gl", debug: false }) }));
vi.mock("@/lib/errors/report", () => ({ reportError: vi.fn() }));
vi.mock("@/features/owner/place/usePlaceLabel", () => ({ usePlaceLabel: () => ({ kind: "place", text: "Юнусабад · Ташкент" }) }));
vi.mock("@/features/map/useLocate", () => ({ useLocate: () => ({ available: true, busy: false, me, locate: vi.fn() }) }));

let fake: FakeTelegram | null = null;
let me: UserPosition | null;
const START = { lat: 41.3111, lon: 69.2797, zoom: 13 };
const button = (action: string) => document.querySelector<HTMLButtonElement>(`[data-action="${action}"]`)!;
const imported = () => act(() => vi.dynamicImportSettled());

function engine(start: GeoPoint) {
  const instance = {
    center: vi.fn(() => start),
    zoom: vi.fn(() => START.zoom),
    flyTo: vi.fn<PickInstance["flyTo"]>(),
    showUser: vi.fn<PickInstance["showUser"]>(),
    remove: vi.fn(),
  } satisfies PickInstance;
  const create = vi.fn<PickEngine["create"]>().mockReturnValue(instance);
  // The flight arrives inside the call, as it does under reduced motion.
  instance.flyTo.mockImplementation(({ lat, lon }: GeoPoint) => {
    instance.center.mockReturnValue({ lat, lon });
    create.mock.lastCall?.[1].onMoveEnd({ lat, lon });
  });
  return { instance, create };
}

let gl: ReturnType<typeof engine>;
let leaflet: ReturnType<typeof engine>;

function mount() {
  const onDone = vi.fn();
  const picker = (mode: "visible" | "hidden" = "visible") =>
    withIntl(
      <Activity mode={mode}>
        <PlacePicker start={START} first={false} onDone={onDone} onManual={vi.fn()} onCancel={vi.fn()} onSwipe={vi.fn()} />
      </Activity>,
    );
  const { rerender } = render(picker());
  return { onDone, update: (mode?: "visible" | "hidden") => rerender(picker(mode)) };
}

beforeEach(() => {
  resetEngineForTests();
  resetBasemapForTests();
  localStorage.clear();
  const context = { getExtension: () => null };
  vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(context as unknown as WebGL2RenderingContext);
  gl = engine({ lat: 41.311081234, lon: 69.240562678 });
  leaflet = engine({ lat: START.lat, lon: START.lon });
  loaders.gl.mockReset().mockResolvedValue(gl);
  loaders.leaflet.mockReset().mockResolvedValue(leaflet);
  me = null;
  fake = fakeTelegram({ version: "8.0" });
});

afterEach(() => {
  cleanup();
  fake?.uninstall();
  fake = null;
  delete document.documentElement.dataset.scheme;
});

describe("PlacePicker (WP-81, SCR-051)", () => {
  it("shows the pin, the label, «Найти меня», the panel; «Готово» saves the centre at 5 decimals", async () => {
    const { onDone } = mount();
    await imported();

    expect(document.querySelector("[data-pin]")).toBeTruthy();
    expect(document.querySelector("[data-picker-label]")?.textContent).toBe("Юнусабад · Ташкент");
    expect(button("locate")).toBeTruthy();
    fireEvent.click(button("pick-done"));
    expect(onDone).toHaveBeenCalledWith({ lat: 41.31108, lon: 69.24056 }, false);
  });

  it("«Готово» is disabled until the map is there; both engines failing shows own.pickFailed", async () => {
    const pending = Promise.withResolvers<PickEngine>();
    loaders.leaflet.mockReturnValue(pending.promise);
    const { onDone } = mount();
    await imported();
    expect(button("pick-done").disabled).toBe(false);

    act(() => gl.create.mock.calls[0][2]("webgl"));
    expect(button("pick-done").disabled).toBe(true);
    fireEvent.click(button("pick-done"));
    expect(onDone).not.toHaveBeenCalled();

    await act(async () => pending.resolve(leaflet));
    await imported();
    expect(button("pick-done").disabled).toBe(false);

    act(() => leaflet.create.mock.calls[0][2]("chunk"));
    const alert = document.querySelector("[data-picker-failed]");
    expect(alert?.textContent).toContain("Не получилось определить");
    expect(alert?.getAttribute("role")).toBe("alert");
    expect(document.querySelector("[data-pin]")).toBeNull();
    expect(alert?.classList.contains("bg-bg")).toBe(true);
    expect(button("pick-done").disabled).toBe(true);
  });

  it.each([false, true])("retries Leaflet on the same host after setView throws (remove throws: %s)", async (removeThrows) => {
    const realPicker = await vi.importActual<typeof import("@/features/owner/place/pickLeaflet")>("@/features/owner/place/pickLeaflet");
    loaders.leaflet.mockImplementation(realPicker.loadPickEngine);
    const { L } = await loadLeaflet();
    const create = vi.spyOn(L, "map");
    vi.spyOn(L.Map.prototype, "setView").mockImplementationOnce(() => {
      throw new Error("initial view failed");
    });
    const removeMap = L.Map.prototype.remove;
    const remove = vi.spyOn(L.Map.prototype, "remove");
    if (removeThrows) {
      remove.mockImplementationOnce(function (this: typeof L.Map.prototype) {
        removeMap.call(this);
        throw new Error("remove failed");
      });
    }

    mount();
    await imported();
    act(() => gl.create.mock.calls[0][2]("webgl"));
    await imported();

    const host = document.querySelector("[data-map]");
    expect(host).not.toBeNull();
    expect(document.querySelector("[data-picker-failed]")).not.toBeNull();
    expect(remove).toHaveBeenCalledOnce();
    expect(host?.querySelector(".leaflet-map-pane")).toBeNull();

    await act(async () => {
      document.documentElement.dataset.scheme = "dark";
    });
    await imported();

    expect(create).toHaveBeenCalledTimes(2);
    expect(create.mock.calls[0][0]).toBe(host);
    expect(create.mock.calls[1][0]).toBe(host);
    expect(document.querySelector("[data-picker-failed]")).toBeNull();
    expect(host?.querySelector(".leaflet-map-pane")).not.toBeNull();
    expect(button("pick-done").disabled).toBe(false);
  });

  it("saves the replacement's start without located after Locate was applied to GL", async () => {
    const { onDone, update } = mount();
    await imported();
    me = { lat: 41.34, lon: 69.32, accuracy: 20 };
    update();
    expect(gl.instance.flyTo).toHaveBeenCalledExactlyOnceWith(me, PLACE_ZOOM);
    fireEvent.click(button("pick-done"));
    expect(onDone).toHaveBeenLastCalledWith({ lat: me.lat, lon: me.lon }, true);

    act(() => gl.create.mock.calls[0][2]("webgl"));
    await imported();
    expect(leaflet.instance.showUser).not.toHaveBeenCalled();
    expect(leaflet.instance.flyTo).not.toHaveBeenCalled();
    fireEvent.click(button("pick-done"));
    expect(onDone).toHaveBeenNthCalledWith(2, { lat: START.lat, lon: START.lon }, false);
  });

  it("accepts a new Locate result after an Activity reveal without replaying the previous result", async () => {
    const { onDone, update } = mount();
    await imported();
    me = { lat: 41.34, lon: 69.32, accuracy: 20 };
    update();
    expect(gl.instance.flyTo).toHaveBeenCalledOnce();
    const moved = { lat: 41.37, lon: 69.28 };
    gl.instance.center.mockReturnValue(moved);

    update("hidden");
    expect(gl.instance.remove).toHaveBeenCalledOnce();
    const reopened = engine(moved);
    loaders.gl.mockResolvedValue(reopened);
    update("visible");
    await imported();
    // Hidden, the picker keeps nothing: it opens at its start again.
    expect(reopened.create).toHaveBeenCalledExactlyOnceWith(expect.any(HTMLElement), expect.objectContaining({ start: START }), expect.any(Function));
    expect(reopened.instance.flyTo).not.toHaveBeenCalled();
    fireEvent.click(button("pick-done"));
    expect(onDone).toHaveBeenLastCalledWith(moved, false);

    me = { ...me };
    update();
    expect(reopened.instance.flyTo).toHaveBeenCalledExactlyOnceWith(me, PLACE_ZOOM);
  });

  it("«Готово» waits while the map flies to the found position, then saves it as located", async () => {
    gl.instance.flyTo.mockImplementation(() => undefined);
    const { onDone, update } = mount();
    await imported();
    me = { lat: 41.34, lon: 69.32, accuracy: 20 };
    update();

    expect(button("pick-done").disabled).toBe(true);
    fireEvent.click(button("pick-done"));
    expect(onDone).not.toHaveBeenCalled();

    const arrived = { lat: me.lat, lon: me.lon };
    gl.instance.center.mockReturnValue(arrived);
    act(() => gl.create.mock.calls[0][1].onMoveEnd(arrived));
    fireEvent.click(button("pick-done"));
    expect(onDone).toHaveBeenCalledExactlyOnceWith(arrived, true);
  });

  it("retries a failed Leaflet map when the document scheme changes", async () => {
    loaders.leaflet.mockRejectedValueOnce(new Error("chunk"));
    mount();
    await imported();
    act(() => gl.create.mock.calls[0][2]("webgl"));
    await imported();
    expect(document.querySelector("[data-picker-failed]")).not.toBeNull();
    expect(button("pick-done").disabled).toBe(true);

    await act(async () => {
      document.documentElement.dataset.scheme = "dark";
    });
    await imported();

    expect(leaflet.create).toHaveBeenCalledExactlyOnceWith(expect.any(HTMLElement), expect.objectContaining({ scheme: "dark" }), expect.any(Function));
    expect(document.querySelector("[data-picker-failed]")).toBeNull();
    expect(button("pick-done").disabled).toBe(false);
  });

  it.each(["one position", "a newer position", "a newer outside position"] as const)(
    "handles %s arriving during GL replacement before enabling «Готово»",
    async (scenario) => {
      const pending = Promise.withResolvers<PickEngine>();
      loaders.leaflet.mockReturnValue(pending.promise);
      const flyTo = leaflet.instance.flyTo.getMockImplementation()!;
      leaflet.instance.flyTo.mockImplementation((point, zoom) => {
        expect(button("pick-done").disabled).toBe(true);
        flyTo(point, zoom);
      });
      const { onDone, update } = mount();
      await imported();
      act(() => gl.create.mock.calls[0][2]("webgl"));
      await imported();
      expect(loaders.leaflet).toHaveBeenCalledOnce();

      me = { lat: 41.34, lon: 69.32, accuracy: 20 };
      update();
      if (scenario === "a newer position") {
        me = { lat: 41.37, lon: 69.28, accuracy: 30 };
        update();
      } else if (scenario === "a newer outside position") {
        me = { lat: 55.75, lon: 37.62, accuracy: 30 };
        update();
        expect(document.querySelector('[data-picker-note="pickFarMe"]')).not.toBeNull();
        expect(fake!.calls.some((call) => call.member === "HapticFeedback.notificationOccurred" && call.args[0] === "warning")).toBe(true);
      }
      expect(gl.instance.showUser).not.toHaveBeenCalled();
      expect(gl.instance.flyTo).not.toHaveBeenCalled();
      expect(button("pick-done").disabled).toBe(true);
      fireEvent.click(button("pick-done"));
      expect(onDone).not.toHaveBeenCalled();

      await act(async () => pending.resolve(leaflet));
      expect(button("pick-done").disabled).toBe(false);
      update();
      fireEvent.click(button("pick-done"));
      if (scenario === "a newer outside position") {
        expect(leaflet.instance.showUser).not.toHaveBeenCalled();
        expect(leaflet.instance.flyTo).not.toHaveBeenCalled();
        expect(onDone).toHaveBeenCalledExactlyOnceWith({ lat: START.lat, lon: START.lon }, false);
      } else {
        expect(leaflet.instance.showUser).toHaveBeenCalledExactlyOnceWith(me);
        expect(leaflet.instance.flyTo).toHaveBeenCalledExactlyOnceWith(me, PLACE_ZOOM);
        expect(onDone).toHaveBeenCalledExactlyOnceWith({ lat: me.lat, lon: me.lon }, true);
      }
    },
  );

  it("a centre outside Uzbekistan refuses with own.pickOutside and the warning haptic", async () => {
    gl.instance.center.mockReturnValue({ lat: 55.75, lon: 37.62 });
    const { onDone } = mount();
    await imported();
    act(() => fireEvent.click(button("pick-done")));

    expect(onDone).not.toHaveBeenCalled();
    expect(document.querySelector("[data-picker-note]")?.getAttribute("data-picker-note")).toBe("pickOutside");
    expect(fake!.calls.some((call) => call.member === "HapticFeedback.notificationOccurred" && call.args[0] === "warning")).toBe(true);
  });

  it("step «where» offers «Указать вручную»; from the questionnaire «Отмена»", () => {
    const onManual = vi.fn();
    const { unmount } = render(withIntl(<PlacePicker start={START} first onDone={vi.fn()} onManual={onManual} onCancel={vi.fn()} onSwipe={vi.fn()} />));
    fireEvent.click(button("pick-manual"));
    expect(onManual).toHaveBeenCalledTimes(1);
    unmount();

    const onCancel = vi.fn();
    render(withIntl(<PlacePicker start={START} first={false} onDone={vi.fn()} onManual={vi.fn()} onCancel={onCancel} onSwipe={vi.fn()} />));
    fireEvent.click(button("pick-cancel"));
    expect(onCancel).toHaveBeenCalledTimes(1);
  });

  it("is a dialog named «Где квартира?» that takes the focus, covers the shell and gives the focus back", async () => {
    const below = (picker: boolean) =>
      withIntl(
        <div data-shell="">
          <button type="button" data-map-button="" />
          {picker ? <PlacePicker start={START} first={false} onDone={vi.fn()} onManual={vi.fn()} onCancel={vi.fn()} onSwipe={vi.fn()} /> : null}
        </div>,
      );
    const { rerender } = render(below(false));
    const opener = document.querySelector<HTMLButtonElement>("[data-map-button]")!;
    const shell = document.querySelector("[data-shell]")!;
    opener.focus();

    rerender(below(true));
    await act(async () => {});
    const dialog = screen.getByRole("dialog", { name: "Где квартира?" });
    expect(dialog.hasAttribute("data-owner-picker")).toBe(true);
    expect(dialog.getAttribute("aria-modal")).toBe("true");
    expect(document.activeElement).toBe(dialog);
    expect(shell.hasAttribute("inert")).toBe(true);

    rerender(below(false));
    await act(async () => {});
    expect(shell.hasAttribute("inert")).toBe(false);
    expect(document.activeElement).toBe(opener);
  });

  it("Escape is the picker's Back, once for a held key", () => {
    const onSwipe = vi.fn();
    render(withIntl(<PlacePicker start={START} first onDone={vi.fn()} onManual={vi.fn()} onCancel={vi.fn()} onSwipe={onSwipe} />));

    fireEvent.keyDown(button("pick-done"), { key: "Escape" });
    fireEvent.keyDown(button("pick-done"), { key: "Escape", repeat: true });

    expect(onSwipe).toHaveBeenCalledTimes(1);
  });

  it("is portalled into the body, marked for the edge-only swipe", () => {
    render(withIntl(<PlacePicker start={START} first={false} onDone={vi.fn()} onManual={vi.fn()} onCancel={vi.fn()} onSwipe={vi.fn()} />));

    const picker = document.querySelector("[data-owner-picker]");
    expect(picker?.parentElement).toBe(document.body);
    expect(picker?.hasAttribute("data-edge-swipe")).toBe(true);
  });
});
