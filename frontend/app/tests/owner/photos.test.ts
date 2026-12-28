import { fakeTelegram } from "@homi/testing";
import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { ActionResult } from "@/lib/actions/run";

const state = vi.hoisted(() => ({
  upload: vi.fn(),
  shrink: vi.fn(),
  order: vi.fn(),
  remove: vi.fn(),
  invalidate: vi.fn(),
  disabled: vi.fn(),
}));
vi.mock("@/features/owner/photos/shrinkPhoto", () => ({ shrinkPhoto: (file: Blob) => state.shrink(file) }));
vi.mock("@/features/owner/photos/upload", async (original) => ({
  ...(await original<typeof import("@/features/owner/photos/upload")>()),
  uploadPhoto: (id: string, blob: Blob, onProgress: (share: number) => void) => state.upload(id, blob, onProgress),
}));
vi.mock("@/lib/actions/owner", () => ({ orderOwnerPhotos: (input: unknown) => state.order(input), deleteOwnerPhoto: (input: unknown) => state.remove(input) }));
vi.mock("@/lib/actions/useAction", () => ({ useAction: (action: (input: unknown) => unknown) => (input: unknown) => action(input) }));
vi.mock("@/features/owner/store", () => ({ putOwnerListing: vi.fn(), invalidateOwner: state.invalidate }));
vi.mock("@/lib/session/bootstrap", () => ({ refresh: vi.fn(), reauthenticate: vi.fn() }));

import { usePhotos } from "@/features/owner/photos/usePhotos";
import { failureOf } from "@/lib/api/errors";
import { tg } from "@/lib/telegram";
import { TOAST_ACTION_MS, currentToast, dismissToast, showToast } from "@/lib/ui/toast";

import { deferred } from "../settings/harness";

const ID = "01JF0000000000000000000004";
const P1 = { id: "01JF0000000000000000000101", url: "https://cdn.test/1.jpg" };
const P2 = { id: "01JF0000000000000000000102", url: "https://cdn.test/2.jpg" };
const P3 = { id: "01JF0000000000000000000103", url: "https://cdn.test/3.jpg" };
const listing = (photos: { id: string; url: string }[]) => ({ ok: true, data: { id: ID, photos }, meta: {} }) as ActionResult<unknown>;
const failure = (status: number, code: string) => failureOf({ method: "POST", path: "p" }, { status, code });
const file = (name: string) => new File(["x"], name, { type: "image/jpeg" });
const texts = { deleted: "Фото удалили", undo: "Вернуть" };

function hook(photos = [P1], limit = 10) {
  return renderHook(() => usePhotos({ listingId: ID, photos, limit, onDisabled: state.disabled, texts }));
}

beforeEach(() => {
  vi.useFakeTimers();
  for (const mock of Object.values(state)) {
    mock.mockReset();
  }
  state.shrink.mockImplementation(async () => new Blob(["jpeg"]));
});

afterEach(() => {
  dismissToast("app");
  vi.useRealTimers();
});

describe("usePhotos (WP-81, BR-APP-082, DEV-057)", () => {
  it("uploads one by one with progress; a new photo is marked arrived", async () => {
    state.upload.mockImplementation(async (_id: string, _blob: Blob, onProgress: (share: number) => void) => {
      onProgress(0.5);
      return listing([P1, P2]);
    });
    const { result } = hook();
    await act(() => result.current.add([file("a.jpg")]));

    expect(state.upload).toHaveBeenCalledTimes(1);
    expect(result.current.arrived.has(P2.id)).toBe(true);
    expect(result.current.tiles).toEqual([]);
    await act(() => vi.advanceTimersByTimeAsync(1500));
    expect(result.current.arrived.size).toBe(0);
  });

  it("cuts a selection to the free places and says «Не больше N фото.»", async () => {
    state.upload.mockResolvedValue(listing([P1, P2]));
    const { result } = hook([P1], 2);
    await act(() => result.current.add([file("a.jpg"), file("b.jpg"), file("c.jpg")]));

    expect(state.upload).toHaveBeenCalledTimes(1);
    expect(result.current.error).toEqual({ key: "own.photosMax", n: 2 });
  });

  it("at the limit, queues a replacement immediately but waits for the delete before uploading", async () => {
    const removed = deferred<ActionResult<unknown>>();
    state.remove.mockReturnValueOnce(removed.promise);
    state.upload.mockResolvedValueOnce(listing([P1, P3]));
    const { result } = hook([P1, P2], 2);
    act(() => result.current.remove(P2.id));
    let batch!: Promise<void>;
    act(() => {
      batch = result.current.add([file("replacement.jpg")]);
    });

    expect(result.current.busy).toBe(true);
    expect(currentToast()).toBeNull();
    expect(state.remove).toHaveBeenCalledWith({ id: ID, photo: P2.id });
    expect(state.upload).not.toHaveBeenCalled();
    await act(async () => {
      removed.resolve(listing([P1]));
      await batch;
    });
    expect(state.upload).toHaveBeenCalledTimes(1);
    expect(result.current.arrived.has(P3.id)).toBe(true);
    expect(result.current.error).toBeNull();
    expect(result.current.busy).toBe(false);
  });

  it("a failed delete gives the photo back and says so in place of a batch that finds no room", async () => {
    state.remove.mockResolvedValueOnce(failure(500, "server_error"));
    const { result } = hook([P1, P2], 2);
    act(() => result.current.remove(P2.id));
    await act(() => result.current.add([file("replacement.jpg")]));

    expect(state.upload).not.toHaveBeenCalled();
    expect(result.current.photos).toEqual([P1, P2]);
    expect(result.current.error).toEqual({ key: "common.saveFailed" });
    expect(result.current.busy).toBe(false);

    state.remove.mockResolvedValueOnce(listing([P1]));
    act(() => result.current.remove(P2.id));
    await act(() => result.current.flushDeletes());
    expect(result.current.error).toBeNull();
  });

  it("a successful delete keeps the upload error", async () => {
    state.upload.mockResolvedValueOnce(failure(422, "unsupported_mime"));
    state.remove.mockResolvedValueOnce(listing([P1]));
    const { result } = hook([P1, P2]);
    await act(() => result.current.add([file("bad.jpg")]));
    act(() => result.current.remove(P2.id));
    await act(() => result.current.flushDeletes());
    expect(result.current.error).toEqual({ key: "own.photoBad" });
  });

  it("several owner_disabled deletes close the form once without a save error", async () => {
    state.remove.mockResolvedValue(failure(403, "owner_disabled"));
    const { result } = hook([P1, P2]);
    act(() => {
      result.current.remove(P1.id);
      result.current.remove(P2.id);
    });
    await act(async () => {
      await expect(result.current.flushDeletes()).resolves.toEqual({ ok: false, error: "disabled" });
    });

    expect(state.remove).toHaveBeenCalledTimes(2);
    expect(state.disabled).toHaveBeenCalledTimes(1);
    expect(result.current.photos).toEqual([P1, P2]);
    expect(result.current.error).toBeNull();
  });

  it("owner_disabled on a cover change closes the form without a photo error", async () => {
    state.order.mockResolvedValueOnce(failure(403, "owner_disabled"));
    const { result } = hook([P1, P2]);
    await act(() => result.current.makeCover(P2.id));

    expect(state.disabled).toHaveBeenCalledTimes(1);
    expect(result.current.error).toBeNull();
  });

  it("a lock during upload refreshes the listing and drops the rest of the batch silently", async () => {
    state.upload.mockResolvedValue(failure(409, "owner_listing_locked"));
    const { result } = hook();
    await act(() => result.current.add([file("a.jpg"), file("b.jpg")]));

    expect(state.upload).toHaveBeenCalledTimes(1);
    expect(state.invalidate).toHaveBeenCalledTimes(1);
    expect(result.current.error).toBeNull();
    expect(result.current.busy).toBe(false);
  });

  it("a locked delete restores the photo and stops the queued upload without an error line", async () => {
    state.remove.mockResolvedValueOnce(failure(409, "owner_listing_locked"));
    const { result } = hook([P1, P2], 2);
    act(() => result.current.remove(P2.id));
    await act(() => result.current.add([file("a.jpg")]));

    expect(state.invalidate).toHaveBeenCalledTimes(1);
    expect(state.upload).not.toHaveBeenCalled();
    expect(result.current.photos).toEqual([P1, P2]);
    expect(result.current.busy).toBe(false);
    expect(result.current.error).toBeNull();
  });

  it("a locked cover change refreshes silently and stops the batch before its second file", async () => {
    const first = deferred<ActionResult<unknown>>();
    state.upload.mockReturnValueOnce(first.promise);
    state.order.mockResolvedValueOnce(failure(409, "owner_listing_locked"));
    const { result } = hook([P1, P2]);
    let batch!: Promise<void>;
    await act(async () => {
      batch = result.current.add([file("a.jpg"), file("b.jpg")]);
    });
    expect(state.upload).toHaveBeenCalledTimes(1);
    const haptic = vi.spyOn(tg.haptic, "error");
    await act(() => result.current.makeCover(P2.id));
    await act(async () => {
      first.resolve(listing([P1, P2, P3]));
      await batch;
    });

    expect(haptic).not.toHaveBeenCalled();
    haptic.mockRestore();
    expect(state.upload).toHaveBeenCalledTimes(1);
    expect(state.invalidate).toHaveBeenCalledTimes(1);
    expect(result.current.error).toBeNull();
    expect(result.current.busy).toBe(false);
  });

  it("skips a file the browser cannot read, goes on after a media code, stops at owner_photo_limit", async () => {
    state.shrink.mockResolvedValueOnce(null);
    state.upload.mockResolvedValueOnce(failure(422, "unsupported_mime")).mockResolvedValueOnce(failure(409, "owner_photo_limit"));
    const { result } = hook();
    await act(() => result.current.add([file("bad.heic"), file("a.txt"), file("c.jpg"), file("d.jpg")]));

    expect(state.upload).toHaveBeenCalledTimes(2);
    expect(result.current.error).toEqual({ key: "own.photosMax", n: 10 });
  });

  it("«Сделать обложкой» sends the full order with that id first", async () => {
    state.order.mockResolvedValue(listing([P2, P1, P3]));
    const { result } = hook([P1, P2, P3]);
    await act(() => result.current.makeCover(P2.id));

    expect(state.order).toHaveBeenCalledWith({ id: ID, ids: [P2.id, P1.id, P3.id] });
  });

  it("«Удалить фото» hides at once and sends after the toast's 6 s; «Вернуть» shows it again and sends nothing", async () => {
    state.remove.mockResolvedValue(listing([P1]));
    const { result } = hook([P1, P2]);
    act(() => result.current.remove(P2.id));
    expect(result.current.photos).toEqual([P1]);
    expect(currentToast("app")?.message).toMatchObject({ text: "Фото удалили", action: "Вернуть" });
    await act(() => vi.advanceTimersByTimeAsync(TOAST_ACTION_MS));
    expect(state.remove).toHaveBeenCalledWith({ id: ID, photo: P2.id });

    state.remove.mockClear();
    const second = hook([P1, P2]);
    act(() => second.result.current.remove(P2.id));
    act(() => (currentToast("app")!.message as { run: () => void }).run());
    expect(second.result.current.photos).toEqual([P1, P2]);
    await act(() => vi.advanceTimersByTimeAsync(TOAST_ACTION_MS));
    expect(state.remove).not.toHaveBeenCalled();
  });

  it("«Сделать обложкой» keeps a photo whose delete is still waiting, at the end of the order (first review)", async () => {
    state.order.mockResolvedValue(listing([P3, P1, P2]));
    const { result } = hook([P1, P2, P3]);
    act(() => result.current.remove(P2.id));
    await act(() => result.current.makeCover(P3.id));

    expect(state.order).toHaveBeenCalledWith({ id: ID, ids: [P3.id, P1.id, P2.id] });
  });

  it("flushDeletes sends the waiting deletes at once (before «Дальше» and publish)", async () => {
    state.remove.mockResolvedValue(listing([P1]));
    const { result } = hook([P1, P2]);
    act(() => result.current.remove(P2.id));
    showToast("Another message");
    await act(() => result.current.flushDeletes());

    expect(currentToast()?.message).toBe("Another message");
    expect(state.remove).toHaveBeenCalledWith({ id: ID, photo: P2.id });
    state.remove.mockClear();
    await act(() => vi.advanceTimersByTimeAsync(TOAST_ACTION_MS));
    expect(state.remove).not.toHaveBeenCalled();
  });

  it("a flush speaks only for the deletes it waits for: a later one that fails is told once", async () => {
    const fake = fakeTelegram({ version: "8.0" });
    const errors = () => fake.calls.filter((call) => call.member === "HapticFeedback.notificationOccurred").map((call) => call.args[0]);
    const first = deferred<ActionResult<unknown>>();
    const second = deferred<ActionResult<unknown>>();
    const third = deferred<ActionResult<unknown>>();
    state.remove.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise).mockReturnValueOnce(third.promise);
    const { result } = hook([P1, P2, P3]);
    try {
      act(() => result.current.remove(P1.id));
      const flushed = result.current.flushDeletes();
      // Two overlapping flushes: the end of the first must not make the hook speak for the second.
      act(() => result.current.remove(P2.id));
      const again = result.current.flushDeletes();
      await act(async () => first.resolve(listing([P2, P3])));
      await expect(flushed).resolves.toEqual({ ok: true });
      await act(async () => second.resolve(failure(500, "server_error")));
      await expect(again).resolves.toEqual({ ok: false, error: "failed" });
      expect(errors()).toEqual([]);
      expect(result.current.error).toEqual({ key: "common.saveFailed" });

      // No flush waits for this one, so it reports itself.
      act(() => result.current.remove(P3.id));
      await act(() => vi.advanceTimersByTimeAsync(TOAST_ACTION_MS));
      await act(async () => third.resolve(failure(500, "server_error")));
      expect(errors()).toEqual(["error"]);
    } finally {
      fake.uninstall();
    }
  });

  it("a delete that its own timer sends while a flush waits for another reports its own failure", async () => {
    const first = deferred<ActionResult<unknown>>();
    state.remove.mockReturnValueOnce(first.promise).mockResolvedValueOnce(failure(500, "server_error"));
    const { result } = hook([P1, P2]);
    act(() => result.current.remove(P1.id));
    const flushed = result.current.flushDeletes();
    act(() => result.current.remove(P2.id));
    await act(() => vi.advanceTimersByTimeAsync(TOAST_ACTION_MS));

    expect(result.current.error).toEqual({ key: "common.saveFailed" });
    expect(result.current.photos).toEqual([P2]);
    await act(async () => first.resolve(listing([P2])));
    await expect(flushed).resolves.toEqual({ ok: true });
  });

  it("a delete still waiting is sent when the form unmounts", async () => {
    state.remove.mockResolvedValue(listing([P1]));
    const { result, unmount } = hook([P1, P2]);
    act(() => result.current.remove(P2.id));
    unmount();

    expect(state.remove).toHaveBeenCalledWith({ id: ID, photo: P2.id });
  });
});
