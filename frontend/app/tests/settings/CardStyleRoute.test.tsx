import { act, cleanup, render } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const state = vi.hoisted(() => ({ replace: vi.fn<(href: string) => void>(), updateSettings: vi.fn() }));
vi.mock("@/lib/navigation/nav", () => ({ nav: { replace: (href: string) => state.replace(href), push: vi.fn(), back: vi.fn(), tab: vi.fn() } }));
vi.mock("@/lib/api/browser", () => ({ bffFetch: () => new Promise(() => undefined) }));
vi.mock("@/lib/session/bootstrap", () => ({ onForbidden: vi.fn(), reauthenticate: vi.fn(), patchMe: vi.fn() }));
vi.mock("@/lib/session/SessionProvider", () => ({ useSession: () => ({ status: "ready", me: null }) }));
vi.mock("@/lib/actions/settings", () => ({ updateSettings: state.updateSettings, sendCardSample: vi.fn() }));
vi.mock("@/lib/actions/hidden", () => ({ unblockAuthorById: vi.fn(), unhideAll: vi.fn(), unhideListing: vi.fn() }));
vi.mock("@/lib/actions/useAction", () => ({ useAction: (action: (input: unknown) => unknown) => (input: unknown) => action(input) }));
vi.mock("@/i18n/navigation", () => ({ useRouter: () => ({ refresh: vi.fn(), push: vi.fn(), replace: vi.fn(), back: vi.fn() }) }));
vi.mock("@/features/shell/SubPage", () => ({
  SubPage: ({ title, children }: { title: string; children: ReactNode }) => <section data-subpage-title={title}>{children}</section>,
}));

import { CardStyleRoute } from "@/features/settings/CardStyleRoute";
import { SETTINGS_KEY } from "@/features/settings/useSettings";
import { resetResources, seedResource } from "@/lib/data/useResource";
import { resetReference } from "@/lib/reference/useReference";

import { feedReference } from "../helpers/reference";
import { settingsOf, withIntl } from "./harness";

const frame = () => document.querySelector('[data-subpage-title="Вид карточек"]');
const options = () => document.querySelectorAll("[data-card-style-option]");

beforeEach(() => {
  state.replace.mockReset();
  state.updateSettings.mockReset();
  resetResources();
  resetReference();
  seedResource(SETTINGS_KEY, settingsOf({ card_style: "rich" }));
});

afterEach(() => {
  cleanup();
  resetReference();
  // The address is only left: whatever the switch says, no saved style changes.
  expect(state.updateSettings).not.toHaveBeenCalled();
});

describe("CardStyleRoute (WP-66)", () => {
  it.each([
    ["the card is switched off", { rich_cards_enabled: false }],
    ["the reference data could not be read", null],
  ])("gives way to the settings tab once when %s", (_name, reference) => {
    feedReference({ reference });
    const view = render(withIntl(<CardStyleRoute />));
    view.rerender(withIntl(<CardStyleRoute />));
    act(() => feedReference({ reference }));

    expect(state.replace).toHaveBeenCalledExactlyOnceWith("/settings");
    expect(frame()).toBeNull();
  });

  it("shows the two styles while the card is on", () => {
    feedReference({ reference: { rich_cards_enabled: true } });
    render(withIntl(<CardStyleRoute />));

    expect(options()).toHaveLength(2);
    expect(state.replace).not.toHaveBeenCalled();
  });

  it("stands as an empty frame until the reference data arrives, then follows it", () => {
    render(withIntl(<CardStyleRoute />));
    expect(frame()).not.toBeNull();
    expect(options()).toHaveLength(0);
    expect(state.replace).not.toHaveBeenCalled();

    act(() => feedReference({ reference: { rich_cards_enabled: true } }));
    expect(options()).toHaveLength(2);

    act(() => feedReference({ reference: { rich_cards_enabled: false } }));
    expect(frame()).toBeNull();
    expect(state.replace).toHaveBeenCalledExactlyOnceWith("/settings");
  });
});
