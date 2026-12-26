import { readFileSync } from "node:fs";

import { describe, expect, it } from "vitest";

import { locales } from "@homi/config";

import brandWords from "../brand-words.json";
import overrideEn from "../messages/homi-landing/en.json";
import overrideRu from "../messages/homi-landing/ru.json";
import overrideUz from "../messages/homi-landing/uz.json";
import homiEn from "../messages/homi/en.json";
import homiRu from "../messages/homi/ru.json";
import homiUz from "../messages/homi/uz.json";
import landingEn from "../messages/landing/en.json";
import landingRu from "../messages/landing/ru.json";
import landingUz from "../messages/landing/uz.json";
import legacyEn from "../messages/legacy/en.json";
import legacyRu from "../messages/legacy/ru.json";
import legacyUz from "../messages/legacy/uz.json";
import { getLandingMessages, getMessages, mergeMessages, type MessageTree } from "../src";

const referenceEn = JSON.parse(readFileSync(
  new URL("../../../../backend/resources/fixtures/v1/reference/default.en.json", import.meta.url),
  "utf8",
)) as { cities: { code: string; districts: { code: string; name: string }[] }[] };

function flatten(tree: MessageTree, prefix = ""): [string, string][] {
  return Object.entries(tree).flatMap(([key, value]) =>
    typeof value === "string" ? [[`${prefix}${key}`, value]] : flatten(value, `${prefix}${key}.`),
  );
}

function icuArguments(message: string): Set<string> {
  const names = new Set<string>();
  const optionLists: boolean[] = [];
  // Skip quoted literals. A brace inside an option list opens a message branch.
  const tokens =
    /''|'(?=[{}<>#])(?:[^']|'')*'|\{\s*([^\p{White_Space}\p{Pattern_Syntax}]+)\s*(?=[,}])(?:,\s*(plural|selectordinal|select)\s*,)?|[{}]/gu;
  for (const [token, name, selector] of message.matchAll(tokens)) {
    if (token.startsWith("{")) {
      const isBranch = optionLists.at(-1);
      if (name && !isBranch) names.add(name);
      optionLists.push(Boolean(selector) && !isBranch);
    } else if (token === "}") {
      optionLists.pop();
    }
  }
  return names;
}

describe("the landing overrides", () => {
  const generated = { ru: landingRu, uz: landingUz, en: landingEn };
  const overrides = { ru: overrideRu, uz: overrideUz, en: overrideEn };
  const homiOnlyKeys = new Map<string, string[]>([
    ["demo.label", []],
    ["demo.hint", []],
    ["lang.name", []],
    ["lang.hint", []],
    ["errors.notFound", []],
    ["errors.error", []],
    ["errors.retry", []],
    ["errors.home", []],
    ["foot.copyright", ["year", "brand"]],
    ["foot.instagram", []],
    ["foot.map", []],
    ["phone.flat", ["n"]],
    ["phone.displayOnly", []],
    ["phone.perMonth", []],
    ["phone.marketSame", []],
    ["phone.marketDelta", ["delta"]],
    ["owners.meta.title", ["brand"]],
    ["owners.meta.desc", ["brand"]],
    ["owners.title", []],
    ["owners.lead", []],
    ["owners.open", ["brand"]],
    ["owners.details", []],
    ["owners.publish", []],
    ["owners.contact", []],
    ["owners.via", ["brand"]],
    ["owners.viaText", []],
    ["owners.show", []],
    ["owners.showText", []],
    ["owners.requests", []],
    ["owners.requestsText", []],
    ["owners.privacy", []],
    ["owners.list", []],
    ["owners.bot", []],
    ["dist.yangi_toshkent", []],
  ]);

  it.each(locales)("has only generated keys and known HOMI additions in %s", (locale) => {
    const generatedKeys = new Set(flatten(generated[locale]).map(([key]) => key));
    const strayKeys = flatten(overrides[locale])
      .map(([key]) => key)
      .filter((key) => !generatedKeys.has(key) && !homiOnlyKeys.has(key));

    expect(strayKeys).toEqual([]);
  });

  it.each(locales)("preserves ICU arguments and allows adding bot in %s", (locale) => {
    const base = new Map(flatten(generated[locale]));

    for (const [key, value] of flatten(overrides[locale])) {
      const original = base.get(key);
      const expected = original === undefined ? new Set(homiOnlyKeys.get(key)) : icuArguments(original);
      const actual = icuArguments(value);
      if (!expected.has("bot")) actual.delete("bot");
      expect(actual, key).toEqual(expected);
    }
  });

  const tashkentNames = Object.fromEntries(
    referenceEn.cities
      .filter(({ code }) => code === "tashkent")
      .flatMap(({ districts }) => districts.map(({ code, name }) => [code, name])),
  );

  it("matches all English Tashkent district labels to the reference fixture", () => {
    expect(getLandingMessages("en").dist).toEqual({ ...tashkentNames, yangi_toshkent: "Yangi Toshkent" });
    const changed = Object.entries(landingEn.dist)
      .filter(([code, name]) => tashkentNames[code] !== name)
      .map(([code]) => code);
    expect(Object.keys(overrideEn.dist)).toEqual([...changed, "yangi_toshkent"]);
  });

  it.each([
    ["dist.shayxontohur", "shayxontohur", "Shaykhantakhur"],
    ["faq.a2", "chilonzor", "Chilonzor"],
  ] as const)("uses the reference district spelling in %s and preserves the rest of the value", (key, code, oldName) => {
    const before = new Map(flatten(landingEn)).get(key);
    const referenceName = tashkentNames[code];
    expect(before).toContain(oldName);
    expect(referenceName).toBeDefined();
    expect(new Map(flatten(overrideEn)).get(key)).toBe(before?.replaceAll(oldName, referenceName));
  });
});

describe("the merged landing catalogue", () => {
  const entries = Object.fromEntries(locales.map((locale) => [locale, flatten(getLandingMessages(locale))]));

  it("has the same leaf keys in ru, uz and en", () => {
    const keys = (locale: (typeof locales)[number]) => entries[locale].map(([key]) => key).sort();
    expect(keys("uz")).toEqual(keys("ru"));
    expect(keys("en")).toEqual(keys("ru"));
  });

  it.each(["uz", "en"] as const)("keeps every privacy placeholder in %s", (locale) => {
    const args = (language: "ru" | "uz" | "en") =>
      Object.fromEntries(flatten(getLandingMessages(language).privacy).map(([key, value]) => [key, icuArguments(value)]));
    expect(args(locale)).toEqual(args("ru"));
  });

  it("uses bot in the same messages in ru, uz and en", () => {
    const botKeys = (locale: (typeof locales)[number]) => entries[locale]
      .filter(([, value]) => icuArguments(value).has("bot"))
      .map(([key]) => key)
      .sort();

    expect(botKeys("ru")).toEqual(["about.line", "faq.a0"]);
    expect(botKeys("uz")).toEqual(botKeys("ru"));
    expect(botKeys("en")).toEqual(botKeys("ru"));
  });

  it.each(locales)("has no legacy brand words in %s", (locale) => {
    const patterns = brandWords.patterns.map((pattern) => new RegExp(pattern, "i"));
    const violations = entries[locale].flatMap(([key, value]) =>
      patterns.filter((pattern) => pattern.test(value)).map((pattern) => `${key} — ${pattern.source}`),
    );
    expect(violations).toEqual([]);
  });

  it("adds the English demo copy", () => {
    expect(getLandingMessages("en").demo).toEqual(homiEn.demo);
  });

  it.each([
    ["ru", legacyRu.own, homiRu.own],
    ["en", legacyEn.own, homiEn.own],
    ["uz", legacyUz.own, homiUz.own],
  ] as const)("keeps the Mini App's exact owner tree in %s", (locale, legacyOwner, homiOwner) => {
    const fallback = mergeMessages(legacyRu.own, homiRu.own);
    const appOwner = mergeMessages(fallback, mergeMessages(legacyOwner, homiOwner));
    expect(getMessages(locale).own).toEqual(appOwner);
    expect(getMessages(locale)).not.toHaveProperty("vit");
  });
});
