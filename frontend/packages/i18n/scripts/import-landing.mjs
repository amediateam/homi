#!/usr/bin/env node
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

import { escapeIcu } from "./import-legacy.mjs";

const LOCALES = /** @type {const} */ (["ru", "uz", "en"]);
const PLURAL_FORMS = {
  ru: ["one", "few", "many"],
  uz: ["other"],
  en: ["one", "other"],
};

/** @typedef {{ [key: string]: string | MessageTree }} MessageTree */

/**
 * Reads only the JSON in a copied landing catalogue.
 * @returns {unknown}
 */
export function parseLandingModule(/** @type {string} */ source) {
  const match = /^(?:\s*\/\/[^\r\n]*(?:\r\n|\n|\r))*\s*window\.LANDING_TEXTS\s*=\s*(\{[\s\S]*\})\s*;\s*$/.exec(source);
  if (!match) throw new Error("Expected window.LANDING_TEXTS = { … }; after the comments");
  return JSON.parse(match[1]);
}

/**
 * @param {string} text
 * @param {string} key
 */
function decodeEntities(text, key) {
  return text.replace(/&(#[^&;\s]*|[A-Za-z][A-Za-z0-9]*);?/g, (entity, body) => {
    if (!entity.endsWith(";")) throw new Error(`${key}: entity ${entity} is missing its semicolon`);
    if (body === "nbsp") return "\u00a0";

    const decimal = /^#([0-9]+)$/.exec(body);
    const hex = /^#[xX]([0-9a-fA-F]+)$/.exec(body);
    const code = decimal ? Number(decimal[1]) : hex ? Number.parseInt(hex[1], 16) : NaN;
    if (!Number.isInteger(code) || code > 0x10ffff || (code >= 0xd800 && code <= 0xdfff)) {
      throw new Error(`${key}: unsupported entity ${entity}`);
    }
    const decoded = String.fromCodePoint(code);
    if (/[{}<>]/.test(decoded)) throw new Error(`${key}: entity ${entity} decodes to ICU syntax`);
    return decoded;
  });
}

/** @param {string} text @param {string} key @param {boolean} inPlural */
function convertText(text, key, inPlural) {
  // Apply the tag allowlist to literal markup before decoding text entities.
  const parts = text.split(/(<(?:[A-Za-z/!?])[^<>]*>?)/g);
  let boldDepth = 0;
  let out = "";
  for (const [index, part] of parts.entries()) {
    if (index % 2 === 0) {
      out += escapeIcu(decodeEntities(part, key), inPlural);
    } else if (part === "<br>") {
      out += "<br></br>";
    } else if (part === "<b>") {
      boldDepth++;
      out += part;
    } else if (part === "</b>" && boldDepth > 0) {
      boldDepth--;
      out += part;
    } else {
      throw new Error(`${key}: unsupported or unmatched tag ${part}`);
    }
  }
  if (boldDepth > 0) throw new Error(`${key}: unclosed <b> tag`);
  return out;
}

/** @param {unknown} value @param {keyof typeof PLURAL_FORMS} locale @param {string} key */
function convertValue(value, locale, key) {
  const context = `${locale}.${key}`;
  if (typeof value === "string") return convertText(value, context, false);

  const forms = PLURAL_FORMS[locale];
  if (!Array.isArray(value) || value.length !== forms.length || !value.every((form) => typeof form === "string")) {
    throw new Error(`${context}: expected a string or ${forms.length} plural strings`);
  }
  const branches = forms.map((form, index) => convertText(value[index], `${context}.${form}`, true));
  const options = forms.map((form, index) => `${form} {${branches[index]}}`);
  if (locale === "ru") options.push(`other {${branches[2]}}`);
  return `{n, plural, ${options.join(" ")}}`;
}

/** @param {Record<string, unknown>} flat @param {keyof typeof PLURAL_FORMS} locale */
function buildLayer(flat, locale) {
  const keys = Object.keys(flat);
  const prefixes = new Set(keys.flatMap((key) => {
    const segments = key.split(".");
    if (segments.some((segment) => segment === "" || segment === "__proto__")) {
      throw new Error(`${locale}: invalid message path "${key}"`);
    }
    return segments.slice(1).map((_, index) => segments.slice(0, index + 1).join("."));
  }));
  const leafAndPrefix = keys.filter((key) => prefixes.has(key)).sort();
  /** @type {MessageTree} */
  const messages = Object.create(null);
  const changed = [];

  for (const key of keys) {
    const before = flat[key];
    const after = convertValue(before, locale, key);
    if (before !== after) changed.push({ key, before, after });

    const path = key.split(".");
    if (prefixes.has(key)) path.push("_");
    let node = messages;
    for (const segment of path.slice(0, -1)) {
      const child = node[segment];
      if (typeof child === "string") throw new Error(`${locale}: message path collision at "${key}"`);
      node = child ?? (node[segment] = Object.create(null));
    }
    const leaf = /** @type {string} */ (path.at(-1));
    if (Object.hasOwn(node, leaf)) throw new Error(`${locale}: message path collision at "${key}"`);
    node[leaf] = after;
  }
  return { messages, keys, leafAndPrefix, changed };
}

/** @param {unknown} value @returns {value is Record<string, unknown>} */
function isRecord(value) {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

/** @param {{ from: string, to: string, release: string }} options */
export function importLanding({ from, to, release }) {
  const source = parseLandingModule(readFileSync(from, "utf8"));
  if (!isRecord(source) || Object.keys(source).length !== LOCALES.length) {
    throw new Error("Expected exactly the ru, uz and en catalogues");
  }

  const layers = LOCALES.map((locale) => {
    const flat = source[locale];
    if (!isRecord(flat)) throw new Error(`Expected a catalogue object for ${locale}`);
    return { locale, ...buildLayer(flat, locale) };
  });
  const [reference] = layers;
  const keys = new Set(reference.keys);
  for (const layer of layers.slice(1)) {
    if (layer.keys.length !== keys.size || !layer.keys.every((key) => keys.has(key))) {
      throw new Error(`${layer.locale}: key set differs from ru`);
    }
  }

  // Validate every locale before writing the generated layer.
  mkdirSync(to, { recursive: true });
  const write = (/** @type {string} */ file, /** @type {unknown} */ value) =>
    writeFileSync(join(to, file), `${JSON.stringify(value, null, 2)}\n`);
  for (const layer of layers) write(`${layer.locale}.json`, layer.messages);
  write("keys.json", { release, keys: reference.keys });
  write("leaf-and-prefix.json", reference.leafAndPrefix);

  return { release, locales: layers.map(({ locale, changed }) => ({ locale, changed })) };
}

/** @param {ReturnType<typeof importLanding>} report */
export function formatReport(report) {
  const lines = [`# Landing catalogue import — ${report.release}`, ""];
  for (const { locale, changed } of report.locales) {
    lines.push(`## ${locale}`, "", `- Changed values (${changed.length})`);
    for (const { key, before, after } of changed) {
      lines.push(`  - \`${key}\` — ${JSON.stringify(before)} → ${JSON.stringify(after)}`);
    }
    lines.push("");
  }
  return lines.join("\n");
}

function main() {
  const args = process.argv.slice(2);
  const option = (/** @type {string} */ name) => {
    const index = args.indexOf(`--${name}`);
    const value = index === -1 ? undefined : args[index + 1];
    if (index !== -1 && (!value || value.startsWith("--"))) throw new Error(`Missing value for --${name}`);
    return value;
  };
  const from = option("from");
  const release = option("release");
  if (!from || !release) {
    console.error("Usage: node scripts/import-landing.mjs --from <copy> --release <name> [--to <dir>] [--report <file.md>]");
    process.exitCode = 2;
    return;
  }

  const to = resolve(option("to") ?? join(dirname(fileURLToPath(import.meta.url)), "../messages/landing"));
  const reportFile = option("report");
  const report = formatReport(importLanding({ from: resolve(from), to, release }));
  if (reportFile) writeFileSync(resolve(reportFile), report);
  console.log(report);
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  main();
}
