import { describe, expect, it } from "vitest";

import { locales } from "@homi/config";

import brandWords from "../brand-words.json";
import { getLandingMessages, getMessages, mergeMessages, type MessageTree } from "../src";
import homiEn from "../messages/homi/en.json";
import legacyEn from "../messages/legacy/en.json";

function flatten(tree: MessageTree, prefix = ""): [string, string][] {
  return Object.entries(tree).flatMap(([key, value]) =>
    typeof value === "string" ? [[`${prefix}${key}`, value]] : flatten(value, `${prefix}${key}.`),
  );
}

describe("the merged landing catalogue", () => {
  const entries = Object.fromEntries(locales.map((locale) => [locale, flatten(getLandingMessages(locale))]));

  it("has the same leaf keys in ru, uz and en", () => {
    const keys = (locale: (typeof locales)[number]) => entries[locale].map(([key]) => key).sort();
    expect(keys("uz")).toEqual(keys("ru"));
    expect(keys("en")).toEqual(keys("ru"));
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
