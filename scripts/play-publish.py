#!/usr/bin/env python3
"""
Publishes Novarr for Android to Google Play through the Play Developer API
(androidpublisher v3), signed in as a service account. Standard library only
(the JWT is signed with the `openssl` command).

  python3 scripts/play-publish.py check
      Opens an edit, prints the tracks and the listing languages, discards it.

  python3 scripts/play-publish.py listing [--dir android/play/listing] [--dry-run]
      Sends the store listing of every language folder in --dir:
      title.txt, short-description.txt, full-description.txt and, under
      images/, icon.png, featureGraphic.png and phoneScreenshots/*.png
      (in name order). Images of a kind that has files replace the ones
      on Play; a kind without files is left alone.

  python3 scripts/play-publish.py contact --email <address> [--website <url>] [--dry-run]
      Sets the contact details shown on the store listing. The address is
      given on the command line, never kept in the repository.

  python3 scripts/play-publish.py notes [--notes "text"] [--notes-dir android/play/release-notes]
          [--changelog android/CHANGELOG.md] [--version 1.38] [--build 39]
      Prints the release notes `release` would send and their length, or says
      why they can't be sent. Needs no network and no key.

  python3 scripts/play-publish.py release <bundle.aab> [--track internal]
          [--status draft|completed] [the options of notes] [--dry-run]
      Uploads the bundle and puts it on the track. Until the app's first
      release has been rolled out in the Play Console, Play accepts only
      --status draft (the default).

The release notes (Play allows 500 characters) are the first of: --notes;
<notes-dir>/<build>.txt when that file exists; the version's section of
--changelog. The file is only needed when that section is too long.

The key file: $NOVARR_PLAY_KEY, else
/Volumes/SecondaryStorage/Projects/.secrets/novarr-play-publisher.json. Never
put it in the repository. The package: $NOVARR_PLAY_PACKAGE, else the
applicationId in android/app/build.gradle.kts.

Every command that talks to Play works in one edit and commits it at the end,
or discards it when anything fails or with --dry-run: Play never sees half a
change.
"""

import argparse
import base64
import json
import os
import re
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DEFAULT_KEY = "/Volumes/SecondaryStorage/Projects/.secrets/novarr-play-publisher.json"
API = "https://androidpublisher.googleapis.com/androidpublisher/v3/applications/"
UPLOAD = "https://androidpublisher.googleapis.com/upload/androidpublisher/v3/applications/"
SCOPE = "https://www.googleapis.com/auth/androidpublisher"
# Play's limits for the listing texts and the release notes (characters).
LIMITS = {"title": 30, "shortDescription": 80, "fullDescription": 4000, "notes": 500}
IMAGE_KINDS = {"icon": "icon.png", "featureGraphic": "featureGraphic.png"}
SCREENSHOT_KINDS = ["phoneScreenshots", "sevenInchScreenshots", "tenInchScreenshots"]


class Failure(Exception):
    pass


def package_name():
    env = os.environ.get("NOVARR_PLAY_PACKAGE", "").strip()
    if env:
        return env
    gradle = os.path.join(ROOT, "android", "app", "build.gradle.kts")
    match = re.search(r'^\s*applicationId\s*=\s*"([^"]+)"', open(gradle, encoding="utf8").read(), re.M)
    if not match:
        raise Failure("Couldn't read applicationId from " + gradle)
    return match.group(1)


def b64(raw):
    return base64.urlsafe_b64encode(raw).rstrip(b"=")


def access_token():
    path = os.environ.get("NOVARR_PLAY_KEY", "").strip() or DEFAULT_KEY
    if not os.path.isfile(path):
        raise Failure("No service account key at " + path + " (set NOVARR_PLAY_KEY).")
    account = json.load(open(path, encoding="utf8"))
    now = int(time.time())
    head = b64(json.dumps({"alg": "RS256", "typ": "JWT"}).encode())
    claim = b64(json.dumps({"iss": account["client_email"], "scope": SCOPE, "aud": account["token_uri"],
                            "iat": now, "exp": now + 900}).encode())
    signing = head + b"." + claim
    # The private key goes to openssl through a file only this user can read, removed straight after.
    handle, key_file = tempfile.mkstemp()
    try:
        os.fchmod(handle, 0o600)
        os.write(handle, account["private_key"].encode())
        os.close(handle)
        signature = subprocess.run(["openssl", "dgst", "-sha256", "-sign", key_file], input=signing,
                                   capture_output=True, check=True).stdout
    finally:
        os.remove(key_file)
    body = ("grant_type=urn%3Aietf%3Aparams%3Aoauth%3Agrant-type%3Ajwt-bearer&assertion="
            + (signing + b"." + b64(signature)).decode()).encode()
    with urllib.request.urlopen(urllib.request.Request(account["token_uri"], data=body), timeout=60) as response:
        return json.load(response)["access_token"]


class Play:
    def __init__(self, package):
        self.package = package
        self.token = access_token()
        self.edit = None

    def call(self, method, path, body=None, raw=None, content_type="application/json", upload=False, timeout=120):
        url = (UPLOAD if upload else API) + self.package + path
        data = raw if raw is not None else (None if body is None else json.dumps(body).encode())
        request = urllib.request.Request(url, method=method, data=data,
                                         headers={"Authorization": "Bearer " + self.token, "Content-Type": content_type})
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                text = response.read()
                return json.loads(text) if text else {}
        except urllib.error.HTTPError as error:
            text = error.read().decode("utf8", "replace")
            try:
                message = json.loads(text)["error"]["message"]
            except Exception:
                message = text[:300]
            raise Failure(f"Play answered {error.code} to {method} {path}: {message}") from None

    def open(self):
        self.edit = self.call("POST", "/edits", {})["id"]
        return self

    def within(self, path):
        return f"/edits/{self.edit}{path}"

    def commit(self):
        self.call("POST", self.within(":commit"))
        self.edit = None

    def discard(self):
        if self.edit is not None:
            try:
                self.call("DELETE", self.within(""))
            except Failure:
                pass
            self.edit = None


def read_text(path, kind):
    text = open(path, encoding="utf8").read().strip()
    if text == "":
        raise Failure(path + " is empty (0 characters).")
    if len(text) > LIMITS[kind]:
        raise Failure(f"{path} is {len(text)} characters; Play allows {LIMITS[kind]}.")
    return text


def changelog_notes(path, version, build, notes_file=None):
    """The bullets of "## <version> (<build>)" in android/CHANGELOG.md, as plain lines.
    notes_file is where a shorter text would go, for the message when they are too long."""
    section = None
    lines = []
    for line in open(path, encoding="utf8"):
        heading = re.match(r"^##\s+(\S+)\s+\((\d+)\)\s*$", line)
        if heading:
            if section:
                break
            section = heading.group(1) == version and heading.group(2) == str(build)
            continue
        if section and line.strip():
            lines.append(line.strip())
    if not lines:
        raise Failure(f"No notes for {version} ({build}) in {path}.")
    # The placeholder a new section starts with (`make release-android` refuses it too).
    if any(re.match(r"^\W*notes to come\b", line, re.IGNORECASE) for line in lines):
        raise Failure(f"The notes for {version} ({build}) in {path} still say \"Notes to come\".")
    text = "\n".join(re.sub(r"^[-*]\s+", "• ", line) for line in lines)
    if len(text) > LIMITS["notes"]:
        shorter = f"Write a shorter text to {notes_file}, or pass --notes." if notes_file else "Pass --notes with a shorter text."
        raise Failure(f"The notes for {version} ({build}) in {path} are {len(text)} characters; Play allows {LIMITS['notes']}. {shorter}")
    return text


def release_notes(args):
    """The notes to send: --notes, else <notes-dir>/<build>.txt, else the changelog section; None without any of them."""
    if args.notes is not None:
        if len(args.notes) > LIMITS["notes"]:
            raise Failure(f"The release notes are {len(args.notes)} characters; Play allows {LIMITS['notes']}.")
        return args.notes
    notes_file = None
    if args.notes_dir:
        if not args.build:
            raise Failure("--notes-dir needs --build.")
        notes_file = os.path.join(args.notes_dir, f"{args.build}.txt")
        if os.path.isfile(notes_file):
            return read_text(notes_file, "notes")
    if args.changelog:
        if not args.version or not args.build:
            raise Failure("--changelog needs --version and --build.")
        return changelog_notes(args.changelog, args.version, args.build, notes_file)
    return None


def command_notes(args):
    notes = release_notes(args)
    if not notes:
        raise Failure("No release notes: pass --notes, --notes-dir or --changelog.")
    print(notes)
    print(f"({len(notes)} of {LIMITS['notes']} characters)")


def command_check(play, args):
    play.open()
    tracks = play.call("GET", play.within("/tracks")).get("tracks", [])
    for track in tracks:
        releases = [f"{r.get('name') or r.get('versionCodes')} {r.get('status')}" for r in track.get("releases", [])]
        print(f"track {track['track']}: {', '.join(releases) or 'no release'}")
    listings = play.call("GET", play.within("/listings")).get("listings", [])
    print("listings:", ", ".join(f"{l['language']} ({l.get('title') or 'no title'})" for l in listings) or "none")
    play.discard()


def command_listing(play, args):
    languages = sorted(d for d in os.listdir(args.dir) if os.path.isdir(os.path.join(args.dir, d)))
    if not languages:
        raise Failure("No language folders in " + args.dir)
    play.open()
    for language in languages:
        base = os.path.join(args.dir, language)
        body = {
            "language": language,
            "title": read_text(os.path.join(base, "title.txt"), "title"),
            "shortDescription": read_text(os.path.join(base, "short-description.txt"), "shortDescription"),
            "fullDescription": read_text(os.path.join(base, "full-description.txt"), "fullDescription"),
        }
        play.call("PUT", play.within(f"/listings/{language}"), body)
        print(f"{language}: title, short description ({len(body['shortDescription'])}), full description ({len(body['fullDescription'])})")
        images = os.path.join(base, "images")
        kinds = {kind: [os.path.join(images, name)] for kind, name in IMAGE_KINDS.items() if os.path.isfile(os.path.join(images, name))}
        for kind in SCREENSHOT_KINDS:
            folder = os.path.join(images, kind)
            if os.path.isdir(folder):
                files = sorted(os.path.join(folder, f) for f in os.listdir(folder) if f.lower().endswith((".png", ".jpg", ".jpeg")))
                if files:
                    kinds[kind] = files
        for kind, files in kinds.items():
            play.call("DELETE", play.within(f"/listings/{language}/{kind}"))
            for path in files:
                mime = "image/png" if path.lower().endswith(".png") else "image/jpeg"
                play.call("POST", play.within(f"/listings/{language}/{kind}?uploadType=media"),
                          raw=open(path, "rb").read(), content_type=mime, upload=True)
            print(f"{language}: {kind} × {len(files)}")
    finish(play, args)


def command_contact(play, args):
    play.open()
    before = play.call("GET", play.within("/details"))
    body = {"contactEmail": args.email}
    if args.website:
        body["contactWebsite"] = args.website
    play.call("PATCH", play.within("/details"), body)
    after = play.call("GET", play.within("/details"))
    print("contact email:", "set" if after.get("contactEmail") == args.email else "NOT set",
          "(was empty)" if not before.get("contactEmail") else "(replaced an earlier one)")
    if args.website:
        print("contact website:", after.get("contactWebsite"))
    finish(play, args)


def command_release(play, args):
    if not os.path.isfile(args.bundle):
        raise Failure("No bundle at " + args.bundle)
    notes = release_notes(args)
    play.open()
    size = os.path.getsize(args.bundle)
    print(f"uploading {args.bundle} ({size / 1048576:.1f} MB)…")
    bundle = play.call("POST", play.within("/bundles?uploadType=media"), raw=open(args.bundle, "rb").read(),
                       content_type="application/octet-stream", upload=True, timeout=900)
    code = bundle["versionCode"]
    release = {"versionCodes": [str(code)], "status": args.status}
    if args.version:
        release["name"] = f"{args.version} ({code})"
    if notes:
        release["releaseNotes"] = [{"language": "en-US", "text": notes}]
    play.call("PUT", play.within(f"/tracks/{args.track}"), {"track": args.track, "releases": [release]})
    print(f"version code {code} on the {args.track} track as {args.status}")
    finish(play, args)


def finish(play, args):
    if args.dry_run:
        play.discard()
        print("Dry run: Play checked the change; it was discarded.")
    else:
        play.commit()
        print("Committed.")


def main():
    parser = argparse.ArgumentParser(description="Publish Novarr for Android to Google Play.")
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("check")
    listing = commands.add_parser("listing")
    listing.add_argument("--dir", default=os.path.join(ROOT, "android", "play", "listing"))
    listing.add_argument("--dry-run", action="store_true")
    contact = commands.add_parser("contact")
    contact.add_argument("--email", required=True)
    contact.add_argument("--website")
    contact.add_argument("--dry-run", action="store_true")
    # What `notes` and `release` share: where the release notes come from.
    noted = argparse.ArgumentParser(add_help=False)
    noted.add_argument("--notes")
    noted.add_argument("--notes-dir")
    noted.add_argument("--changelog")
    noted.add_argument("--version")
    noted.add_argument("--build")
    commands.add_parser("notes", parents=[noted])
    release = commands.add_parser("release", parents=[noted])
    release.add_argument("bundle")
    release.add_argument("--track", default="internal")
    release.add_argument("--status", default="draft", choices=["draft", "completed"])
    release.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()
    # Progress and a refusal must come out in the order they happened, also through a pipe.
    sys.stdout.reconfigure(line_buffering=True)

    play = None
    try:
        if args.command == "notes":
            command_notes(args)
            return 0
        play = Play(package_name())
        {"check": command_check, "listing": command_listing, "contact": command_contact, "release": command_release}[args.command](play, args)
    except Failure as failure:
        if play is not None:
            play.discard()
        print(str(failure), file=sys.stderr)
        return 1
    except (urllib.error.URLError, subprocess.CalledProcessError, OSError, KeyError, ValueError) as error:
        if play is not None:
            play.discard()
        print(f"Failed: {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
