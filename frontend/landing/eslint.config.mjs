import { defineConfig, globalIgnores } from "eslint/config";
import nextVitals from "eslint-config-next/core-web-vitals";
import nextTs from "eslint-config-next/typescript";

const eslintConfig = defineConfig([
  ...nextVitals,
  ...nextTs,
  {
    // @homi/testing is dev only (WP-03): test files may import it, product code may not.
    files: ["**/*.{js,jsx,mjs,cjs,ts,tsx,mts,cts}"],
    ignores: ["**/*.test.{ts,tsx}", "**/*.spec.{ts,tsx}", "e2e/**"],
    rules: {
      "no-restricted-imports": [
        "error",
        {
          patterns: [
            {
              group: ["@homi/testing", "@homi/testing/*"],
              message: "@homi/testing is dev only: import it from test files (*.test.ts[x], e2e/**) alone.",
            },
          ],
        },
      ],
    },
  },
  {
    // No raw HTML in React (WP-70): dangerouslySetInnerHTML turns a string into markup and script. The files
    // below are the only ones allowed to use it, each for a string no request, user or API value reaches. `[` is escaped,
    // or the glob would read `[locale]` as a set of letters.
    files: ["**/*.{js,jsx,mjs,cjs,ts,tsx,mts,cts}"],
    ignores: [
      "app/\\[locale\\]/layout.tsx", // displayBootScript of lib/motion/display.ts
      "components/JsonLd.tsx", // JSON-LD of the brand's configuration, every `<` escaped
      "components/landing/LangHint.tsx", // languageBootScript, built from fixed paths and pure helpers
    ],
    rules: {
      "no-restricted-syntax": [
        "error",
        {
          selector:
            "JSXAttribute[name.name='dangerouslySetInnerHTML'], Property[key.name='dangerouslySetInnerHTML'], Property[key.value='dangerouslySetInnerHTML']",
          message:
            "No dangerouslySetInnerHTML: render text as text. A constant script needs a reviewed entry in this rule's `ignores` (WP-70).",
        },
      ],
    },
  },
  // Override default ignores of eslint-config-next.
  globalIgnores([
    // Default ignores of eslint-config-next:
    ".next/**",
    "out/**",
    "build/**",
    "next-env.d.ts",
  ]),
]);

export default eslintConfig;
