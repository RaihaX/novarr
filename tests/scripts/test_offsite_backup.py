"""
What scripts/offsite-backup.sh tells the backup monitor and the owner. Every program it calls is a
stub and every path is in a temporary folder: no network, no restic, no Novarr.

  python3 -m unittest discover -s tests/scripts
"""

import os
import re
import subprocess
import tempfile
import unittest

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..")
SCRIPT = os.path.join(ROOT, "scripts", "offsite-backup.sh")
FAILED_UNIT = os.path.join(ROOT, "scripts", "systemd", "novarr-offsite-backup-failed.service")
PING = "https://monitor.test/secret-id"

STUBS = {
    # Notes its arguments; the step named in FAIL_STEP fails.
    "restic": 'echo "$1" >> "$HOME/restic.txt"\n[ "$1" != "${FAIL_STEP:-}" ]',
    "mariadb-dump": 'echo "-- dump"',
    # Notes the config it is given on stdin (the address), and its arguments.
    "curl": 'cat >> "$HOME/pings.txt"\necho "$*" >> "$HOME/curl-args.txt"\nexit "${CURL_EXIT:-0}"',
    "sudo": 'printf "%s\\n" "$@" >> "$HOME/mail.txt"',
    # A Sunday, so that prune runs.
    "date": 'case "$1" in +%u) echo 7;; +%s) echo 1000;; *) echo 2026-12-27T04:30:00+08:00;; esac',
}


class OffsiteBackupTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.home = folder.name
        for path in ("bin", "root", "app", "metrics"):
            os.makedirs(os.path.join(self.home, path))
        for name, body in STUBS.items():
            self.write(f"bin/{name}", f"#!/bin/bash\n{body}\n")
            os.chmod(os.path.join(self.home, "bin", name), 0o755)
        self.write("root/.restic-hetzner.pass", "x")
        self.write("app/.env", f'DB_DATABASE=novarr\nNOVARR_BACKUP_PING_URL="{PING}/"\n')

    def write(self, path, text):
        with open(os.path.join(self.home, path), "w", encoding="utf8") as file:
            file.write(text)

    def read(self, path):
        try:
            with open(os.path.join(self.home, path), encoding="utf8") as file:
                return file.read()
        except FileNotFoundError:
            return ""

    def moved(self, text):
        """The production paths, in the temporary folder."""
        for path, to in (("/root/", "/root/"), ("/var/www/novarr", "/app"), ("/mnt/manga/.offsite-dump", "/dump"),
                         ("/var/log/", "/"), ("/var/lib/prometheus/node-exporter", "/metrics")):
            text = text.replace(path, self.home + to)
        return text

    def env(self, **more):
        env = {k: v for k, v in os.environ.items() if k != "NOVARR_BACKUP_PING_URL"}
        return {**env, "HOME": self.home, "PATH": os.path.join(self.home, "bin") + ":" + os.environ["PATH"], **more}

    def run_backup(self, **env):
        with open(SCRIPT, encoding="utf8") as file:
            self.write("backup.sh", self.moved(file.read()))
        result = subprocess.run(["bash", os.path.join(self.home, "backup.sh")], capture_output=True, encoding="utf8", env=self.env(**env))
        self.assertNotIn("secret-id", result.stdout + result.stderr + self.read("novarr-offsite-backup.log") + self.read("curl-args.txt"))
        return result

    def metrics(self):
        return self.read("metrics/novarr_offsite_backup.prom")

    def test_a_clean_run_pings_the_monitor_and_mails_nobody(self):
        result = self.run_backup()

        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertEqual(f'url = "{PING}"\n', self.read("pings.txt"))
        self.assertEqual("", self.read("mail.txt"))
        self.assertIn("last_success_timestamp", self.metrics())

    def test_a_failed_backup_pings_fail_and_mails_the_owner(self):
        result = self.run_backup(FAIL_STEP="backup")

        self.assertEqual(1, result.returncode)
        self.assertEqual(f'url = "{PING}/fail"\n', self.read("pings.txt"))
        self.assertIn("backup to Hetzner failed: restic backup failed (exit 1)", self.read("mail.txt"))
        self.assertIn("Novarr backup failed", self.read("mail.txt"))
        self.assertNotIn("last_success_timestamp", self.metrics())

    def test_a_failed_forget_or_prune_is_a_warning_not_a_clean_run(self):
        for step in ("forget", "prune"):
            with self.subTest(step):
                for path in ("pings.txt", "mail.txt", "restic.txt"):
                    self.write(path, "")
                result = self.run_backup(FAIL_STEP=step)

                self.assertEqual(2, result.returncode)
                self.assertIn("check", self.read("restic.txt"), "the rest of the run went on")
                self.assertEqual(f'url = "{PING}/fail"\n', self.read("pings.txt"))
                self.assertIn("Novarr backup warning", self.read("mail.txt"))
                self.assertIn(f"(restic {step})", self.read("mail.txt"))
                self.assertNotIn("last_success_timestamp", self.metrics())

    def test_an_unreachable_monitor_fails_nothing(self):
        result = self.run_backup(CURL_EXIT="6")

        self.assertEqual(0, result.returncode)
        self.assertIn("monitor could not be reached", result.stdout)

    def test_without_an_address_nothing_is_pinged_and_the_environment_wins(self):
        self.write("app/.env", "DB_DATABASE=novarr\n")
        self.assertEqual(0, self.run_backup().returncode)
        self.assertEqual("", self.read("pings.txt"))

        self.run_backup(NOVARR_BACKUP_PING_URL=PING + "-2")
        self.assertEqual(f'url = "{PING}-2"\n', self.read("pings.txt"))

    def test_the_onfailure_unit_pings_fail(self):
        with open(FAILED_UNIT, encoding="utf8") as file:
            command = re.search(r"^ExecStart=/bin/sh -c '(.*)'$", file.read(), re.M).group(1)
        # As systemd reads it: \\ is \, $$ is $, %% is %.
        command = self.moved(command.replace("\\\\", "\\").replace("$$", "$").replace("%%", "%"))

        for quote in ('"', "'", ""):
            self.write("app/.env", f"NOVARR_BACKUP_PING_URL={quote}{PING}{quote}\n")
            self.write("pings.txt", "")
            self.assertEqual(0, subprocess.run(["/bin/sh", "-c", command], env=self.env()).returncode)
            self.assertEqual(f'url = "{PING}/fail"\n', self.read("pings.txt"))

        self.write("app/.env", "")
        self.write("pings.txt", "")
        self.assertEqual(0, subprocess.run(["/bin/sh", "-c", command], env=self.env()).returncode)
        self.assertEqual("", self.read("pings.txt"))


if __name__ == "__main__":
    unittest.main()
