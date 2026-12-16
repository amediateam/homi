import { cleanup, render, screen, waitFor } from "@testing-library/react";
import { renderToString } from "react-dom/server";
import { afterEach, describe, expect, it } from "vitest";

import { BotLink } from "../components/BotLink";

afterEach(() => {
  cleanup();
  sessionStorage.clear();
});

describe("BotLink", () => {
  it("adds the visit after mount, keeping the server HTML and first render usable without it", async () => {
    sessionStorage.setItem("homi-visit", "abcd0123xy");
    const button = <BotLink botUsername="homi_example_bot" tag="Insta_1">Open Telegram</BotLink>;
    const initial = "https://t.me/homi_example_bot?start=s_web_insta_1";
    expect(renderToString(button)).toContain(`href="${initial}"`);

    render(button);
    const link = screen.getByRole("link", { name: "Open Telegram" });
    expect(link.getAttribute("href")).toBe(initial);
    await waitFor(() => expect(link.getAttribute("href")).toBe(`${initial}--vabcd0123xy`));
  });
});
