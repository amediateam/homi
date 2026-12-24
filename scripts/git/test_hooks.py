#!/usr/bin/env python3
"""Tests of the git hooks and their installer (ADR-0010). Standard library only, no network, no PHP.

    python3 scripts/git/test_hooks.py
    HOMI_PINT=/path/to/backend/vendor/bin/pint python3 scripts/git/test_hooks.py   # also one case with the real Pint

Each test copies scripts/git into a repository of its own, with a bare repository beside it as `origin`, so nothing is
installed into the repository this file lies in. A shell script stands in for Pint: it refuses a file that contains
BADSTYLE, and prints its arguments and the files it was given.
"""

import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
GOOD = "<?php\n\n// fine\n"
BAD = "<?php\n\n// BADSTYLE\n"
FAKE_PINT = """#!/bin/sh
echo "pint $*"
find . -type f | sort
! grep -rq BADSTYLE .
"""


def environment():
    """No git settings of the user who runs the tests, and none of a git command that started them."""
    return {
        "PATH": os.environ["PATH"],
        "TMPDIR": tempfile.gettempdir(),
        "LC_ALL": "C",
        "GIT_CONFIG_GLOBAL": os.devnull,
        "GIT_CONFIG_NOSYSTEM": "1",
        "GIT_AUTHOR_NAME": "Test",
        "GIT_AUTHOR_EMAIL": "test@example.invalid",
        "GIT_COMMITTER_NAME": "Test",
        "GIT_COMMITTER_EMAIL": "test@example.invalid",
    }


class HookCase(unittest.TestCase):
    def setUp(self):
        base = Path(tempfile.mkdtemp(prefix="homi-hooks-")).resolve()
        self.addCleanup(shutil.rmtree, base)
        self.base = base
        self.root = base / "repo"
        self.hooks = self.root / ".git/hooks"
        shutil.copytree(HERE, self.root / "scripts/git", ignore=shutil.ignore_patterns("__pycache__"))
        self.write("backend/pint.json", '{"preset": "laravel"}\n')
        self.write(".gitignore", "/backend/vendor\n")
        self.run_in(base, "git", "init", "-q", "--bare", "origin.git")
        self.git("init", "-q", "-b", "main")
        self.git("remote", "add", "origin", str(base / "origin.git"))
        self.git("add", "-A")
        self.git("commit", "-q", "-m", "start")
        self.git("push", "-q", "origin", "main")  # before the hooks are installed

    def write(self, path, text, root=None):
        file = (root or self.root) / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text(text, encoding="utf-8")
        return file

    def run_in(self, folder, *command):
        done = subprocess.run(command, cwd=folder, env=environment(), capture_output=True, text=True)
        return done.returncode, done.stdout + done.stderr

    def git(self, *arguments, root=None):
        code, output = self.run_in(root or self.root, "git", *arguments)
        self.assertEqual(code, 0, output)
        return output.strip()

    def installer(self, *arguments, root=None):
        root = root or self.root
        return self.run_in(root, str(root / "scripts/git/install-hooks.sh"), *arguments)

    def install(self):
        code, output = self.installer()
        self.assertEqual(code, 0, output)

    def install_pint(self, text=FAKE_PINT):
        self.write("backend/vendor/bin/pint", text).chmod(0o755)


class InstallerTest(HookCase):
    def snapshot(self):
        return {file.name: (file.read_bytes(), file.stat().st_mtime_ns) for file in self.hooks.iterdir()}

    def test_install_check_and_uninstall(self):
        code, output = self.installer("--check")
        self.assertEqual(code, 1, output)
        self.assertIn("WARN  pre-push hook is not installed", output)

        self.install()
        code, output = self.installer("--check")
        self.assertEqual(code, 0, output)
        self.assertEqual(output.count("PASS  "), 2, output)

        code, output = self.installer("--uninstall")
        self.assertEqual(code, 0, output)
        self.assertFalse((self.hooks / "pre-push").exists())
        self.assertFalse((self.hooks / "pre-commit").exists())

    def test_a_second_run_changes_nothing(self):
        self.install()
        before = self.snapshot()
        self.install()
        self.assertEqual(self.snapshot(), before)

    def test_an_outdated_hook_is_reported_and_updated(self):
        self.install()
        with (self.hooks / "pre-push").open("a", encoding="utf-8") as hook:
            hook.write("# older\n")
        code, output = self.installer("--check")
        self.assertEqual(code, 1, output)
        self.assertIn("pre-push hook differs", output)
        self.install()
        self.assertEqual(self.installer("--check")[0], 0)

    def test_a_foreign_hook_stays_and_nothing_is_installed(self):
        self.hooks.mkdir(exist_ok=True)
        foreign = self.hooks / "pre-commit"
        foreign.write_text("#!/bin/sh\nexit 0\n", encoding="utf-8")
        code, output = self.installer()
        self.assertEqual(code, 1, output)
        self.assertIn("is not a HOMI hook", output)
        self.assertFalse((self.hooks / "pre-push").exists())
        self.assertEqual(self.installer("--uninstall")[0], 0)
        self.assertEqual(foreign.read_text(encoding="utf-8"), "#!/bin/sh\nexit 0\n")

    def test_another_hooks_path_is_named_instead_of_installing_in_vain(self):
        self.git("config", "core.hooksPath", str(self.base / "elsewhere"))
        for arguments in ((), ("--check",)):
            code, output = self.installer(*arguments)
            self.assertEqual(code, 1, output)
            self.assertIn("core.hooksPath", output)
        self.assertFalse((self.hooks / "pre-push").exists())

    def test_a_linked_worktree_installs_into_the_shared_directory(self):
        linked = self.base / "linked"
        self.git("worktree", "add", "-q", "-b", "work", str(linked))
        code, output = self.installer(root=linked)
        self.assertEqual(code, 0, output)
        self.assertTrue((self.hooks / "pre-push").exists())
        self.assertEqual(self.installer("--check")[0], 0)


class PrePushTest(HookCase):
    def setUp(self):
        super().setUp()
        self.install()
        self.start = self.git("rev-parse", "HEAD")
        self.git("switch", "-q", "-c", "feat/main-page")
        self.git("commit", "-q", "--allow-empty", "-m", "work")

    def remote(self, ref):
        return self.git("ls-remote", "origin", ref).split("\t")[0]

    def test_every_way_to_push_to_main_is_refused(self):
        self.git("branch", "-f", "main", "HEAD")
        for arguments in (
            ("origin", "main"),
            ("origin", "HEAD:main"),
            ("origin", "HEAD:refs/heads/main"),
            ("--force", "origin", "HEAD:main"),
            ("origin", "feat/main-page", "main"),
            ("origin", ":main"),
            ("--delete", "origin", "main"),
            ("--all", "origin"),
        ):
            with self.subTest(arguments):
                code, output = self.run_in(self.root, "git", "push", *arguments)
                self.assertNotEqual(code, 0, output)
                self.assertIn("pre-push: refused", output)
                self.assertEqual(self.remote("refs/heads/main"), self.start)
        self.assertEqual(self.remote("refs/heads/feat/main-page"), "", "a refused push sent another branch")

    def test_other_branches_and_tags_pass(self):
        self.git("tag", "main")
        self.git("push", "-q", "origin", "feat/main-page", "refs/tags/main", "HEAD:refs/heads/fix/main")
        self.git("push", "-q", "origin", "--delete", "fix/main")
        self.assertEqual(self.remote("refs/heads/feat/main-page"), self.git("rev-parse", "HEAD"))
        self.assertEqual(self.remote("refs/heads/main"), self.start)

    def test_no_verify_is_the_way_past(self):
        self.git("push", "-q", "--no-verify", "origin", "HEAD:main")
        self.assertEqual(self.remote("refs/heads/main"), self.git("rev-parse", "HEAD"))


class PreCommitTest(HookCase):
    def setUp(self):
        super().setUp()
        self.install()

    def commit(self, *arguments, root=None):
        return self.run_in(root or self.root, "git", "commit", "-m", "change", *arguments)

    def test_only_the_staged_php_files_of_the_backend_reach_pint(self):
        self.install_pint()
        self.write("backend/app/Old.php", BAD)
        self.write("tools/x.php", BAD)
        self.git("add", "-A")
        self.git("commit", "-q", "--no-verify", "-m", "old style and a file outside backend")
        self.write("backend/app/With space.php", GOOD)
        self.write("backend/notes.md", "BADSTYLE\n")
        self.write("tools/x.php", BAD + "// BADSTYLE\n")
        self.git("add", "-A")
        code, output = self.commit()
        self.assertEqual(code, 0, output)
        self.assertIn("pint --test\n./app/With space.php\n./pint.json\n", output)

    def test_a_badly_formatted_file_is_refused(self):
        self.install_pint()
        self.write("backend/app/A.php", BAD)
        self.git("add", "-A")
        code, output = self.commit()
        self.assertEqual(code, 1, output)
        self.assertIn("pre-commit: refused", output)

    def test_the_staged_content_counts_not_the_working_copy(self):
        self.install_pint()
        self.write("backend/app/A.php", GOOD)
        self.git("add", "-A")
        self.write("backend/app/A.php", BAD)
        code, output = self.commit()
        self.assertEqual(code, 0, output)

        self.git("add", "-A")
        self.write("backend/app/A.php", GOOD)
        self.assertEqual(self.commit()[0], 1)
        # `commit -a` hands the hook an index of its own.
        self.git("add", "-A")
        self.write("backend/app/A.php", BAD)
        self.assertEqual(self.commit("-a")[0], 1)

    def test_a_commit_without_backend_php_or_with_a_deletion_does_not_start_pint(self):
        self.write("backend/app/A.php", BAD)
        self.git("add", "-A")
        self.git("commit", "-q", "--no-verify", "-m", "old style")
        self.install_pint()
        self.git("rm", "-q", "backend/app/A.php")
        self.write("README.md", "BADSTYLE\n")
        self.git("add", "-A")
        code, output = self.commit()
        self.assertEqual(code, 0, output)
        self.assertNotIn("pint", output)

    def test_without_pint_or_php_a_notice_and_the_commit_passes(self):
        self.write("backend/app/A.php", BAD)
        self.git("add", "-A")
        code, output = self.commit()
        self.assertEqual(code, 0, output)
        self.assertIn("Pint is not installed", output)

        self.install_pint("#!/usr/bin/env homi-no-such-php\n")
        self.write("backend/app/B.php", BAD)
        self.git("add", "-A")
        code, output = self.commit()
        self.assertEqual(code, 0, output)
        self.assertIn("Pint could not start", output)

    def test_a_linked_worktree_uses_the_pint_of_the_main_checkout(self):
        self.install_pint()
        linked = self.base / "linked"
        self.git("worktree", "add", "-q", "-b", "work", str(linked))
        self.write("backend/app/A.php", BAD, root=linked)
        self.git("add", "-A", root=linked)
        code, output = self.commit(root=linked)
        self.assertEqual(code, 1, output)
        self.assertIn(str(self.root / "backend/vendor/bin/pint"), output)

    @unittest.skipUnless(os.environ.get("HOMI_PINT"), "HOMI_PINT is not set")
    def test_the_real_pint(self):
        self.install_pint('#!/bin/sh\nexec "%s" "$@"\n' % os.environ["HOMI_PINT"])
        self.write("backend/app/A.php", "<?php\n\nreturn ['a' => 1];\n")
        self.git("add", "-A")
        code, output = self.commit()
        self.assertEqual(code, 0, output)

        self.write("backend/app/A.php", '<?php\nreturn array( "a"=>1 );\n')
        self.git("add", "-A")
        code, output = self.commit()
        self.assertEqual(code, 1, output)
        self.assertIn("A.php", output)


if __name__ == "__main__":
    unittest.main()
