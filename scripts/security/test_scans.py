#!/usr/bin/env python3
"""Tests of the scans in this folder (WP-70, "Tests" row 10): a planted secret fails each of them, and none of them
prints it. Standard library only, no network.

    python3 scripts/security/test_scans.py

Every secret below is synthetic and put together at run time, so this file holds no secret shape itself. The secret
scan reads the repository it lies in, so each test copies it into a repository of its own.
"""

import gzip
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
TOKEN = "123456789" + ":" + "AAsynthetic" + "Ab1_-" * 5
HASH = "0a1b2c3d" * 8
PHONE = "+998 90 " + "000 00 67"
SECRET = "synthetic-" + "webhook-secret-" * 2


def environment(**extra):
    """The environment of a scan: no secret of the machine that runs the tests, and no git settings of its user."""
    return {
        "PATH": os.environ["PATH"],
        "LC_ALL": "C",
        "GIT_CONFIG_GLOBAL": os.devnull,
        "GIT_CONFIG_NOSYSTEM": "1",
        **extra,
    }


class SecretScanTest(unittest.TestCase):
    def setUp(self):
        self.root = Path(tempfile.mkdtemp(prefix="homi-scan-"))
        self.addCleanup(shutil.rmtree, self.root)
        (self.root / "scripts/security").mkdir(parents=True)
        shutil.copy2(HERE / "scan-secrets.sh", self.root / "scripts/security/scan-secrets.sh")
        self.write("scripts/security/secret-allowlist.txt", "# no rows\n")
        self.write("docs/security/public-env.md", "| `NEXT_PUBLIC_API_URL` | app | the address | public |\n")
        self.git("init", "-q", "-b", "main")
        self.commit("start")

    def write(self, path, text):
        file = self.root / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text(text, encoding="utf-8")

    def git(self, *arguments):
        done = subprocess.run(["git", *arguments], cwd=self.root, env=environment(), capture_output=True, text=True)
        self.assertEqual(done.returncode, 0, done.stderr)

    def commit(self, message):
        self.git("add", "-A")
        self.git("-c", "user.name=Test", "-c", "user.email=test@example.invalid", "commit", "-q", "-m", message)

    def scan(self, *arguments):
        done = subprocess.run(
            [str(self.root / "scripts/security/scan-secrets.sh"), *arguments],
            cwd=self.root, env=environment(), capture_output=True, text=True,
        )
        for secret in (TOKEN, SECRET):
            self.assertNotIn(secret, done.stdout + done.stderr, "the scan printed the secret")
        return done.returncode, done.stdout

    def test_a_clean_tree_passes(self):
        self.write("a.php", "'token' => env('TELEGRAM_BOT_TOKEN'),\nTELEGRAM_BOT_TOKEN=\n'TELEGRAM_BOT_TOKEN' => 'telegram.bot.token',\n")
        self.commit("references")
        code, output = self.scan("tree")
        self.assertEqual(code, 0, output)
        self.assertIn("PASS", output)

    def test_a_planted_bot_token_fails_the_tree(self):
        self.write("a.txt", "first line\n" + TOKEN + "\n")
        self.commit("token")
        code, output = self.scan("tree")
        self.assertEqual(code, 1, output)
        self.assertIn("a.txt:2  telegram-bot-token", output)

    def test_a_named_secret_and_an_env_file_fail_the_tree(self):
        self.write("config.php", "'TELEGRAM_WEBHOOK_SECRET' => '" + SECRET + "',\n")
        self.write("backend/.env", "APP_NAME=x\n")
        self.commit("named")
        code, output = self.scan("tree")
        self.assertEqual(code, 1, output)
        self.assertIn("config.php:1  named-secret", output)
        self.assertIn("backend/.env  env-file", output)

    def test_the_allow_list_accepts_only_as_many_findings_as_its_row(self):
        self.write("scripts/security/secret-allowlist.txt", "a.txt | telegram-bot-token | 1 | synthetic\n")
        self.write("a.txt", TOKEN + "\n")
        self.commit("allowed")
        self.assertEqual(self.scan("tree")[0], 0)
        self.assertEqual(self.scan("--no-allow-list", "tree")[0], 1)

        self.write("a.txt", TOKEN + "\n" + TOKEN + "\n")
        self.commit("one more")
        self.assertEqual(self.scan("tree")[0], 1)

    def test_a_secret_that_a_later_commit_removed_is_still_found(self):
        self.git("switch", "-q", "-c", "work")
        self.write("a.txt", TOKEN + "\n")
        self.commit("oops")
        self.write("a.txt", "clean\n")
        self.commit("removed")
        self.assertEqual(self.scan("tree")[0], 0)
        code, output = self.scan("commits", "main..work")
        self.assertEqual(code, 1, output)
        self.assertRegex(output, r"[0-9a-f]{10}:a\.txt:1  telegram-bot-token")

    def bundle(self, chunk):
        self.write("frontend/app/.next/BUILD_ID", "1\n")
        self.write("frontend/app/.next/static/chunks/a.js", chunk)

    def test_the_bundle_scan(self):
        self.bundle("const a='https://api.example.invalid'")
        self.assertEqual(self.scan("bundle", "app")[0], 0)

        self.bundle("const a='" + TOKEN + "'")
        code, output = self.scan("bundle", "app")
        self.assertEqual(code, 1, output)
        self.assertIn("telegram-bot-token", output)

    def test_a_public_name_off_the_list_fails_the_bundle_scan(self):
        self.bundle("const a=1")
        self.write("frontend/app/lib/a.ts", "export const a = process.env.NEXT_PUBLIC_API_URL;\n")
        self.commit("listed")
        self.assertEqual(self.scan("bundle", "app")[0], 0)

        self.write("frontend/app/lib/b.ts", "export const b = process.env.NEXT_PUBLIC_SOMETHING;\n")
        self.commit("not listed")
        code, output = self.scan("bundle", "app")
        self.assertEqual(code, 1, output)
        self.assertIn("frontend/app/lib/b.ts:1  public-env-name", output)

    def test_a_missing_build_is_an_error_and_no_pass(self):
        self.assertEqual(self.scan("bundle", "app")[0], 2)


class LogScanTest(unittest.TestCase):
    def setUp(self):
        self.logs = Path(tempfile.mkdtemp(prefix="homi-logs-"))
        self.addCleanup(shutil.rmtree, self.logs)

    def scan(self, secrets=None):
        done = subprocess.run([str(HERE / "scan-logs.sh"), str(self.logs)], env=environment(**(secrets or {})), capture_output=True, text=True)
        for value in (TOKEN, HASH, PHONE, SECRET):
            self.assertNotIn(value, done.stdout + done.stderr, "the scan printed a match")
        return done.returncode, done.stdout

    def test_a_redacted_log_passes(self):
        (self.logs / "laravel.log").write_text("[2026-12-24 10:00:00] local.INFO: token [redacted], phone [phone], 203.0.113.7\nGET /go/spring?fbclid=[redacted] /call/[redacted] go_spring\n", encoding="utf-8")
        self.assertEqual(self.scan({"TELEGRAM_WEBHOOK_SECRET": SECRET})[0], 0)

    def test_each_kind_of_leak_fails(self):
        for name, line in {
            "token": "GET /bot" + TOKEN + "/getMe",
            "launch data": "initData=auth_date=1798102800&hash=" + HASH,
            "bearer": "Authorization: Bearer 12|" + "aB3" * 16,
            "phone": "called " + PHONE,
            "ad tag": "GET /go/spring?fbclid=" + "IwAR0-" + "private_tag HTTP/1.1",
            "ad click": "start go_spring--c" + "a1b2" * 4,
            "call link": "GET /call/" + "eyJuIjox" * 3 + "." + "c2ln" * 6 + " HTTP/1.1",
            "configured value": "header " + SECRET,
        }.items():
            with self.subTest(name):
                (self.logs / "laravel.log").write_text(line + "\n", encoding="utf-8")
                self.assertEqual(self.scan({"TELEGRAM_WEBHOOK_SECRET": SECRET})[0], 1)

    def test_a_rotated_file_is_read(self):
        with gzip.open(self.logs / "laravel.log.1.gz", "wt", encoding="utf-8") as file:
            file.write(TOKEN + "\n")
        self.assertEqual(self.scan()[0], 1)

    def test_a_missing_folder_is_an_error_and_no_pass(self):
        done = subprocess.run([str(HERE / "scan-logs.sh"), str(self.logs / "none")], env=environment(), capture_output=True, text=True)
        self.assertEqual(done.returncode, 2)


if __name__ == "__main__":
    unittest.main()
