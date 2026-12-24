# Phase 4 — AI infrastructure: inventory and plan (proposal for discussion)

Status: PARTIALLY APPLIED, 2026-11-08. Written at the developer's request ("настроить среду, установить все необходимые плагины и скиллы — skills.laravel.cloud") before any further application code. Facts below were verified in the session unless marked "inferred".

Developer decisions (same day): D1 Tier 1 only + `vercel/next.js` `next-bundle-optimizer` + `coreyhaines31/marketingskills` (SEO core); D2/D3/D4 yes (root canonical `.ai/skills`, vendored with `SOURCES.md`, `backend/.ai → ../.ai`); D5–D8 and the Codex/Gemini/Grok setup, hooks and the rest of the SEO pack **wait for the developer's go**. No application code is written until the developer says so.

Applied (commit on `chore/phase-4-ai-infra`): §4.1–4.2 MCP fix (root `.mcp.json`, broken entries removed, handshake verified); §5 layout (`.ai/README.md`, `.ai/skills/` with 18 vendored skills + `SOURCES.md`, `backend/.ai` symlink, `config/boost.php` agent paths, `backend/boost.json` tracked, root `.claude/skills` regenerated with 17 official + 18 vendored skills, `make ai-sync` / `make ai-skills`, `dev-setup` runs `boost:update`); docs (`CLAUDE.md`, `getting-started.md`, KI-2 resolved, KI-16/17).

Applied, second batch (2026-11-08, developer: "items 1–6 of card C, properly"; app.uz security findings deferred by the developer): **D7 hooks** — `.ai/hooks/{guard_paths,session_context,format_on_edit}.py` (Python 3.9+ stdlib — the agent's choice over app.uz's bash + `jq` scripts: `jq` is not guaranteed on every machine and the path rules need unit tests; 46 unit tests, `make ai-hooks-test`, CI `tooling.yml`) wired in the committed `.claude/settings.json` together with the permission baseline (allow/ask/deny, no blanket allows); live-verified in the session (Read and `cat` of a `.env.probe` denied). **Agents** — `.ai/agents/` with six definitions (`reference-reader` + five domain agents distilled from the app.uz archive personas), `.claude/agents → ../.ai/agents` symlink verified with a one-shot session. **Skills** — `better-accessibility` vendored (C3); `save-session` written as HOMI's first first-party skill in `.ai/skills/`. Details: `docs/reference-codebase/c-agent-config.md` "Status".

ASSUMPTION_MISMATCH AM-35: `.ai/local.env` was described as the home of machine-specific paths since Phase 1, but the file did not exist on the first developer's machine (only the template did); the tooling worked because `scripts/dev/lib.sh` falls back to defaults. Resolution: created locally (gitignored), `getting-started.md` now says to copy the template, the SessionStart hook warns when it is missing and the guard falls back to folder-name matching.

Developer decision 2026-11-09: work is split into a **development track** (the second developer, with Codex, continues the unfinished development tasks) and a **production track** (the first developer prepares staging/production); the handoff must let the second developer restore the environment and the context on their own machine.

Applied, third batch (2026-11-09, handoff): `HANDOFF.md` (quick start, plan T0–T11 with priorities, dependencies and done criteria, manual transfers, checks), `docs/handoff/{project-context,environment,parallel-work}.md`, and the **root `AGENTS.md`** — the one D6 item the handoff needs, because the second developer works with Codex (Codex 0.167 loads the root `AGENTS.md` and the 37 skills in `.agents/skills`; checked with `codex debug prompt-input`, no model call). The Boost MCP for Codex is a user-level `codex mcp add homi-boost -- php <repo>/backend/artisan boost:mcp` (documented, not committed — Codex keeps MCP servers in `~/.codex/config.toml`). KI-19 (pushes to `main` not blocked technically) and KI-20 (one `session-handoff.md` for two tracks) recorded.

ASSUMPTION_MISMATCH AM-36: the first two batches assumed agent-tooling changes cannot affect the backend gate, and `composer ci:check` was not run after them. It had failed since `0f888d6` on three counts: Vite+ formatting of `backend/boost.json` (Boost rewrites it with PHP's pretty-printer on every `boost:update`, so a reformat does not last), Vite+ lint of a placeholder template in a vendored skill reached through the `backend/.ai` symlink, and PHPStan level 7 on the published `config/boost.php` (`env()` bool|string). GitHub never showed it because `backend.yml` runs only on PRs and `main`. Resolution: `boost.json` added to `fmt.ignorePatterns` and `.ai/**` to `lint.ignorePatterns` in `backend/vite.config.ts` (same reason as the existing `composer.json` entry), `config/boost.php` added to the vendor-published `excludePaths` in `backend/phpstan.neon` (KI-10 pattern); `make ci-backend` → exit 0, 47 tests.

ASSUMPTION_MISMATCH AM-37 (T0, second machine, 2026-11-09): `docs/handoff/setup.md` B3 assumed a clean machine where `postgresql@18` is keg-only, so its check expected `createdb`/`psql` under `/opt/homebrew/opt/postgresql@18/bin`. On the second machine the formula was already linked into `/opt/homebrew/bin` (symlinks into the same keg, PostgreSQL 18.6), so the check failed although the tools were correct. Resolution: B3 now notes the linked case and checks the resolved path (`readlink -f`) inside the keg. The other T0 findings are KI-21 … KI-24; the run is recorded in `docs/testing/verification-log.md`.

ASSUMPTION_MISMATCH AM-38 (T0, 2026-11-09): `HANDOFF.md` §5, `setup.md` F3 and `docs/handoff/parallel-work.md` §2 assume the second developer has their own GitHub login (added as collaborator and next to `@amediateam` in `.github/CODEOWNERS`, reviewing and being reviewed through GitHub). The second developer works under the `amediateam` account itself (`gh api user` → `amediateam`; the only collaborator). Consequences: `CODEOWNERS` stays unchanged (F3 not applicable); both tracks' PRs have the same author, so GitHub cannot record an approval by "the other developer" — review is a human read plus a PR comment, and commit authorship does not show which track made a change. Resolution: recorded; how reviews are signed off is the first developer's call (open question in the T0 PR).

Applied 2026-12-12 (developer: «читай тебе можно! У нас все в разработке еще можно все пока», then «Снять запрет для всех»): ADR-0022, PR #205 — the guard hook and `.claude/settings.json` no longer close HOMI's own local `.env*` files to agents; an edit of one asks first; `envprod*`, `key.md`, private keys and the reference codebases' `.env*` stay closed; the external dispatcher keeps `.env*` closed. `make ai-hooks-test` → 58 OK.

Applied 2026-12-12 (developer: «после слияния начинай WP-88 и действуй как опытный оркестратор и дай Codex»): WP-88 is the first package whose build is delegated to Codex through `scripts/ai/run.py exec --role complex --provider codex --write` (ADR-0021); the lead writes the brief and the spec decisions, Claude agents review, the lead runs every gate and commits. No new ADR: the dispatcher's process is unchanged.

Applied 2026-12-13: WP-57 part A was run the same way. The lead read the code with a Codex research run and wrote decisions A0–A14; Codex built; `security-reviewer` and `executor` reviewed; the lead wrote F1–F17; Codex built the fix round; the lead gated it (9 163 tests, Pgsql 113, 14 mutations). Two incidents set a rule: start the dispatcher of the worktree itself, from the worktree root (`python3 scripts/ai/run.py` there), since the dispatcher resolves the repository from its own path and wrote into the main checkout once; and an external model's unquoted `>` in a shell command emptied a config file, so the lead diffs every file and checks for emptied ones after each run.

Applied 2026-12-13: WP-57 part B the same way (Codex research and build, three Claude reviews, decisions G1–G25, two Claude fixers in parallel worktrees, the lead's G26 and the `operator_actions` trigger; 29 mutations, each caught; merged as #219). WP-89 part A followed (Codex research, N1–N16; Codex build; `security-reviewer` and an `executor` spec review, which found a High the gate and 13 mutations had missed; P1–P16; Codex fix round; the lead's gate and 16 mutations; PR #220). The lead now has the fix round reviewed again before merging. WP-89 part A merged as #220 after two more rounds: the review of the fix round found two Medium findings (P17–P21, built by `executor` because Codex ran out of credits), the review of that round none (its Lows N3–N6 fixed by the lead). The flaky e2e of #219 and #220 was a real Mini App bug (a pull lost when the photo under the finger is swapped), fixed in #222. WP-89 part B followed in two PRs: B1 (#224; Gemini research, R1–R12, Codex build, two Claude reviews, R13–R22, Codex fix round, a second security review, R23–R30, a second Codex round, a third short pass whose Lows the lead fixed; the lead repaired the race-test helper) and B2 (#225; a Codex read-only check of the lead's draft, S1–S11 corrected after an advisor pass, Codex build, two Claude reviews — one Medium the lead's own gate fix had caused, and a leak test that could not fail — T1–T12, Codex fix round; the lead's gate, Pgsql 120/120 and seven mutations, each caught). Codex could not boot Laravel in its sandbox while the worktree's `backend/.env` symlink existed; it ran the suite once on an isolated SQLite config.


Applied 2026-12-14: WP-58 parts A and B and WP-59 part A were run the same way. When Codex ran out of credits, its
partial work was committed as WIP and Gemini continued it with the original brief inlined. Gemini cannot read files
outside its worktree. WP-59 part B was built by Codex after two re-dispatches that authorised named test changes:
Codex stops on any change to an existing test unless the brief names it. Both external models were out of quota
during the part B fix round, so the developer asked to hand the WIP (draft #233) to a colleague instead of waiting.
Later that day (developer: «продолжай WP-59 часть B действуй как оркестратор и передай Codex») part B was finished
the same way, in four steps:
- Codex audited Y1–Y20 against the code, Gemini's unreported partial round included, and finished the round.
- The lead gated it. One surviving mutation became the gate fix G1.
- A Claude security re-review produced R1–R7, and Codex built R1–R6. A follow-up check found them closed.
- The lead re-ran all 27 mutations on the final code. #233 was merged after green CI with the developer's go.

On 2026-12-15 (developer: «начинай WP-60, действуй как оркестратор и передай Codex») WP-60 was built the same way,
in five steps:
- Codex compared the specification with the code, and the lead decided L1–L20.
- Codex built the package.
- Two Claude reviews found nothing High. The lead decided F1–F15, and Codex built them.
- A security re-review found nothing High or Medium. The lead decided G1–G9, and Codex built them.
- The lead gated each round:
  - Codex's nginx example failed `nginx -t`, and the lead fixed it;
  - Pest's `not->toContain(a, b)` passes when only one value is absent, so nine such assertions were split;
  - the lead ran 61 mutations on the final code. 60 were caught and 1 is equivalent, 4 of them on PostgreSQL.

It was merged as #237 after green CI on the developer's go. The env keys were merged first, as #236.

Tooling note: the worktree's `backend/.env` symlink is removed for a Codex `--write` run and restored for the gate.

Still not applied (waiting for the developer's go; now tracked as `HANDOFF.md` T9–T11): §3 / D5 plugins (user-level), the rest of D6 (`GEMINI.md`, Grok, `boost:install --mcp`, hook adapters for Codex, smoke tests), D8 remaining `coreyhaines31/marketingskills`, `.ai/rules` + `boost:index-rules`, `.ai/tasks`, §7 steps 5–8.

## 1. What exists today

| Area | Verified state |
|---|---|
| Claude Code | 2.1.319. User-level plugins installed: `superpowers`, `code-review`, `feature-dev`, `playwright` (MCP), `typescript-lsp`, `context7` (MCP), `frontend-design`, `chrome-devtools-mcp`, `greptile`, `vercel`, `neon`, `ecc` (everything-claude-code), `tailwind-v4-shadcn`, `design-review`, `ui-ux-pro-max`, `document-skills`, `slack`, `ralph-loop`, `quarkus-agent`, `sap-cds-mcp`, `vue-skills-bundle`. No repository-level `.claude/` at the root yet. |
| Laravel Boost | 2.10.4. 17 official skills in `backend/.claude/skills/` (gitignored; regenerated by `boost:update` after `composer update`) — incl. `scramble-development` added with the Scramble install. Commands: `boost:add-skill owner/repo [--skill=…] [--all] [--list] [--force] [--skip-audit]` → canonical dir **`.ai/skills/<name>`** (relative to `backend/`), `boost:list-skills`, `boost:install [--guidelines] [--skills] [--mcp]`, `boost:index-rules` (indexes path-scoped rules in `.ai/rules`), `boost:update`. Agents Boost can write for: Claude Code, Codex, Cursor, Copilot, Zed, Junie, Kiro, OpenCode, Amp, Antigravity, Factory, **Grok Build**, Pi — **not Gemini CLI**. Skills are synced per agent by copy/symlink into `.claude/skills`, `.agents/skills` (Codex), `.grok/skills`. Config (`config/boost.php`, not published): `rules.scoped_guidelines`, `guidelines.exclude`, `skills.exclude`, `executable_paths.*`. |
| Boost MCP | Works: a JSON-RPC `initialize` against `php artisan boost:mcp` in `backend/` answers with tools/resources/prompts. **Fails in Claude Code** because the project entry in `~/.claude.json` runs `php artisan boost:mcp` from the repository root, where there is no `artisan` ("Could not open input file: artisan"). A second, global entry named `php` (`artisan boost:mcp`, no path) is broken everywhere outside a Laravel root. This is the real cause of KI-2. |
| Other agent CLIs | `codex` 0.167 (`~/.codex/config.toml` has trust entries for app.uz/nom.uz/geo.uz, none for HOMI), `gemini` 0.67 (`~/.gemini/settings.json`, default context file `GEMINI.md`), `grok` 1.0.70 (`~/.grok`). None configured for this repository. |
| skills.laravel.cloud | Open directory "powered by skills.sh"; **1,365 skills** indexed on 2026-11-08 (full catalogue scraped from the Inertia page props). Categories and the `is_official` flag are not populated. Install = `php artisan boost:add-skill owner/repo` (the page shows the exact command); listing requires three security audits (Gen Agent Trust Hub, Socket, Snyk) and Boost audits again on install. No update command or lockfile — updates are a manual re-run. |
| skills.sh | The wider ecosystem (same `SKILL.md` format, `npx skills add owner/repo`); its search API answers JSON. Vercel's `vercel-labs/agent-skills` and Anthropic's `anthropics/skills` live there. |

## 2. Proposed skill set

Selection rules: relevant to **this** stack (Laravel 13 / Pest 4 / Sanctum / Horizon / PostgreSQL / Scramble; Next.js 16 / React 19 / TS / Tailwind 4; SEO-first SSR per ADR-0013), high adoption, maintained, no overlap with the version-matched official Boost skills, English. Install counts are the directory's numbers on 2026-11-08.

### 2a. Backend — `php artisan boost:add-skill <repo> --skill=<name>`

| Tier | Skill | Source | Installs | Why |
|---|---|---|---|---|
| 1 | `laravel-best-practices` | asyrafhussin/agent-skills | 2.3k | Laravel **13** conventions (controllers, models, requests, policies); complements Boost's official skill with concrete patterns |
| 1 | `laravel-testing` | asyrafhussin/agent-skills | 972 | **Pest 4** / PHPUnit 12 feature tests, factories, HTTP/Sanctum testing |
| 1 | `laravel-queues` | asyrafhussin/agent-skills | 739 | job design: idempotency, `ShouldBeUnique`, batching, failure handling — Media/Bot/Intake jobs |
| 1 | `laravel-database-optimization` | asyrafhussin/agent-skills | 1.1k | indexes, N+1, chunking, query review — Listings/Stats modules |
| 1 | `laravel-owasp-security` | asyrafhussin/agent-skills | 1.06k | OWASP Top 10 for Laravel + React/Inertia APIs (mandate §15) |
| 1 | `php-best-practices` | asyrafhussin/agent-skills | 3.8k | PHP 8.x patterns, PSR, SOLID — review baseline |
| 1 | `code-slop` | asyrafhussin/agent-skills | 831 | detects AI-generated anti-patterns in PHP/Laravel **and** TypeScript/React — fits the mandate's review gate |
| 1 | `test-guard` | amelnagdy/guard-skills | 4.3k | reviews generated/changed tests against testing rules before they ship (rule 7: no fake green) |
| 1 | `docs-guard` | amelnagdy/guard-skills | 4.1k | reviews READMEs/API docs/ADRs before they ship (documentation-as-code, §21) |
| 2 | `laravel-security`, `laravel-patterns`, `laravel-tdd`, `laravel-verification` | affaan-m/everything-claude-code | 6.6k / 6.6k / 5.9k / 4.8k | most-installed Laravel set; broad and opinionated. The developer already has the `ecc` plugin — check overlap before adding |
| 2 | `laravel-specialist`, `php-pro`, `postgres-pro` | jeffallan/claude-skills | 21.6k / 16k / — | persona-style, "Laravel 10+" (not version-pinned); `postgres-pro` is the only PostgreSQL-specific candidate of value |
| 2 | `eloquent-best-practices` | iserter/laravel-claude-agents | 1.3k | Eloquent relationships/scopes/query patterns |
| 2 | `spatie-laravel-php` | spatie/guidelines-skills | 1.3k | Spatie coding standards — may contradict our Pint/Boost conventions; evaluate before adopting |
| skip | Filament, Livewire, Volt, Flux, WordPress, Bitrix, Magento, Craft, CodeIgniter, Yii | — | — | not our stack |
| skip | `sentry-php-sdk` | getsentry | 1.7k | only if Sentry is adopted (PROPOSED, paid — Phase 6) |
| skip | Telegram-bot skills (`telegram-bot`, `telegram-bot-builder`) | various | ≤6.4k | Node/Python-generic; HOMI writes its own `homi-telegram-webhook` project skill (mandate §10) |

### 2b. Frontend — `npx skills add <repo>` (location: see D2)

| Skill | Source | Installs | Why |
|---|---|---|---|
| `react-best-practices`, `composition-patterns`, `web-design-guidelines` | vercel-labs/agent-skills | 880k / 443k / — | React 19 + App Router idioms from the Next.js vendor; design-review checklist |
| `nextjs-app-router-patterns` | wshobson/agents | 33.6k | App Router: layouts, server/client boundaries, streaming |
| `nextjs-cache-architecture` | mohamed-hossam1/nextjs-skills | 5.1k | `cacheComponents`/revalidation — our apps already enable it |
| `nextjs-performance` | giuseppe-trisciuoglio/developer-kit | 5.0k | Core Web Vitals, images, bundle budgets |
| `tailwind-4-docs` | lombiq/tailwind-agent-skills | 18.5k | Tailwind **4** reference (Boost's `tailwindcss-development` is also v4 and already present — pick one) |
| `playwright-cli` | microsoft/playwright-cli | 211k | E2E for Phase 6/7 (the `playwright` MCP plugin is already installed) |
| `webapp-testing` | anthropics/skills | 200k | Anthropic's browser-testing skill |
| `playwright-best-practices` | currents-dev | 104k | test design for Playwright |
| optional: `setup-ts-deep-modules`, `migrate-to-shoehorn` | mattpocock/skills | 411k / 519k | TypeScript module design; opinionated |

Source of truth for Next.js 16 itself remains the vendor docs in `node_modules/next/dist/docs/` (each app's `AGENTS.md` already points there).

### 2c. SEO / GEO / AEO (new priority — ADR-0013)

| Skill | Source | Installs | Why |
|---|---|---|---|
| `seo-audit` | coreyhaines31/marketingskills | 249k | technical SEO audit checklist for the SSR pages |
| `ai-seo` | coreyhaines31/marketingskills | 160k | GEO/AEO: how answer engines cite pages — structured answers, entity clarity |
| `programmatic-seo` | coreyhaines31/marketingskills | 158k | templates for thousands of listing/district pages — exactly HOMI's shape |
| `schema` | coreyhaines31/marketingskills | 87k | JSON-LD (`RealEstateListing`, `Offer`, `BreadcrumbList`, `FAQPage`) |
| `site-architecture` | coreyhaines31/marketingskills | 131k | URL/hierarchy design, internal linking, sitemaps |

### 2d. Data and tooling

| Skill | Source | Installs | Why |
|---|---|---|---|
| `supabase-postgres-best-practices` | supabase/agent-skills | 478k | the Postgres-generic parts (indexing, query plans, RLS concepts); Supabase-specific parts are noise |
| `mcp-builder` | anthropics/skills | 139k | when HOMI exposes its own MCP tools (mandate §10, `laravel/mcp` is installed) |
| `doc-coauthoring` | anthropics/skills | — | long-form docs with the developer |

### 2e. Already covered — do not duplicate
Official Boost skills (Laravel, Pest, Horizon, Pulse, Telescope, Scout, Socialite, Pennant, Wayfinder, Inertia React, Echo, Tailwind, Scramble, MCP, AI SDK), `superpowers` (TDD, debugging, brainstorming, planning), `code-review`/`feature-dev`, `frontend-design`, `skill-creator`, `context7` (docs lookup), `playwright` MCP.

## 3. Claude Code plugins (user-level, official marketplace)

- **Enable**: `php-lsp` (Intelephense code intelligence for `backend/`), `security-guidance` (pattern warnings on edits + diff review on stop — mandate §15), `hookify` (author the Phase 6 hooks from rules), `claude-md-management` (CLAUDE.md audits — Phase 5 memory hygiene).
- **Optional**: `github` (GitHub MCP; `gh` CLI already works), `commit-commands`, `redis-development`, `pr-review-toolkit` (overlaps `code-review`).
- **Not needed**: `laravel-boost` plugin — the project `.mcp.json` does the same once fixed (§4).
- **Review** (irrelevant to HOMI, user's call): `slack`, `vercel`, `neon`, `sap-cds-mcp`, `quarkus-agent`, `vue-skills-bundle`, `ralph-loop`.

## 4. MCP servers

1. Replace the broken project entry with a committed root `.mcp.json`: `claude mcp remove laravel-boost -s local && claude mcp add laravel-boost -s project -- php backend/artisan boost:mcp` (Boost's own config path is `.mcp.json` at `base_path`, i.e. `backend/.mcp.json`, which Claude Code never reads when started at the repository root). Verify with `/mcp` and a `search-docs` call.
2. Remove the stray global `php` server (`artisan boost:mcp` without a path) from `~/.claude.json`.
3. Keep `context7`, `playwright`, `chrome-devtools`. A PostgreSQL MCP is unnecessary: Boost ships `database-schema` and `database-query`.
4. Codex and Grok get the same Boost server through `boost:install --mcp` (`.codex/config.toml`, `.grok/config.toml`, both with `cwd`); Gemini CLI: `mcpServers` in `.gemini/settings.json` by hand.

## 5. Repository layout for agents (mandate §9–11)

- Root `AGENTS.md` — the cross-agent entry point (Codex and Grok read it natively; Boost regenerates `backend/AGENTS.md` only): short, links to `CLAUDE.md` sections, `.ai/`, `docs/ai/reports/`, and the hard rules (app.uz read-only, no secrets, commit per phase, rule 7).
- Root `GEMINI.md` — same content for Gemini CLI, or `.gemini/settings.json` → `contextFileName: ["GEMINI.md", "AGENTS.md"]`.
- Root `.ai/` (exists: `memory/`, `local.env.example`) gains `rules/` (path-scoped rules with `paths` frontmatter, indexed by `boost:index-rules`), `skills/` (canonical skills: vendored third-party + HOMI's own, e.g. `homi-intake-contract`, `homi-telegram-webhook`, `homi-media-pipeline`), `agents/` (subagent definitions, task contracts §10), `tasks/`.
- Boost's `base_path()` is `backend/`, so `backend/.ai → ../.ai` (symlink) makes `boost:add-skill` and `boost:index-rules` write into the one canonical `.ai/`. Agent-specific dirs stay generated: `backend/.claude/skills` (official Boost skills), root `.claude/skills` (symlinks to `.ai/skills/*` for Claude Code), `.agents/skills` (Codex), `.grok/skills` (Grok).
- **Vendoring policy (recommended)**: third-party skills are committed under `.ai/skills/` with `.ai/skills/SOURCES.md` (repo, commit SHA, date, install count at adoption, licence). Updates are explicit re-runs reviewed as diffs (Phase 5 dependency-change detection). Alternative: an install script (`make ai-skills`) — not reproducible over time.
- Hooks needed before more coding (Phase 6 pulled forward): PreToolUse deny on writes under `$APPUZ_ROOT` and on reading `.env*`/`envprod`/`key.md`; PostToolUse Pint on edited PHP; `security-guidance` plugin.
- Model routing (mandate §9): Claude Fable 5.1 drives; Sonnet 5.5 for test authoring/review passes (mandate §16); Codex/Gemini/Grok get read-only smoke tasks via task contracts in Phase 4 step 10.

## 6. Decisions needed from the developer

| # | Question | Recommendation |
|---|---|---|
| D1 | Backend skills: Tier 1 only, or Tier 1 + which Tier 2? | Tier 1 now; Tier 2 after reading them (overlap with Boost/ecc) |
| D2 | Frontend/SEO skills location: root `.claude/skills` (visible everywhere) vs `frontend/.claude/skills` (scoped) | root via canonical `.ai/skills/` + symlinks |
| D3 | Vendor third-party skills into git (with `SOURCES.md`) vs install script | vendor |
| D4 | `backend/.ai → ../.ai` symlink so Boost writes into the root `.ai/` | yes |
| D5 | Plugins to enable (`php-lsp`, `security-guidance`, `hookify`, `claude-md-management`) and which irrelevant ones to disable | enable the four; disabling is the developer's call |
| D6 | Configure Codex/Gemini/Grok now (AGENTS.md, GEMINI.md, MCP, smoke tests) or after Phase 3 is finished | now — it is Phase 4's core |
| D7 | Hooks blocking app.uz writes / `.env` reads now (Phase 6 pulled forward) | yes, minimal set |
| D8 | SEO skill pack (§2c) — all five? | yes |

## 7. Execution order once approved

1. MCP fix (§4) → verify `search-docs`, `database-schema`, `browser-logs` from Claude Code.
2. `.ai/` layout, symlink, root `AGENTS.md` + `GEMINI.md`, `.ai/rules` seed + `boost:index-rules`.
3. `php artisan boost:install --guidelines --skills --mcp` for Claude Code, Codex, Grok (interactive, in `backend/`).
4. `boost:add-skill` (backend list) and `npx skills add` (frontend/SEO/data) → vendored + `SOURCES.md`; read each skill once for conflicts with CLAUDE.md/ADRs.
5. Plugins (§3) — developer runs `/plugin` or `claude plugin install …` (user scope).
6. Minimal hooks (§5) in `.claude/settings.json` (project scope, committed).
7. Smoke tests: codex / gemini / grok each run a read-only task contract (e.g. "list the ADR titles and the open questions") — results recorded.
8. `docs/ai/reports/phase-4.md`, `.ai/memory/*`, CLAUDE.md pointers; commit on `chore/phase-4-ai-infra`.

On 2026-12-16 (developer: «посмотри что нужно нам перенести … CHANGELOG.md оркестрируй задачу Codex»; «да, после
intake сразу WP-91 через Codex») the new legacy release `index-Bu4n8zm5.js` went through the same split:
- the lead read the legacy checkout (r52) and attached its reports, diffs and numbered source to the briefs, since a
  delegate cannot reach the reference codebases;
- Codex wrote a read-only gap table, then the intake documents and the WP-91 specification; the lead decided L1–L8
  (the developer delegates technical decisions: «Ты мой CTO»), re-stamped the `legacy` catalogue, regenerated
  `ids.csv` and `20` and moved 648 stale `doc:line` references; merged as #246;
- Codex built WP-91; the lead's local e2e run found two test defects, a Codex review (Gemini was out of quota) two
  test gaps and two older races; Codex fixed F1–F4; `make ci-frontend` and 66 e2e cases passed locally (#247).
- A Codex run that calls `pnpm` in a linked worktree breaks its `node_modules` (KI-81).
- The developer then asked for the two older races as their own package («отдай две гонки из ревью Codex отдельным
  пакетом»): the lead wrote decisions N1–N4 into the brief, Codex wrote the WP-92 specification and the code; three
  Codex reviews gave fix rounds R1–R6 and S1–S2 and a clean third pass; the lead's gates (`make ci-frontend`, five map
  e2e specs, 83 passed) ran after each round (#248). Briefs now forbid `pnpm` and name the `node_modules/.bin`
  binaries, and no further `node_modules` breakage happened.

On 2026-12-24 (developer: «Да надо перенести все! Чтобы в main было все акутальное и последное и еще чтобы не слитые
ветки не было») the two legacy releases `index-iUBzVnPW` (WP-93, #267) and `index-BQ21TiYL` (WP-94, #269) and every
open dependency update were brought into `main`:
- Developer's decisions: `chore/php-8.6` is merged («Слить в main», #265; `main` is not deployable until the hosts run
  PHP 8.6); Dependabot PR #5 (TypeScript 7) stays open («Оставить открытым»).
- #264 replaced the six Dependabot pull requests #258 … #263 by one, so that each lock file was written once; #268 took
  in the developer's own local `composer update`.
- Codex had no credits and Gemini no quota, so Claude agents (`executor`) built and reviewed; the lead decided and ran
  the gates. The review of WP-94 found one High (an author label with an emoji before it could show the legacy brand).
- After the merges (same day): the map warm-up test that failed locally was a gap of the local runner, not of the machine
  (KI-82, #271), which had also shared one API port between its two runs; the baseline rows of WP-94 are closed (#272);
  the bot's radar link was checked in a browser on stubs and got tests for an unknown radar and for radars switched off
  (#273). It has not been opened from Telegram itself: that needs WP-52 and WP-57 on staging.

On 2026-12-24, in a second session (developer: «давай ускоримся, никаких тестов, никаких гейтов, только разработка по
плану»), WP-63 (Meta ads) was built and opened as #276 on top of its env keys #275:
- Developer's decision: for that session no new tests, no local suites and no review rounds. The lead read it as
  leaving the rule of one pull request per package in force, so nothing was pushed to `main` and nothing was merged.
- Applied: a workflow with one documentation agent and three `executor` agents on disjoint files over one fixed PHP
  contract; the lead ran the generators, tried `/go`, the parser and the start trigger once in `tinker`, and wrote the
  corrections of step 1 into the specification (form-encoded body, the token as a body field, seconds and
  milliseconds, the retry kept because Meta drops a repeated `event_id`).
- Not applied: the tests 1 – 8 of WP-63 and its security review; WP-70 owes them before the switch is on.
- Stopped by the developer («на сегодня все! … новые задачи не делай»): WP-70 was scoped into four parts and not
  started; no branch of it existed.

Later on 2026-12-24 (developer: «1-2 добей сегодня», that is: merge #276 and build WP-70):
- #276 was merged as `bbc48e83` after green `ci` and `e2e`.
- WP-70 was built under the same word of that day, without new tests, local suites or review rounds: the redaction of
  the logs with its configuration by the lead (#277, shared files), the commands with the metrics endpoint, the scripts
  with the CI steps, and the documents by three `executor` agents on disjoint files. The lead read the diffs.
- Not applied: the tests of WP-70 and WP-63, both security reviews, every measurement and every check on a server.
- Choices of the lead: the redaction also wraps the formatters, because a processor cannot change the text of an
  exception; the full `pnpm audit` and the bundle size only report until the lock file and a baseline are updated.
- Found and not fixed: the list "Findings" in the handoff of the specification, and KI-83.

Still on 2026-12-24 (developer: «да, пиши недостающие тесты и обнови cross-spawn»; asked together with the security
reviews of both packages):
- `cross-spawn` 7.1.1 and the full `pnpm audit` as the blocking step (#279).
- The tests of WP-70 and WP-63 (`feat/wp-70-tests`): three `executor` agents on disjoint files, the browser specs and the
  scanner tests by the lead; then the `security-reviewer` agent over both diffs. Its 13 findings and the four defects the
  tests found are in `docs/security/checklist.md` ("Security review"), with what was done about each.
- Not applied: the review of the owner cabinet, every measurement and every check on a server, KI-83 (its question is open).
