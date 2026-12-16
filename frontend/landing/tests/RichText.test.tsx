import { cleanup, render, screen } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, expect, it, vi } from "vitest";

import { getLandingMessages } from "@homi/i18n";

import { RichText } from "../components/RichText";

afterEach(cleanup);

it("renders paired ICU rich tags as elements and keeps interpolation as text", () => {
  const error = vi.fn();
  const { container } = render(
    <NextIntlClientProvider
      locale="en"
      timeZone="Asia/Tashkent"
      messages={{ hero: { title: "<b>Homes for {name}</b><br></br>Nearby" } }}
      onError={error}
    >
      <RichText message="hero.title" values={{ name: "<img src=x>" }} />
    </NextIntlClientProvider>,
  );

  expect(screen.getByText("Homes for <img src=x>").tagName).toBe("B");
  expect(container.querySelectorAll("br")).toHaveLength(1);
  expect(container.querySelector("img")).toBeNull();
  expect(screen.getByText("Nearby").textContent).toContain("Nearby");
  expect(error).not.toHaveBeenCalled();
});

it("renders the bot handle in about.line from the merged landing catalogue", () => {
  const bot = "HomiExampleBot";
  const { container } = render(
    <NextIntlClientProvider locale="en" messages={getLandingMessages("en")} timeZone="Asia/Tashkent">
      <RichText message="about.line" values={{ bot }} />
    </NextIntlClientProvider>,
  );

  expect(container.textContent).toContain(`@${bot}`);
});
