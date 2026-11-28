#!/usr/bin/env python3
"""ai-run — provider-agnostic dispatcher of delegated tasks to external AI CLIs.

Walks the role's chain of executors (scripts/ai/routing.json), skips providers whose CLI
is missing, that are disabled personally or whose quota is exhausted, and prints only the
final answer plus status lines. Logs, brief and result live in ~/.ai-run/tasks/<repo>/.

The external CLI's permissions come from the role's access mode (isolated / repo-read /
repo-write) — profiles in routing.json. In every profile the network is off, the home
directory and secret files are closed for reading. CLI bypass flags (--dangerously-*) are
never used.

Exit codes: 0 — done; 75 — DELEGATE claude:<agent> (a Claude agent in the current session
must take the task, same brief); 76 — a writing executor failed and the working copy was
changed (the orchestrator decides who continues); 1 — nobody succeeded; 2 — usage error.

Stdlib only. Personal state (quotas, disabled providers, own chains) lives in
~/.ai-run/state.json, never in versioned files: everyone has their own quotas.

Everything project-specific (prompt texts, VCS, documentation path) is in the "project"
block of routing.json; the code holds no project texts.
"""
from __future__ import annotations

import argparse
import copy
import fnmatch
import json
import os
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time
from datetime import datetime
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
ROUTING_FILE = Path(__file__).resolve().with_name("routing.json")
HOME = Path(os.environ.get("AI_RUN_HOME", "~/.ai-run")).expanduser()
STATE_FILE = HOME / "state.json"
TASKS_DIR = HOME / "tasks" / REPO.name

EXIT_DELEGATE = 75
EXIT_PARTIAL = 76
KEEP_TASKS = 40
ARGV_PROMPT_LIMIT = 120_000  # bytes; longer prompts make agy read the task from a file
DEFAULT_COOLDOWN = 3600
CODEX_PROFILE = "airun"
SECRET_SCAN_DEPTH = 10
SECRET_SCAN_SKIP = {"node_modules", "vendor", ".svn", ".git", "storage", "dist", "build", ".idea"}

# project.prompts: every value is an array of strings, joined with "\n".
PROMPT_KEYS = (
    "rules_common", "rules_repo", "rules_read", "rules_write",
    "report_review", "report_research", "report_write",
    "task_heading", "diff_heading",
)
# Optional keys; {path} is replaced with the file path. Defaults are generic, not project texts.
PROMPT_DEFAULTS = {
    "attachment_heading": ["### File `{path}`"],
    "task_file_pointer": [
        "Read the file {path} in full and carry out the task from it. The delegate rules in the file are mandatory."
    ],
}
VCS_KINDS = ("svn", "git")


def fail(message: str, code: int = 2) -> "None":
    print(f"[ai-run] error: {message}", file=sys.stderr)
    sys.exit(code)


def load_json(path: Path, default):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except FileNotFoundError:
        return default
    except (OSError, ValueError) as exc:
        fail(f"cannot read {path}: {exc}")


def load_state() -> dict:
    state = load_json(STATE_FILE, {})
    state.setdefault("cooldowns", {})
    state.setdefault("disabled", [])
    state.setdefault("chains", {})
    return state


def save_state(state: dict) -> None:
    HOME.mkdir(parents=True, exist_ok=True)
    tmp = STATE_FILE.with_suffix(".tmp")
    tmp.write_text(json.dumps(state, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    tmp.replace(STATE_FILE)


def prompt_text(value, key: str) -> str:
    """project.prompts.<key>: an array of strings → one text joined with "\\n"."""
    if not isinstance(value, list) or not all(isinstance(line, str) for line in value):
        fail(f"routing.json: project.prompts.{key} must be an array of strings")
    return "\n".join(value)


def load_project(routing: dict) -> dict:
    """Validated "project" block with prompts normalized to plain strings."""
    project = routing.get("project")
    if not isinstance(project, dict):
        fail(f'{ROUTING_FILE}: no "project" block (doc, vcs, prompts) — see routing.sample.json')
    for key in ("doc", "vcs", "prompts"):
        if key not in project:
            fail(f"routing.json: project.{key} is missing")
    if not isinstance(project["doc"], str) or not project["doc"].strip():
        fail("routing.json: project.doc must be a non-empty string")
    if project["vcs"] not in VCS_KINDS:
        fail(f"routing.json: project.vcs must be one of {', '.join(VCS_KINDS)}, got {project['vcs']!r}")
    if project["vcs"] == "git":
        base = project.get("diff_base")
        if not isinstance(base, str) or not base.strip():
            fail("routing.json: project.diff_base (branch to diff against) is required when vcs is git")
    prompts = project["prompts"]
    if not isinstance(prompts, dict):
        fail("routing.json: project.prompts must be an object")
    texts = {}
    for key in PROMPT_KEYS:
        if key not in prompts:
            fail(f"routing.json: project.prompts.{key} is missing")
        texts[key] = prompt_text(prompts[key], key)
    for key, default in PROMPT_DEFAULTS.items():
        texts[key] = prompt_text(prompts.get(key, default), key)
    project = dict(project)
    project["prompts"] = texts
    return project


def load_routing(state: dict) -> dict:
    routing = load_json(ROUTING_FILE, None)
    if not routing:
        fail(f"no routing file {ROUTING_FILE}")
    routing["project"] = load_project(routing)
    for role, chain in state["chains"].items():
        if role in routing["roles"]:
            routing["roles"][role]["chain"] = chain
    return routing


def find_bin(candidates: list) -> "str | None":
    for candidate in candidates:
        if "/" in candidate or candidate.startswith("~"):
            path = Path(candidate).expanduser()
            if path.is_file() and os.access(path, os.X_OK):
                return str(path)
        else:
            found = shutil.which(candidate)
            if found:
                return found
    return None


def fmt_time(epoch: float) -> str:
    moment = datetime.fromtimestamp(epoch)
    if moment.date() == datetime.now().date():
        return moment.strftime("%H:%M")
    return moment.strftime("%d.%m %H:%M")


def availability(name: str, cfg: dict, state: dict) -> "tuple[bool, str]":
    """(available, reason) — no network calls."""
    if name in state["disabled"]:
        return False, "disabled manually"
    cooldown = state["cooldowns"].get(name)
    if cooldown:
        if cooldown.get("until", 0) > time.time():
            return False, f"quota until {fmt_time(cooldown['until'])}"
        del state["cooldowns"][name]
        save_state(state)
    if not find_bin(cfg["bin"]):
        return False, "CLI not installed"
    return True, "ok"


# --- exhausted-quota detection (only the two signatures captured live) ---

CODEX_QUOTA = re.compile(r"hit your usage limit", re.I)
CODEX_RETRY = re.compile(
    r"try again at ([A-Z][a-z]{2})[a-z]* (\d{1,2})(?:st|nd|rd|th)?, (\d{4}) (\d{1,2}):(\d{2}) ?(AM|PM)"
)
AGY_QUOTA = re.compile(r"RESOURCE_EXHAUSTED|Individual quota reached", re.I)
AGY_RESET = re.compile(r"Resets in ((?:\d+h)?(?:\d+m)?(?:\d+s)?)")
MONTHS = {m: i for i, m in enumerate(
    ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"], 1)}


def quota_until(kind: str, text: str) -> "float | None":
    """Quota reset time (epoch) or None if this is not a quota error."""
    now = time.time()
    if kind == "codex":
        if not CODEX_QUOTA.search(text):
            return None
        match = CODEX_RETRY.search(text)
        if match and match.group(1) in MONTHS:
            month, day, year, hour, minute, ampm = match.groups()
            hour = int(hour) % 12 + (12 if ampm == "PM" else 0)
            try:
                return datetime(int(year), MONTHS[month], int(day), hour, int(minute)).timestamp()
            except ValueError:
                pass
        return now + DEFAULT_COOLDOWN
    if kind == "agy":
        if not AGY_QUOTA.search(text):
            return None
        match = AGY_RESET.search(text)
        if match and match.group(1):
            parts = dict((unit, int(num)) for num, unit in re.findall(r"(\d+)([hms])", match.group(1)))
            seconds = parts.get("h", 0) * 3600 + parts.get("m", 0) * 60 + parts.get("s", 0)
            if seconds:
                return now + seconds + 60
        return now + DEFAULT_COOLDOWN
    return None


# --- secrets: one list of names for every check ---

def is_secret_name(name: str, routing: dict) -> bool:
    """The file name matches secrets.names (case-insensitive: APFS does not distinguish case)."""
    name = name.lower()
    secrets = routing.get("secrets", {})
    if any(fnmatch.fnmatchcase(name, pattern.lower()) for pattern in secrets.get("allow_names", [])):
        return False
    return any(fnmatch.fnmatchcase(name, pattern.lower()) for pattern in secrets.get("names", []))


def is_secret(path: str, routing: dict) -> bool:
    """The path (relative to the project root or absolute) is a secret by name or by secrets.paths."""
    normalized = path.replace("\\", "/").lower()
    for entry in routing.get("secrets", {}).get("paths", []):
        entry = entry.strip("/").lower()
        if normalized == entry or normalized.startswith(entry + "/") or f"/{entry}/" in f"/{normalized}/":
            return True
    return is_secret_name(normalized.rsplit("/", 1)[-1], routing)


def secret_paths(root: Path, routing: dict) -> list:
    """Existing files and directories under root from secrets.paths (relative, as in routing.json)."""
    return [p.strip("/") for p in routing.get("secrets", {}).get("paths", []) if (Path(root) / p).exists()]


def secret_files(root: Path, routing: dict) -> list:
    """Absolute paths of secret files under root (the walk is depth-limited)."""
    root = Path(os.path.realpath(root))
    found = {str(root / p) for p in secret_paths(root, routing)}
    for current, dirs, files in os.walk(root):
        depth = len(Path(current).relative_to(root).parts)
        dirs[:] = [] if depth >= SECRET_SCAN_DEPTH else [d for d in dirs if d not in SECRET_SCAN_SKIP]
        for name in files:
            if is_secret_name(name, routing):
                found.add(str(Path(current) / name))
    return sorted(found)


# --- version control: svn and git behind one dispatch table (VCS) ---
#
# Each backend has three parts: "diff" runs the diff command and returns its text,
# "sections" splits a diff text into (paths of the section, section text) — pure parsing,
# "status" returns [(status, path)] of the working copy or None if the VCS is unavailable.

GIT = ["git", "-c", "core.quotePath=false"]


def _vcs_run(cmd: list) -> "subprocess.CompletedProcess | None":
    try:
        return subprocess.run(cmd, cwd=REPO, capture_output=True, text=True, errors="replace")
    except FileNotFoundError:
        return None


def _svn_diff_text(paths: list, project: dict) -> str:
    proc = _vcs_run(["svn", "diff", *paths])
    if proc is None:
        fail("svn not found — --diff is unavailable")
    if proc.returncode != 0:
        fail(f"svn diff: {proc.stderr.strip()[:300]}")
    return proc.stdout


def _svn_sections(text: str) -> list:
    sections = []
    for section in re.split(r"(?m)^(?=Index: )", text):
        header = re.match(r"Index: (.+)", section)
        sections.append(([header.group(1).strip()] if header else [], section))
    return sections


def _svn_status() -> "list | None":
    proc = _vcs_run(["svn", "status"])
    if proc is None or proc.returncode != 0:
        return None
    entries = []
    for line in proc.stdout.splitlines():
        if len(line) < 9:
            continue
        entries.append((line[:7], line[8:].strip()))
    return entries


def _git_diff_text(paths: list, project: dict) -> str:
    """Working tree (uncommitted changes included) against merge-base(HEAD, diff_base);
    without a merge-base — against HEAD."""
    base = _vcs_run([*GIT, "merge-base", "HEAD", project["diff_base"]])
    if base is None:
        fail("git not found — --diff is unavailable")
    ref = base.stdout.strip() if base.returncode == 0 and base.stdout.strip() else "HEAD"
    # Prefixes and external tools are pinned so user config (diff.noprefix, diff.mnemonicPrefix,
    # diff.external, color.ui=always) cannot change the headers the secret filter relies on.
    proc = _vcs_run([*GIT, "diff", "--no-color", "--no-ext-diff", "--no-textconv",
                     "--src-prefix=a/", "--dst-prefix=b/", ref, "--", *paths])
    if proc is None:
        fail("git not found — --diff is unavailable")
    if proc.returncode != 0:
        fail(f"git diff {ref}: {proc.stderr.strip()[:300]}")
    return proc.stdout


GIT_ESCAPES = {"n": "\n", "t": "\t", "r": "\r", '"': '"', "\\": "\\"}


def _git_unquote(path: str) -> str:
    """Undo git's C-style quoting of a path ("a/x\\ty")."""
    if len(path) >= 2 and path.startswith('"') and path.endswith('"'):
        return re.sub(r'\\(["\\ntr])', lambda m: GIT_ESCAPES[m.group(1)], path[1:-1])
    return path


def _git_section_paths(section: str) -> list:
    """Every path a `diff --git` section may refer to: both sides of the header (names may contain
    spaces, so each " b/" split is tried), ---/+++ lines and rename/copy lines. Over-inclusive on
    purpose: a secret anywhere in the section drops the whole section."""
    lines = section.split("\n")
    candidates = []
    rest = lines[0][len("diff --git "):]
    for match in re.finditer(r' (?="?b/)', rest):
        candidates += [rest[:match.start()], rest[match.start() + 1:]]
    for line in lines[1:]:
        if line.startswith("@@"):
            break
        for prefix in ("--- ", "+++ ", "rename from ", "rename to ", "copy from ", "copy to "):
            if line.startswith(prefix):
                candidates.append(line[len(prefix):].rstrip("\t"))
    paths = []
    for raw in candidates:
        path = _git_unquote(raw)
        if path == "/dev/null":
            continue
        if path.startswith(("a/", "b/")):
            path = path[2:]
        if path and path not in paths:
            paths.append(path)
    return paths


def _git_sections(text: str) -> list:
    sections = []
    for section in re.split(r"(?m)^(?=diff --git )", text):
        paths = _git_section_paths(section) if section.startswith("diff --git ") else []
        sections.append((paths, section))
    return sections


def _git_status() -> "list | None":
    proc = _vcs_run([*GIT, "status", "--porcelain", "-z", "--untracked-files=all"])
    if proc is None or proc.returncode != 0:
        return None
    entries = []
    items = proc.stdout.split("\0")
    index = 0
    while index < len(items):
        item = items[index]
        index += 1
        if len(item) < 4:
            continue
        status, path = item[:2], item[3:]
        if "R" in status or "C" in status:
            index += 1  # with -z a rename/copy is followed by its original path
        entries.append((status, path))
    return entries


VCS = {
    "svn": {"diff": _svn_diff_text, "sections": _svn_sections, "status": _svn_status},
    "git": {"diff": _git_diff_text, "sections": _git_sections, "status": _git_status},
}


def vcs_backend(routing: dict) -> dict:
    return VCS[routing["project"]["vcs"]]


def filter_diff(text: str, routing: dict) -> "tuple[str, list]":
    """Diff text without sections touching secrets. Returns (diff, dropped paths)."""
    kept, dropped = [], []
    for paths, section in vcs_backend(routing)["sections"](text):
        secret = next((path for path in paths if is_secret(path, routing)), None)
        if secret is not None:
            dropped.append(secret)
        else:
            kept.append(section)
    return "".join(kept), dropped


def vcs_diff(paths: list, routing: dict) -> "tuple[str, list]":
    """Diff of the working copy (svn) or of the branch (git) without secret sections."""
    return filter_diff(vcs_backend(routing)["diff"](paths, routing["project"]), routing)


# --- task assembly ---

def read_attachment(raw: str, routing: dict) -> str:
    path = Path(raw).expanduser()
    if not path.is_absolute():
        path = REPO / path
    resolved = path.resolve()
    try:
        shown = str(resolved.relative_to(REPO))
    except ValueError:
        shown = str(path)
    # The real target is checked too: a harmless name may be a symlink to a secret file.
    if is_secret(shown, routing) or is_secret(str(resolved), routing):
        fail(f"--attach {shown}: looks like a secret file, not sending it to an external service")
    try:
        body = path.read_text(encoding="utf-8", errors="replace")
    except OSError as exc:
        fail(f"--attach {shown}: {exc}")
    heading = routing["project"]["prompts"]["attachment_heading"].replace("{path}", shown)
    return f"{heading}\n\n~~~\n{body.rstrip()}\n~~~"


def build_prompt(role: str, access: str, write: bool, brief: str, diff: str, attachments: list,
                 prompts: dict) -> str:
    """prompts — project.prompts normalized by load_project (plain strings)."""
    rules = [prompts["rules_common"]]
    if access != "isolated":
        rules.append(prompts["rules_repo"])
    rules.append(prompts["rules_write"] if write else prompts["rules_read"])
    if write:
        report = prompts["report_write"]
    elif role == "review":
        report = prompts["report_review"]
    else:
        report = prompts["report_research"]
    parts = ["\n".join(rules), report, prompts["task_heading"] + "\n\n" + brief.strip()]
    parts.extend(attachments)
    if diff:
        parts.append(prompts["diff_heading"] + "\n\n~~~diff\n" + diff.rstrip() + "\n~~~")
    return "\n\n".join(parts) + "\n"


# --- working copy ---

def wc_snapshot(routing: dict) -> "dict | None":
    """Path → (status, mtime, size) from the VCS status; None if the VCS is unavailable."""
    entries = vcs_backend(routing)["status"]()
    if entries is None:
        return None
    snapshot = {}
    for status, path in entries:
        try:
            stat = (REPO / path).stat()
            snapshot[path] = (status, stat.st_mtime_ns, stat.st_size)
        except OSError:
            snapshot[path] = (status, 0, 0)
    return snapshot


def wc_changed(before: "dict | None", after: "dict | None") -> list:
    if before is None or after is None:
        return []
    return sorted(p for p in set(before) | set(after) if before.get(p) != after.get(p))


# --- permissions: profiles from routing.json → CLI arguments ---

def toml_inline(value) -> str:
    """JSON value → TOML (nested tables inline), for `codex -c key=value`."""
    if isinstance(value, dict):
        return "{" + ",".join(f"{json.dumps(str(k), ensure_ascii=False)}={toml_inline(v)}" for k, v in value.items()) + "}"
    if isinstance(value, list):
        return "[" + ",".join(toml_inline(item) for item in value) + "]"
    if isinstance(value, bool):
        return "true" if value else "false"
    if isinstance(value, (int, float)):
        return str(value)
    if value is None:
        fail("null in a codex permission profile — TOML has no such value")
    return json.dumps(str(value), ensure_ascii=False)


def codex_launch(binary: str, routing: dict) -> "tuple[str, list]":
    """(what to launch Codex with, which directories to additionally open for reading).

    The Codex sandbox helper re-executes its own binary inside the profile. A binary outside
    the toolchains directories (standalone install: a link from ~/.local/bin to ~/.codex/packages)
    cannot be read by the profile, and the session dies with
    `sandbox-exec: execvp() … Operation not permitted`. Then we launch it by its real path and
    open one install directory for reading — not the whole ~/.codex, where auth.json lives.
    If both paths are already inside toolchains, nothing changes.
    """
    real = os.path.realpath(binary)
    roots = set()
    for path in routing.get("toolchains", {}).get("paths", []):
        expanded = Path(path).expanduser()
        if expanded.is_dir():
            roots.update((str(expanded), os.path.realpath(expanded)))

    def inside(path: str, parent: str) -> bool:
        return path == parent or path.startswith(parent.rstrip("/") + "/")

    if all(any(inside(path, root) for root in roots) for path in (os.path.abspath(binary), real)):
        return binary, []
    home = os.path.realpath(Path.home())

    def grantable(directory: Path) -> bool:
        # Not the home directory nor its ancestor (root included); not a directory right inside
        # home (~/.local, ~/bin, ~/Downloads — unrelated things lie next to it); no secret files inside.
        if inside(home, str(directory)) or str(directory.parent) == home:
            return False
        try:
            return not any(is_secret_name(entry.name, routing) for entry in directory.iterdir())
        except OSError:
            return False

    # First the install root (parent of bin), then the binary's directory, as a last resort the file itself.
    parent = Path(real).parent
    for directory in ([parent.parent, parent] if parent.name == "bin" else [parent]):
        if grantable(directory):
            return real, [str(directory)]
    return real, [real]


def codex_profile(cfg: dict, access: str, routing: dict, extra_read: "tuple | list" = ()) -> str:
    """Codex permission profile. "@secrets" → patterns **/<name>; "@toolchains" → existing
    directories and extra_read (the install directory of Codex itself, see codex_launch)."""
    def expand(node):
        if not isinstance(node, dict):
            return node
        out = {}
        for key, val in node.items():
            if key == "@secrets":
                for name in routing.get("secrets", {}).get("names", []):
                    out[f"**/{name}"] = val
                for path in secret_paths(REPO, routing):
                    out[path] = val
            elif key == "@toolchains":
                for path in routing.get("toolchains", {}).get("paths", []):
                    if Path(path).expanduser().is_dir():
                        out[path] = val
                for path in extra_read:
                    out.setdefault(path, val)
            else:
                out[key] = expand(val)
        return out
    profile = cfg.get("profiles", {}).get(access)
    if not profile:
        fail(f"routing.json has no codex permission profile for access mode {access}")
    return toml_inline(expand(copy.deepcopy(profile)))


def agy_settings(cfg: dict, access: str, cwd: Path, routing: dict) -> "tuple[str | None, dict]":
    """(agy mode, session settings) with paths substituted."""
    profile = cfg.get("profiles", {}).get(access)
    if not profile:
        fail(f"routing.json has no agy permission profile for access mode {access}")
    real_cwd = os.path.realpath(cwd)
    real_home = os.path.realpath(Path.home())
    secrets = secret_files(cwd, routing) if access != "isolated" else []

    def expand(rule: str) -> list:
        if "{SECRETS}" in rule:
            return [rule.replace("{SECRETS}", path) for path in secrets]
        return [rule.replace("{CWD}", real_cwd).replace("{HOME}", real_home)]

    settings = copy.deepcopy(profile.get("settings", {}))
    permissions = settings.get("permissions", {})
    for kind in ("allow", "deny", "ask"):
        if kind in permissions:
            permissions[kind] = [expanded for rule in permissions[kind] for expanded in expand(rule)]
    return profile.get("mode"), settings


# --- running providers ---

def child_env(routing: dict) -> dict:
    """Environment of the external CLI. In a git project git is pointed at an empty global config:
    the home directory is closed in every profile, and git stops on an unreadable ~/.gitconfig."""
    env = dict(os.environ)
    if routing["project"]["vcs"] == "git":
        env.update({"GIT_CONFIG_GLOBAL": os.devnull, "GIT_CONFIG_NOSYSTEM": "1", "GIT_OPTIONAL_LOCKS": "0"})
    return env


def run_process(cmd: list, cwd: Path, stdin_text: "str | None", timeout: int, log: Path,
                env: "dict | None" = None) -> "tuple[int | None, str, str]":
    """(exit code | None on timeout, stdout, stderr). All output goes to the log."""
    proc = subprocess.Popen(
        cmd, cwd=cwd, env=env, text=True, errors="replace", start_new_session=True,
        stdin=subprocess.PIPE if stdin_text is not None else subprocess.DEVNULL,
        stdout=subprocess.PIPE, stderr=subprocess.PIPE,
    )
    try:
        out, err = proc.communicate(stdin_text, timeout=timeout)
        code = proc.returncode
    except subprocess.TimeoutExpired:
        try:
            os.killpg(proc.pid, signal.SIGTERM)
        except OSError:
            pass
        try:
            out, err = proc.communicate(timeout=10)
        except subprocess.TimeoutExpired:
            try:
                os.killpg(proc.pid, signal.SIGKILL)
            except OSError:
                pass
            out, err = proc.communicate()
        code = None
    except BaseException:
        # We were interrupted (SIGTERM, Ctrl+C): the external CLI in its own process group won't stop by itself.
        try:
            os.killpg(proc.pid, signal.SIGTERM)
        except OSError:
            pass
        raise
    out, err = out or "", err or ""
    log.write_text(f"{out}\n--- stderr ---\n{err}", encoding="utf-8")
    return code, out, err


def run_codex(cfg, binary, effort, access, routing, prompt, cwd, task_dir, timeout) -> dict:
    result_file = task_dir / "codex.last.md"
    binary, install_dirs = codex_launch(binary, routing)
    profile = codex_profile(cfg, access, routing, install_dirs)
    (task_dir / "codex.profile.toml").write_text(f"permissions.{CODEX_PROFILE} = {profile}\n", encoding="utf-8")
    cmd = [
        binary, "exec", "--ignore-user-config",
        "-m", cfg["model"], "-c", f'model_reasoning_effort="{effort}"',
        "-c", f"permissions.{CODEX_PROFILE}={profile}",
        "-c", f'default_permissions="{CODEX_PROFILE}"',
        "--skip-git-repo-check", "--color", "never",
        "-C", str(cwd), "-o", str(result_file),
    ]
    if access == "isolated":
        cmd.append("--ephemeral")
    cmd.append("-")
    code, out, err = run_process(cmd, cwd, prompt, timeout, task_dir / "codex.log", child_env(routing))
    text = result_file.read_text(encoding="utf-8", errors="replace").strip() if result_file.exists() else ""
    # Codex prints a banner, the task echo and errors to stderr. The echo is cut out so that a task
    # line starting with "ERROR:" is not taken for a provider error (and does not set a false quota).
    stream = out + "\n" + err
    echo = stream.rfind(prompt.strip()) if prompt.strip() else -1
    if echo >= 0:
        stream = stream[:echo] + stream[echo + len(prompt.strip()):]
    errors = "\n".join(line for line in stream.splitlines() if line.startswith(("ERROR:", "Error:", "error:")))
    return classify("codex", code, errors, text, f"{cfg['model']} / {effort}")


def run_agy(cfg, binary, effort, access, routing, prompt, cwd, task_dir, timeout) -> dict:
    model = cfg["models"][effort]
    mode, settings = agy_settings(cfg, access, cwd, routing)
    settings_file = task_dir / "gemini.settings.json"
    cmd = [binary, "--model", model, "--sandbox", "--settings", str(settings_file),
           "--output-format", "json", "--print-timeout", f"{timeout}s"]
    if mode:
        cmd += ["--mode", mode]
    if len(prompt.encode("utf-8")) > ARGV_PROMPT_LIMIT:
        if access == "isolated":
            task_file = cwd / "TASK.md"
        else:
            # The task directory is attached read-only: it holds the brief, settings and logs.
            real_task_dir = os.path.realpath(task_dir)
            task_file = Path(real_task_dir) / "TASK.md"
            cmd += ["--add-dir", real_task_dir]
            settings.setdefault("permissions", {}).setdefault("deny", []).append(f"write_file({real_task_dir})")
        task_file.write_text(prompt, encoding="utf-8")
        cmd += ["-p", routing["project"]["prompts"]["task_file_pointer"].replace("{path}", str(task_file))]
    else:
        cmd += ["-p", prompt]
    settings_file.write_text(json.dumps(settings, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    code, out, err = run_process(cmd, cwd, None, timeout + 30, task_dir / "gemini.log", child_env(routing))
    payload = {}
    try:
        payload = json.loads(out.strip())
    except ValueError:
        for line in out.splitlines():
            if line.lstrip().startswith("{"):
                try:
                    payload = json.loads(line)
                except ValueError:
                    continue
    if not isinstance(payload, dict):
        payload = {}
    failed = payload.get("status") == "ERROR"
    text = "" if failed else (payload.get("response") or "").strip()
    errors = "\n".join(filter(None, [str(payload.get("error") or ""), err.strip()]))
    denied = payload.get("denied_actions") or []
    if denied and not text:
        names = ", ".join(str(item.get("display_name") or item.get("action")) for item in denied if isinstance(item, dict))
        errors = f"denied without asking: {names}\n{errors}"
    return classify("agy", code if not failed else (code or 1), errors, text, model)


def classify(kind: str, code: "int | None", errors: str, text: str, model: str) -> dict:
    """errors — provider diagnostics only, without the task text and without the model's answer."""
    if code == 0 and text:
        return {"status": "ok", "model": model, "text": text, "detail": "ok"}
    until = quota_until(kind, errors)
    if until:
        return {"status": "quota", "until": until, "model": model, "detail": f"quota until {fmt_time(until)}"}
    if code is None:
        return {"status": "timeout", "model": model, "detail": "timeout"}
    tail = " ".join(errors.strip().splitlines()[:2])[:240]
    if code != 0:
        return {"status": "error", "model": model, "detail": f"exit {code}: {tail or 'no message, see the log'}"}
    return {"status": "error", "model": model, "detail": f"exit 0 but empty answer{': ' + tail if tail else ''}"}


RUNNERS = {"codex": run_codex, "agy": run_agy}


# --- commands ---

def new_task_dir(role: str, label: str) -> Path:
    slug = re.sub(r"[^a-zA-Z0-9а-яА-Я_-]+", "-", label).strip("-")[:40] if label else ""
    name = datetime.now().strftime("%Y%m%d-%H%M%S") + f"-{role}" + (f"-{slug}" if slug else "")
    task_dir = TASKS_DIR / name
    task_dir.mkdir(parents=True, exist_ok=True)
    existing = sorted(p for p in TASKS_DIR.iterdir() if p.is_dir())
    for old in existing[:-KEEP_TASKS]:
        shutil.rmtree(old, ignore_errors=True)
    return task_dir


def cmd_exec(args) -> int:
    state = load_state()
    routing = load_routing(state)
    role_cfg = routing["roles"].get(args.role)
    if not role_cfg:
        fail(f"no role {args.role!r}; available: {', '.join(routing['roles'])}")

    access = role_cfg["access"]
    if args.repo and access == "isolated":
        access = "repo-read"
    write = access == "repo-write"
    effort = args.effort or role_cfg.get("effort", "high")

    if args.provider:
        if args.provider not in routing["providers"]:
            fail(f"no provider {args.provider!r}; available: {', '.join(routing['providers'])}")
        chain = [args.provider]
    else:
        chain = list(role_cfg["chain"])

    if args.prompt:
        brief = args.prompt
    elif args.brief == "-":
        brief = sys.stdin.read()
    elif args.brief:
        try:
            brief = Path(args.brief).expanduser().read_text(encoding="utf-8")
        except OSError as exc:
            fail(f"--brief: {exc}")
    else:
        fail("need --brief FILE (or -) or --prompt TEXT")
    if not brief.strip():
        fail("empty brief")

    diff, dropped = ("", [])
    if args.diff is not None:
        diff, dropped = vcs_diff(args.diff, routing)
        if not diff.strip():
            fail(f"{routing['project']['vcs']} diff is empty — nothing to send for review")
    attachments = [read_attachment(p, routing) for p in args.attach]

    task_dir = new_task_dir(args.role, args.label)
    (task_dir / "brief.md").write_text(brief, encoding="utf-8")
    prompt = build_prompt(args.role, access, write, brief, diff, attachments, routing["project"]["prompts"])
    (task_dir / "prompt.md").write_text(prompt, encoding="utf-8")
    timeout = args.timeout or routing.get("timeouts", {}).get(effort, 540)

    if dropped:
        print(f"[ai-run] secret files excluded from the diff: {', '.join(dropped)}")

    attempts = []
    outcome = {"code": 1, "line": "nobody in the chain completed the task"}

    for entry in chain:
        if entry.startswith("claude:"):
            outcome = {"code": EXIT_DELEGATE,
                       "line": f"DELEGATE {entry} role={args.role} effort={effort} brief={task_dir / 'brief.md'}"}
            break

        cfg = routing["providers"].get(entry)
        if not cfg:
            attempts.append(f"{entry}: not in routing.json")
            continue
        ok, reason = availability(entry, cfg, state)
        if not ok:
            attempts.append(f"{entry}: {reason}")
            continue
        if effort not in (cfg.get("models") or cfg.get("efforts") or []):
            attempts.append(f"{entry}: no {effort} level")
            continue
        if write and not args.write:
            fail(f"role {args.role} gives the external CLI ({entry}) write access to the working copy — "
                 "pass --write explicitly (one writer at a time)")

        # isolated: an empty temporary directory outside home — the repository is not visible from there.
        cwd = Path(os.path.realpath(tempfile.mkdtemp(prefix="ai-run-"))) if access == "isolated" else REPO
        before = wc_snapshot(routing) if write else None
        started = time.time()
        try:
            result = RUNNERS[cfg["kind"]](cfg, find_bin(cfg["bin"]), effort, access, routing, prompt, cwd, task_dir, timeout)
        finally:
            if access == "isolated":
                shutil.rmtree(cwd, ignore_errors=True)
        seconds = int(time.time() - started)
        after = wc_snapshot(routing) if write else None
        changed = wc_changed(before, after) if write else []
        # Without a VCS status nobody can tell whether a failed writer left changes behind.
        unknown = write and (before is None or after is None)

        if result["status"] == "quota":
            state["cooldowns"][entry] = {"until": result["until"], "seen": time.time()}
            save_state(state)

        if result["status"] == "ok":
            (task_dir / "result.md").write_text(result["text"] + "\n", encoding="utf-8")
            outcome = {"code": 0, "text": result["text"], "changed": changed,
                       "line": f"OK role={args.role} provider={entry} model={result['model']} "
                               f"access={access} {seconds}s task={task_dir}"}
            attempts.append(f"{entry}: ok")
            break

        attempts.append(f"{entry}: {result['detail']}")
        if changed or unknown:
            what = "working copy changed" if changed else "working copy state unknown (VCS status unavailable)"
            outcome = {"code": EXIT_PARTIAL, "changed": changed,
                       "line": f"PARTIAL provider={entry} ({result['detail']}) — {what}, "
                               f"automatic fallback disabled; brief={task_dir / 'brief.md'}"}
            break

    (task_dir / "meta.json").write_text(json.dumps({
        "role": args.role, "access": access, "effort": effort, "chain": chain,
        "attempts": attempts, "exit": outcome["code"], "changed": outcome.get("changed", []),
        "finished": datetime.now().isoformat(timespec="seconds"),
    }, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    print(f"[ai-run] {outcome['line']}")
    skipped = [a for a in attempts if not a.endswith(": ok")]
    if skipped:
        print(f"[ai-run] skipped/failed: {'; '.join(skipped)}")
    if outcome.get("changed"):
        print(f"[ai-run] changed in the working copy: {', '.join(outcome['changed'])}")
    if outcome.get("text"):
        print("---")
        print(outcome["text"])
    return outcome["code"]


ACCESS_ABOUT = {
    "isolated": "empty directory; repository, home and network closed",
    "repo-read": "repository read-only; writes, network, home and secrets closed",
    "repo-write": "repository writable (needs --write); network, home and secrets closed",
}


def cmd_status(args) -> int:
    state = load_state()
    routing = load_routing(state)
    print("Providers:")
    for name, cfg in routing["providers"].items():
        _, reason = availability(name, cfg, state)
        model = cfg.get("model") or " | ".join(cfg.get("models", {}).values())
        print(f"  {name:<7} {model:<44} {reason}")
    print("Roles (chain left to right; claude:<agent> = hand over to a Claude agent in the session):")
    for role, cfg in routing["roles"].items():
        mark = " (personal chain)" if role in state["chains"] else ""
        print(f"  {role:<11} {' → '.join(cfg['chain']):<40} [{cfg['access']}, {cfg.get('effort', 'high')}]{mark}")
    print("External CLI permissions by access mode:")
    for access, about in ACCESS_ABOUT.items():
        print(f"  {access:<11} {about}")
    print(f"Personal state: {STATE_FILE}")
    print(f"Documentation: {routing['project']['doc']}")
    return 0


def cmd_provider(args) -> int:
    state = load_state()
    routing = load_routing(state)
    if args.name not in routing["providers"]:
        fail(f"no provider {args.name!r}; available: {', '.join(routing['providers'])}")
    if args.action == "off" and args.name not in state["disabled"]:
        state["disabled"].append(args.name)
    elif args.action == "on":
        state["disabled"] = [p for p in state["disabled"] if p != args.name]
    elif args.action == "reset":
        state["cooldowns"].pop(args.name, None)
    save_state(state)
    return cmd_status(args)


def cmd_chain(args) -> int:
    state = load_state()
    routing = load_routing(state)
    if args.role not in routing["roles"]:
        fail(f"no role {args.role!r}; available: {', '.join(routing['roles'])}")
    if args.reset or not args.entries:
        state["chains"].pop(args.role, None)
    else:
        for entry in args.entries:
            if not entry.startswith("claude:") and entry not in routing["providers"]:
                fail(f"unknown executor {entry!r}: a provider from routing.json or claude:<agent>")
        state["chains"][args.role] = args.entries
    save_state(state)
    return cmd_status(args)


def cmd_last(args) -> int:
    if not TASKS_DIR.is_dir():
        print("no tasks yet")
        return 0
    for task in sorted(p for p in TASKS_DIR.iterdir() if p.is_dir())[-args.count:]:
        meta = load_json(task / "meta.json", {})
        print(f"{task.name}  exit={meta.get('exit', '?')}  {'; '.join(meta.get('attempts', []))}")
    print(f"directory: {TASKS_DIR}")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(prog="ai-run", description=__doc__.split("\n\n")[0])
    sub = parser.add_subparsers(dest="command", required=True)

    p_exec = sub.add_parser("exec", help="run a task along the role's chain")
    p_exec.add_argument("--role", required=True)
    p_exec.add_argument("--brief", help="file with the brief or - (stdin)")
    p_exec.add_argument("--prompt", help="short brief as a string")
    p_exec.add_argument("--diff", nargs="*", metavar="PATH",
                        help="attach the VCS diff, all or the given paths (svn: working copy; "
                             "git: working tree against merge-base with project.diff_base)")
    p_exec.add_argument("--attach", action="append", default=[], metavar="FILE", help="attach a file (repeatable)")
    p_exec.add_argument("--provider", help="only this provider, no chain")
    p_exec.add_argument("--effort", choices=["high", "xhigh"])
    p_exec.add_argument("--repo", action="store_true", help="for an isolated role: grant read access to the repository")
    p_exec.add_argument("--write", action="store_true", help="allow the external CLI to write to the working copy")
    p_exec.add_argument("--timeout", type=int, help="seconds per provider")
    p_exec.add_argument("--label", default="", help="task label for the directory name")
    p_exec.set_defaults(func=cmd_exec)

    p_status = sub.add_parser("status", help="providers, quotas, role chains and permissions")
    p_status.set_defaults(func=cmd_status)

    p_provider = sub.add_parser("provider", help="personally enable/disable a provider or reset its quota")
    p_provider.add_argument("name")
    p_provider.add_argument("action", choices=["on", "off", "reset"])
    p_provider.set_defaults(func=cmd_provider)

    p_chain = sub.add_parser("chain", help="personal role chain: chain mechanical codex gemini claude:mechanic")
    p_chain.add_argument("role")
    p_chain.add_argument("entries", nargs="*")
    p_chain.add_argument("--reset", action="store_true")
    p_chain.set_defaults(func=cmd_chain)

    p_last = sub.add_parser("last", help="latest tasks")
    p_last.add_argument("count", nargs="?", type=int, default=5)
    p_last.set_defaults(func=cmd_last)

    args = parser.parse_args()
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(128 + signal.SIGTERM))
    return args.func(args)


if __name__ == "__main__":
    sys.exit(main())
