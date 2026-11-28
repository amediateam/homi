# `.ai/agents/` — HOMI subagent definitions (canonical)

Claude Code loads these through the `.claude/agents → ../.ai/agents` symlink (verified 2026-11-08 with a
one-shot session). Other agent CLIs get adapters in Phase 4 D6; the content stays here, in English, with
Russian trigger words in each description because the developer writes Russian.

| Agent | Use it for | Tools | Source |
|---|---|---|---|
| `reference-reader` | every look into `app.uz`, the collectors and the nginx mirrors — read-only, reports facts with `path:line`, never secrets | Read, Grep, Glob, Bash | HOMI (master prompt §4) |
| `telegram-bot-engineer` | radar bot: webhook, dedup, FSM, keyboards, broadcasts, deep links, locale | Read, Edit, Write, Bash, Grep, Glob | app.uz `agents-archive/elmarket/telegram-bot-engineer.md`, adapted; 5 sample bugs fixed |
| `intake-pipeline-engineer` | intake API and event contract, idempotency, failure handling, source onboarding | same | `ingestion-engineer.md`, adapted; all anti-bot/evasion content removed |
| `listing-matching-engineer` | duplicate detection and merging of listings, review queue, shadow log, benchmarks | same | `catalog-matching-engineer.md`, adapted to housing; tier-2 auto-merge contradiction fixed |
| `postgis-geo-engineer` | migrations, indexes, partitioning, EXPLAIN, PostGIS for the map | same | `postgres-architect.md` (PostgreSQL rules); PostGIS rules are HOMI's own and marked "verify" |
| `security-reviewer` | reviews auth, personal data, uploads, detectors; STRIDE; ЗРУ-547 checklist | Read, Grep, Glob, Bash (no edits) | `security-engineer.md`, adapted; law section marked "verify with a lawyer" |
| `executor` | a complex task that fits no domain agent: design decisions, multi-file changes, hard debugging, an independent review of a diff | Read, Edit, Write, Bash, Grep, Glob, Skill | HOMI (model tiers, 2026-11-28) |
| `mechanic` | a mechanical task with an unambiguous brief: edits by a sample, tests by a template, renames, moves, documentation, re-running checks | Read, Edit, Write, Bash, Grep, Glob | HOMI (model tiers, 2026-11-28) |

Conventions
- Frontmatter: `name`, `description` ("Use when …" + boundaries + Russian triggers), `tools`, `model`
  (`opus` for the engineering agents and `executor`, `sonnet` for the reader and `mechanic`) and `effort`
  (`high` everywhere). The frontmatter must be strict YAML: a
  `description` that contains ": " (for example `Триггеры: …`) goes in double quotes, with `\` and `"`
  escaped. Claude Code tolerates the unquoted form, but Grok silently drops such an agent (`grok inspect`
  listed 1 of 6 project agents until 2026-11-16). Supported fields per the Claude Code docs:
  also `disallowedTools`, `permissionMode`, `skills`, `memory`, `hooks`, `maxTurns`, `color`.
- Body skeleton: mandate → HOMI context (verified facts, dated) → numbered rules → scope boundaries →
  output format → "not inherited" (what the source got wrong or what does not apply). Rules carry the
  numbers and thresholds; prose stays short.
- Agents inherit the session hooks (`.ai/hooks`), so the path guard and the formatter apply to them too.
- The developer's standing instruction applies to every agent: no application code until they say so.
  The engineering agents exist so that Phase 3+ work starts with the rules in place.
- Provenance: the five source personas were read by a read-only subagent on 2026-11-08
  (`docs/reference-codebase/c-agent-config.md`, C4); no text was copied verbatim, only rules and
  thresholds. The source's e-commerce content, R-rule labels, Octane rationale and evasion techniques
  were dropped on purpose.

Model tiers (2026-11-28)
- The main session is the lead: it plans, splits the work, accepts results and commits. It hands the work
  itself to a cheaper model: a domain agent or `executor` on Opus 5.5 for anything that needs decisions,
  `mechanic` on Sonnet 5.5 for work that follows a sample, `reference-reader` on Sonnet 5.5 for reads.
- Every agent names its model. `model: inherit` runs an agent on the lead's model: a one-shot session
  on 2026-11-28 ran `security-reviewer` (then `inherit`) on the session's own model although
  `.claude/settings.json` sets `CLAUDE_CODE_SUBAGENT_MODEL`. That variable is only the default for agents
  with no `model` line (the built-in `general-purpose`, for example); `CLAUDE_CODE_SUBAGENT_EFFORT` is the
  default effort. The same session returned `effort=high` from `mechanic`, `executor` and `security-reviewer`.
- `effort: xhigh` is passed in the Agent call, per task, only for a critical or stuck one.
- Not verified: how Grok and Codex treat the `effort` key when they read these files.
