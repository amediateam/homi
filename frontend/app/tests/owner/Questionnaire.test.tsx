import { fakeTelegram, type FakeTelegram } from "@homi/testing";
import { act, cleanup, fireEvent, render } from "@testing-library/react";
import { Activity, StrictMode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { ActionResult } from "@/lib/actions/run";

const state = vi.hoisted(() => ({
  update: vi.fn<(input: { id: string; fields: Record<string, unknown> }) => Promise<ActionResult<unknown>>>(),
  read: vi.fn(() => new Promise(() => undefined)),
  upload: vi.fn(),
  remove: vi.fn(),
  publish: vi.fn(),
  close: vi.fn(async () => undefined),
  back: vi.fn(),
  push: vi.fn(),
  replace: vi.fn(),
  me: { city: "tashkent" } as { city: string | null } | null,
  query: "",
}));
vi.mock("@/lib/api/browser", () => ({ bffFetch: state.read }));
vi.mock("@/features/owner/closeOwnerForm", () => ({ closeOwnerForm: state.close, openMyListings: vi.fn() }));
vi.mock("@/features/owner/photos/shrinkPhoto", () => ({ shrinkPhoto: async (file: File) => file }));
vi.mock("@/features/owner/photos/upload", () => ({ uploadPhoto: state.upload }));
vi.mock("@/lib/session/bootstrap", () => ({ onForbidden: vi.fn(), reauthenticate: vi.fn(), patchMe: vi.fn(), refresh: vi.fn(async () => undefined) }));
vi.mock("@/lib/session/SessionProvider", () => ({ useSession: () => ({ status: "ready", me: state.me }) }));
vi.mock("@/lib/actions/owner", () => ({
  updateOwnerListing: (input: { id: string; fields: Record<string, unknown> }) => state.update(input),
  orderOwnerPhotos: vi.fn(),
  deleteOwnerPhoto: state.remove,
  setContactMode: vi.fn(),
  publishOwnerListing: state.publish,
}));
vi.mock("@/lib/actions/useAction", () => ({ useAction: (action: (input: unknown) => unknown) => (input: unknown) => action(input) }));
vi.mock("@/lib/navigation/nav", () => ({ nav: { push: state.push, replace: state.replace, back: state.back, tab: vi.fn() } }));
vi.mock("next/navigation", () => ({ useSearchParams: () => new URLSearchParams(state.query) }));
vi.mock("@/i18n/navigation", () => ({ usePathname: () => "/owner/01JF0000000000000000000004" }));

import { Questionnaire } from "@/features/owner/form/Questionnaire";
import { normalizeOwnerListing } from "@/features/owner/normalize";
import { DoneStep } from "@/features/owner/steps/DoneStep";
import { ModeStep } from "@/features/owner/steps/ModeStep";
import { resetResources } from "@/lib/data/useResource";
import { resetReference } from "@/lib/reference/useReference";
import { currentToast, dismissToast, TOAST_ACTION_MS } from "@/lib/ui/toast";

import { cityOf, feedReference } from "../helpers/reference";
import { deferred, withIntl } from "../settings/harness";

const ID = "01JF0000000000000000000004";
const listingOf = (overrides: Record<string, unknown> = {}, form: Record<string, unknown> = {}) =>
  normalizeOwnerListing({
    id: ID,
    status: "draft",
    photos: [{ id: "01JF0000000000000000000101", url: "https://cdn.test/1.jpg" }],
    phone_set: false,
    form: { city: "tashkent", district_code: "yunusabad", rooms: 2, price: 600, currency: "USD", ...form },
    ...overrides,
  })!;

let fake: FakeTelegram | null = null;
const ok: ActionResult<unknown> = { ok: true, data: { id: ID }, meta: { source: "stub" } };
const failedDelete = { ok: false, error: "server", status: 500, method: "DELETE", path: "owner" };
const disabledDelete = { ...failedDelete, error: "forbidden", status: 403, code: "owner_disabled" };
const photos = Array.from({ length: 3 }, (_, i) => ({ id: String(i), url: `https://cdn.test/${i}.jpg` }));
const photoInput = () => document.querySelector<HTMLInputElement>("[data-photo-input]")!;
function removeFirstPhoto() {
  fireEvent.click(document.querySelector("[data-photo]")!);
  fireEvent.click(document.querySelector('[data-action="remove-photo"]')!);
}
const next = () => document.querySelector<HTMLButtonElement>('[data-action="next"]')!;
const done = () => document.querySelector<HTMLButtonElement>('[data-action="done-close"]')!;
const review = { status: "paused", held: true, review: true, review_photos: true };
const note = () => document.querySelector("[data-footer-note]")?.textContent ?? null;
const notified = () => (fake?.calls ?? []).filter((call) => call.member === "HapticFeedback.notificationOccurred").map((call) => call.args[0]);

beforeEach(() => {
  vi.useFakeTimers();
  state.update.mockReset();
  state.update.mockResolvedValue(ok);
  state.read.mockClear();
  state.close.mockClear();
  state.upload.mockReset();
  state.remove.mockReset();
  state.publish.mockReset();
  state.back.mockClear();
  state.push.mockReset();
  state.replace.mockReset();
  state.me = { city: "tashkent" };
  state.query = "";
  resetResources();
  feedReference({ cities: [cityOf(), cityOf({ code: "samarkand", name: "Самарканд", districts: [] })] });
  fake = fakeTelegram({ version: "8.0" });
});

afterEach(() => {
  cleanup();
  dismissToast("app");
  resetReference();
  fake?.uninstall();
  fake = null;
  vi.useRealTimers();
});

describe("Questionnaire (WP-81, SCR-052)", () => {
  it("in review, focuses only the photos and shows the request above the video without reading demand", async () => {
    state.query = "focus=photos";
    render(withIntl(<Questionnaire listing={listingOf({ ...review, review_code: "4821" })} />));

    expect(document.querySelector("[data-owner-title]")?.textContent).toBe("Добавить фото");
    expect([...document.querySelectorAll("[data-owner-note]")].map((node) => node.textContent)).toEqual([
      "Для проверки нужны ещё фото: комната целиком, кухня, ванная.",
      expect.stringContaining("с кодом 4821"),
    ]);
    expect([...document.querySelectorAll("[data-focus]")].map((node) => node.getAttribute("data-focus"))).toEqual(["photos"]);
    expect(document.querySelector('[data-focus="photos"]')?.hasAttribute("data-highlight")).toBe(true);
    expect(state.replace).toHaveBeenCalledWith(`/owner/${ID}`);
    expect(document.querySelector("[data-photos-count]")?.textContent).toBe("1 из 10");
    expect(document.querySelector("[data-cover]")).not.toBeNull();
    expect(document.querySelector("[data-footer-note], [data-owner-welcome], [data-field]")).toBeNull();
    expect([...document.querySelectorAll("[data-owner-footer] button")].map((node) => node.textContent)).toEqual(["Готово"]);
    expect(done().dataset.variant).toBe("primary");
    await act(() => vi.advanceTimersByTimeAsync(600));
    expect(state.read).not.toHaveBeenCalled();
  });

  it("keeps photos editable without a request, explains the limit and never defaults a locked listing's city", async () => {
    const photos = Array.from({ length: 10 }, (_, i) => ({ id: String(i), url: `https://cdn.test/${i}.jpg` }));
    render(withIntl(<Questionnaire listing={listingOf({ ...review, review_photos: false, photos }, { city: null })} />));
    await act(() => vi.advanceTimersByTimeAsync(600));

    expect(state.update).not.toHaveBeenCalled();
    expect(document.querySelector("[data-owner-note]")?.textContent).toBe("Кружок получили — проверяем.");
    expect(document.querySelector("[data-owner-body]")?.textContent).toContain("Не больше 10 фото.");
    expect(document.querySelector('[data-action="add-photo"]')).toBeNull();
    fireEvent.click(document.querySelectorAll("[data-photo]")[1]!);
    expect(document.querySelector('[data-action="cover"]')).not.toBeNull();
    expect(document.querySelector('[data-action="remove-photo"]')).not.toBeNull();
  });

  it("disables «Готово» during upload, then waits for the undoable delete before closing", async () => {
    const uploaded = deferred<ActionResult<unknown>>();
    const removed = deferred<ActionResult<unknown>>();
    state.upload.mockReturnValueOnce(uploaded.promise);
    state.remove.mockReturnValueOnce(removed.promise);
    const listing = listingOf({ ...review, photos });
    render(withIntl(<Questionnaire listing={listing} />));
    await act(async () => fireEvent.change(photoInput(), { target: { files: [new File(["x"], "room.jpg")] } }));
    expect(state.upload).toHaveBeenCalledTimes(1);
    expect(done().disabled).toBe(true);
    await act(async () => uploaded.resolve(ok));
    expect(done().disabled).toBe(false);

    removeFirstPhoto();
    fireEvent.click(document.querySelectorAll("[data-photo]")[1]!);
    fireEvent.click(done());
    expect(state.remove).toHaveBeenCalledWith({ id: ID, photo: listing.photos[0]!.id });
    expect(state.close).not.toHaveBeenCalled();
    for (const action of ["add-photo", "cover", "remove-photo"]) {
      expect(document.querySelector<HTMLButtonElement>(`[data-action="${action}"]`)!.disabled).toBe(true);
    }
    expect(photoInput().disabled).toBe(true);
    fireEvent.change(photoInput(), { target: { files: [new File(["x"], "late.jpg")] } });
    expect(document.querySelector("[data-upload]")).toBeNull();
    await act(async () => removed.resolve(ok));
    expect(state.upload).toHaveBeenCalledTimes(1);
    expect(state.close).toHaveBeenCalledTimes(1);
    expect(state.push).not.toHaveBeenCalled();
  });

  it("stays open with the photo back when its delete failed", async () => {
    state.remove.mockResolvedValueOnce(failedDelete);
    render(withIntl(<Questionnaire listing={listingOf(review)} />));
    removeFirstPhoto();
    fireEvent.click(done());
    expect(done().disabled).toBe(true);
    await act(async () => undefined);
    expect(state.close).not.toHaveBeenCalled();
    expect(done().disabled).toBe(false);
    expect(document.querySelector("[data-photos-count]")?.textContent).toBe("1 из 10");
    expect(document.querySelector("[data-photo-error]")?.textContent).toMatch(/^Не получилось/);
  });

  it("does not close the page below when Back wins the race with a delete", async () => {
    const removed = deferred<ActionResult<unknown>>();
    state.remove.mockReturnValueOnce(removed.promise);
    render(withIntl(<Questionnaire listing={listingOf(review)} />));
    removeFirstPhoto();
    fireEvent.click(done());
    const from = window.location.href;
    window.history.replaceState(null, "", "/ru/settings/owner");
    await act(async () => removed.resolve(ok));
    window.history.replaceState(null, "", from);
    expect(state.close).not.toHaveBeenCalled();
  });

  it("«Готово» keeps the photos locked until the page below shows", async () => {
    const closed = deferred<undefined>();
    state.close.mockReturnValueOnce(closed.promise);
    render(withIntl(<Questionnaire listing={listingOf({ ...review, photos })} />));
    await act(async () => fireEvent.click(done()));

    expect(state.close).toHaveBeenCalledTimes(1);
    expect(photoInput().disabled).toBe(true);
    expect(done().disabled).toBe(true);
    expect(document.querySelector<HTMLButtonElement>("[data-photo]")!.disabled).toBe(true);

    await act(async () => closed.resolve(undefined));
    expect(done().disabled).toBe(false);
  });

  it("a pending «Готово» cannot close a later opening of the same form", async () => {
    const removed = deferred<ActionResult<unknown>>();
    state.remove.mockReturnValueOnce(removed.promise);
    const form = (mode: "visible" | "hidden") => withIntl(<Activity mode={mode}><Questionnaire listing={listingOf(review)} /></Activity>);
    const view = render(form("visible"));
    removeFirstPhoto();
    fireEvent.click(done());
    expect(done().disabled).toBe(true);
    view.rerender(form("hidden"));
    view.rerender(form("visible"));
    expect(done().disabled).toBe(false);
    await act(async () => removed.resolve(ok));
    expect(state.close).not.toHaveBeenCalled();
  });

  it("keeps the mode and done steps over a new review and restores the whole form when it ends", () => {
    const view = render(withIntl(<Questionnaire listing={listingOf()}><ModeStep /></Questionnaire>));
    const mode = document.querySelector('[data-owner-step="mode"]');
    expect(mode).not.toBeNull();
    view.rerender(withIntl(<Questionnaire listing={listingOf(review)}><ModeStep /></Questionnaire>));
    expect(document.querySelector('[data-owner-step="mode"]')).toBe(mode);
    expect(next()).toBeNull();
    view.rerender(withIntl(<Questionnaire listing={listingOf(review)}><DoneStep /></Questionnaire>));
    expect(document.querySelector('[data-done="review"] [data-review-got]')).not.toBeNull();
    view.rerender(withIntl(<Questionnaire listing={listingOf({ status: "active", review_photos: true })} />));
    expect(document.querySelector('[data-focus="price"]')).not.toBeNull();
    expect(next()).not.toBeNull();
    expect(done()).toBeNull();
  });

  it("uploads a choice from the same system picker after review ends", async () => {
    state.upload.mockResolvedValueOnce(ok);
    const view = render(withIntl(<Questionnaire listing={listingOf(review)} />));
    const input = photoInput();
    const opened = vi.fn();
    input.addEventListener("click", opened);
    fireEvent.click(document.querySelector('[data-action="add-photo"]')!);
    expect(opened).toHaveBeenCalledOnce();

    view.rerender(withIntl(<Questionnaire listing={listingOf({ status: "active" })} />));
    expect(photoInput()).toBe(input);
    const file = new File(["x"], "room.jpg");
    await act(async () => fireEvent.change(input, { target: { files: [file] } }));
    expect(state.upload.mock.calls[0]?.[1]).toBe(file);
  });

  it("renders the sections in order with the draft's title; «Дальше: подтвердить номер» without a phone", () => {
    render(withIntl(<Questionnaire listing={listingOf()} />));

    const order = [...document.querySelectorAll("[data-focus]")].map((node) => node.getAttribute("data-focus"));
    expect(order.slice(0, 4)).toEqual(["landmark", "photos", "city", "district_code"]);
    expect(document.querySelector("[data-owner-title]")?.textContent).toBe("Сдать квартиру");
    expect(next().textContent).toBe("Дальше: подтвердить номер");
  });

  it("under StrictMode (the double run of effects) an edit still saves (first review)", async () => {
    render(
      <StrictMode>
        {withIntl(<Questionnaire listing={listingOf()} />)}
      </StrictMode>,
    );
    fireEvent.click(document.querySelector('[data-rooms="4"]')!);
    await act(() => vi.advanceTimersByTimeAsync(600));

    expect(state.update).toHaveBeenCalledWith({ id: ID, fields: { rooms: 4, room: false } });
  });

  it("an edit saves after 600 ms with the changed field only", async () => {
    render(withIntl(<Questionnaire listing={listingOf()} />));
    fireEvent.click(document.querySelector('[data-rooms="3"]')!);
    await act(() => vi.advanceTimersByTimeAsync(600));

    expect(state.update).toHaveBeenCalledWith({ id: ID, fields: { rooms: 3, room: false } });
  });

  it("a draft without a city takes the profile's", async () => {
    render(withIntl(<Questionnaire listing={listingOf({}, { city: null, district_code: null })} />));
    await act(() => vi.advanceTimersByTimeAsync(600));

    expect(state.update).toHaveBeenCalledWith({ id: ID, fields: { city: "tashkent" } });
  });

  it("«Дальше» with missing parts: the note names only them, they are highlighted, the warning haptic, no step", async () => {
    render(withIntl(<Questionnaire listing={listingOf({ photos: [] }, { price: null })} />));
    await act(async () => fireEvent.click(next()));

    expect(note()).toBe("Заполните: цену, фото");
    expect(document.querySelector('[data-focus="price"]')?.hasAttribute("data-invalid")).toBe(true);
    expect(notified()).toContain("warning");
    expect(state.push).not.toHaveBeenCalled();
  });

  describe("the price check (WP-90, BR-APP-125, DEC-119)", () => {
    const price = () => document.querySelector<HTMLInputElement>('[data-field="price"]')!;
    const hint = () => document.querySelector<HTMLElement>("[data-price-issue]");
    const field = () => document.querySelector('[data-focus="price"]')!;

    it("while typing in dollars: a sum amount shows «нажмите „сум“» at once, as an alert, and marks the field; the draft still saves it", async () => {
      render(withIntl(<Questionnaire listing={listingOf()} />));
      fireEvent.focus(price());
      fireEvent.change(price(), { target: { value: "2000000" } });

      expect(hint()?.getAttribute("data-price-issue")).toBe("sum");
      expect(hint()?.getAttribute("role")).toBe("alert");
      expect(hint()?.textContent).toBe("Похоже, это сумы — нажмите «сум» справа.");
      expect(field().hasAttribute("data-invalid")).toBe(true);
      expect(price().getAttribute("aria-invalid")).toBe("true");

      await act(() => vi.advanceTimersByTimeAsync(600));
      expect(state.update).toHaveBeenCalledWith({ id: ID, fields: { price: 2_000_000, currency: "USD" } });

      fireEvent.change(price(), { target: { value: "650" } });
      expect(hint()).toBeNull();
      expect(field().hasAttribute("data-invalid")).toBe(false);
    });

    it("a typo or a sum sale price waits for the blur", () => {
      render(withIntl(<Questionnaire listing={listingOf({}, { price: null, currency: "UZS" })} />));
      fireEvent.focus(price());
      fireEvent.change(price(), { target: { value: "50000" } });
      expect(hint()).toBeNull();

      fireEvent.blur(price());
      expect(hint()?.getAttribute("data-price-issue")).toBe("sale");
      expect(hint()?.textContent).toBe("Похоже, это цена продажи. Здесь пока только аренда надолго — напишите цену в месяц.");
    });

    it("«Дальше» names an implausible price as missing and shows its hint, even with the focus in the field", async () => {
      render(withIntl(<Questionnaire listing={listingOf({}, { price: 5 })} />));
      fireEvent.focus(price());
      expect(hint()).toBeNull();

      await act(async () => fireEvent.click(next()));
      expect(note()).toBe("Заполните: цену");
      expect(hint()?.getAttribute("data-price-issue")).toBe("range");
      expect(state.push).not.toHaveBeenCalled();
    });
  });

  it("a published listing: «Комната» taken off without rooms is refused by the server, marked and explained; a number of rooms saves", async () => {
    const refused: ActionResult<unknown> = {
      ok: false,
      error: "validation",
      status: 422,
      code: "validation_failed",
      detail: { fields: ["rooms"] },
      method: "PATCH",
      path: "owner/listings/:id",
    };
    state.update.mockResolvedValueOnce(refused);
    const rooms = () => document.querySelector('[data-focus="rooms"]')!;
    render(withIntl(<Questionnaire listing={listingOf({ status: "active", phone_set: true }, { rooms: null, room: true })} />));

    fireEvent.click(document.querySelector('[data-rooms="room"]')!);
    await act(() => vi.advanceTimersByTimeAsync(600));
    expect(state.update.mock.calls.map(([input]) => input.fields)).toEqual([{ room: false }]);
    expect(rooms().hasAttribute("data-invalid")).toBe(true);
    expect(note()).toBe("Проверьте поля, выделенные красным, — остальное сохранили.");

    fireEvent.click(document.querySelector('[data-rooms="3"]')!);
    expect(rooms().hasAttribute("data-invalid")).toBe(false);
    await act(() => vi.advanceTimersByTimeAsync(600));
    expect(state.update).toHaveBeenLastCalledWith({ id: ID, fields: { room: false, rooms: 3 } });
  });

  it("«Дальше» when complete flushes, then pushes the phone step; with phone_set the mode step", async () => {
    const { unmount } = render(withIntl(<Questionnaire listing={listingOf()} />));
    await act(async () => fireEvent.click(next()));
    expect(state.push).toHaveBeenCalledWith(`/owner/${ID}/phone`);
    unmount();

    render(withIntl(<Questionnaire listing={listingOf({ phone_set: true })} />));
    expect(next().textContent).toBe("Дальше");
    await act(async () => fireEvent.click(next()));
    expect(state.push).toHaveBeenLastCalledWith(`/owner/${ID}/mode`);
  });

  it("a flush that fails keeps the form: the error haptic and the save-failed text", async () => {
    state.update.mockResolvedValue({ ok: false, error: "server", status: 500, method: "PATCH", path: "owner/listings/:id" });
    render(withIntl(<Questionnaire listing={listingOf()} />));
    fireEvent.click(document.querySelector('[data-rooms="4"]')!);
    await act(async () => fireEvent.click(next()));

    expect(notified()).toContain("error");
    expect(note()).toContain("Не получилось сохранить");
    expect(state.push).not.toHaveBeenCalled();
  });

  it("«Дальше» stops before saving or navigating when pending deletes fail, with one error haptic", async () => {
    state.remove.mockResolvedValue(failedDelete);
    render(withIntl(<Questionnaire listing={listingOf({ photos })} />));
    fireEvent.click(document.querySelector('[data-rooms="4"]')!);
    removeFirstPhoto();
    removeFirstPhoto();
    await act(async () => fireEvent.click(next()));

    expect(state.remove).toHaveBeenCalledTimes(2);
    expect(state.update).not.toHaveBeenCalled();
    expect(state.push).not.toHaveBeenCalled();
    expect(notified()).toEqual(["error"]);
    expect(note()).toContain("Не получилось сохранить");

    // The edit itself is not held back by a photo: the autosave sends it at its own time (BR-APP-079).
    await act(() => vi.advanceTimersByTimeAsync(600));
    expect(state.update.mock.calls).toEqual([[{ id: ID, fields: { rooms: 4, room: false } }]]);
    expect(state.push).not.toHaveBeenCalled();

    // The retry that succeeds takes both lines away without another «Дальше».
    state.remove.mockResolvedValue(ok);
    removeFirstPhoto();
    await act(() => vi.advanceTimersByTimeAsync(TOAST_ACTION_MS));
    expect(state.remove).toHaveBeenCalledTimes(3);
    expect(document.querySelector("[data-photo-error]")).toBeNull();
    expect(note() ?? "").not.toContain("Не получилось сохранить");
  });

  it("«Дальше» takes no second tap and no photo change while a delete is on its way, and opens one step", async () => {
    const removed = deferred<ActionResult<unknown>>();
    state.remove.mockReturnValueOnce(removed.promise);
    render(withIntl(<Questionnaire listing={listingOf({ photos })} />));
    removeFirstPhoto();
    fireEvent.click(next());
    expect(next().disabled).toBe(true);
    expect(photoInput().disabled).toBe(true);
    expect(document.querySelector<HTMLButtonElement>("[data-photo]")!.disabled).toBe(true);
    fireEvent.click(next());

    await act(async () => removed.resolve(ok));
    expect(state.push.mock.calls).toEqual([[`/owner/${ID}/phone`]]);
    expect(next().disabled).toBe(false);
  });

  it("a pending «Дальше» opens no step over a later opening of the same form", async () => {
    const removed = deferred<ActionResult<unknown>>();
    state.remove.mockReturnValueOnce(removed.promise);
    const form = (mode: "visible" | "hidden") => withIntl(<Activity mode={mode}><Questionnaire listing={listingOf({ photos })} /></Activity>);
    const view = render(form("visible"));
    removeFirstPhoto();
    fireEvent.click(next());
    view.rerender(form("hidden"));
    view.rerender(form("visible"));
    await act(async () => removed.resolve(ok));
    expect(state.push).not.toHaveBeenCalled();
  });

  it("«Дальше» stops without a save-failed text when the delete finds the listing locked", async () => {
    state.remove.mockResolvedValueOnce({ ...failedDelete, error: "conflict", status: 409, code: "owner_listing_locked" });
    render(withIntl(<Questionnaire listing={listingOf({ photos })} />));
    removeFirstPhoto();
    await act(async () => fireEvent.click(next()));

    expect(state.push).not.toHaveBeenCalled();
    expect(state.close).not.toHaveBeenCalled();
    expect(note() ?? "").not.toContain("Не получилось сохранить");
    expect(document.querySelector("[data-photo-error]")).toBeNull();
    expect(document.querySelectorAll("[data-photo]")).toHaveLength(photos.length);
  });

  it.each([
    { reason: "failed", answer: failedDelete, backs: 1, closes: 0 },
    { reason: "disabled", answer: disabledDelete, backs: 0, closes: 1 },
  ])("a $reason delete stops publish in the mode step and leaves it only once", async ({ answer, backs, closes }) => {
    state.remove.mockResolvedValueOnce(answer);
    render(withIntl(<Questionnaire listing={listingOf({ photos, phone_set: true })}><ModeStep /></Questionnaire>));
    fireEvent.click(document.querySelector('[data-rooms="4"]')!);
    removeFirstPhoto();
    await act(async () => fireEvent.click(document.querySelector('[data-action="publish"]')!));

    expect(state.update).not.toHaveBeenCalled();
    expect(state.publish).not.toHaveBeenCalled();
    expect(state.back).toHaveBeenCalledTimes(backs);
    expect(state.close).toHaveBeenCalledTimes(closes);
    expect(notified()).toEqual(["error"]);
  });

  it("another city clears the district and the point and offers «Вернуть», which restores them (DEV-058)", async () => {
    render(withIntl(<Questionnaire listing={listingOf({}, { lat: 41.3, lon: 69.2 })} />));
    fireEvent.click(document.querySelector('[data-city="samarkand"]')!);
    const toast = currentToast("app");

    expect(toast?.message).toMatchObject({ text: "Район и точку сбросили", action: "Вернуть" });
    await act(() => vi.advanceTimersByTimeAsync(600));
    expect(state.update).toHaveBeenLastCalledWith({ id: ID, fields: { city: "samarkand", district_code: null, lat: null, lon: null } });

    await act(async () => (toast!.message as { run: () => void }).run());
    await act(() => vi.advanceTimersByTimeAsync(600));
    expect(state.update).toHaveBeenLastCalledWith({ id: ID, fields: { city: "tashkent", district_code: "yunusabad", lat: 41.3, lon: 69.2 } });
  });

  it("«5/9» in «Этаж» fills the floors; a floor above the floors shows own.floorBad", async () => {
    render(withIntl(<Questionnaire listing={listingOf()} />));
    fireEvent.change(document.querySelector('[data-field="floor"]')!, { target: { value: "5/9" } });
    await act(() => vi.advanceTimersByTimeAsync(600));
    expect(state.update).toHaveBeenLastCalledWith({ id: ID, fields: { floor: 5, floors_total: 9 } });

    fireEvent.change(document.querySelector('[data-field="floor"]')!, { target: { value: "12" } });
    expect(note()).toBe("Этаж не может быть выше, чем этажей в доме.");
  });

  it("?focus= highlights its element and drops the parameter", () => {
    state.query = "focus=description";
    render(withIntl(<Questionnaire listing={listingOf()} />));

    expect(document.querySelector('[data-focus="description"]')?.hasAttribute("data-highlight")).toBe(true);
    expect(state.replace).toHaveBeenCalledWith(`/owner/${ID}`);
  });

  it("a listing that is not a draft is an edit", () => {
    render(withIntl(<Questionnaire listing={listingOf({ status: "active", number: 10000008 })} />));

    expect(document.querySelector("[data-owner-title]")?.textContent).toBe("Изменить объявление");
  });
});
