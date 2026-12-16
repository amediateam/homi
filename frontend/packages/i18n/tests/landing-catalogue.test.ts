import { describe, expect, it } from "vitest";

import { locales } from "@homi/config";

import brandWords from "../brand-words.json";
import overrideEn from "../messages/homi-landing/en.json";
import overrideRu from "../messages/homi-landing/ru.json";
import overrideUz from "../messages/homi-landing/uz.json";
import homiEn from "../messages/homi/en.json";
import landingEn from "../messages/landing/en.json";
import landingRu from "../messages/landing/ru.json";
import landingUz from "../messages/landing/uz.json";
import legacyEn from "../messages/legacy/en.json";
import { getLandingMessages, getMessages, mergeMessages, type MessageTree } from "../src";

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
  const demoKeys = new Set(["demo.label", "demo.hint"]);

  it.each(locales)("has only generated keys and the demo copy in %s", (locale) => {
    const generatedKeys = new Set(flatten(generated[locale]).map(([key]) => key));
    const strayKeys = flatten(overrides[locale])
      .map(([key]) => key)
      .filter((key) => !generatedKeys.has(key) && !demoKeys.has(key));

    expect(strayKeys).toEqual([]);
  });

  it.each(locales)("preserves ICU arguments and allows adding bot in %s", (locale) => {
    const base = new Map(flatten(generated[locale]));

    for (const [key, value] of flatten(overrides[locale])) {
      const expected = icuArguments(base.get(key) ?? "");
      const actual = icuArguments(value);
      if (!expected.has("bot")) actual.delete("bot");
      expect(actual, key).toEqual(expected);
    }
  });
});

describe("the merged landing catalogue", () => {
  const entries = Object.fromEntries(locales.map((locale) => [locale, flatten(getLandingMessages(locale))]));

  it("has the same leaf keys in ru, uz and en", () => {
    const keys = (locale: (typeof locales)[number]) => entries[locale].map(([key]) => key).sort();
    expect(keys("uz")).toEqual(keys("ru"));
    expect(keys("en")).toEqual(keys("ru"));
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

  it("adds the demo copy and leaves the Mini App's overlapping owner tree intact", () => {
    expect(getLandingMessages("en").demo).toEqual(homiEn.demo);
    // The Mini App also offers ru as a fallback, tested in messages.test.ts.
    const appOwner = mergeMessages(legacyEn.own, homiEn.own);
    expect(getMessages("en").own).toMatchObject(appOwner);
    expect(getMessages("en")).not.toHaveProperty("vit");
  });
});
