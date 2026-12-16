import { cleanup, render, screen } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { renderToString } from "react-dom/server";
import { afterEach, describe, expect, it } from "vitest";

import { getLandingMessages } from "@homi/i18n";
import type { SourceDriver } from "@homi/types";

import { DemoMarker } from "../components/DemoMarker";

afterEach(cleanup);

function marker(source?: SourceDriver | null) {
  return (
    <NextIntlClientProvider locale="en" messages={getLandingMessages("en")} timeZone="Asia/Tashkent">
      <DemoMarker source={source} />
    </NextIntlClientProvider>
  );
}

describe("DemoMarker", () => {
  it("renders the translated label and description on the server for stub data", () => {
    const element = marker("stub");
    expect(renderToString(element)).toContain("Demo data");
    render(element);
    const label = screen.getByText("Demo data");
    const hintId = label.getAttribute("aria-describedby");
    expect(document.getElementById(hintId ?? "")?.textContent).toBe("This section still runs on test data");
  });

  it.each(["legacy", "native", undefined, null] as const)("hides the marker for %s", (source) => {
    const { container } = render(marker(source));
    expect(container.querySelector("[data-demo-marker]")).toBeNull();
  });
});
