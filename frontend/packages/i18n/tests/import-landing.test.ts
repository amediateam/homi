import { execFileSync } from "node:child_process";
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";

import { afterEach, beforeEach, describe, expect, it } from "vitest";

import { formatReport, importLanding, parseLandingModule } from "../scripts/import-landing.mjs";

const fixture = fileURLToPath(new URL("./fixtures/landing-i18n.sample.js", import.meta.url));
const source = readFileSync(fixture, "utf8");

describe("landing catalogue importer", () => {
  let scratch: string;
  let to: string;

  beforeEach(() => {
    scratch = mkdtempSync(join(tmpdir(), "homi-import-landing-"));
    to = join(scratch, "messages");
  });

  afterEach(() => rmSync(scratch, { recursive: true, force: true }));

  const read = (file: string) => JSON.parse(readFileSync(join(to, file), "utf8"));
  const importSample = () => importLanding({ from: fixture, to, release: "sample" });

  function importVariant(text: string) {
    const from = join(scratch, "variant.js");
    writeFileSync(from, text);
    return importLanding({ from, to, release: "sample" });
  }

  it("writes dotted paths, keeps a prefix leaf under _, and records the release keys", () => {
    importSample();
    expect(read("keys.json")).toEqual({
      release: "sample",
      keys: ["card", "card.title", "card.facts.room", "card.count", "card.name", "card.note"],
    });
    expect(read("leaf-and-prefix.json")).toEqual(["card"]);
    expect(read("ru.json")).toMatchObject({
      card: { _: "Карточка", facts: { room: "2\u2011комн.\u00a0рядом" } },
    });
  });

  it("converts all three plural shapes to ICU using the third Russian form for other", () => {
    importSample();
    expect(read("ru.json").card.count).toBe("{n, plural, one {{n} дом} few {{n} дома} many {{n} домов} other {{n} домов}}");
    expect(read("uz.json").card.count).toBe("{n, plural, other {{n} uy}}");
    expect(read("en.json").card.count).toBe("{n, plural, one {{n} home} other {{n} homes}}");
  });

  it("decodes decimal and hex entities and emits paired rich tags", () => {
    importSample();
    expect(read("en.json").card.title).toBe("<b>Homes</b><br></br>Nearby");
    expect(read("en.json").card.facts.room).toBe("2\u2011room\u00a0home");
    expect(read("uz.json").card.facts.room).toBe("2\u2011xona\u00a0yaqin");
  });

  it.each(["&#123;", "&#x7d;", "&#60;", "&#x3E;"])("rejects the ICU syntax entity %s", (entity) => {
    expect(() => importVariant(source.replace("&nbsp;", entity)))
      .toThrow(`ru.card.facts.room: entity ${entity} decodes to ICU syntax`);
    expect(existsSync(to)).toBe(false);
  });

  it.each(["&copy", "&nbsp", "&#8209", "&#x2011"])("rejects the unterminated entity %s", (entity) => {
    expect(() => importVariant(source.replace("&nbsp;", `${entity} `)))
      .toThrow(`ru.card.facts.room: entity ${entity} is missing its semicolon`);
    expect(existsSync(to)).toBe(false);
  });

  it("keeps a literal ampersand surrounded by spaces", () => {
    importVariant(source.replace("Don't change this.", "Homes & apartments"));
    expect(read("en.json").card.note).toBe("Homes & apartments");
  });

  it("escapes ICU braces, adjacent apostrophes and plural # while preserving arguments and ordinary apostrophes", () => {
    importVariant(source
      .replace("It's {name}'s marker: {1, 2}.", "It's {name}'s marker: '{1, 2}.")
      .replace("{n} homes", "{n} homes #"));
    expect(read("en.json").card.name).toBe("It's {name}'s marker: '''{'1, 2'}'.");
    expect(read("en.json").card.count).toBe("{n, plural, one {{n} home} other {{n} homes '#'}}");
    expect(read("en.json").card.note).toBe("Don't change this.");
    expect(read("uz.json").card.note).toBe("O\u02bbzbekcha ma\u02bclumot.");
  });

  it("reports every changed value, including converted plural arrays", () => {
    const report = importSample();
    expect(report.locales.map(({ locale, changed }) => [locale, changed.map(({ key }) => key)])).toEqual([
      ["ru", ["card.title", "card.facts.room", "card.count", "card.name"]],
      ["uz", ["card.title", "card.facts.room", "card.count"]],
      ["en", ["card.title", "card.facts.room", "card.count", "card.name"]],
    ]);
    expect(formatReport(report)).toContain('`card.title` — "<b>Homes</b><br>Nearby" → "<b>Homes</b><br></br>Nearby"');
  });

  it.each([
    ["&nbsp;", "&unknown;", /ru\.card\.facts\.room.*entity &unknown;/],
    ["&#8209;", "&#x110000;", /ru\.card\.facts\.room.*entity/],
    ["<b>Квартиры</b>", "<i>Italic</i>", /ru\.card\.title.*tag <i>/],
    ["<b>Квартиры</b>", '<b class="test">Квартиры</b>'.replaceAll('"', '\\"'), /ru\.card\.title.*tag <b class/],
    ["</b><br>Рядом", "<br>Рядом", /ru\.card\.title.*unclosed/],
    ['"{n} дом", "{n} дома", "{n} домов"', '"{n} дом", "{n} домов"', /ru\.card\.count.*3 plural strings/],
    ['"card.note": "Don\'t change this."', '"card.extra": "Extra"', /en: key set differs/],
  ] as const)("rejects invalid content replacing %s before writing files", (before, after, error) => {
    expect(() => importVariant(source.replace(before, after))).toThrow(error);
    expect(existsSync(to)).toBe(false);
  });

  it("accepts only JSON in the assignment and never accepts surrounding code", () => {
    expect(() => parseLandingModule(source.replace('"Card"', "window.sideEffect()"))).toThrow(SyntaxError);
    expect(() => parseLandingModule(source + "window.sideEffect();")).toThrow(/Expected window\.LANDING_TEXTS/);
    expect(() => parseLandingModule("window.sideEffect();\n" + source)).toThrow(/Expected window\.LANDING_TEXTS/);
  });

  it("accepts the documented CLI arguments and can save the report", () => {
    const script = fileURLToPath(new URL("../scripts/import-landing.mjs", import.meta.url));
    const file = join(scratch, "report.md");
    const stdout = execFileSync(process.execPath, [script, "--from", fixture, "--release", "cli", "--to", to, "--report", file], {
      encoding: "utf8",
    });
    expect(read("keys.json").release).toBe("cli");
    const report = readFileSync(file, "utf8");
    expect(report).toContain("# Landing catalogue import — cli");
    expect(stdout).toContain(report);
  });
});
