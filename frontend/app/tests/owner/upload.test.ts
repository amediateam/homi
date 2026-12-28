import { afterEach, expect, it, vi } from "vitest";

import { uploadPhoto } from "@/features/owner/photos/upload";
import { reauthenticate } from "@/lib/session/bootstrap";

vi.mock("@/lib/session/bootstrap", () => ({ reauthenticate: vi.fn() }));

afterEach(() => {
  vi.restoreAllMocks();
});

it("does not retry a 401 if the upload was aborted during sign-in", async () => {
  const controller = new AbortController();
  const send = vi.spyOn(XMLHttpRequest.prototype, "send").mockImplementation(function (this: XMLHttpRequest) {
    Object.defineProperty(this, "status", { value: 401 });
    this.dispatchEvent(new Event("load"));
  });
  vi.mocked(reauthenticate).mockImplementationOnce(async () => {
    controller.abort();
    return true;
  });

  const result = await uploadPhoto("listing", new Blob(["jpeg"]), vi.fn(), controller.signal);

  expect(reauthenticate).toHaveBeenCalledOnce();
  expect(send).toHaveBeenCalledOnce();
  expect(result.ok).toBe(false);
});
