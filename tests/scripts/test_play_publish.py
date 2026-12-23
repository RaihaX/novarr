"""
The release notes scripts/play-publish.py sends to Google Play. No network, no key.

  python3 -m unittest discover -s tests/scripts
"""

import argparse
import contextlib
import importlib.util
import io
import os
import subprocess
import sys
import tempfile
import unittest

SCRIPT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..", "scripts", "play-publish.py")
CHANGELOG = """# What's new

## 1.3 (13)

- {long}

## 1.25 (125)

- Notes to come.

## 1.2 (12)

- Progress syncs.
- A “Stats” page.

## 1.1 (11)

- The first one.
""".format(long="x" * 600)


class ReleaseNotesTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.changelog = os.path.join(folder.name, "CHANGELOG.md")
        self.notes_dir = os.path.join(folder.name, "release-notes")
        self.missing_key = os.path.join(folder.name, "no-key.json")
        self.write(self.changelog, CHANGELOG)

    def write(self, path, text):
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w", encoding="utf8") as file:
            file.write(text)

    def notes_file(self, build, text=None):
        path = os.path.join(self.notes_dir, f"{build}.txt")
        if text is not None:
            self.write(path, text)
        return path

    def run_script(self, *args):
        # A key path that doesn't exist: anything that reached for Play would fail on it.
        env = {**os.environ, "NOVARR_PLAY_KEY": self.missing_key, "PYTHONIOENCODING": "utf8"}
        return subprocess.run([sys.executable, SCRIPT, *args], capture_output=True, encoding="utf8", env=env)

    def notes(self, version, build, *more):
        return self.run_script("notes", "--changelog", self.changelog, "--notes-dir", self.notes_dir,
                               "--version", version, "--build", build, *more)

    def assert_sent(self, result, text):
        self.assertEqual((0, ""), (result.returncode, result.stderr))
        self.assertEqual(f"{text}\n({len(text)} of 500 characters)\n", result.stdout)

    def assert_refused(self, result, *parts):
        self.assertEqual((1, ""), (result.returncode, result.stdout))
        for part in parts:
            self.assertIn(part, result.stderr)

    def test_the_changelog_section_is_sent_when_there_is_no_notes_file(self):
        self.assert_sent(self.notes("1.2", "12"), "• Progress syncs.\n• A “Stats” page.")

    def test_a_notes_file_wins_over_the_changelog(self):
        self.notes_file(12, "Short for Play.\n")
        self.assert_sent(self.notes("1.2", "12"), "Short for Play.")

    def test_notes_on_the_command_line_win_over_the_notes_file(self):
        self.notes_file(12, "Short for Play.")
        self.assert_sent(self.notes("1.2", "12", "--notes", "Typed."), "Typed.")

    def test_the_notes_file_of_another_build_is_not_used(self):
        self.notes_file(11, "Short for Play.")
        self.assert_sent(self.notes("1.2", "12"), "• Progress syncs.\n• A “Stats” page.")

    def test_a_section_that_is_too_long_names_the_file_to_write(self):
        self.assert_refused(self.notes("1.3", "13"), "602 characters", "500", self.notes_file(13), "--notes")

    def test_a_section_that_is_too_long_is_fine_with_a_notes_file(self):
        self.notes_file(13, "y" * 500)
        self.assert_sent(self.notes("1.3", "13"), "y" * 500)

    def test_a_notes_file_that_is_too_long_is_refused(self):
        path = self.notes_file(12, "y" * 501)
        self.assert_refused(self.notes("1.2", "12"), path, "501 characters", "500")

    def test_an_empty_notes_file_is_refused(self):
        path = self.notes_file(12, " \n")
        self.assert_refused(self.notes("1.2", "12"), path, "is empty (0 characters)")

    def test_notes_on_the_command_line_that_are_too_long_are_refused(self):
        self.assert_refused(self.notes("1.2", "12", "--notes", "y" * 501), "501 characters", "500")

    def test_a_missing_section_is_refused(self):
        self.assert_refused(self.notes("1.4", "14"), "No notes for 1.4 (14)", self.changelog)
        self.assert_refused(self.notes("1.2", "13"), "No notes for 1.2 (13)")

    def test_a_section_that_still_says_notes_to_come_is_refused(self):
        self.assert_refused(self.notes("1.25", "125"), "1.25 (125)", "Notes to come")

    def test_no_source_at_all_is_refused(self):
        self.assert_refused(self.run_script("notes"), "No release notes")

    def test_release_sends_the_notes_file(self):
        spec = importlib.util.spec_from_file_location("play_publish", SCRIPT)
        play_publish = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(play_publish)
        calls = []

        class FakePlay:
            def open(self):
                pass

            def discard(self):
                pass

            def within(self, path):
                return path

            def call(self, method, path, body=None, **_):
                calls.append((method, path, body))
                return {"versionCode": 13}

        bundle = os.path.join(os.path.dirname(self.changelog), "app.aab")
        self.write(bundle, "bundle")
        self.notes_file(13, "Short for Play.")
        with contextlib.redirect_stdout(io.StringIO()):
            play_publish.command_release(FakePlay(), argparse.Namespace(
                bundle=bundle, track="alpha", status="draft", notes=None, notes_dir=self.notes_dir,
                changelog=self.changelog, version="1.3", build="13", dry_run=True))
        method, path, body = calls[-1]
        self.assertEqual(("PUT", "/tracks/alpha"), (method, path))
        self.assertEqual([{"language": "en-US", "text": "Short for Play."}], body["releases"][0]["releaseNotes"])


if __name__ == "__main__":
    unittest.main()
