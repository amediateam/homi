import { type Locale, locales } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import type { ReactNode } from "react";
import { afterEach, expect, it, vi } from "vitest";

import { Faq } from "../components/landing/Faq";
import { OwnerAgentSwitch } from "../components/landing/OwnerAgentSwitch";
import { OwnersBlock } from "../components/landing/OwnersBlock";
import { type RentSnapshot, SavingsBlock } from "../components/landing/SavingsBlock";
import { getPins } from "../lib/landing-data";
import { pins } from "./fixtures/landing-data";

afterEach(() => {
  cleanup();
  vi.unstubAllEnvs();
});

function localized(locale: Locale, children: ReactNode) {
  return <NextIntlClientProvider locale={locale} messages={getLandingMessages(locale)} timeZone="UTC">
    {children}
  </NextIntlClientProvider>;
}

it.each(locales)("switches between two localized sets of three examples in %s", (locale) => {
  const { or2, ev, dist } = getLandingMessages(locale);
  render(localized(locale, <OwnerAgentSwitch locale={locale} />));
  expect(screen.getByRole("heading", { name: or2.title })).toBeTruthy();
  const toggle = screen.getByRole("switch", { name: `${or2.owner} ${or2.agent}` });
  const current = () => within(screen.getByRole("list"));
  expect(toggle.tagName).toBe("BUTTON");
  expect(toggle.getAttribute("aria-checked")).toBe("false");
  expect(toggle.title).toBe(or2.showAgents);
  expect(current().getAllByRole("listitem")).toHaveLength(3);
  expect(current().getByText(`$650 · ${dist.chilonzor}`)).toBeTruthy();
  expect(current().getByText(`$550 · ${dist.mirzo_ulugbek}`)).toBeTruthy();
  expect(current().getByText(`$850 · ${dist.yunusobod}`)).toBeTruthy();
  expect(current().getAllByText(ev.ownerSays)).toHaveLength(2);
  expect(current().getByText(ev.ownerTag)).toBeTruthy();
  const first = current().getAllByRole("listitem")[0];
  expect(first.textContent).toContain({ en: "2‑room", ru: "2‑комн.", uz: "2 xonali" }[locale]);
  if (locale === "ru") expect(first.textContent).toContain("2‑комн. · 60 м² · 1/7 эт.");
  toggle.focus();
  fireEvent.click(toggle);
  expect(document.activeElement).toBe(toggle);
  expect(toggle.getAttribute("aria-checked")).toBe("true");
  expect(toggle.title).toBe(or2.showOwners);
  expect(current().getAllByRole("listitem")).toHaveLength(3);
  expect(current().getByText(`$550 · ${dist.chilonzor}`)).toBeTruthy();
  expect(current().getByText(`$750 · ${dist.yakkasaroy}`)).toBeTruthy();
  expect(current().getByText(`$700 · ${dist.shayxontohur}`)).toBeTruthy();
  expect(current().getAllByRole("listitem")[1].textContent).toContain(ev.agentFee);
  expect(current().getAllByRole("listitem")[2].textContent).toContain(ev.agentSeen);
  expect(current().getAllByRole("listitem")[0].querySelector("b")?.textContent).toBe(ev.agentPhone.split("<b>")[1].split("</b>")[0]);
  expect(screen.getByRole("list").parentElement?.textContent).toContain(or2.lead.agent);
  fireEvent.click(toggle);
  expect(screen.getByRole("list").parentElement?.textContent).toContain(or2.lead.owner);
});

it.each(locales)("renders both fixed figures and the supplied owners address in %s", (locale) => {
  const { own } = getLandingMessages(locale);
  render(localized(locale, <OwnersBlock href="/owner-path/" />));
  const region = screen.getByRole("region", { name: own.h2 });
  expect(region.textContent).toContain(own.text);
  expect(region.textContent).toContain(own.kicker);
  expect([...region.querySelectorAll("b")].map((node) => node.textContent)).toEqual(["×11", "40%"]);
  expect(within(region).getByRole("link", { name: own.cta }).getAttribute("href")).toBe("/owner-path/");
});

it.each(locales)("renders two independent FAQ columns, the configured bot and the privacy answer in %s", (locale) => {
  const { faq } = getLandingMessages(locale);
  const { container } = render(localized(locale, <Faq botUsername="test_bot" />));
  const details = [...container.querySelectorAll("details")];
  expect(details).toHaveLength(10);
  expect(details.filter((item) => item.open)).toEqual([details[0]]);
  expect(details[0].parentElement?.childElementCount).toBe(5);
  expect(details[5].parentElement).not.toBe(details[0].parentElement);
  expect(details[0].textContent).toContain("@test_bot");
  for (const [index, item] of details.entries()) {
    expect(item.querySelector("summary")?.textContent).toBe(faq[`q${index}` as keyof typeof faq]);
  }
  const answer = details[8].querySelector("p")!.textContent;
  expect(answer).toBe(faq.a8);
  for (const fact of ["cookie", "Telegram ID", "90", "/privacy"]) expect(answer).toContain(fact);
  expect(answer).toContain({ ru: "номер визита", en: "visit number", uz: "tashrif raqamini" }[locale]);
  expect(answer).toContain({ ru: "в открытом виде", en: "in plain text", uz: "ochiq matn" }[locale]);
  fireEvent.click(details[9].querySelector("summary")!);
  expect(details.filter((item) => item.open)).toEqual([details[0], details[9]]);
  expect(container.querySelector("script")).toBeNull();
});

const rent: NonNullable<RentSnapshot> = {
  source: "stub",
  data: { ...pins, pins: [], bargains_week: 100, medians: [
    { district_code: "chilonzor", rooms: 2, median_usd: 600, n: 10 },
    { district_code: "mirobod", rooms: 2, median_usd: 725, n: 5 },
    { district_code: "mirobod", rooms: 1, median_usd: 510, n: 20 },
    { district_code: "sergeli", rooms: 1, median_usd: 415, n: 18 },
  ] },
};

it("switches rooms, districts, annual savings and explanations together", () => {
  const { container } = render(localized("en", <SavingsBlock locale="en" rent={rent} />));
  const districts = () => within(screen.getByRole("group", { name: "District" }));
  const rooms = within(screen.getByRole("group", { name: "Rooms" }));
  const total = () => container.querySelector(".savings-total strong")?.textContent;
  const sentence = () => container.querySelector(".savings-description")!.textContent;
  expect(container.querySelector("[data-demo-marker]")).toBeTruthy();
  expect(container.querySelector(".savings-week")!.textContent).toContain("100 apartments");
  expect(rooms.getByRole("button", { pressed: true }).textContent).toBe("2 rooms");
  expect(rooms.getByRole<HTMLButtonElement>("button", { name: "3 rooms" }).disabled).toBe(true);
  expect(districts().getAllByRole("button").map((button) => button.textContent)).toEqual(["Mirabad", "Chilanzar"]);
  expect(districts().getByRole("button", { pressed: true }).textContent).toBe("Chilanzar");
  expect(total()).toBe("$1,440");
  expect(sentence()).toContain("$600");
  expect(sentence()).toContain("$480");
  fireEvent.click(rooms.getByRole("button", { name: "1 room" }));
  expect(districts().getByRole("button", { pressed: true }).textContent).toBe("Mirabad");
  expect(total()).toBe("$1,200");
  fireEvent.click(districts().getByRole("button", { name: "Sergeli" }));
  expect(districts().getByRole("button", { pressed: true }).textContent).toBe("Sergeli");
  expect(total()).toBe("$1,020");
  expect(sentence()).toContain("1-room apartment in Sergeli");
  expect(sentence()).toContain("$330");
  fireEvent.click(rooms.getByRole("button", { name: "2 rooms" }));
  expect(total()).toBe("$1,740");
  expect(sentence()).toContain("$725");
});

it("keeps point medians out of the rendered row and hides a small week", async () => {
  vi.stubEnv("API_URL", "https://api.example.test/api/v1");
  vi.stubGlobal("fetch", vi.fn().mockResolvedValue(Response.json({ success: true, data: pins, meta: { source: "stub" } })));
  const result = await getPins("en", "rent");
  expect(result).not.toBeNull();
  const { container } = render(localized("en", <SavingsBlock locale="en" rent={result} />));
  expect(container.textContent).not.toContain("pt:");
  expect(container.textContent).not.toContain("fixture_unknown");
  const district = within(screen.getByRole("group", { name: "District" }));
  expect(district.getAllByRole("button").map((button) => button.textContent)).toEqual(["Chilanzar"]);
  expect(screen.getByRole("button", { name: "3 rooms", pressed: true })).toBeTruthy();
  expect(container.querySelector(".savings-week")).toBeNull();
});

it("distinguishes an empty median list from a missing API response", () => {
  const empty = { ...rent, data: { ...rent.data, medians: [] } };
  const { container, rerender } = render(localized("ru", <SavingsBlock locale="ru" rent={empty} />));
  expect(screen.queryByRole("group")).toBeNull();
  expect(container.querySelector(".savings-week")?.textContent).toContain("100 квартир");
  rerender(localized("ru", <SavingsBlock locale="ru" rent={null} />));
  expect(container.querySelector(".savings-total strong")?.textContent).toBe("$1\u00a0440");
  expect(container.querySelector(".savings-week, [data-demo-marker]")).toBeNull();
});
