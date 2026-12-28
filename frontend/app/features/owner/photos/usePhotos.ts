"use client";

import { useCallback, useEffect, useRef, useState } from "react";

import { deleteOwnerPhoto, orderOwnerPhotos } from "@/lib/actions/owner";
import { useAction } from "@/lib/actions/useAction";
import { tg } from "@/lib/telegram";
import { currentToast, dismissToast, showToast, TOAST_ACTION_MS } from "@/lib/ui/toast";

import type { FlushResult } from "../form/autosave";
import type { OwnerPhoto } from "../normalize";
import { invalidateOwner, type OwnerListingBody, putOwnerListing } from "../store";
import { shrinkPhoto } from "./shrinkPhoto";
import { photoErrorKey, uploadPhoto } from "./upload";

/** A file of the batch on its way: waiting, uploading with its share, or answered. */
export interface UploadTile {
  key: string;
  status: "queued" | "uploading";
  progress: number;
}

export type PhotoError = { key: "own.photosMax"; n: number } | { key: "own.photoBad" | "own.photoBig" | "own.photoFailed" | "own.photoUnreadable" | "common.saveFailed" };

export interface Photos {
  /** The listing's photos without the ones deleted in this form and not yet sent. */
  photos: OwnerPhoto[];
  tiles: UploadTile[];
  /** The ids of photos that arrived in this batch, for their tick (1.5 s). */
  arrived: ReadonlySet<string>;
  busy: boolean;
  error: PhotoError | null;
  add: (files: readonly File[]) => Promise<void>;
  makeCover: (id: string) => Promise<void>;
  remove: (id: string) => void;
  /** Finish waiting deletes before uploading, continuing, publishing or closing. */
  flushDeletes: () => Promise<FlushResult>;
}

/** How long a new photo carries its tick. */
export const ARRIVED_MS = 1500;

/**
 * The photos of the questionnaire (WP-81, BR-APP-082, DEV-057, LB-APP-061): one batch at a time, files one by one,
 * cut to the free places of `limit` («Не больше N фото.»); each shrunk (a file the browser cannot read is skipped
 * with `own.photoUnreadable`) and sent with its progress; `409 owner_photo_limit` stops the batch, the media codes
 * show their text and the batch goes on. «Сделать обложкой» sends the full order with that id first. «Удалить фото»
 * frees the place at once. «Вернуть» lasts up to 6 s, until the delete is sent. A lock on any photo write stops the
 * batch and refreshes the listing (WP-113).
 */
export function usePhotos({
  listingId,
  photos: all,
  limit,
  onDisabled,
  texts,
}: {
  listingId: string;
  photos: readonly OwnerPhoto[];
  limit: number;
  onDisabled: () => void;
  /** The toast of a deleted photo: `own.photoDeleted` and «Вернуть», translated by the caller. */
  texts: { deleted: string; undo: string };
}): Photos {
  const order = useAction(orderOwnerPhotos);
  const remove = useAction(deleteOwnerPhoto);
  const [tiles, setTiles] = useState<UploadTile[]>([]);
  const [arrived, setArrived] = useState<ReadonlySet<string>>(new Set());
  const [hidden, setHidden] = useState<ReadonlySet<string>>(new Set());
  const [error, setError] = useState<PhotoError | null>(null);
  const busy = tiles.length > 0;
  const visible = all.filter((photo) => !hidden.has(photo.id));
  const pending = useRef(new Map<string, { timer: ReturnType<typeof setTimeout>; toastId: number | undefined }>());
  const upload = useRef<AbortController | null>(null);
  const disabled = useRef(false);
  /** False once the form is hidden or gone: files picked after that are not sent. */
  const shown = useRef(false);
  useEffect(() => {
    shown.current = true;
    disabled.current = false;
    return () => {
      shown.current = false;
      upload.current?.abort();
    };
  }, []);

  const disable = useCallback(() => {
    if (!disabled.current) {
      disabled.current = true;
      upload.current?.abort();
      setError(null);
      onDisabled();
    }
  }, [onDisabled]);

  const onLocked = useCallback(() => {
    upload.current?.abort();
    setError(null);
    invalidateOwner();
  }, []);

  const accept = useCallback((data: OwnerListingBody) => {
    putOwnerListing(data);
    invalidateOwner();
  }, []);

  /** The deletes on their way, by photo: `flushDeletes` waits for them too. */
  const sending = useRef(new Map<string, Promise<FlushResult>>());
  /** Those a flush waits for: it reports their failure once for the batch. Any other delete reports its own. */
  const awaited = useRef(new Set<string>());
  const send = useCallback(
    (photo: string) => {
      const waiting = pending.current.get(photo);
      if (waiting === undefined) {
        return;
      }
      clearTimeout(waiting.timer);
      pending.current.delete(photo);
      if (waiting.toastId !== undefined) {
        dismissToast("app", waiting.toastId);
      }
      const run = (async (): Promise<FlushResult> => {
        const result = await remove({ id: listingId, photo });
        if (result.ok) {
          accept(result.data);
          setError((current) => current?.key === "common.saveFailed" ? null : current);
          return { ok: true };
        }
        setHidden((set) => new Set([...set].filter((id) => id !== photo)));
        if (result.code === "owner_disabled") {
          disable();
          return { ok: false, error: "disabled" };
        }
        if (result.code === "owner_listing_locked") {
          onLocked();
          return { ok: false, error: "locked" };
        }
        if (!awaited.current.has(photo)) {
          tg.haptic.error();
          setError({ key: "common.saveFailed" });
        }
        return { ok: false, error: "failed" };
      })();
      sending.current.set(photo, run);
      void run.finally(() => {
        sending.current.delete(photo);
        awaited.current.delete(photo);
      });
      return run;
    },
    [remove, listingId, accept, onLocked, disable],
  );

  const flushDeletes = useCallback(async (): Promise<FlushResult> => {
    for (const photo of pending.current.keys()) {
      void send(photo);
    }
    for (const photo of sending.current.keys()) {
      awaited.current.add(photo);
    }
    const results = await Promise.all(sending.current.values());
    for (const error of ["disabled", "locked", "failed"] as const) {
      if (results.some((result) => !result.ok && result.error === error)) {
        if (error === "failed") {
          setError({ key: "common.saveFailed" });
        }
        return { ok: false, error };
      }
    }
    return { ok: true };
  }, [send]);

  const add = useCallback(
    async (files: readonly File[]) => {
      if (busy || files.length === 0 || !shown.current) {
        return;
      }
      tg.haptic.impact("light");
      const free = Math.max(0, limit - visible.length);
      const batch = files.slice(0, free);
      setError(files.length > free ? { key: "own.photosMax", n: limit } : null);
      const keys = batch.map((_, index) => `upload-${Date.now()}-${index}`);
      setTiles(keys.map((key) => ({ key, status: "queued", progress: 0 })));
      // Keep the grid busy while the server frees the places already visible to the owner.
      const controller = new AbortController();
      upload.current = controller;
      const { signal } = controller;
      const deleted = await flushDeletes();
      if (!deleted.ok) {
        // The photo is back and so is its place: the batch would end in «Не больше N фото.».
        if (deleted.error === "failed") {
          tg.haptic.error();
        }
        setTiles([]);
        return;
      }
      let known = new Set(all.map((photo) => photo.id));
      for (const [index, file] of batch.entries()) {
        if (signal.aborted) {
          break;
        }
        const key = keys[index]!;
        setTiles((list) => list.map((tile) => (tile.key === key ? { ...tile, status: "uploading" } : tile)));
        const photo = await shrinkPhoto(file);
        if (signal.aborted) {
          break;
        }
        if (photo === null) {
          setError({ key: "own.photoUnreadable" });
          setTiles((list) => list.filter((tile) => tile.key !== key));
          continue;
        }
        const result = await uploadPhoto(
          listingId,
          photo,
          (share) => setTiles((list) => list.map((tile) => (tile.key === key ? { ...tile, progress: share } : tile))),
          signal,
        );
        if (signal.aborted) {
          break;
        }
        setTiles((list) => list.filter((tile) => tile.key !== key));
        if (result.ok) {
          const fresh = (result.data.photos ?? []).map((item) => item.id).filter((id) => !known.has(id));
          known = new Set([...known, ...fresh]);
          setArrived((set) => new Set([...set, ...fresh]));
          setTimeout(() => setArrived((set) => new Set([...set].filter((id) => !fresh.includes(id)))), ARRIVED_MS);
          accept(result.data);
          continue;
        }
        if (result.code === "owner_listing_locked") {
          onLocked();
          break;
        }
        tg.haptic.error();
        if (result.code === "owner_disabled") {
          setTiles([]);
          disable();
          return;
        }
        const text = photoErrorKey(result);
        setError(text === "own.photosMax" ? { key: text, n: limit } : { key: text });
        if (result.code === "owner_photo_limit") {
          setTiles([]);
          return;
        }
      }
      setTiles([]);
    },
    [busy, limit, visible.length, all, flushDeletes, listingId, accept, onLocked, disable],
  );

  const makeCover = useCallback(
    async (id: string) => {
      tg.haptic.impact("light");
      // The full order the contract asks for: a photo hidden by a delete not sent yet stays, at the end.
      const visible = all.filter((photo) => !hidden.has(photo.id));
      const waiting = all.filter((photo) => hidden.has(photo.id));
      const ids = [id, ...visible.map((photo) => photo.id).filter((other) => other !== id), ...waiting.map((photo) => photo.id)];
      const result = await order({ id: listingId, ids });
      if (result.ok) {
        accept(result.data);
      } else if (result.code === "owner_listing_locked") {
        onLocked();
      } else if (result.code === "owner_disabled") {
        disable();
      } else {
        tg.haptic.error();
        setError({ key: "own.photoFailed" });
      }
    },
    [all, hidden, order, listingId, accept, onLocked, disable],
  );

  const removePhoto = useCallback(
    (photo: string) => {
      tg.haptic.impact("light");
      setHidden((set) => new Set([...set, photo]));
      const timer = setTimeout(() => void send(photo), TOAST_ACTION_MS);
      showToast({
        text: texts.deleted,
        action: texts.undo,
        run: () => {
          clearTimeout(timer);
          pending.current.delete(photo);
          setHidden((set) => new Set([...set].filter((id) => id !== photo)));
        },
      });
      pending.current.set(photo, { timer, toastId: currentToast()?.id });
    },
    [send, texts.deleted, texts.undo],
  );

  // The form unmounts: the deletes still waiting are sent now.
  const sendRef = useRef(send);
  useEffect(() => {
    sendRef.current = send;
  }, [send]);
  useEffect(() => {
    const waiting = pending.current;
    return () => {
      for (const photo of waiting.keys()) {
        void sendRef.current(photo);
      }
    };
  }, []);

  return { photos: visible, tiles, arrived, busy, error, add, makeCover, remove: removePhoto, flushDeletes };
}
