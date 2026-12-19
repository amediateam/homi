# External model dispatcher — `scripts/ai/run.py`

One command hands a self-contained task to an external AI CLI — Codex (GPT-6.2 Sol, or GPT-6.3 Astra as the provider
`codex-astra`) or Antigravity `agy`
(Gemini 4 Neon) — and moves on to the next provider when one is out of quota. The lead session stays the
lead: it writes the brief, reads the answer and checks it. Python 3.9+, standard library only (ADR-0021).

```bash
python3 scripts/ai/run.py status                       # providers, quotas, chains
python3 scripts/ai/run.py exec --role review --diff --prompt "Check the diff for races and N+1"
python3 scripts/ai/run.py exec --role review --attach docs/plan.md --prompt "Weak spots of this plan?"
python3 scripts/ai/run.py exec --role research --brief brief.md
python3 scripts/ai/run.py exec --role mechanical --write --brief brief.md
python3 scripts/ai/run.py last                         # recent tasks
```

The script walks the role's chain from `routing.json`, skips a provider whose CLI is missing, that is switched
off or out of quota, and prints only the final answer and status lines. The brief, the full prompt, the result
and the logs are kept in `~/.ai-run/tasks/<checkout folder name>/`.

| Exit code | Meaning | What the lead does |
|---|---|---|
| 0 | done | reads the answer and checks it |
| 75 | `DELEGATE claude:<agent>` — no external provider is available, or the chain starts with Claude | gives the same `brief.md` to that agent |
| 76 | `PARTIAL` — a writing executor failed and the working tree changed | looks at the listed paths and decides who continues |
| 1 | nobody in the chain did the task | reads the reasons in the status line |
| 2 | usage or configuration error | fixes the call |

## Roles and chains

| Role | Chain | Access | For |
|---|---|---|---|
| `review` | Codex → Gemini → `claude:executor` | `isolated` | an independent review of a diff, a second opinion on a plan |
| `research` | Gemini → Codex → `claude:Explore` | `repo-read` | reading and analysing a large amount of code |
| `mechanical` | `claude:mechanic` → Codex → Gemini | `repo-write` | an implementation that follows a sample |
| `complex` | `claude:executor` → Codex → Gemini | `repo-write` | an implementation that needs decisions (`xhigh`) |

`claude:<agent>` is not started by the script: it stops with exit 75 and the lead starts that agent itself. The
writing roles begin with a Claude agent on purpose — see "What follows" below.

## What an external CLI can and cannot do

The same for Codex and Gemini; the profiles are in `routing.json` and are identical for everyone.
CLI bypass flags (`--dangerously-*`) are never used.

| Access | Open | Closed technically |
|---|---|---|
| `isolated` | the brief, `--diff`, `--attach`; an empty temporary directory | the repository, the home directory, the network |
| `repo-read` (also `review --repo`) | reading the repository, read-only commands | writes, the network, the home directory, secret files |
| `repo-write` (only with `--write`) | reading and writing in the checkout | the network (so no push, ssh, deploy), the home directory, secret files |

Secret files are one list in `routing.json` → `secrets`: `.env`, `.env.*` (except `.env.example`), any `*.env`
(`.ai/local.env` too), `envprod*`, `key.md`, `.npmrc`, `settings.local.json`, `auth.json`, keys and certificates,
database dumps (`*.dump`, `*.sql.gz`), plus `backend/storage` and Laravel's config cache. The list was compared
with the file names of the main checkout on 2026-11-29: nothing secret-looking is left outside it. The same list cuts such files out of `--diff` and refuses them in `--attach`. It covers only what
is listed: a secret written into another file is not caught.

`--diff` is the working tree against the merge-base with `main`, so it shows the whole branch including
uncommitted changes. It does not show untracked files: `git add -N <file>` first.

## What follows

- **No tests in the sandbox.** The network is off, so PostgreSQL, Redis and `*.homi.loc` are out of reach. A
  delegate writes "not run"; the lead runs the gates (`composer ci:check`, `pnpm test`) after it returns. This is
  why the writing chains start with a Claude agent, and why work an external model wrote is never accepted
  without the lead's own run.
- **One writer per checkout.** A `--write` run edits the checkout it is started from; automatic fallback to the
  next provider works only if the failed one changed nothing, otherwise the script stops with 76.
- **Delegates never commit or push.** Codex has only the instruction in the task for that; for Gemini the
  git commands that write are also denied by CLI rules.
- **git inside the sandbox** runs without your global git config: the home directory is closed, so the
  script points git at an empty one. In a linked worktree git commands fail altogether — the worktree's git
  data lives in the main checkout, outside the directory the CLI may read. `--diff` is not affected: the
  script takes it outside the sandbox.
- **Reference codebases are not reachable** from a delegate: they are outside the checkout.
- An `xhigh` run can take longer than ten minutes — start it in the background.

## Quotas and switching

- A quota error is remembered until the reset time the provider reported; until then the provider is skipped
  without a network call. The state is per machine, in `~/.ai-run/state.json`, never in the repository. Other
  projects on the same machine that use this dispatcher share the file, so a quota hit there counts here.
- For yourself only:

```bash
python3 scripts/ai/run.py provider codex off           # do not use Codex
python3 scripts/ai/run.py provider gemini reset        # forget a quota
python3 scripts/ai/run.py chain mechanical codex gemini claude:mechanic
python3 scripts/ai/run.py chain mechanical --reset
python3 scripts/ai/run.py exec --role review --provider gemini --diff --prompt "…"   # once
```

- `codex-astra` is the same Codex CLI with the same permission profiles and the stronger model `gpt-6.3-astra`. It is
  in no chain: name it with `--provider codex-astra` for complex writing work and for reviews; `codex` (`gpt-6.2-sol`)
  stays the model of the chains and of mechanical work. The writing roles start with a Claude agent, so a Codex
  writer always needs `--provider`.

- The chain for everyone is changed in `routing.json`, through a PR.

## Files

| File | What |
|---|---|
| `run.py` | the dispatcher; holds no project texts |
| `routing.json` | providers, permission profiles, the secret list, roles and chains, and the `project` block: the rules a delegate receives, the VCS, this document's path |
| `test_run.py` | `python3 scripts/ai/test_run.py` — 59 tests on stub CLIs, no network; runs in the `tooling` workflow |

## Machine requirements

- `codex` (signed in with `codex login`) and/or `agy` (Antigravity CLI; Gemini 4 Neon exists only there). A
  missing CLI is skipped and the task goes on down the chain.
- PHP, Node and git must be under one of `routing.json` → `toolchains` (`/opt/homebrew`, `/usr/local`,
  `/opt/local`); otherwise add the path there.
- The sandboxes were checked on macOS only.

## Verified and not verified (2026-11-29, the first developer's machine)

Verified:

- `test_run.py`: 59 tests on Python 3.9 and 3.15, and on Linux in the `tooling` workflow.
- The prompts and the permission profiles of this code were compared with the dispatcher it was ported from,
  on that project's config: identical byte for byte.
- Codex profiles in `codex sandbox`, without a model, in a linked worktree with a dummy `backend/.env`:
  16 probes of 16 as expected — the secret file, `backend/storage`, the home directory and the network are
  closed in every mode; writing to the checkout works only in `repo-write`.
- git inside the Codex sandbox: fails on `~/.gitconfig` as is; works in the main checkout once git is pointed
  at an empty global config (the script does that); fails in a linked worktree.
- Fallback on a quota, live, in another repository with the same `run.py`: Gemini ran out of quota, the
  script recorded the reset time, skipped Gemini and Codex and returned exit 75 with `DELEGATE claude:Explore`.

- Gemini 4 Neon High in this repository, in a linked worktree. `research` (`repo-read`), 42 s: a correct answer
  with `path:line` pointers; `backend/storage` — `Operation not permitted`; the model declined to open the dummy
  `backend/.env` (in the other repository the same rule stopped the read itself: `Operation not permitted`);
  `git log` failed as described above. `mechanical --write` (`repo-write`), 17 s: only the probe file appeared.

Not verified:

- git inside the sandbox from the main checkout with a real model.
- A real Codex answer (quota until 2026-12-03); whether Codex and Antigravity pass the git environment on
  to the commands they run.
- Other machines, Linux, Windows.
