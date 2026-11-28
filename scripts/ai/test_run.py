#!/usr/bin/env python3
"""Tests for run.py (stdlib unittest). Real codex/agy and the network are never called:
providers point at stub scripts, state lives in a temporary AI_RUN_HOME.

Run: python3 test_run.py   (AIRUN_TARGET=/path/to/run.py tests another copy, e.g. a mutant)
"""
from __future__ import annotations

import contextlib
import copy
import importlib.util
import io
import json
import os
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import time
import unittest
from datetime import datetime
from pathlib import Path

sys.dont_write_bytecode = True
HERE = Path(__file__).resolve().parent
TARGET = Path(os.environ.get("AIRUN_TARGET", HERE / "run.py")).resolve()
os.environ["AI_RUN_HOME"] = tempfile.mkdtemp(prefix="airun-test-home-")
# Hermetic git: no user/system config (signing, hooks, prefixes), fixed identity.
os.environ.update({
    "GIT_CONFIG_GLOBAL": os.devnull, "GIT_CONFIG_NOSYSTEM": "1",
    "GIT_AUTHOR_NAME": "t", "GIT_AUTHOR_EMAIL": "t@example.invalid",
    "GIT_COMMITTER_NAME": "t", "GIT_COMMITTER_EMAIL": "t@example.invalid",
})

_spec = importlib.util.spec_from_file_location("airun_under_test", TARGET)
run = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(run)

HAS_GIT = shutil.which("git") is not None
CODEX_QUOTA_TEXT = ("ERROR: You've hit your usage limit. Upgrade to Pro (https://chatgpt.com/explore/pro), "
                    "visit https://chatgpt.com/codex/settings/usage to purchase more credits or try again at "
                    "Mar 5th, 2099 3:07 PM.")
CODEX_QUOTA_UNTIL = datetime(2099, 3, 5, 15, 7).timestamp()
AGY_QUOTA_TEXT = "RESOURCE_EXHAUSTED: Individual quota reached. Resets in 2h3m4s."

PROMPTS = {
    "rules_common": ["## Rules", "common line"],
    "rules_repo": ["- repo rule"],
    "rules_read": ["- read only"],
    "rules_write": ["- write rule"],
    "report_review": ["## Report", "review format"],
    "report_research": ["## Report", "research format"],
    "report_write": ["## Report", "write format"],
    "task_heading": ["## Task"],
    "diff_heading": ["## Diff (git diff)"],
    "attachment_heading": ["### Attached `{path}`"],
    "task_file_pointer": ["POINTER {path}"],
}
TEXT = {key: "\n".join(value) for key, value in PROMPTS.items()}
SECRETS = {
    "names": [".env", ".env.*", "settings.local.json", "auth.json", "*.pem", "*.key"],
    "allow_names": [".env.example"],
    "paths": ["backend/storage", "backend/bootstrap/cache/config.php"],
}

STUB = r'''
import json, os, re, sys
name = os.path.basename(sys.argv[0])
argv = sys.argv[1:]
scenario = os.environ.get("STUB_" + name.upper(), "ok")
stdin = sys.stdin.read() if name == "codex" else ""
record = {"name": name, "argv": argv, "stdin": stdin, "cwd": os.getcwd()}
record["git_env"] = [os.environ.get(key) for key in ("GIT_CONFIG_GLOBAL", "GIT_CONFIG_NOSYSTEM", "GIT_OPTIONAL_LOCKS")]
if "-p" in argv:
    pointer = argv[argv.index("-p") + 1]
    match = re.search(r"(/\S*TASK\.md)", pointer)
    record["task_file_exists"] = bool(match and os.path.exists(match.group(1)))
if os.environ.get("STUB_LOG"):
    with open(os.environ["STUB_LOG"], "a", encoding="utf-8") as fh:
        fh.write(json.dumps(record) + "\n")
if scenario.startswith("write-ok:") or scenario.startswith("write-fail:"):
    kind, target = scenario.split(":", 1)
    with open(os.path.join(os.getcwd(), target), "a", encoding="utf-8") as fh:
        fh.write("changed by stub\n")
    scenario = "ok" if kind == "write-ok" else "error"
if name == "codex":
    out = argv[argv.index("-o") + 1]
    if scenario == "ok":
        with open(out, "w", encoding="utf-8") as fh:
            fh.write("codex answer\n")
        sys.exit(0)
    if scenario == "quota":
        sys.stderr.write("OpenAI Codex banner\n" + os.environ["CODEX_QUOTA_TEXT"] + "\n")
        sys.exit(1)
    if scenario == "echo":
        sys.stderr.write("user\n" + stdin + "\nERROR: something broke\n")
        sys.exit(1)
    sys.stderr.write("ERROR: something broke\n")
    sys.exit(1)
if scenario == "ok":
    print(json.dumps({"session_id": "x", "status": "OK", "response": "agy answer"}))
    sys.exit(0)
if scenario == "quota":
    print(json.dumps({"status": "ERROR", "error": os.environ["AGY_QUOTA_TEXT"]}))
    sys.exit(1)
print(json.dumps({"status": "ERROR", "error": "agy broke"}))
sys.exit(1)
'''


def expect_exit(test: unittest.TestCase, func, *args) -> str:
    """Call func, expect sys.exit(2); return what it printed to stderr."""
    err = io.StringIO()
    with contextlib.redirect_stderr(err), test.assertRaises(SystemExit) as ctx:
        func(*args)
    test.assertEqual(ctx.exception.code, 2)
    return err.getvalue()


def git(cwd: Path, *args: str) -> str:
    return subprocess.run(["git", *args], cwd=cwd, check=True, capture_output=True, text=True).stdout


def make_routing(bin_dir: "Path | None" = None, vcs: str = "svn") -> dict:
    project = {"doc": "docs/test-routing.md", "vcs": vcs, "prompts": copy.deepcopy(PROMPTS)}
    if vcs == "git":
        project["diff_base"] = "main"
    codex_profile = {"filesystem": {":minimal": "read", "@toolchains": "read",
                                    ":workspace_roots": {".": "read", "@secrets": "deny"}},
                     "network": {"enabled": False}}
    agy_profile = {"mode": None, "settings": {"permissions": {
        "allow": ["read_file({HOME}/.subversion)"],
        "deny": ["write_file({CWD})", "read_file({SECRETS})"]}}}
    bin_dir = bin_dir or Path("/nonexistent")
    return {
        "version": 3,
        "project": project,
        "secrets": copy.deepcopy(SECRETS),
        "toolchains": {"paths": []},
        "providers": {
            "codex": {"kind": "codex", "bin": [str(bin_dir / "codex")], "model": "gpt-test",
                      "efforts": ["high", "xhigh"],
                      "profiles": {a: copy.deepcopy(codex_profile) for a in ("isolated", "repo-read", "repo-write")}},
            "gemini": {"kind": "agy", "bin": [str(bin_dir / "agy")],
                       "models": {"high": "agy-high", "xhigh": "agy-xhigh"},
                       "profiles": {a: copy.deepcopy(agy_profile) for a in ("isolated", "repo-read", "repo-write")}},
        },
        "roles": {
            "review": {"chain": ["codex", "gemini", "claude:executor"], "effort": "high", "access": "isolated"},
            "research": {"chain": ["gemini", "codex", "claude:Explore"], "effort": "high", "access": "repo-read"},
            "mechanical": {"chain": ["codex", "gemini"], "effort": "high", "access": "repo-write"},
            "complex": {"chain": ["claude:executor", "codex"], "effort": "xhigh", "access": "repo-write"},
        },
        "timeouts": {"high": 60, "xhigh": 60},
    }


class Sandbox:
    """<root>/repo/scripts/ai/run.py (copy of TARGET) + routing.json, stub CLIs in <root>/bin,
    state in <root>/home (AI_RUN_HOME)."""

    def __init__(self, vcs: str = "svn", routing: "dict | None" = None, git_init: bool = False):
        self.root = Path(os.path.realpath(tempfile.mkdtemp(prefix="airun-sandbox-")))
        self.repo = self.root / "repo"
        self.home = self.root / "home"
        self.bin = self.root / "bin"
        (self.repo / "scripts" / "ai").mkdir(parents=True)
        self.bin.mkdir()
        self.script = self.repo / "scripts" / "ai" / "run.py"
        shutil.copyfile(TARGET, self.script)
        # A guard `svn` first in PATH: tests must never reach a real svn.
        self.guard = self.root / "guard"
        self.guard.mkdir()
        for name, directory in (("codex", self.bin), ("agy", self.bin), ("svn", self.guard)):
            stub = directory / name
            stub.write_text(f"#!{sys.executable}\n{STUB}", encoding="utf-8")
            stub.chmod(stub.stat().st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
        self.log = self.root / "stub.log"
        self.routing = routing if routing is not None else make_routing(self.bin, vcs)
        self.write_routing()
        if git_init:
            git(self.repo, "init", "-q", "-b", "main")
            (self.repo / "README.md").write_text("readme\n", encoding="utf-8")
            git(self.repo, "add", "README.md")
            git(self.repo, "commit", "-q", "-m", "init")

    def write_routing(self) -> None:
        (self.repo / "scripts" / "ai" / "routing.json").write_text(json.dumps(self.routing), encoding="utf-8")

    @property
    def state_file(self) -> Path:
        return self.home / "state.json"

    def set_state(self, state: dict) -> None:
        self.home.mkdir(exist_ok=True)
        self.state_file.write_text(json.dumps(state), encoding="utf-8")

    def state(self) -> dict:
        return json.loads(self.state_file.read_text(encoding="utf-8"))

    def calls(self) -> list:
        if not self.log.exists():
            return []
        return [json.loads(line) for line in self.log.read_text(encoding="utf-8").splitlines()]

    def run(self, *args: str, **scenario: str) -> subprocess.CompletedProcess:
        env = dict(os.environ, AI_RUN_HOME=str(self.home), STUB_LOG=str(self.log),
                   PATH=f"{self.guard}{os.pathsep}{os.environ.get('PATH', '')}",
                   CODEX_QUOTA_TEXT=CODEX_QUOTA_TEXT, AGY_QUOTA_TEXT=AGY_QUOTA_TEXT)
        for key, value in scenario.items():
            env[f"STUB_{key.upper()}"] = value
        proc = subprocess.run([sys.executable, str(self.script), *args], cwd=self.root, env=env,
                              capture_output=True, text=True, timeout=120)
        if any(call["name"] == "svn" for call in self.calls()):
            raise AssertionError(f"run.py called svn: {args}")
        return proc


def status_line(proc: subprocess.CompletedProcess) -> str:
    return proc.stdout.splitlines()[0] if proc.stdout else ""


# --- prompt assembly -------------------------------------------------------

class PromptTests(unittest.TestCase):
    def setUp(self):
        self.prompts = run.load_project(make_routing())["prompts"]

    def build(self, role, access, write, diff="", attachments=()):
        return run.build_prompt(role, access, write, "  do the thing \n", diff, list(attachments), self.prompts)

    def test_prompts_are_joined_arrays(self):
        self.assertEqual(self.prompts["rules_common"], "## Rules\ncommon line")
        self.assertEqual(self.prompts["task_file_pointer"], "POINTER {path}")

    def test_review_isolated_has_no_repo_rules(self):
        expected = ("## Rules\ncommon line\n- read only\n\n## Report\nreview format\n\n"
                    "## Task\n\ndo the thing\n")
        self.assertEqual(self.build("review", "isolated", False), expected)

    def test_review_with_repo_access_gets_repo_rules(self):
        prompt = self.build("review", "repo-read", False)
        self.assertTrue(prompt.startswith("## Rules\ncommon line\n- repo rule\n- read only\n\n## Report\nreview format"))

    def test_research_repo_read(self):
        expected = ("## Rules\ncommon line\n- repo rule\n- read only\n\n## Report\nresearch format\n\n"
                    "## Task\n\ndo the thing\n")
        self.assertEqual(self.build("research", "repo-read", False), expected)

    def test_write_roles_get_write_rules_and_report(self):
        for role in ("mechanical", "complex"):
            prompt = self.build(role, "repo-write", True)
            self.assertEqual(prompt, "## Rules\ncommon line\n- repo rule\n- write rule\n\n## Report\nwrite format\n\n"
                                     "## Task\n\ndo the thing\n")
            self.assertNotIn("- read only", prompt)

    def test_attachment_and_diff_order(self):
        prompt = self.build("review", "isolated", False, diff="Index: a\n+x\n\n", attachments=["ATT1", "ATT2"])
        self.assertTrue(prompt.endswith("## Task\n\ndo the thing\n\nATT1\n\nATT2\n\n"
                                        "## Diff (git diff)\n\n~~~diff\nIndex: a\n+x\n~~~\n"))

    def test_optional_prompt_defaults(self):
        routing = make_routing()
        del routing["project"]["prompts"]["attachment_heading"]
        del routing["project"]["prompts"]["task_file_pointer"]
        prompts = run.load_project(routing)["prompts"]
        self.assertEqual(prompts["attachment_heading"], "### File `{path}`")
        self.assertIn("{path}", prompts["task_file_pointer"])

    def test_read_attachment_uses_project_heading(self):
        tmp = Path(tempfile.mkdtemp(prefix="airun-att-"))
        (tmp / "notes.md").write_text("body\n\n", encoding="utf-8")
        routing = make_routing()
        routing["project"] = run.load_project(routing)
        text = run.read_attachment(str(tmp / "notes.md"), routing)
        self.assertEqual(text, f"### Attached `{tmp / 'notes.md'}`\n\n~~~\nbody\n~~~")

    def test_project_routing_is_consistent(self):
        # The routing.json shipped next to this file — the project's real config.
        routing = json.loads((HERE / "routing.json").read_text(encoding="utf-8"))
        project = run.load_project(routing)
        self.assertEqual(routing["version"], 3)
        self.assertIn(project["vcs"], run.VCS_KINDS)
        self.assertEqual(set(run.PROMPT_KEYS) | set(run.PROMPT_DEFAULTS), set(project["prompts"]))
        for role, cfg in routing["roles"].items():
            self.assertTrue(cfg["chain"], role)
            for entry in cfg["chain"]:
                if entry.startswith("claude:"):
                    continue
                self.assertIn(entry, routing["providers"], f"{role}: {entry}")
                self.assertIn(cfg["access"], routing["providers"][entry]["profiles"], f"{role}: {entry}")


# --- project block validation (exit code 2, no traceback) -------------------

class ProjectValidationTests(unittest.TestCase):
    def assert_usage_error(self, routing: dict, needle: str):
        box = Sandbox(routing=routing)
        for args in (["status"], ["exec", "--role", "review", "--prompt", "x"]):
            proc = box.run(*args)
            self.assertEqual(proc.returncode, 2, proc.stderr)
            self.assertIn("[ai-run] error:", proc.stderr)
            self.assertIn(needle, proc.stderr)
            self.assertNotIn("Traceback", proc.stderr)
        self.assertEqual(box.calls(), [])

    def test_missing_project_block(self):
        routing = make_routing()
        del routing["project"]
        self.assert_usage_error(routing, '"project"')

    def test_missing_prompt_key(self):
        routing = make_routing()
        del routing["project"]["prompts"]["rules_read"]
        self.assert_usage_error(routing, "project.prompts.rules_read")

    def test_missing_doc(self):
        routing = make_routing()
        del routing["project"]["doc"]
        self.assert_usage_error(routing, "project.doc")

    def test_unknown_vcs(self):
        routing = make_routing()
        routing["project"]["vcs"] = "hg"
        self.assert_usage_error(routing, "project.vcs")

    def test_git_requires_diff_base(self):
        routing = make_routing(vcs="git")
        del routing["project"]["diff_base"]
        self.assert_usage_error(routing, "project.diff_base")

    def test_prompt_must_be_array_of_strings(self):
        routing = make_routing()
        routing["project"]["prompts"]["rules_common"] = "plain string"
        self.assert_usage_error(routing, "array of strings")

    def test_load_project_exits_2_in_process(self):
        self.assertIn('no "project" block', expect_exit(self, run.load_project, {"roles": {}}))


# --- diff filtering on text samples -----------------------------------------

SVN_DIFF = (
    "Index: backend/.env\n===================================================================\n"
    "--- backend/.env\t(revision 10)\n+++ backend/.env\t(working copy)\n@@ -1 +1 @@\n-APP_KEY=old\n+APP_KEY=new\n"
    "Index: backend/.env.example\n===================================================================\n"
    "--- backend/.env.example\t(revision 10)\n+++ backend/.env.example\t(working copy)\n@@ -1 +1 @@\n-A=\n+B=\n"
    "Index: backend/storage/app/x.json\n===================================================================\n"
    "@@ -1 +1 @@\n-1\n+2\n"
    "Index: backend/app/Foo.php\n===================================================================\n"
    "--- backend/app/Foo.php\t(revision 10)\n+++ backend/app/Foo.php\t(working copy)\n@@ -1 +1 @@\n-old\n+new\n"
)

GIT_DIFF = (
    "diff --git a/.env b/.env\nindex 1111111..2222222 100644\n--- a/.env\n+++ b/.env\n@@ -1 +1 @@\n-SECRET=1\n+SECRET=2\n"
    "diff --git a/.env.example b/.env.example\nindex 1111111..2222222 100644\n--- a/.env.example\n+++ b/.env.example\n"
    "@@ -1 +1 @@\n-A=\n+B=\n"
    "diff --git a/config/app.txt b/config/.env.local\nsimilarity index 90%\nrename from config/app.txt\n"
    "rename to config/.env.local\n--- a/config/app.txt\n+++ b/config/.env.local\n@@ -1 +1 @@\n-x\n+TOKEN=y\n"
    "diff --git \"a/dir with space/.env\" \"b/dir with space/.env\"\nnew file mode 100644\n--- /dev/null\n"
    "+++ \"b/dir with space/.env\"\n@@ -0,0 +1 @@\n+K=v\n"
    "diff --git a/certs/site.key b/certs/site.key\nnew file mode 100644\nindex 0000000..3333333\n"
    "Binary files /dev/null and b/certs/site.key differ\n"
    "diff --git a/src/doc with space.md b/src/doc with space.md\nindex 1..2 100644\n--- a/src/doc with space.md\n"
    "+++ b/src/doc with space.md\n@@ -1,2 +1,2 @@\n--- a/.env\n+--- b/.env\n"
    "diff --git a/src/main.py b/src/main.py\nindex 1..2 100644\n--- a/src/main.py\n+++ b/src/main.py\n"
    "@@ -1 +1 @@\n-print(1)\n+print(2)\n"
)


class DiffFilterTests(unittest.TestCase):
    def routing(self, vcs: str) -> dict:
        routing = make_routing(vcs=vcs)
        routing["project"] = run.load_project(routing)
        return routing

    def test_svn_sections(self):
        kept, dropped = run.filter_diff(SVN_DIFF, self.routing("svn"))
        self.assertEqual(dropped, ["backend/.env", "backend/storage/app/x.json"])
        self.assertIn("Index: backend/.env.example\n", kept)
        self.assertIn("Index: backend/app/Foo.php\n", kept)
        self.assertNotIn("APP_KEY", kept)
        self.assertNotIn("Index: backend/.env\n", kept)

    def test_git_sections(self):
        kept, dropped = run.filter_diff(GIT_DIFF, self.routing("git"))
        # the rename is dropped by its new name: renaming into a secret name is caught
        self.assertEqual(dropped, [".env", "config/.env.local", "dir with space/.env", "certs/site.key"])
        self.assertNotIn("SECRET=", kept)
        self.assertNotIn("TOKEN=", kept)
        self.assertNotIn("K=v", kept)
        self.assertIn("diff --git a/.env.example b/.env.example\n", kept)
        self.assertIn("diff --git a/src/main.py b/src/main.py\n", kept)
        # a hunk line that looks like a header does not make a normal file secret
        self.assertIn("diff --git a/src/doc with space.md b/src/doc with space.md\n", kept)

    def test_git_svn_headers_not_mixed(self):
        # a git diff parsed as svn has no "Index:" sections — nothing is dropped, so vcs matters
        kept, dropped = run.filter_diff(GIT_DIFF, self.routing("svn"))
        self.assertEqual(dropped, [])


# --- git working copy: diff against merge-base, snapshot ---------------------

@unittest.skipUnless(HAS_GIT, "git is not installed")
class GitRepoTests(unittest.TestCase):
    def setUp(self):
        self.repo = Path(os.path.realpath(tempfile.mkdtemp(prefix="airun-git-")))
        self.saved_repo = run.REPO
        run.REPO = self.repo
        git(self.repo, "init", "-q", "-b", "main")
        (self.repo / "app.txt").write_text("v1\n", encoding="utf-8")
        (self.repo / "keep.txt").write_text("keep\n", encoding="utf-8")
        git(self.repo, "add", ".")
        git(self.repo, "commit", "-q", "-m", "base")
        git(self.repo, "checkout", "-q", "-b", "feature")
        (self.repo / "app.txt").write_text("v2 committed on feature\n", encoding="utf-8")
        (self.repo / ".env").write_text("SECRET=committed\n", encoding="utf-8")
        (self.repo / ".env.example").write_text("SECRET=\n", encoding="utf-8")
        git(self.repo, "add", ".")
        git(self.repo, "commit", "-q", "-m", "feature work")
        self.routing = make_routing(vcs="git")
        self.routing["project"] = run.load_project(self.routing)

    def tearDown(self):
        run.REPO = self.saved_repo

    def test_diff_against_merge_base_includes_uncommitted(self):
        (self.repo / "keep.txt").write_text("keep\nuncommitted\n", encoding="utf-8")
        (self.repo / ".env").write_text("SECRET=uncommitted\n", encoding="utf-8")
        diff, dropped = run.vcs_diff([], self.routing)
        self.assertEqual(dropped, [".env"])
        self.assertIn("v2 committed on feature", diff)
        self.assertIn("+uncommitted", diff)
        self.assertIn("diff --git a/.env.example b/.env.example", diff)
        self.assertNotIn("SECRET=committed", diff)
        self.assertNotIn("SECRET=uncommitted", diff)

    def test_diff_paths_limit(self):
        (self.repo / "keep.txt").write_text("keep\nuncommitted\n", encoding="utf-8")
        diff, _ = run.vcs_diff(["keep.txt"], self.routing)
        self.assertIn("+uncommitted", diff)
        self.assertNotIn("app.txt", diff)

    def test_user_diff_config_does_not_break_filter(self):
        config = Path(tempfile.mkdtemp(prefix="airun-gitcfg-")) / "gitconfig"
        config.write_text("[diff]\n\tnoprefix = true\n\tmnemonicPrefix = true\n[color]\n\tui = always\n"
                          "[core]\n\tquotePath = true\n", encoding="utf-8")
        saved = os.environ["GIT_CONFIG_GLOBAL"]
        os.environ["GIT_CONFIG_GLOBAL"] = str(config)
        try:
            (self.repo / ".env").write_text("SECRET=uncommitted\n", encoding="utf-8")
            diff, dropped = run.vcs_diff([], self.routing)
        finally:
            os.environ["GIT_CONFIG_GLOBAL"] = saved
        self.assertEqual(dropped, [".env"])
        self.assertNotIn("SECRET=committed", diff)
        self.assertNotIn("SECRET=uncommitted", diff)
        self.assertIn("diff --git a/.env.example b/.env.example", diff)
        self.assertNotIn("\x1b[", diff)
        self.assertIn("diff --git a/app.txt b/app.txt", diff)

    def test_diff_falls_back_to_head_without_merge_base(self):
        self.routing["project"]["diff_base"] = "no-such-branch"
        (self.repo / "keep.txt").write_text("keep\nuncommitted\n", encoding="utf-8")
        diff, _ = run.vcs_diff([], self.routing)
        self.assertIn("+uncommitted", diff)
        self.assertNotIn("v2 committed on feature", diff)

    def test_snapshot_and_changed(self):
        before = run.wc_snapshot(self.routing)
        self.assertEqual(before, {})
        time.sleep(0.01)
        (self.repo / "app.txt").write_text("v3 working tree\n", encoding="utf-8")
        (self.repo / "new dir").mkdir()
        (self.repo / "new dir" / "новый файл.txt").write_text("x\n", encoding="utf-8")
        after = run.wc_snapshot(self.routing)
        self.assertEqual(after["app.txt"][0], " M")
        self.assertEqual(after["new dir/новый файл.txt"][0], "??")
        self.assertGreater(after["new dir/новый файл.txt"][1], 0)  # stat worked: path not escaped
        self.assertEqual(run.wc_changed(before, after), ["app.txt", "new dir/новый файл.txt"])
        # a second edit of an already modified file is still a change
        time.sleep(0.01)
        (self.repo / "app.txt").write_text("v4 longer working tree\n", encoding="utf-8")
        self.assertEqual(run.wc_changed(after, run.wc_snapshot(self.routing)), ["app.txt"])

    def test_snapshot_none_outside_repo(self):
        run.REPO = Path(os.path.realpath(tempfile.mkdtemp(prefix="airun-nogit-")))
        self.assertIsNone(run.wc_snapshot(self.routing))
        self.assertEqual(run.wc_changed(None, {}), [])


class SvnStatusParsingTests(unittest.TestCase):
    def test_svn_status_lines(self):
        sample = ("M       backend/app/Foo.php\n?       docs/new.md\n"
                  "A  +    frontend/x.ts\nshort\n")
        saved = run._vcs_run
        run._vcs_run = lambda cmd: subprocess.CompletedProcess(cmd, 0, sample, "")
        try:
            entries = run._svn_status()
        finally:
            run._vcs_run = saved
        self.assertEqual(entries, [("M      ", "backend/app/Foo.php"), ("?      ", "docs/new.md"),
                                   ("A  +   ", "frontend/x.ts")])


# --- permission profiles -----------------------------------------------------

class ProfileTests(unittest.TestCase):
    def setUp(self):
        self.saved_repo = run.REPO

    def tearDown(self):
        run.REPO = self.saved_repo

    def test_toml_inline(self):
        value = {"a": {"b": True, "c": [1, 'x"y'], "d": False}, "n": 2.5, "ключ": "значение"}
        self.assertEqual(run.toml_inline(value), '{"a"={"b"=true,"c"=[1,"x\\"y"],"d"=false},"n"=2.5,"ключ"="значение"}')
        self.assertIn("null", expect_exit(self, run.toml_inline, {"a": None}))

    def test_codex_profile_expands_toolchains_and_secrets(self):
        repo = Path(os.path.realpath(tempfile.mkdtemp(prefix="airun-repo-")))
        (repo / "backend" / "storage").mkdir(parents=True)
        run.REPO = repo
        tool = Path(tempfile.mkdtemp(prefix="airun-tool-"))
        routing = make_routing()
        routing["toolchains"]["paths"] = [str(tool), "/nonexistent/toolchain"]
        routing["secrets"]["names"] = [".env", "*.pem"]
        cfg = routing["providers"]["codex"]
        profile = run.codex_profile(cfg, "repo-read", routing, ["/opt/codex-install", str(tool)])
        self.assertEqual(profile, (
            '{"filesystem"={":minimal"="read",' + json.dumps(str(tool)) + '="read","/opt/codex-install"="read",'
            '":workspace_roots"={"."="read","**/.env"="deny","**/*.pem"="deny","backend/storage"="deny"}},'
            '"network"={"enabled"=false}}'))
        self.assertIn("no codex permission profile",
                      expect_exit(self, run.codex_profile, {"profiles": {}}, "repo-read", routing))

    def test_codex_launch(self):
        root = Path(os.path.realpath(tempfile.mkdtemp(prefix="airun-launch-")))
        (root / "install" / "bin").mkdir(parents=True)
        binary = root / "install" / "bin" / "codex"
        binary.write_text("", encoding="utf-8")
        routing = make_routing()
        self.assertEqual(run.codex_launch(str(binary), routing), (str(binary), [str(root / "install")]))
        routing["toolchains"]["paths"] = [str(root)]
        self.assertEqual(run.codex_launch(str(binary), routing), (str(binary), []))

    def test_agy_settings_substitutions(self):
        cwd = Path(os.path.realpath(tempfile.mkdtemp(prefix="airun-agy-")))
        (cwd / ".env").write_text("x", encoding="utf-8")
        (cwd / ".env.example").write_text("x", encoding="utf-8")
        (cwd / "sub").mkdir()
        (cwd / "sub" / ".env.local").write_text("x", encoding="utf-8")
        (cwd / "node_modules").mkdir()
        (cwd / "node_modules" / ".env").write_text("x", encoding="utf-8")
        routing = make_routing()
        cfg = routing["providers"]["gemini"]
        home = os.path.realpath(Path.home())
        mode, settings = run.agy_settings(cfg, "repo-read", cwd, routing)
        self.assertIsNone(mode)
        self.assertEqual(settings["permissions"]["allow"], [f"read_file({home}/.subversion)"])
        self.assertEqual(settings["permissions"]["deny"], [
            f"write_file({cwd})", f"read_file({cwd}/.env)", f"read_file({cwd}/sub/.env.local)"])
        _, isolated = run.agy_settings(cfg, "isolated", cwd, routing)
        self.assertEqual(isolated["permissions"]["deny"], [f"write_file({cwd})"])
        # the profile in routing is not mutated
        self.assertEqual(cfg["profiles"]["repo-read"]["settings"]["permissions"]["deny"],
                         ["write_file({CWD})", "read_file({SECRETS})"])


class QuotaTests(unittest.TestCase):
    def test_codex(self):
        self.assertEqual(run.quota_until("codex", CODEX_QUOTA_TEXT), CODEX_QUOTA_UNTIL)
        until = run.quota_until("codex", "ERROR: You've hit your usage limit.")
        self.assertAlmostEqual(until, time.time() + run.DEFAULT_COOLDOWN, delta=5)
        self.assertIsNone(run.quota_until("codex", "ERROR: stream disconnected"))

    def test_agy(self):
        until = run.quota_until("agy", AGY_QUOTA_TEXT)
        self.assertAlmostEqual(until, time.time() + 2 * 3600 + 3 * 60 + 4 + 60, delta=5)
        self.assertIsNone(run.quota_until("agy", "agy broke"))


# --- end to end: chains, quotas, delegation, writes ---------------------------

class ChainTests(unittest.TestCase):
    def test_first_available_succeeds(self):
        box = Sandbox()
        proc = box.run("exec", "--role", "review", "--prompt", "check it")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        line = status_line(proc)
        self.assertRegex(line, r"^\[ai-run\] OK role=review provider=codex model=gpt-test / high "
                               r"access=isolated \d+s task=" + re.escape(str(box.home / "tasks" / "repo")) + r"/\S+$")
        self.assertIn("\n---\ncodex answer\n", proc.stdout)
        call = box.calls()[0]
        self.assertIn("--ephemeral", call["argv"])
        self.assertEqual(call["stdin"], "## Rules\ncommon line\n- read only\n\n## Report\nreview format\n\n"
                                        "## Task\n\ncheck it\n")
        self.assertNotEqual(os.path.realpath(call["cwd"]), str(box.repo))

    def test_disabled_provider_is_skipped(self):
        box = Sandbox()
        box.set_state({"disabled": ["codex"]})
        proc = box.run("exec", "--role", "review", "--prompt", "x")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("provider=gemini model=agy-high", status_line(proc))
        self.assertIn("[ai-run] skipped/failed: codex: disabled manually", proc.stdout)
        self.assertIn("\n---\nagy answer\n", proc.stdout)
        self.assertEqual([c["name"] for c in box.calls()], ["agy"])

    def test_provider_on_cooldown_is_skipped(self):
        box = Sandbox()
        box.set_state({"cooldowns": {"codex": {"until": time.time() + 3600, "seen": time.time()}}})
        proc = box.run("exec", "--role", "review", "--prompt", "x")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("provider=gemini", status_line(proc))
        self.assertIn("codex: quota until ", proc.stdout)

    def test_expired_cooldown_is_dropped(self):
        box = Sandbox()
        box.set_state({"cooldowns": {"codex": {"until": time.time() - 10, "seen": 1}}, "chains": {"x": ["y"]}})
        proc = box.run("exec", "--role", "review", "--prompt", "x")
        self.assertIn("provider=codex", status_line(proc))
        self.assertEqual(box.state()["cooldowns"], {})
        self.assertEqual(box.state()["chains"], {"x": ["y"]})

    def test_missing_cli_is_skipped(self):
        box = Sandbox()
        box.routing["providers"]["codex"]["bin"] = ["/nonexistent/airun/codex"]
        box.write_routing()
        proc = box.run("exec", "--role", "review", "--prompt", "x")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("provider=gemini", status_line(proc))
        self.assertIn("codex: CLI not installed", proc.stdout)

    def test_codex_quota_sets_cooldown_and_falls_through(self):
        box = Sandbox()
        foreign = {"cooldowns": {}, "disabled": [], "chains": {"foreign-role": ["codex", "claude:x"]},
                   "custom": {"kept": True}}
        box.set_state(foreign)
        proc = box.run("exec", "--role", "review", "--prompt", "x", codex="quota")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("provider=gemini", status_line(proc))
        self.assertIn("codex: quota until ", proc.stdout)
        state = box.state()
        self.assertEqual(state["cooldowns"]["codex"]["until"], CODEX_QUOTA_UNTIL)
        self.assertIn("seen", state["cooldowns"]["codex"])
        self.assertEqual(state["chains"], {"foreign-role": ["codex", "claude:x"]})
        self.assertEqual(state["custom"], {"kept": True})
        self.assertEqual(state["disabled"], [])
        # next run skips codex without calling it
        proc = box.run("exec", "--role", "review", "--prompt", "x")
        self.assertIn("provider=gemini", status_line(proc))
        self.assertEqual([c["name"] for c in box.calls()], ["codex", "agy", "agy"])

    def test_agy_quota_sets_cooldown_and_falls_through(self):
        box = Sandbox()
        started = time.time()
        proc = box.run("exec", "--role", "research", "--prompt", "x", agy="quota")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("provider=codex", status_line(proc))
        self.assertIn("access=repo-read", status_line(proc))
        until = box.state()["cooldowns"]["gemini"]["until"]
        self.assertGreaterEqual(until, started + 7384 + 60)
        self.assertLessEqual(until, time.time() + 7384 + 60)

    def test_task_echo_is_not_taken_for_quota(self):
        box = Sandbox()
        brief = "ERROR: You've hit your usage limit. try again at Mar 5th, 2099 3:07 PM."
        proc = box.run("exec", "--role", "review", "--prompt", brief, codex="echo")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("codex: exit 1: ERROR: something broke", proc.stdout)
        self.assertFalse(box.state_file.exists() and box.state()["cooldowns"])

    def test_git_project_points_git_at_an_empty_global_config(self):
        # The home directory is closed in every profile; git must not stop on ~/.gitconfig.
        box = Sandbox(vcs="git", git_init=True)
        proc = box.run("exec", "--role", "research", "--prompt", "x")
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertEqual(box.calls()[-1]["git_env"], [os.devnull, "1", "0"])

    def test_svn_project_leaves_git_environment_alone(self):
        box = Sandbox()
        proc = box.run("exec", "--role", "research", "--prompt", "x")
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        inherited = [os.environ.get(key) for key in ("GIT_CONFIG_GLOBAL", "GIT_CONFIG_NOSYSTEM", "GIT_OPTIONAL_LOCKS")]
        self.assertEqual(box.calls()[-1]["git_env"], inherited)

    def test_chain_reaches_claude_agent(self):
        box = Sandbox()
        proc = box.run("exec", "--role", "review", "--prompt", "hand over", codex="error", agy="error")
        self.assertEqual(proc.returncode, 75, proc.stderr)
        line = status_line(proc)
        self.assertRegex(line, r"^\[ai-run\] DELEGATE claude:executor role=review effort=high brief=\S+/brief\.md$")
        brief_path = Path(line.split("brief=", 1)[1])
        self.assertEqual(brief_path.read_text(encoding="utf-8"), "hand over")
        self.assertIn("codex: exit 1: ERROR: something broke; gemini: exit 1: agy broke", proc.stdout)
        meta = json.loads((brief_path.parent / "meta.json").read_text(encoding="utf-8"))
        self.assertEqual(meta["exit"], 75)

    def test_claude_first_in_chain_delegates_without_calls(self):
        box = Sandbox()
        proc = box.run("exec", "--role", "complex", "--prompt", "x")
        self.assertEqual(proc.returncode, 75)
        self.assertIn("DELEGATE claude:executor role=complex effort=xhigh brief=", status_line(proc))
        self.assertEqual(box.calls(), [])

    def test_nobody_succeeds(self):
        box = Sandbox()
        proc = box.run("exec", "--role", "review", "--provider", "codex", "--prompt", "x", codex="error")
        self.assertEqual(proc.returncode, 1, proc.stderr)
        self.assertEqual(status_line(proc), "[ai-run] nobody in the chain completed the task")
        self.assertIn("[ai-run] skipped/failed: codex: exit 1: ERROR: something broke", proc.stdout)

    def test_write_role_requires_flag(self):
        box = Sandbox()
        proc = box.run("exec", "--role", "mechanical", "--prompt", "x")
        self.assertEqual(proc.returncode, 2)
        self.assertIn("--write", proc.stderr)
        self.assertEqual(box.calls(), [])

    def test_large_prompt_goes_through_task_file_for_agy(self):
        box = Sandbox()
        brief = box.root / "brief.md"
        brief.write_text("x" * (run.ARGV_PROMPT_LIMIT + 10), encoding="utf-8")
        proc = box.run("exec", "--role", "review", "--provider", "gemini", "--brief", str(brief))
        self.assertEqual(proc.returncode, 0, proc.stderr)
        call = box.calls()[0]
        pointer = call["argv"][call["argv"].index("-p") + 1]
        self.assertRegex(pointer, r"^POINTER /\S+/TASK\.md$")
        self.assertTrue(call["task_file_exists"])


@unittest.skipUnless(HAS_GIT, "git is not installed")
class WriteTests(unittest.TestCase):
    def test_failed_writer_with_changes_is_partial(self):
        box = Sandbox(vcs="git", git_init=True)
        proc = box.run("exec", "--role", "mechanical", "--write", "--prompt", "x", codex="write-fail:touched.txt")
        self.assertEqual(proc.returncode, 76, proc.stdout + proc.stderr)
        line = status_line(proc)
        self.assertRegex(line, r"^\[ai-run\] PARTIAL provider=codex \(exit 1: ERROR: something broke\) — "
                               r"working copy changed, automatic fallback disabled; brief=\S+/brief\.md$")
        self.assertIn("[ai-run] changed in the working copy: touched.txt", proc.stdout)
        self.assertEqual([c["name"] for c in box.calls()], ["codex"])  # no fallback to gemini
        self.assertEqual(box.calls()[0]["cwd"], str(box.repo))

    def test_failed_writer_without_changes_falls_through(self):
        box = Sandbox(vcs="git", git_init=True)
        proc = box.run("exec", "--role", "mechanical", "--write", "--prompt", "x", codex="error", agy="error")
        self.assertEqual(proc.returncode, 1, proc.stderr)
        self.assertEqual(status_line(proc), "[ai-run] nobody in the chain completed the task")
        self.assertEqual([c["name"] for c in box.calls()], ["codex", "agy"])

    def test_failed_writer_with_unknown_working_copy_state_is_partial(self):
        # No VCS status (not a repository): nobody can tell whether the failed writer changed anything,
        # so the chain must stop instead of handing the task to the next writer.
        box = Sandbox(vcs="git")
        proc = box.run("exec", "--role", "mechanical", "--write", "--prompt", "x", codex="error", agy="ok")
        self.assertEqual(proc.returncode, 76, proc.stdout + proc.stderr)
        self.assertIn("working copy state unknown", status_line(proc))
        self.assertEqual([c["name"] for c in box.calls()], ["codex"])

    def test_successful_writer_reports_changes(self):
        box = Sandbox(vcs="git", git_init=True)
        proc = box.run("exec", "--role", "mechanical", "--write", "--prompt", "x", codex="write-ok:README.md")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("access=repo-write", status_line(proc))
        self.assertIn("[ai-run] changed in the working copy: README.md", proc.stdout)
        self.assertIn("- write rule", box.calls()[0]["stdin"])

    def test_diff_option_end_to_end(self):
        box = Sandbox(vcs="git", git_init=True)
        (box.repo / ".env").write_text("SECRET=1\n", encoding="utf-8")
        (box.repo / ".env.example").write_text("SECRET=\n", encoding="utf-8")
        git(box.repo, "add", ".env", ".env.example")
        (box.repo / "README.md").write_text("readme changed\n", encoding="utf-8")
        proc = box.run("exec", "--role", "review", "--prompt", "review it", "--diff")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertEqual(proc.stdout.splitlines()[0], "[ai-run] secret files excluded from the diff: .env")
        prompt = box.calls()[0]["stdin"]
        self.assertIn("## Diff (git diff)\n\n~~~diff\ndiff --git a/", prompt)
        self.assertIn("+readme changed", prompt)
        self.assertIn("b/.env.example", prompt)
        self.assertNotIn("SECRET=1", prompt)

    def test_empty_diff_is_usage_error(self):
        box = Sandbox(vcs="git", git_init=True)
        proc = box.run("exec", "--role", "review", "--prompt", "x", "--diff", "README.md")
        self.assertEqual(proc.returncode, 2)
        self.assertIn("git diff is empty", proc.stderr)


class AttachTests(unittest.TestCase):
    def test_secret_attachment_is_refused(self):
        box = Sandbox()
        (box.repo / "config").mkdir()
        for name in (".env", "config/.env.local", "config/server.KEY"):
            (box.repo / name).write_text("SECRET=1\n", encoding="utf-8")
            proc = box.run("exec", "--role", "review", "--prompt", "x", "--attach", name)
            self.assertEqual(proc.returncode, 2, name)
            self.assertIn("looks like a secret file", proc.stderr)
            self.assertNotIn("Traceback", proc.stderr)
        self.assertEqual(box.calls(), [])

    def test_symlink_to_a_secret_is_refused(self):
        # A harmless name outside the repository that points at a secret file.
        box = Sandbox()
        outside = box.root / "outside"
        outside.mkdir()
        (outside / ".env").write_text("SECRET=1\n", encoding="utf-8")
        link = outside / "notes.txt"
        link.symlink_to(outside / ".env")
        proc = box.run("exec", "--role", "review", "--prompt", "x", "--attach", str(link))
        self.assertEqual(proc.returncode, 2, proc.stdout + proc.stderr)
        self.assertIn("looks like a secret file", proc.stderr)
        self.assertEqual(box.calls(), [])

    def test_allowed_attachment_is_sent(self):
        box = Sandbox()
        (box.repo / ".env.example").write_text("SECRET=\n", encoding="utf-8")
        proc = box.run("exec", "--role", "review", "--prompt", "x", "--attach", ".env.example")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("### Attached `.env.example`\n\n~~~\nSECRET=\n~~~", box.calls()[0]["stdin"])


class CommandTests(unittest.TestCase):
    def test_status_shows_roles(self):
        box = Sandbox()
        proc = box.run("status")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        out = proc.stdout
        self.assertIn("Providers:", out)
        for role in ("review", "research", "mechanical", "complex"):
            self.assertRegex(out, rf"\n  {role}\s+\S")
        self.assertIn("codex → gemini → claude:executor", out)
        self.assertIn("[isolated, high]", out)
        self.assertIn(f"Personal state: {box.home / 'state.json'}", out)
        self.assertIn("Documentation: docs/test-routing.md", out)
        self.assertEqual(box.calls(), [])

    def test_provider_and_chain_commands_keep_state(self):
        box = Sandbox()
        box.set_state({"cooldowns": {"gemini": {"until": time.time() + 999, "seen": 1}}, "custom": 1})
        self.assertEqual(box.run("provider", "codex", "off").returncode, 0)
        self.assertEqual(box.state()["disabled"], ["codex"])
        self.assertEqual(box.run("provider", "gemini", "reset").returncode, 0)
        self.assertEqual(box.state()["cooldowns"], {})
        proc = box.run("chain", "review", "gemini", "claude:executor")
        self.assertEqual(proc.returncode, 0)
        self.assertIn("gemini → claude:executor", proc.stdout)
        self.assertIn("(personal chain)", proc.stdout)
        self.assertEqual(box.state()["chains"], {"review": ["gemini", "claude:executor"]})
        self.assertEqual(box.state()["custom"], 1)
        self.assertEqual(box.run("chain", "review", "bogus").returncode, 2)
        self.assertEqual(box.run("chain", "review", "--reset").returncode, 0)
        self.assertEqual(box.state()["chains"], {})

    def test_last(self):
        box = Sandbox()
        self.assertIn("no tasks yet", box.run("last").stdout)
        box.run("exec", "--role", "review", "--prompt", "x")
        out = box.run("last").stdout
        self.assertRegex(out, r"-review  exit=0  codex: ok\n")


if __name__ == "__main__":
    unittest.main(verbosity=1)
