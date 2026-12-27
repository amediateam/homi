import { brand, locales, type Locale } from "@homi/config";
import { getLandingMessages } from "@homi/i18n";
import { cleanup, render, screen, within } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import type { ReactNode } from "react";
import { afterEach, expect, it } from "vitest";

import { OwnersPage } from "../components/landing/OwnersPage";
import { PrivacyPage } from "../components/landing/PrivacyPage";
import { sitePaths } from "../lib/links/site";

afterEach(cleanup);

const site = {
  ...brand, botUsername: "example_bot", supportUsername: "ExampleSupport", llmVendor: null, transcriptionVendor: null,
};

function translated(locale: Locale, children: ReactNode) {
  return (
    <NextIntlClientProvider locale={locale} messages={getLandingMessages(locale)} onError={(error) => { throw error; }}>
      {children}
    </NextIntlClientProvider>
  );
}

it.each(locales)("renders the %s owner page with the right current tab and untagged links", (locale) => {
  const { top, owners, foot } = getLandingMessages(locale);
  render(translated(locale, <OwnersPage site={site} locale={locale} availableLocales={locales} />));
  const tabs = within(screen.getByRole("navigation", { name: top.tabs_aria }));
  const active = tabs.getByRole("link", { current: "page" });
  expect(active.textContent).toBe(top.rent_out);
  expect(active.getAttribute("href")).toBe(sitePaths.owners[locale]);
  expect(tabs.getByRole("link", { name: top.rent }).getAttribute("href")).toBe(sitePaths.home[locale]);
  const column = within(screen.getByRole("navigation", { name: foot.owners._ }));
  expect(column.getByRole("link", { name: foot.owners.list }).getAttribute("href")).toBe(sitePaths.owners[locale]);
  const main = within(screen.getByRole("main"));
  expect(main.getByRole("heading", { level: 1 }).textContent).toBe(owners.title);
  expect(main.getAllByRole("listitem")).toHaveLength(3);
  expect(main.getAllByRole("term").map((term) => term.textContent))
    .toEqual([owners.via.replace("{brand}", site.name), owners.show]);
  expect(main.getAllByRole("definition").map((text) => text.textContent)).toEqual([owners.viaText, owners.showText]);
  expect(main.getByRole("heading", { name: owners.requests })).toBeTruthy();
  expect(main.getByRole("link", { name: owners.list }).getAttribute("href")).toBe("https://t.me/example_bot?startapp=owner_new");
  expect(main.getByRole("link", { name: owners.bot }).getAttribute("href")).toBe("https://t.me/example_bot?start=owner_new");
  expect(main.getByRole("link", { name: owners.privacy }).getAttribute("href")).toBe(sitePaths.privacy[locale]);
});

it.each(locales)("renders the %s policy, including the cabinet terms even when the cabinet is off", (locale) => {
  const { privacy, top } = getLandingMessages(locale);
  const { container, rerender } = render(translated(locale, <PrivacyPage site={site} locale={locale} ownerEnabled={false} metaAds={false} />));
  const main = screen.getByRole("main");
  expect(within(main).getAllByRole("heading", { level: 2 })).toHaveLength(5);
  expect(within(main).getByRole("heading", { level: 3, name: privacy.requests })).toBeTruthy();
  expect(container.querySelector("time")?.dateTime).toBe("2026-12-27");
  expect(main.textContent).toContain(privacy.operator.replace("{brand}", site.name));
  expect(main.textContent).toContain(new URL(site.siteUrl).host);
  expect(main.textContent).toContain(privacy.noModel.replace("{brand}", site.name));
  expect(main.textContent).toContain(privacy.botAnalytics);
  expect(privacy.botAnalytics).toMatch(/PostHog.*Telegram ID/);
  expect(main.textContent).toContain(privacy.botAnalyticsStatus);
  expect(privacy.botAnalyticsStatus).toContain("/privacy");
  expect(main.textContent).toContain(privacy.purpose);
  expect(privacy.purpose).toContain({ ru: "не продаём", uz: "sotmaymiz", en: "do not sell" }[locale]);
  expect(within(main).getByText(privacy.siteListing)).toBeTruthy();
  expect(main.textContent).toContain(privacy.retention);
  expect(main.textContent).toContain(privacy.answers);
  expect(main.textContent).toContain(privacy.delete);
  expect(privacy.delete).toContain("/privacy");
  expect(main.textContent).toContain(privacy.record);
  expect(main.textContent).toContain(privacy.safety);
  expect(main.textContent).toContain(privacy.location);
  expect(main.textContent).toContain(privacy.visit);
  expect(privacy.visit).toMatch(/IP.*\b14\b/);
  expect(main.textContent).toContain(privacy.copy);
  expect(privacy.retention).toMatch(/180.*90/);
  for (const text of [privacy.listingsKept, privacy.withdraw, privacy.withdrawn]) expect(main.textContent).toContain(text);
  expect(privacy.listingsKept).toMatch(/\b60\b.*\b90\b.*\b90\b/);
  expect(privacy.withdraw).toContain({ ru: "три года", uz: "uch yil", en: "three years" }[locale]);
  expect(privacy.withdrawn).toMatch(/\b14\b/);
  expect(privacy.answers).toContain("90");
  expect(privacy.backups).toMatch(/21.*30/);
  expect(main.textContent).toContain(privacy.backups);
  expect(main.textContent).not.toMatch(/Instagram|Facebook/);
  expect(within(main).getByRole("link", { name: "@ExampleSupport" }).getAttribute("href")).toBe("https://t.me/ExampleSupport");
  expect(within(main).getByRole("link", { name: privacy.home }).getAttribute("href")).toBe(sitePaths.home[locale]);
  expect(container.querySelector(`a[href="${sitePaths.owners[locale]}"]`)).toBeNull();
  expect(container.querySelector("#landing-language-hint")).toBeNull();

  const configured = { ...site, llmVendor: "Example AI", supportUsername: null };
  rerender(translated(locale, <PrivacyPage site={configured} locale={locale} ownerEnabled metaAds={false} />));
  expect(main.textContent).toContain("Example AI");
  expect(main.textContent).not.toContain(privacy.noModel.replace("{brand}", site.name));
  expect(main.textContent).toContain(privacy.unavailable);
  expect(main.querySelector('a[href*="t.me"]')).toBeNull();
  const tabs = screen.getByRole("navigation", { name: top.tabs_aria });
  expect(tabs.querySelector("[aria-current]")).toBeNull();
  expect(within(tabs).getByRole("link", { name: top.rent_out }).getAttribute("href")).toBe(sitePaths.owners[locale]);
});

const promises = {
  ru: {
    shifted: "сдвинутую", denied: "три года", block: /заблокировали, — 30 дней.*до конца этого дня/, encrypted: /шифр/i,
    account: "обычный аккаунт Telegram", review: "держат на проверке", linked: /связана с вашим аккаунтом, её можно удалить сразу.*Несвязанная запись ждёт этих 7 дней/,
    absent: /бот\S* поддержки|отдельн\S+ бот|12 месяцев|листаете|передаём этому сервису/i,
  },
  uz: {
    shifted: "surilgan", denied: "uch yil", block: /bloklaganini 30 kun.*oʻsha kun oxirigacha/, encrypted: /shifr/i,
    account: "Telegramdagi oddiy akkaunt", review: "tekshiruvda turgani", linked: /akkauntingizga bogʻlangan boʻlsa, uni darhol.*Bogʻlanmagan yozuv shu 7 kunni kutadi/,
    absent: /yordam boti|alohida bot|12 oy|varaqla|oʻsha xizmatga/i,
  },
  en: {
    shifted: "shifted", denied: "three years", block: /blocked you, for 30 days.*until the end of that day/, encrypted: /encrypt/i,
    account: "ordinary Telegram account", review: "held for review", linked: /linked to your account, you can delete it at once.*not linked waits for those 7 days/,
    absent: /support bot|separate (Telegram )?bot|12 months|scroll|to that service/i,
  },
} satisfies Record<Locale, Record<string, string | RegExp>>;

it.each(locales)("says in %s what is kept, for how long and who answers, and nothing of what is not built or off", (locale) => {
  const { privacy } = getLandingMessages(locale);
  const promise = promises[locale];
  render(translated(locale, <PrivacyPage site={site} locale={locale} ownerEnabled metaAds />));
  const main = screen.getByRole("main");
  const shown = (text: string) => within(main).getByText(text.replaceAll("{brand}", site.name)).textContent;

  expect(shown(privacy.safety)).toMatch(/\b180\b/);
  expect(shown(privacy.location)).toContain(promise.shifted);
  expect(shown(privacy.retention)).toContain(promise.denied);
  expect(shown(privacy.delete)).toMatch(/\b30\b/);
  expect(shown(privacy.record)).toMatch(promise.block);
  expect(shown(privacy.record)).not.toMatch(promise.encrypted);
  expect(shown(privacy.team)).toMatch(/\b10\b/);
  expect(shown(privacy.team)).toContain(promise.account);
  expect(shown(privacy.team)).toContain(promise.review);
  expect(shown(privacy.ads.delete)).toMatch(promise.linked);
  expect(main.textContent).not.toMatch(promise.absent);
});

it.each(locales)("discloses text and unmasked voice processing independently in %s", (locale) => {
  const { privacy } = getLandingMessages(locale);
  const policy = (llmVendor: string | null, transcriptionVendor: string | null) => translated(locale,
    <PrivacyPage site={{ ...site, llmVendor, transcriptionVendor }} locale={locale} ownerEnabled={false} metaAds={false} />,
  );
  const { rerender } = render(policy(null, null));
  const main = screen.getByRole("main");
  const none = privacy.noModel.replace("{brand}", site.name);
  const model = privacy.model.replace("{vendor}", "Text Provider");
  const voice = privacy.voice.replace("{vendor}", "Speech Provider");
  expect(voice).toContain({ ru: "без скрытия номеров", uz: "raqamlarini yashirmasdan", en: "without masking phone numbers" }[locale]);
  expect(voice).toContain({ ru: "бот не сохраняет", uz: "audioning oʻzini saqlamaydi", en: "does not store the audio" }[locale]);
  expect(main.textContent).toContain(none);
  expect(main.textContent).toContain(privacy.modelLog);
  for (const text of [false, true]) {
    for (const audio of [false, true]) {
      rerender(policy(text ? "Text Provider" : null, audio ? "Speech Provider" : null));
      expect(main.textContent?.includes(none)).toBe(!text && !audio);
      expect(main.textContent?.includes(model)).toBe(text);
      expect(main.textContent?.includes(voice)).toBe(audio);
      expect(within(main).getByText(privacy.modelLog)).toBeTruthy();
    }
  }
});

it.each(locales)("shows the %s ads section only while HOMI's Meta ads are disclosed", (locale) => {
  const { privacy } = getLandingMessages(locale);
  const policy = (metaAds: boolean) => translated(locale, <PrivacyPage site={site} locale={locale} ownerEnabled={false} metaAds={metaAds} />);
  const { rerender } = render(policy(false));
  const main = within(screen.getByRole("main"));
  expect(main.queryByRole("heading", { level: 2, name: privacy.ads.title })).toBeNull();
  expect(main.queryByRole("link", { name: /Meta/ })).toBeNull();

  rerender(policy(true));
  const section = main.getByRole("heading", { level: 2, name: privacy.ads.title }).closest("section")!;
  const text = section.textContent ?? "";
  expect(text).toContain(privacy.ads.click.replace("{site}", new URL(site.siteUrl).host));
  expect(text).toContain(privacy.ads.events);
  expect(text).toContain(privacy.ads.purpose.replace("{brand}", site.name));
  expect(text).toContain(privacy.ads.delete);
  expect(privacy.ads.click).toContain("fbclid");
  expect(privacy.ads.click).toMatch(/\b7\b.*\b1\b/);
  expect(privacy.ads.delete).toContain("/privacy");
  expect(privacy.ads.delete).toMatch(/\b21\b/);
  expect(text).not.toMatch(/[{}<>]/);
  const links = within(section).getAllByRole("link");
  expect(links.map((link) => link.getAttribute("href"))).toEqual(["https://www.facebook.com/privacy/policy/"]);
});
