"""
What deploy.sh does while the site is up, what it does in maintenance mode, and how it leaves the site
when a step fails. It runs on a throwaway install with real git; php, composer, yarn, chown, curl and
systemctl are stubs that write down how they were called. No network, no Novarr, nothing outside the
temporary folder.

  python3 -m unittest discover -s tests/scripts
"""

import gzip
import os
import signal
import subprocess
import tempfile
import unittest

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..")

# Every stub notes its call with the directory it ran in (app or app.next), then runs its body.
# FAIL names the start of the call that fails.
NOTE = """#!/bin/bash
call="$(basename "$0") $*"
echo "$(basename "$PWD"): $call" >> "$SANDBOX/calls.txt"
"""
FAIL = '\nif [ -n "${FAIL:-}" ]; then case "$call" in "$FAIL"*) echo "stub: $call failed" >&2; exit 1 ;; esac; fi\n'
STUBS = {
    # What deploy.sh reads from PHP, and the maintenance and cache files of the framework.
    "php": """
case "$*" in
  *Dotenv*) printf '%s\\0\\0\\0%s\\0\\0\\0http://localhost\\0' "${DB:-sqlite}" "${DB_FILE:-$SANDBOX/db.sqlite}" ;;
  *random_bytes*) printf secret ;;
  "artisan down"*) mkdir -p storage/framework; touch storage/framework/down ;;
  "artisan up") rm -f storage/framework/down ;;
  "artisan package:discover") cat vendor/version > bootstrap/cache/packages.php ;;
  "artisan config:clear") rm -f bootstrap/cache/config.php ;;
  "artisan config:cache") cat artisan > bootstrap/cache/config.php ;;
  "artisan migrate --force") echo migrated >> "$SANDBOX/db.sqlite" ;;
esac
""",
    "composer": "mkdir -p vendor && cat artisan > vendor/version",
    "yarn": 'case "$1" in install) mkdir -p node_modules && cat artisan > node_modules/version ;;'
            " build) mkdir -p public/build && cat artisan > public/build/manifest.json ;; esac",
    "chown": "",
    "systemctl": 'case "$1" in list-units) echo "php8.3-fpm.service loaded active running" ;; esac',
    "curl": 'printf "${HTTP:-200}"',
    "sleep": "",
    "mariadb": "cat > /dev/null",
    "mysqldump": "echo '-- dump'",
}
# "php artisan migrate" must do its work before it fails: a migration that stops part-way.
FAIL_LAST = ("php",)


class DeployTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.sandbox = os.path.realpath(folder.name)
        self.app = os.path.join(self.sandbox, "app")
        self.origin = os.path.join(self.sandbox, "origin")
        for path in ("bin", "tmp", "origin"):
            os.makedirs(os.path.join(self.sandbox, path))
        for name, body in STUBS.items():
            self.write(f"bin/{name}", NOTE + (body + FAIL if name in FAIL_LAST else FAIL + body) + "\n")
            os.chmod(os.path.join(self.sandbox, "bin", name), 0o755)

        with open(os.path.join(ROOT, "deploy.sh"), encoding="utf8") as file:
            script = file.read()
        for old, new in (("\nAPP_DIR=/var/www/novarr\n", f"\nAPP_DIR={self.app}\n"),
                         (":-/var/www/novarr-demo}", f":-{self.sandbox}/demo}}")):
            self.assertEqual(1, script.count(old))
            script = script.replace(old, new)

        self.git("init", "--quiet", "--initial-branch=master", cwd=self.origin)
        self.first = self.commit({
            "deploy.sh": script, "artisan": "one", "readme.md": "one", "bootstrap/cache/.gitignore": "*\n!.gitignore\n",
            ".gitignore": "/vendor/\nnode_modules/\npublic/build\n.env\n/storage/\n",
        })
        self.git("clone", "--quiet", self.origin, self.app, cwd=self.sandbox)
        self.write("app/.env", "SECRET=1\n")
        self.write("db.sqlite", "data\n")
        for path in ("vendor/version", "node_modules/version", "public/build/manifest.json", "bootstrap/cache/config.php"):
            self.write(f"app/{path}", "one")
        self.second = self.commit({"artisan": "two"})

    def write(self, path, text):
        file = os.path.join(self.sandbox, path)
        os.makedirs(os.path.dirname(file), exist_ok=True)
        with open(file, "w", encoding="utf8") as handle:
            handle.write(text)

    def read(self, path):
        with open(os.path.join(self.sandbox, path), encoding="utf8") as file:
            return file.read()

    def exists(self, path):
        return os.path.exists(os.path.join(self.sandbox, path))

    def env(self, **more):
        env = {k: v for k, v in os.environ.items() if not k.startswith(("NOVARR_", "GIT_")) and k != "CDPATH"}
        return {**env, "PATH": os.path.join(self.sandbox, "bin") + ":" + os.environ["PATH"],
                "SANDBOX": self.sandbox, "TMPDIR": os.path.join(self.sandbox, "tmp"),
                "GIT_CONFIG_GLOBAL": "/dev/null", "GIT_CONFIG_NOSYSTEM": "1",
                "GIT_AUTHOR_NAME": "Test", "GIT_AUTHOR_EMAIL": "test@example.com",
                "GIT_COMMITTER_NAME": "Test", "GIT_COMMITTER_EMAIL": "test@example.com", **more}

    def git(self, *args, cwd=None):
        return subprocess.run(["git", *args], cwd=cwd or self.app, env=self.env(), check=True,
                              capture_output=True, encoding="utf8").stdout.strip()

    def commit(self, files):
        """Commits the files on origin; returns the commit."""
        for path, text in files.items():
            self.write(f"origin/{path}", text)
        self.git("add", "--all", cwd=self.origin)
        self.git("commit", "--quiet", "-m", "Commit", cwd=self.origin)
        return self.git("rev-parse", "HEAD", cwd=self.origin)

    def deploy(self, *options, **env):
        self.write("calls.txt", "")
        result = subprocess.run(["bash", os.path.join(self.app, "deploy.sh"), *options], cwd=self.sandbox,
                                env=self.env(**env), stdin=subprocess.DEVNULL, capture_output=True, encoding="utf8")
        self.assertEqual([], os.listdir(os.path.join(self.sandbox, "tmp")), "no temporary file is left")
        return result

    def calls(self):
        """Without the inline PHP that only reads .env or makes the secret."""
        return [line for line in self.read("calls.txt").splitlines()
                if line.startswith(("app: ", "app.next: ")) and "php -r" not in line]

    def assert_serving(self, version, commit):
        """The site is up, and code, dependencies, assets and caches are all of one release."""
        self.assertFalse(self.exists("app/storage/framework/down"), "the site is up")
        self.assertEqual(commit, self.git("rev-parse", "HEAD"))
        self.assertEqual("", self.git("status", "--porcelain"))
        for path in ("artisan", "vendor/version", "node_modules/version", "public/build/manifest.json"):
            self.assertEqual(version, self.read(f"app/{path}"), path)
        for path in ("packages.php", "config.php"):
            if self.exists(f"app/bootstrap/cache/{path}"):
                self.assertEqual(version, self.read(f"app/bootstrap/cache/{path}"), path)
        self.assertFalse(self.exists("app.next"), "the build directory is gone")

    def test_a_deploy_builds_first_and_is_down_only_for_the_swap(self):
        result = self.deploy()

        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertEqual("", result.stderr)
        self.assert_serving("two", self.second)
        calls = self.calls()
        down = next(i for i, call in enumerate(calls) if call.startswith("app: php artisan down"))
        self.assertEqual([
            "app: php artisan migrate:status --pending",
            "app.next: composer install --no-dev --no-interaction",
            "app.next: yarn install --frozen-lockfile",
            "app.next: yarn build",
        ], calls[:down])
        self.assertEqual([
            "app: php artisan package:discover",
            "app: php artisan config:clear",
            "app: php artisan migrate --force",
            "app: php artisan config:clear",
            "app: php artisan route:clear",
            "app: php artisan view:clear",
            "app: php artisan event:clear",
            "app: php artisan config:cache",
            "app: php artisan route:cache",
            "app: php artisan view:cache",
            "app: php artisan queue:restart",
            "app: chown -R www-data:www-data storage bootstrap/cache",
        ], calls[down + 1:down + 13])
        up = calls.index("app: php artisan up")
        self.assertIn("app: systemctl reload php8.3-fpm.service", calls[down + 13:up])
        self.assertTrue(calls[up + 1].startswith("app: curl"), "probed once it is up")
        self.assertIn(f"PREV_COMMIT={self.first}", self.read("app/storage/backups/last-deploy.state"))

    def test_a_failure_before_maintenance_mode_leaves_the_site_alone(self):
        for step in ("composer install", "yarn install", "yarn build"):
            with self.subTest(step):
                result = self.deploy(FAIL=step)

                self.assertEqual(1, result.returncode)
                self.assertIn("failed before maintenance mode: the site was not touched", result.stderr)
                self.assertNotIn("artisan down", self.read("calls.txt"))
                self.assertNotIn("artisan up", self.read("calls.txt"))
                self.assert_serving("one", self.first)
                self.assertFalse(self.exists("app/storage/backups/last-deploy.state"))

    def test_code_that_cannot_be_fetched_or_fast_forwarded_is_refused_while_the_site_is_up(self):
        os.rename(self.origin, self.origin + ".gone")
        self.assertNotEqual(0, self.deploy().returncode)
        self.assertEqual([], self.calls())
        self.assert_serving("one", self.first)
        os.rename(self.origin + ".gone", self.origin)

        self.write("app/artisan", "edited here")
        result = self.deploy()
        self.assertEqual(1, result.returncode)
        self.assertIn("in the way of the new code. Nothing was changed.", result.stderr)
        self.assertEqual([], self.calls())
        self.assertEqual("edited here", self.read("app/artisan"))
        self.git("checkout", "--quiet", "--", "artisan")

        self.git("commit", "--quiet", "--allow-empty", "-m", "Made here")
        result = self.deploy()
        self.assertEqual(1, result.returncode)
        self.assertIn("commits of its own", result.stderr)
        self.assertEqual([], self.calls())

    def test_a_failed_dump_leaves_the_site_alone(self):
        os.remove(os.path.join(self.sandbox, "db.sqlite"))
        result = self.deploy("--backup")
        self.assertEqual(1, result.returncode)
        self.assertIn("Database backup failed", result.stderr)
        self.assertNotIn("artisan down", self.read("calls.txt"))
        self.assert_serving("one", self.first)

    def test_a_failure_in_maintenance_mode_brings_the_previous_release_back_up(self):
        for step in ("php artisan down", "php artisan package:discover", "php artisan migrate --force",
                     "php artisan config:cache", "php artisan view:cache", "chown"):
            with self.subTest(step):
                result = self.deploy(FAIL=step)

                self.assertEqual(1, result.returncode)
                self.assertIn("failed while the app is in maintenance mode", result.stderr)
                self.assertIn("The site is back up", result.stderr)
                self.assertIn("app: php artisan up", self.calls())
                self.assert_serving("one", self.first)

        # And the next deploy goes through.
        self.assertEqual(0, self.deploy().returncode)
        self.assert_serving("two", self.second)

    def test_the_site_comes_up_even_when_artisan_up_fails(self):
        result = self.deploy(FAIL="php artisan up")
        self.assertEqual(1, result.returncode)
        self.assertIn("removing the maintenance files instead", result.stderr)
        self.assert_serving("one", self.first)

    def test_an_edit_made_on_the_server_survives_a_failed_deploy(self):
        self.write("app/readme.md", "edited here")
        result = self.deploy(FAIL="php artisan config:cache")
        self.assertEqual(1, result.returncode)
        self.assertIn("edited on this server", result.stderr)
        self.assertEqual("edited here", self.read("app/readme.md"))
        self.assertEqual("one", self.read("app/artisan"))
        self.assertEqual("one", self.read("app/vendor/version"))

    def test_failed_migrations_put_the_code_back_and_keep_the_dump_for_a_rollback(self):
        self.commit({"database/migrations/new.php": "x"})
        result = self.deploy(FAIL="php artisan migrate --force")

        self.assertEqual(1, result.returncode)
        self.assertIn("The migrations failed", result.stderr)
        self.assertIn("deploy.sh --rollback", result.stderr)
        self.assert_serving("one", self.first)
        self.assertEqual("data\nmigrated\n", self.read("db.sqlite"), "the database is not touched on its own")

        result = self.deploy("--rollback", "--yes")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertEqual("data\n", self.read("db.sqlite"))
        self.assert_serving("one", self.first)

    def test_a_failure_after_new_migrations_comes_back_up_with_the_new_code(self):
        third = self.commit({"database/migrations/new.php": "x"})
        result = self.deploy(FAIL="php artisan config:cache")

        self.assertEqual(1, result.returncode)
        self.assertIn("failed, but the app is back up", result.stderr)
        self.assertIn("deploy.sh --rollback", result.stderr)
        self.assert_serving("two", third)
        self.assertFalse(self.exists("app/bootstrap/cache/config.php"), "no half-built cache")

    def test_an_interrupted_deploy_brings_the_site_back_up(self):
        # The connection drops during the migrations.
        path = os.path.join(self.sandbox, "bin", "php")
        with open(path, encoding="utf8") as file:
            body = file.read()
        with open(path, "w", encoding="utf8") as file:
            file.write(body.replace('"artisan migrate --force")', '"artisan migrate --force") kill -HUP $PPID; sleep 0;'))
        result = self.deploy()
        self.assertEqual(128 + signal.SIGHUP, result.returncode)
        self.assert_serving("one", self.first)

    def test_a_second_run_at_the_same_time_is_refused(self):
        self.write("bin/flock", "#!/bin/bash\nexit 1\n")
        os.chmod(os.path.join(self.sandbox, "bin", "flock"), 0o755)
        self.write("app.next/artisan", "being built by the other run")
        result = self.deploy()
        self.assertEqual(1, result.returncode)
        self.assertIn("Another deploy.sh is running", result.stderr)
        self.assertEqual([], self.calls())
        self.assertTrue(self.exists("app.next/artisan"), "the other run's build is left alone")

    def test_an_unhealthy_answer_does_not_roll_back(self):
        result = self.deploy(HTTP="503")
        self.assertEqual(1, result.returncode)
        self.assertIn("answered HTTP 503", result.stderr)
        self.assertEqual(1, self.calls().count("app: php artisan up"))
        self.assert_serving("two", self.second)

    def test_a_rollback_builds_first_too(self):
        self.assertEqual(0, self.deploy().returncode)

        result = self.deploy("--rollback", "--yes", FAIL="yarn build")
        self.assertEqual(1, result.returncode)
        self.assertNotIn("artisan down", self.read("calls.txt"))
        self.assert_serving("two", self.second)

        result = self.deploy("--rollback", "--yes", FAIL="php artisan config:cache")
        self.assertEqual(1, result.returncode)
        self.assert_serving("two", self.second)

        result = self.deploy("--rollback", "--yes")
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assert_serving("one", self.first)

    def test_a_rollback_that_stops_with_the_database_wiped_stays_down(self):
        self.commit({"database/migrations/new.php": "x"})
        self.assertEqual(0, self.deploy(DB="mariadb").returncode)
        backups = os.path.join(self.app, "storage", "backups")
        dump = next(name for name in os.listdir(backups) if name.endswith(".gz"))
        with gzip.open(os.path.join(backups, dump), "rt") as file:
            self.assertIn("dump", file.read())

        result = self.deploy("--rollback", "--yes", DB="mariadb", FAIL="mariadb")
        self.assertEqual(1, result.returncode)
        self.assertIn("STILL in maintenance mode", result.stderr)
        self.assertTrue(self.exists("app/storage/framework/down"))

        # Run again, it finishes.
        self.assertEqual(0, self.deploy("--rollback", "--yes", DB="mariadb").returncode)
        self.assert_serving("one", self.first)


if __name__ == "__main__":
    unittest.main()
