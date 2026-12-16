import { readdirSync, readFileSync } from "node:fs";
import { join, relative } from "node:path";

import brandWords from "@homi/i18n/brand-words.json";
import { expect, it } from "vitest";

const landingRoot = join(import.meta.dirname, "..");
const brandFile = join(landingRoot, "lib", "brand.ts");
const skippedDirs = new Set(["node_modules", ".next", "tests", "e2e"]);
const privateFile =
  /^(?:\.env|envprod)|\.(?:env|dump|key|p12|pem|pfx|sql\.gz)$|^(?:\.npmrc|auth\.json|key\.md|oauth_creds\.json|settings\.local\.json)$/;

function sourceFiles(dir: string): string[] {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = join(dir, entry.name);
    if (path === brandFile || privateFile.test(entry.name)) return [];
    if (entry.isDirectory()) return skippedDirs.has(entry.name) ? [] : sourceFiles(path);
    return entry.isFile() ? [path] : [];
  });
}

it("finds no legacy brand words in landing sources outside lib/brand.ts", () => {
  const patterns = brandWords.patterns.map((pattern) => new RegExp(pattern, "iu"));
  const files = sourceFiles(landingRoot);
  const hits = files.flatMap((file) => {
    const content = readFileSync(file, "utf8");
    return patterns.some((pattern) => pattern.test(content)) ? [relative(landingRoot, file)] : [];
  });

  expect(files.length).toBeGreaterThan(0);
  expect(hits).toEqual([]);
});
