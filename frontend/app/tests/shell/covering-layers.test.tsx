import { fakeTelegram, type FakeTelegram } from "@homi/testing";
import { act, cleanup, render } from "@testing-library/react";
import { Activity, type ReactNode, useRef } from "react";
import { createPortal } from "react-dom";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/lib/navigation/useBack", () => ({ useBack: () => ({ canGoBack: true, back: vi.fn() }) }));

import { RouteOverlay, type RouteOverlayProps } from "@/features/shell/RouteOverlay";
import { SubPage } from "@/features/shell/SubPage";
import { useCoveringLayer, useLayerFocus } from "@/features/shell/useCoveringLayer";

import { withIntl } from "../settings/harness";

/**
 * What a full-screen layer does to the page below it (KI-41): everything beside the top layer's path up to the shell
 * is `inert`, and the focus goes into the layer and back. jsdom sets the attribute but does not enforce it, so a case
 * about the focus also checks that the element was usable at the moment it was focused; what a browser makes of it is
 * `e2e/layer-focus.spec.ts`.
 */

/** The shell of `AppShell` in small: the chrome beside the page, the page's own layer in `<main>`, the overlay slot last. */
function Shell({ inPage, slot, nudge = false }: { inPage?: ReactNode; slot?: ReactNode; nudge?: boolean }) {
  return withIntl(
    <>
      <div data-shell="">
        <header data-part="topbar" />
        <main data-part="main">
          <div data-part="page">
            <button type="button" data-opener="" />
          </div>
          {inPage}
        </main>
        <nav data-part="tabbar" />
        {nudge ? <aside data-part="nudge" /> : null}
        {slot}
      </div>
      <div data-part="toast" />
    </>,
  );
}

/** A layer that takes the focus as the listing and the owner form do: the root is the content of its `RouteOverlay`. */
function FocusLayer({ name, children, ...props }: RouteOverlayProps & { name: string }) {
  const root = useRef<HTMLDivElement>(null);
  useLayerFocus(root);
  return (
    <RouteOverlay {...props}>
      <div ref={root} tabIndex={-1} data-root={name}>
        <div data-part={name} />
        {children}
      </div>
    </RouteOverlay>
  );
}

/** The fullscreen map: its content holds the focus rule, so that effect runs before the one of its own `RouteOverlay`. */
function MapLayer({ name }: { name: string }) {
  return (
    <RouteOverlay scrolls={false}>
      <MapContent name={name} />
    </RouteOverlay>
  );
}

function MapContent({ name }: { name: string }) {
  const root = useRef<HTMLDivElement>(null);
  useLayerFocus(root);
  return <div ref={root} tabIndex={-1} data-root={name} data-part={name} />;
}

/** A layer portalled to `<body>`, as the photo viewer and the place picker are. */
function PortalLayer({ name }: { name: string }) {
  const root = useRef<HTMLDivElement>(null);
  useCoveringLayer(root);
  useLayerFocus(root);
  return createPortal(<div ref={root} tabIndex={-1} data-root={name} data-part={name} />, document.body);
}

const shellInert = () => document.querySelector("[data-shell]")!.hasAttribute("inert");

/** The marks are set in a microtask after the commit, those of a part that streamed in by an observer. */
const settle = () => act(async () => {});

async function show(ui: ReactNode) {
  const view = render(ui);
  await settle();
  return {
    update: async (next: ReactNode) => {
      view.rerender(next);
      await settle();
    },
  };
}

/** The named parts that are inert now, in document order. */
const inert = () => [...document.querySelectorAll("[data-part][inert]")].map((element) => element.getAttribute("data-part"));
const part = (name: string) => document.querySelector<HTMLElement>(`[data-part="${name}"]`)!;
const root = (name: string) => document.querySelector<HTMLElement>(`[data-root="${name}"]`)!;
const opener = () => document.querySelector<HTMLButtonElement>("[data-opener]")!;

/** Records, for each later focus of `element`, whether it lay in an inert part then: a browser would refuse it. */
function watchFocus(element: HTMLElement): boolean[] {
  const refused: boolean[] = [];
  const focus = element.focus.bind(element);
  element.focus = (options) => {
    refused.push(element.closest("[inert]") !== null);
    focus(options);
  };
  return refused;
}

let fake: FakeTelegram | null = null;

beforeEach(() => {
  fake = fakeTelegram({ version: "8.0" });
});

afterEach(() => {
  cleanup();
  fake?.uninstall();
  fake = null;
});

describe("what lies below a full-screen layer (KI-41)", () => {
  it("a layer in the overlay slot: the chrome and the page are inert, the toast host outside the shell is not, until it closes", async () => {
    const view = await show(<Shell slot={<RouteOverlay />} />);
    expect(inert()).toEqual(["topbar", "main", "tabbar"]);

    await view.update(<Shell />);
    expect(inert()).toEqual([]);
  });

  it("a sub-page, which lies inside <main>: the page beside it is inert, <main> itself is not", async () => {
    const view = await show(<Shell inPage={<SubPage title="Тема" />} />);
    expect(inert()).toEqual(["topbar", "page", "tabbar"]);

    await view.update(<Shell />);
    expect(inert()).toEqual([]);
  });

  it("a layer hidden with its cached route lets go, and covers again when it is shown", async () => {
    const layer = (mode: "visible" | "hidden") => (
      <Shell
        slot={
          <Activity mode={mode}>
            <RouteOverlay />
          </Activity>
        }
      />
    );
    const view = await show(layer("visible"));

    await view.update(layer("hidden"));
    expect(inert()).toEqual([]);

    await view.update(layer("visible"));
    expect(inert()).toEqual(["topbar", "main", "tabbar"]);
  });

  it("the page takes taps again as soon as the leave plays, and is covered again when the leave is cancelled", async () => {
    const view = await show(<Shell slot={<RouteOverlay />} />);

    await view.update(<Shell slot={<RouteOverlay leaving />} />);
    expect(inert()).toEqual([]);

    await view.update(<Shell slot={<RouteOverlay />} />);
    expect(inert()).toEqual(["topbar", "main", "tabbar"]);
  });

  it("an inert set by another owner stays when the layer closes", async () => {
    const view = await show(<Shell />);
    part("tabbar").setAttribute("inert", "");

    await view.update(<Shell slot={<RouteOverlay />} />);
    await view.update(<Shell />);

    expect(inert()).toEqual(["tabbar"]);
  });

  it("a part that shows under the open layer later is inert too", async () => {
    const view = await show(<Shell slot={<RouteOverlay />} />);

    await view.update(<Shell nudge slot={<RouteOverlay />} />);
    expect(inert()).toEqual(["topbar", "main", "tabbar", "nudge"]);

    await view.update(<Shell nudge />);
    expect(inert()).toEqual([]);
  });

  it("a layer without a shell around it (the gallery) marks nothing", async () => {
    await show(
      withIntl(
        <>
          <div data-part="gallery" />
          <RouteOverlay />
        </>,
      ),
    );
    expect(inert()).toEqual([]);
  });
});

describe("one layer over another (KI-41)", () => {
  it("two layers mounted in one commit (a child address loaded directly): the inner one covers the outer, and closing it frees the outer alone", async () => {
    const layers = (inner: boolean) => <Shell slot={<FocusLayer name="listing">{inner ? <FocusLayer name="location" /> : null}</FocusLayer>} />;
    const view = await show(layers(true));
    expect(inert()).toEqual(["topbar", "main", "tabbar", "listing"]);

    await view.update(layers(false));
    expect(inert()).toEqual(["topbar", "main", "tabbar"]);
  });

  it("a listing over a sub-page: the sub-page is covered with its page, and is on top again after the listing", async () => {
    const page = <SubPage title="Мои объявления" />;
    const view = await show(<Shell inPage={page} slot={<RouteOverlay />} />);
    expect(inert()).toEqual(["topbar", "main", "tabbar"]);

    await view.update(<Shell inPage={page} />);
    expect(inert()).toEqual(["topbar", "page", "tabbar"]);
  });

  it("of two layers side by side the higher z-index is on top, whatever their order in the document", async () => {
    await show(
      <Shell
        inPage={
          <RouteOverlay style={{ zIndex: 46 }}>
            <div data-part="form" />
          </RouteOverlay>
        }
        slot={<RouteOverlay data-part="listing" style={{ zIndex: 45 }} />}
      />,
    );
    expect(inert()).toEqual(["topbar", "page", "tabbar", "listing"]);
  });
});

describe("a layer portalled out of the shell (KI-41)", () => {
  it("covers the whole shell and nothing beside it: the toast and a sheet portalled to body stay usable", async () => {
    const sheet = document.body.appendChild(document.createElement("div"));
    sheet.dataset.part = "sheet";
    const view = await show(<Shell slot={<PortalLayer name="viewer" />} />);
    expect(shellInert()).toBe(true);
    expect(inert()).toEqual([]);

    await view.update(<Shell />);
    expect(shellInert()).toBe(false);
    sheet.remove();
  });

  it("over a layer of the shell: closing it leaves what that layer covers, and only that", async () => {
    const layers = (viewer: boolean) => <Shell slot={<FocusLayer name="listing">{viewer ? <PortalLayer name="viewer" /> : null}</FocusLayer>} />;
    const view = await show(layers(true));
    expect(shellInert()).toBe(true);

    await view.update(layers(false));
    expect(shellInert()).toBe(false);
    expect(inert()).toEqual(["topbar", "main", "tabbar"]);
  });

  it("an inert the shell had from another owner stays when the layer closes", async () => {
    const view = await show(<Shell />);
    document.querySelector("[data-shell]")!.setAttribute("inert", "");

    await view.update(<Shell slot={<PortalLayer name="viewer" />} />);
    await view.update(<Shell />);

    expect(shellInert()).toBe(true);
  });

  it("takes the focus and gives it back into the layer below, which is usable by then", async () => {
    const layers = (viewer: boolean) => <Shell slot={<FocusLayer name="listing">{viewer ? <PortalLayer name="viewer" /> : null}</FocusLayer>} />;
    const view = await show(layers(false));
    const refused = watchFocus(root("listing"));

    await view.update(layers(true));
    expect(document.activeElement).toBe(root("viewer"));

    await view.update(layers(false));
    expect(refused).toEqual([false]);
    expect(document.activeElement).toBe(root("listing"));
  });
});

describe("the focus of a full-screen layer (KI-41)", () => {
  it.each([
    ["a sub-page", () => <Shell inPage={<SubPage title="Тема" />} />, '[data-slot="subpage"]'],
    ["a layer in the overlay slot", () => <Shell slot={<FocusLayer name="form" />} />, '[data-root="form"]'],
  ] as const)("%s takes the focus and gives it back to the opener, which is usable by then", async (_name, opened, target) => {
    const view = await show(<Shell />);
    opener().focus();
    const refused = watchFocus(opener());

    await view.update(opened());
    expect(document.activeElement).toBe(document.querySelector(target));
    expect(opener().closest("[inert]")).not.toBeNull();

    await view.update(<Shell />);
    expect(refused).toEqual([false]);
    expect(document.activeElement).toBe(opener());
  });

  it("a child layer that already has the focus keeps it when both open in one commit", async () => {
    await show(
      <Shell
        slot={
          <FocusLayer name="listing">
            <FocusLayer name="location" />
          </FocusLayer>
        }
      />,
    );

    expect(document.activeElement).toBe(root("location"));
  });

  /** A listing pushed with its photos, a draft opened at step «where»: the child's effect runs before its parent's. */
  describe.each([
    ["inside it", () => <FocusLayer name="child" />],
    ["portalled out of the shell", () => <PortalLayer name="child" />],
  ] as const)("a layer and its child %s opened in one commit", (_name, child) => {
    const layers = (open: boolean) => <Shell slot={<FocusLayer name="below">{open ? child() : null}</FocusLayer>} />;

    it("the child has the focus, gives it to the layer below it, and that one gives it to the opener", async () => {
      const view = await show(<Shell />);
      opener().focus();

      await view.update(layers(true));
      expect(document.activeElement).toBe(root("child"));

      await view.update(layers(false));
      expect(document.activeElement).toBe(root("below"));

      await view.update(<Shell />);
      expect(document.activeElement).toBe(opener());
    });

    it("both closed in one commit, the opener has the focus", async () => {
      const view = await show(<Shell />);
      opener().focus();
      await view.update(layers(true));

      await view.update(<Shell />);

      expect(document.activeElement).toBe(opener());
    });

    it("both hidden with their cached route, the opener has the focus; shown again, the child", async () => {
      const cached = (mode: "visible" | "hidden") => (
        <Shell
          slot={
            <Activity mode={mode}>
              <FocusLayer name="below">{child()}</FocusLayer>
            </Activity>
          }
        />
      );
      const view = await show(cached("hidden"));
      opener().focus();
      await view.update(cached("visible"));
      expect(document.activeElement).toBe(root("child"));

      await view.update(cached("hidden"));
      expect(document.activeElement).toBe(opener());

      await view.update(cached("visible"));
      expect(document.activeElement).toBe(root("child"));
    });
  });

  it.each([
    ["the fullscreen map, whose content holds the focus rule", () => <MapLayer name="child" />],
    ["a layer that holds it itself", () => <FocusLayer name="child" />],
    ["a layer portalled out of the shell", () => <PortalLayer name="child" />],
  ] as const)("over a listing loaded directly, whose layer marks the hidden copy: %s is usable when it takes the focus again", async (_name, child) => {
    const cached = (mode: "visible" | "hidden") => (
      <Shell
        inPage={
          <RouteOverlay presentation="standalone">
            <button type="button" data-mini-map="" />
          </RouteOverlay>
        }
        slot={
          <div data-part="slot">
            <Activity mode={mode}>
              <FocusLayer name="below">{child()}</FocusLayer>
            </Activity>
          </div>
        }
      />
    );
    const view = await show(cached("hidden"));
    const mini = document.querySelector<HTMLButtonElement>("[data-mini-map]")!;
    mini.focus();
    await view.update(cached("visible"));
    expect(document.activeElement).toBe(root("child"));
    await view.update(cached("hidden"));
    expect(document.activeElement).toBe(mini);
    expect(inert()).toContain("slot");
    const refused = watchFocus(root("child"));
    const parentAsked = watchFocus(root("below"));

    await view.update(cached("visible"));

    expect(refused).toEqual([false]);
    expect(parentAsked).toEqual([]);
    expect(document.activeElement).toBe(root("child"));
  });

  it("closing a child layer gives the focus back into the layer below it, not to the page", async () => {
    const layers = (inner: boolean) => <Shell slot={<FocusLayer name="listing">{inner ? <FocusLayer name="location" /> : null}</FocusLayer>} />;
    const view = await show(layers(false));

    await view.update(layers(true));
    expect(document.activeElement).toBe(root("location"));

    await view.update(layers(false));
    expect(document.activeElement).toBe(root("listing"));
  });
});
