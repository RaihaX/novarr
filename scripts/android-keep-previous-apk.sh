#!/bin/sh
# Keeps the Android APK that is published now, before `make release-android`
# overwrites it. Runs on the server, sent over ssh on standard input (nothing
# to install there), so plain sh, sed and cp only:
#
#   ssh <host> "sh -s -- '<apk>' '<version being released>'" < scripts/android-keep-previous-apk.sh
#
# Copies <dir>/novarr.apk and its .json to <dir>/novarr-<version>.apk.bak and
# <dir>/novarr-<version>.apk.json.bak, <version> being the published one (from
# the .json; "previous" when it cannot be read), with owner and times kept.
# No APK there yet: nothing to do. The published version is the one being
# released again: a backup it already has is left alone, as it holds the build
# that was first replaced. Any failure exits non-zero, and the release stops.
set -eu

apk="${1:?usage: android-keep-previous-apk.sh <apk> <version being released>}"
releasing="${2:?usage: android-keep-previous-apk.sh <apk> <version being released>}"

[ -f "$apk" ] || exit 0

version=""
if [ -f "$apk.json" ]; then
    version="$(sed -n 's/.*"version"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$apk.json" | head -n 1)"
fi
# It becomes part of a file name.
case "$version" in
    ''|*[!A-Za-z0-9._-]*) version=previous ;;
esac

backup="${apk%.apk}-$version.apk"
if [ "$version" = "$releasing" ] && [ -f "$backup.bak" ]; then
    echo "Kept the existing backup of $version: $backup.bak"
    exit 0
fi

# Under another name first: a full disk never leaves half a file as the backup.
trap 'rm -f -- "$backup.bak.partial" "$backup.json.bak.partial"' EXIT
cp -p -- "$apk" "$backup.bak.partial"
if [ -f "$apk.json" ]; then
    cp -p -- "$apk.json" "$backup.json.bak.partial"
    mv -f -- "$backup.json.bak.partial" "$backup.json.bak"
else
    # One from an earlier backup would describe another APK.
    rm -f -- "$backup.json.bak"
fi
mv -f -- "$backup.bak.partial" "$backup.bak"
echo "Kept the published APK ($version) as $backup.bak"
