import { execFileSync } from "node:child_process";

import { defineConfig } from "@playwright/test";

/**
 * End-to-end tests (WP-03). Without `E2E_BASE_URL` Playwright builds and starts `app` on port 3001; with it the
 * suite runs against that address (for example `https://app.homi.loc` of the local stack). Specs import `test` from
 * `@homi/testing/playwright`, whose guard fails a test that sends a request to an external host.
 *
 * - The Mini App's projects (WP-33, DEC-44): every launch takes the session mode and Telegram profile of its project
 *   (`metadata.profile`, read by `launchApp` of `@homi/testing/playwright`) unless the spec names its own.
 *   - `miniapp-cookie`: every spec, cookie mode, a 390 × 844 touch phone with the fake's default profile.
 *   - `miniapp-header`: header mode on Telegram Web (`weba`), every test that does not name its mode (DEC-101). A
 *     spec that is about the modes loops over both and names the mode in the title (`(cookie mode)`, `header mode:`):
 *     both run in `miniapp-cookie`, so this project leaves them out instead of running them again.
 *   - Only with `E2E_FULL=1`, the manual run before a pass inside Telegram (DEC-100, `workflow_dispatch`):
 *     `miniapp-ios` (WebKit; `@smoke`, `@gesture`), `miniapp-desktop` (420 × 720 mouse; `@smoke`), `miniapp-old`
 *     (Telegram 6.0; `@gates`), `miniapp-locales` and `miniapp-dark` (`@render`), and `perf`: the manual run's tests
 *     of the performance budget (`@perf` in `app/e2e/perf/`, WP-33 rows 1, 2 and 7 to 10), each throttling its own
 *     page as its row asks (CPU × 4 and slow 4G, `app/e2e/support/perf.ts`), with no trace recording to disturb the
 *     timings; every other project leaves `@perf` out. The unthrottled rows (`@budget`, rows 3 to 6) run in
 *     `miniapp-cookie` and `miniapp-header`. `app/scripts/check-budgets.mjs` judges what a run measured, right after it.
 * - `landing-desktop`, `landing-phone`: the WP-61 landing specs on port 3000, in every run.
 * - `landing-ios`: the same specs on the phone in WebKit, only with `E2E_FULL=1` as the other clients' projects above.
 *   Playwright's WebKit is not Safari on an iPhone: it does not replace a look at a real one.
 * - Tests tagged `@flaky` are left out of CI runs (`15` §5.5).
 * - Tests tagged `@radars-off` (WP-30, DEC-51) need an API with radars switched off (`RADAR_CREATION_ENABLED=false` in
 *   its env), unlike the default run's: they run only with `E2E_RADARS_OFF=1`, and then alone. Tests tagged
 *   `@owner-off` (WP-81, DEC-81) run with them: that API also leaves `OWNER_CABINET_ENABLED` unset, while the default
 *   run's has the cabinet on. The switch is an env
 *   value of this file because a CLI `--grep` filters in addition to the config's `grepInvert`, never instead of it.
 * - Tests tagged `@analytics` (WP-32, WP-61) need a build with a PostHog key: with `E2E_ANALYTICS=1` the app and the
 *   landing are built with a fake key and the unroutable host `ANALYTICS_HOST`, which the specs answer themselves, and
 *   only those tests run. Of the app's builds that one alone also has a bot's name, without which a listing has no
 *   share link: the share strip's spec (WP-93) carries the tag for it.
 *   Every other run has no key, so no PostHog code is loaded at all (developer's choice of 2026-11-21: a step of the
 *   existing e2e job, not a job of its own).
 */
const baseURL = process.env.E2E_BASE_URL ?? "http://localhost:3001";
const landingBaseURL = "http://127.0.0.1:3000";
const ci = Boolean(process.env.CI);
const radarsOff = process.env.E2E_RADARS_OFF === "1";
const analytics = process.env.E2E_ANALYTICS === "1";
/** The manual run (DEC-100): the projects of other clients. */
const full = process.env.E2E_FULL === "1";
/** `app/scripts/e2e-coverage.mjs` lists every test of every run, the special runs' tags included (WP-33). */
const listAll = process.env.E2E_LIST_ALL === "1";
/** A test that chose its session mode itself (DEC-101): it runs in `miniapp-cookie` only. */
const NAMES_ITS_MODE = /\b(?:cookie|header) mode\b/;
/** The throttled performance tests (WP-33): the `perf` project's alone. */
const PERF = /@perf/;

/** The tags each run leaves out (`@flaky` on CI only); the special runs keep only their own tags. */
const grepInvert = listAll
  ? undefined
  : radarsOff || analytics
    ? ci
      ? /@flaky/
      : undefined
    : ci
      ? /@radars-off|@owner-off|@analytics|@flaky/
      : /@radars-off|@owner-off|@analytics/;

const miniapp = { testDir: "./app/e2e" } as const;
const landing = { testDir: "./landing/e2e" } as const;
const phone = { viewport: { width: 390, height: 844 }, deviceScaleFactor: 1, isMobile: true, hasTouch: true, locale: "ru-RU" } as const;
/** The PostHog host of the `@analytics` builds: never resolvable, answered by each app's `e2e/analytics.spec.ts`. */
const ANALYTICS_HOST = "https://posthog.e2e.invalid";
/** What both apps are built with in the `@analytics` run, and in no other. */
const analyticsEnv: Record<string, string> = analytics
  ? { NEXT_PUBLIC_POSTHOG_KEY: "phc_e2e_fake_key", NEXT_PUBLIC_POSTHOG_HOST: ANALYTICS_HOST }
  : {};

/**
 * The app server signs in through the API (WP-21): CI starts the API on stubs and sets `API_URL`; on a developer
 * machine it is the local stack, whose mkcert certificate Node trusts through `NODE_EXTRA_CA_CERTS`.
 */
function serverEnv(): Record<string, string> {
  const env: Record<string, string> = {
    API_URL: process.env.API_URL ?? "https://api.homi.loc/api/v1",
    // The map's raster fallback (WP-27): without it the CSP stops tile fetches before the guard of
    // `@homi/testing/playwright` or a spec's own route can answer them.
    CSP_TILE_HOSTS: process.env.CSP_TILE_HOSTS ?? "https://tile.openstreetmap.org",
    ...analyticsEnv,
  };
  if (analytics) {
    env.CSP_ANALYTICS_HOSTS = ANALYTICS_HOST;
    env.NEXT_PUBLIC_TELEGRAM_BOT_USERNAME = "homi_ci_bot";
  }
  if (!ci && process.env.NODE_EXTRA_CA_CERTS === undefined) {
    try {
      env.NODE_EXTRA_CA_CERTS = `${execFileSync("mkcert", ["-CAROOT"], { encoding: "utf8" }).trim()}/rootCA.pem`;
    } catch {
      // No mkcert: the specs that sign in fail with 502 and say so.
    }
  }
  return env;
}

const miniappEnv = serverEnv();
const { API_URL, NODE_EXTRA_CA_CERTS } = miniappEnv;

export default defineConfig({
  forbidOnly: ci,
  retries: 0,
  workers: ci ? 1 : undefined,
  reporter: ci ? [["list"], ["html", { open: "never" }]] : "list",
  grep: listAll ? undefined : radarsOff ? /@radars-off|@owner-off/ : analytics ? /@analytics/ : undefined,
  grepInvert,
  use: {
    baseURL,
    trace: "retain-on-failure",
  },
  projects: [
    {
      name: "miniapp-cookie",
      ...miniapp,
      // A project's `grepInvert` replaces the config's, so the run's own exclusions come along.
      grepInvert: listAll ? undefined : grepInvert ? [grepInvert, PERF] : PERF,
      use: { browserName: "chromium", ...phone },
      metadata: { profile: { sessionMode: "cookie" } },
    },
    {
      name: "miniapp-header",
      ...miniapp,
      grepInvert: grepInvert ? [grepInvert, NAMES_ITS_MODE, PERF] : [NAMES_ITS_MODE, PERF],
      use: { browserName: "chromium", ...phone },
      metadata: { profile: { sessionMode: "header", platform: "weba" } },
    },
    ...(full && !radarsOff && !analytics
      ? [
          {
            name: "miniapp-ios",
            ...miniapp,
            grep: /@smoke|@gesture/,
            use: { browserName: "webkit" as const, ...phone },
            metadata: { profile: { sessionMode: "cookie", platform: "ios" } },
          },
          {
            name: "miniapp-desktop",
            ...miniapp,
            grep: /@smoke/,
            use: { browserName: "chromium" as const, viewport: { width: 420, height: 720 }, locale: "ru-RU" },
            metadata: { profile: { sessionMode: "cookie", platform: "tdesktop" } },
          },
          {
            name: "miniapp-old",
            ...miniapp,
            grep: /@gates/,
            use: { browserName: "chromium" as const, ...phone },
            metadata: { profile: { sessionMode: "cookie", platform: "android", version: "6.0" } },
          },
          {
            name: "miniapp-locales",
            ...miniapp,
            grep: /@render/,
            use: { browserName: "chromium" as const, ...phone },
            metadata: { profile: { sessionMode: "cookie", platform: "android" }, locales: ["uz", "en"] },
          },
          {
            name: "miniapp-dark",
            ...miniapp,
            grep: /@render/,
            use: { browserName: "chromium" as const, ...phone, colorScheme: "dark" as const },
            metadata: { profile: { sessionMode: "cookie", platform: "android", colorScheme: "dark" } },
          },
          {
            name: "perf",
            testDir: "./app/e2e/perf",
            grep: PERF,
            use: { browserName: "chromium" as const, ...phone, trace: "off" as const },
            metadata: { profile: { sessionMode: "cookie", platform: "android" } },
          },
          {
            name: "landing-ios",
            ...landing,
            use: { baseURL: landingBaseURL, browserName: "webkit" as const, ...phone },
          },
        ]
      : []),
    {
      name: "landing-desktop",
      ...landing,
      use: { baseURL: landingBaseURL, browserName: "chromium", viewport: { width: 1366, height: 860 } },
    },
    {
      name: "landing-phone",
      ...landing,
      use: { baseURL: landingBaseURL, browserName: "chromium", ...phone },
    },
  ],
  webServer: [
    ...(!process.env.E2E_BASE_URL ? [{
      command: "pnpm --filter app build && pnpm --filter app exec next start -p 3001",
      env: miniappEnv,
      url: baseURL,
      reuseExistingServer: !ci,
      timeout: 300_000,
    }] : []),
    {
      command: "pnpm --filter landing build && pnpm --filter landing exec next start -p 3000",
      env: {
        API_URL,
        ...(NODE_EXTRA_CA_CERTS && { NODE_EXTRA_CA_CERTS }),
        NEXT_PUBLIC_APP_ENV: ci ? "ci" : "local",
        NEXT_PUBLIC_SITE_URL: landingBaseURL,
        NEXT_PUBLIC_TELEGRAM_BOT_USERNAME: "homi_ci_bot",
        ...analyticsEnv,
      },
      url: landingBaseURL,
      reuseExistingServer: !ci,
      timeout: 300_000,
    },
  ],
});
