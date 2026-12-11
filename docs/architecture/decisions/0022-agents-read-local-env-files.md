# ADR-0022: Agents may read HOMI's own local `.env` files

- Status: Accepted
- Date: 2026-12-12
- Deciders: the developer (2026-12-12: «читай тебе можно! У нас все в разработке еще можно
  все пока», then «поправ хук проекта», choosing «Снять запрет для всех» over a per-machine flag)
- Source: the pull request that changes `.ai/hooks/guard_paths.py` and `.claude/settings.json`

## Context

Since Phase 1, the path guard of `.ai/hooks/guard_paths.py` and the `deny` list of `.claude/settings.json` have
treated every `.env*` file (except the templates) as a secret: agents could list key names only. That rule comes
from the master prompt's red line on secrets (§15.4).

On the developer machines, though, `backend/.env` and `frontend/*/.env.local` hold development values only: the
dev bot's token, a local database, locally generated keys. The real secrets of staging and production live on the
servers and in the password manager. Their copies on a developer machine are named `envprod*` or `key.md`, and stay
closed.

The guard kept the agent from setting up a developer's local environment. On 2026-12-12 the local `backend/.env`
lacked about 70 of the template's keys. The agent could only write a script for the developer to run, and could
not compare a colleague's env file with the local one.

## Decision

The guard and the permission lists no longer treat **HOMI's own** `.env*` files as secrets.

- **Readable:** `backend/.env`, `frontend/*/.env.local` and any other `.env*` or `*.env` outside a reference
  codebase. Read, `grep`, `cat`, `diff` and `cp` are allowed, for example a colleague's env file in Downloads.
- **Edits ask first.** The `deny` entries `Edit(**/.env)`, `.env.local`, `.env.production` and `.env.staging`
  become `ask` entries, with `.env.*.local` added. This is the master prompt's own permission list
  ("ask: изменение `.env*`").
- **Closed as before:**
  - `envprod*`, the servers' env copies;
  - `key.md` and private keys (`*.key`, `*-key.pem`, `*.p12`, `*.pfx`, `*.keystore`, `id_*`), plus `~/.ssh` and
    `~/.aws`;
  - inside a reference codebase (`app.uz`, the collectors, the legacy kvadro² checkout): every `.env*`,
    `settings.local.json` and database dump.
- **Unchanged:** the external model dispatcher (`scripts/ai/`, ADR-0021) keeps `.env*` on its closed list. Files
  sent to a third-party CLI stay limited by §15.4: values of secrets are not passed to subagents and external CLIs.
- **Values stay out of the record:** a value read from a local `.env` never goes into a commit, a document, a PR,
  a report or a brief for an external model.

## Consequences

- The agent sets up and repairs local environments itself: missing keys, generated local secrets, a comparison
  with a colleague's file. The developer no longer has to run scripts for it.
- A local `.env` value can now enter the model's context. This is acceptable for development values. Anyone who
  keeps a real staging or production value in a local `.env` must move it to an `envprod*` file or to the password
  manager.
- The rule applies to both developers: it lives in the committed hook and settings, because a project `deny`
  cannot be lifted per machine.
- The hook tests (`make ai-hooks-test`, CI's `tooling.yml`) pin the new boundary:
  - a local `.env` and a `.env` outside the project are allowed;
  - `envprod*`, `key.md`, private keys and a reference codebase's `.env*` are denied.
