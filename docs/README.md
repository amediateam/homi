# HOMI documentation

Documentation is code: it lives next to the source, changes in the same PR as the code it describes, and is written in English (team conversations may be in Russian). Every statement is one of: **fact** (verified, with a command or path), **decision** (an ADR), **assumption** (labelled), or **open question** (tracked). Generated files say so in their first lines and are never edited by hand.

## Reading order

| Who | Read first |
|---|---|
| New developer | `/HANDOFF.md` (quick start, plan, ownership) → `handoff/setup.md` (runbook for a new machine) → `development/getting-started.md` → `architecture/overview.md` → `infrastructure/environments.md` |
| AI agent starting a session | `/CLAUDE.md` (Claude Code) or `/AGENTS.md` (Codex, Grok) → `/HANDOFF.md` → `.ai/memory/current-state.md` → `.ai/memory/session-handoff.md` → the ADR index |
| Anyone changing architecture | `architecture/decisions/README.md` (write a new ADR, do not edit old ones) |
| Anyone adding a backend dependency | `backend/package-registry.md` §Proposed, then master prompt §3 |

## Map

| Path | Content | State |
|---|---|---|
| `about.md` | Preliminary product description (Russian). Requirements are extracted and labelled in `architecture/requirements.md`. | preliminary |
| `architecture/overview.md` | System context, containers, backend module boundaries, listing data flow | living |
| `architecture/requirements.md` | Functional / non-functional requirements and entities derived from `about.md`, each labelled CONFIRMED / ASSUMED / OPEN | living |
| `architecture/decisions/` | ADRs (index in its README) | living |
| `development/getting-started.md` | Prerequisites and local setup | draft until Phase 2 ships `make dev-setup` |
| `development/workflows.md` | Git, PR, commit, task and documentation workflows | living |
| `handoff/setup.md`, `handoff/project-context.md`, `handoff/environment.md`, `handoff/parallel-work.md` | Second-developer handoff (2026-11-09): step-by-step setup runbook for the developer and their agent, project and decisions with reasons, reproducible environment incl. Codex and Claude Code, rules for the development and production tracks; entry point `/HANDOFF.md` | living |
| `backend/package-registry.md` | **Generated** Composer registry (`scripts/packages/registry`) | generated |
| `infrastructure/environments.md` | Domain matrix, hosts, ports, services per environment | living |
| `infrastructure/deployment.md` | Production web host: layout, deploy sequence, checks, rollback (production track; copies of the server files in `infra/production/`) | living |
| `infrastructure/backup-recovery.md` | Backups of both environments (databases + `storage/app` → MinIO `homi-backups`), checks, restore and secret rotation (production track) | living |
| `infrastructure/monitoring.md` | Monitoring and alerts: external HTTPS/TLS probes from the MinIO host, systemd and backup checks on the app host, routing to the ops chat, change and rollback (production track) | living |
| `infrastructure/cdn.md` | Media on MinIO and the CDN vhosts (staging and production): buckets, users, `.env` keys, cache, checks, rotation, rollback (production track) | living |
| `infrastructure/telegram-webhook.md` | The two bots' webhooks, commands, profile, callbacks and what the production track sets up | living |
| `infrastructure/geo-boundaries.md` | Boundaries of the owner cabinet's place picker: the source and its licence, download, conversion, load on staging and production, update | living |
| `api/intake-sources.md` | What the collectors (`telegram.uz`, `datahub.uz`, `geo.uz`) store and expose; source-mapped intake payload draft | living |
| `api/intake.md`, `api/openapi.json` | Intake contract and the OpenAPI spec — created with the first endpoint (Phase 3) | planned |
| `testing/` | Signed passes of the Mini App and the bot, performance targets, `verification-log.md` | living |
| `launch/` | WP-71: launch checklist, go record, announcement drafts, watch log, rollback procedure | living |
| `reference-codebase.md` + `reference-codebase/*.md` | Index of reusable `app.uz` modules (status, HOMI use) and detailed cards with port plans | living |
| `ai/master-prompt.md` | Engineering mandate v3.1 (changed only via PR + ADR) | fixed |
| `ai/reports/phase-N.md` | Phase reports in the mandate's §26 format | append per phase |
| `ai/orchestration.md`, `model-routing.md`, `skills.md`, `context-management.md` | Planned for Phase 4 | planned |

## Rules

- No placeholder files: a document is created when the thing it describes exists.
- Each document starts with a one-line purpose and, when it depends on an environment, says which.
- Secrets, tokens, internal admin URLs and personal data never appear here; environment variable **names** are fine.
- Long documents (>300 lines) are split by concern; memory files in `.ai/memory/` stay under ~150 lines.
- Russian-language sources (`about.md`, team docs in sibling projects) are summarised in English here, with a pointer to the original.
