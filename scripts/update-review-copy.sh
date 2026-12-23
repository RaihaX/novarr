#!/usr/bin/env bash
# Updates a second, small Novarr on the same server (the copy Google's
# reviewers sign in to: readme.md, "A sign-in for Google's reviewers") to the
# commit the main install runs. Run it on the server, from inside that copy:
#
#   scripts/update-review-copy.sh --assets-from /path/to/the/main/install
#
# It works on the copy it lives in, or on the one NOVARR_REVIEW_COPY_DIR names
# (deploy.sh runs the main install's script that way after a deploy), and only
# reads the main install. The built assets (public/build) come from there
# instead of a second yarn build, so the code has to be the very same commit.
# The copy's own deploy.sh is not for this: it deploys the main install.
#
# Order: checks (nothing changed until they pass) -> code (fast-forward only)
#   -> composer -> public/build -> config:clear -> migrate -> clear + rebuild
#   caches -> ownership. Safe to run again after a failure: every step is
#   idempotent. No maintenance mode, no backup, no queue restart (the copy's
#   queue is `sync`) and no PHP-FPM reload (that service is the main install's).
set -euo pipefail

# bash reads its script lazily from the open file, and the git step below can
# rewrite this file, so run from a private copy (as deploy.sh does). The app
# directory is worked out first: the private copy lives elsewhere. A marker of
# its own says "this is the private copy", which is deleted at the end: never
# NOVARR_REVIEW_COPY_DIR, which the caller may set.
if [[ "${NOVARR_REVIEW_COPY_SCRIPT:-}" != 1 ]]; then
    review_copy="${NOVARR_REVIEW_COPY_DIR:-$(dirname -- "${BASH_SOURCE[0]}")/..}"
    if ! NOVARR_REVIEW_COPY_DIR="$(CDPATH='' cd -- "$review_copy" 2>/dev/null && pwd -P)"; then
        echo "!! $review_copy is not a directory that can be opened. Nothing was changed." >&2
        exit 2
    fi
    export NOVARR_REVIEW_COPY_DIR
    tmp="$(mktemp)"
    cp "${BASH_SOURCE[0]}" "$tmp"
    NOVARR_REVIEW_COPY_SCRIPT=1 exec bash "$tmp" "$@"
fi
SCRIPT_COPY="${BASH_SOURCE[0]}"
APP_DIR="$NOVARR_REVIEW_COPY_DIR"
NEW_BUILD="$APP_DIR/public/build.incoming"
OLD_BUILD="$APP_DIR/public/build.previous"
# Set once this run starts changing the copy.
CHANGED=0

on_exit() {
    local status=$?
    rm -f -- "$SCRIPT_COPY"
    if [[ $CHANGED -eq 1 ]]; then
        rm -rf -- "$NEW_BUILD"
        if [[ $status -ne 0 ]]; then
            echo "!! The update of $APP_DIR stopped part-way. Fix the error above and run it again: every step can be repeated." >&2
        fi
    fi
}
trap on_exit EXIT

usage() {
    cat <<'USAGE'
Usage: update-review-copy.sh --assets-from <dir>

Updates the Novarr copy this script lives in to the commit the main install
has checked out, and takes the built assets from there. Set
NOVARR_REVIEW_COPY_DIR to update the copy in that directory instead.

  --assets-from <dir>   The main install (required; it is only read). It must
                        be a Novarr checkout with its assets built.
  --help, -h            Show this help.
USAGE
}

# A check that failed before anything was changed.
refuse() {
    echo "!! $1 Nothing was changed." >&2
    exit 2
}

ASSETS_FROM=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        --assets-from)
            [[ $# -ge 2 && -n "$2" ]] || refuse "--assets-from needs the main install's directory."
            ASSETS_FROM="$2"
            shift
            ;;
        --help|-h) usage; exit 0 ;;
        *) usage >&2; refuse "Unknown option: $1." ;;
    esac
    shift
done

# Whether $1 (a resolved path) is the top of a Novarr git checkout.
is_novarr_checkout() {
    [[ -f "$1/artisan" && -f "$1/deploy.sh" && "$(git -C "$1" rev-parse --show-toplevel 2>/dev/null)" == "$1" ]]
}

if [[ -z "$ASSETS_FROM" ]]; then
    usage >&2
    refuse "--assets-from is missing."
fi
MAIN_DIR="$(CDPATH='' cd -- "$ASSETS_FROM" 2>/dev/null && pwd -P)" || refuse "$ASSETS_FROM is not a directory that can be opened."
[[ "$MAIN_DIR" != "$APP_DIR" ]] || refuse "--assets-from is this copy itself ($APP_DIR); give the main install's directory."
is_novarr_checkout "$APP_DIR" || refuse "$APP_DIR is not a Novarr checkout."
is_novarr_checkout "$MAIN_DIR" || refuse "$MAIN_DIR is not a Novarr checkout."
# deploy.sh names the main install (its APP_DIR): that one is deployed, never
# updated from another copy, even when the two are on the same commit.
deploy_target="$(sed -n 's/^APP_DIR=//p' "$APP_DIR/deploy.sh" | head -n 1)"
if [[ -n "$deploy_target" && "$(CDPATH='' cd -- "$deploy_target" 2>/dev/null && pwd -P)" == "$APP_DIR" ]]; then
    refuse "$APP_DIR is the main install: it is deployed with deploy.sh."
fi
[[ -f "$MAIN_DIR/public/build/manifest.json" ]] || refuse "$MAIN_DIR has no built assets (public/build/manifest.json)."

cd "$APP_DIR"

tracked_changes="$(git status --porcelain --untracked-files=no)" || refuse "git could not read the state of $APP_DIR."
if [[ -n "$tracked_changes" ]]; then
    echo "$tracked_changes" >&2
    refuse "$APP_DIR has uncommitted changes to the files above."
fi

MAIN_COMMIT="$(git -C "$MAIN_DIR" rev-parse --verify 'HEAD^{commit}')" || refuse "$MAIN_DIR has no commit checked out."
echo "==> Fetching the code"
git fetch --quiet || refuse "git fetch failed."
if ! git cat-file -e "$MAIN_COMMIT^{commit}" 2>/dev/null; then
    refuse "The main install is on $MAIN_COMMIT, which this copy cannot fetch (is it pushed?)."
fi
if ! git merge-base --is-ancestor HEAD "$MAIN_COMMIT"; then
    refuse "This copy ($(git rev-parse --short HEAD)) cannot be fast-forwarded to the main install's commit ($(git rev-parse --short "$MAIN_COMMIT")): it is ahead of it or on another line."
fi

CHANGED=1

# Copied before the code moves: a full disk then stops the run early.
echo "==> Copying the built assets from $MAIN_DIR"
rm -rf -- "$NEW_BUILD" "$OLD_BUILD"
mkdir -- "$NEW_BUILD"
cp -a "$MAIN_DIR/public/build/." "$NEW_BUILD/"

echo "==> Moving the code to $(git rev-parse --short "$MAIN_COMMIT")"
git merge --ff-only --quiet "$MAIN_COMMIT"

echo "==> Installing PHP dependencies"
composer install --no-dev --no-interaction

echo "==> Replacing public/build"
if [[ -e public/build || -L public/build ]]; then
    mv -- public/build "$OLD_BUILD"
fi
mv -- "$NEW_BUILD" public/build
rm -rf -- "$OLD_BUILD"

# From here as deploy.sh does it. The cached config goes first, so migrate
# reads the new config + .env.
echo "==> Clearing cached config"
php artisan config:clear

echo "==> Running migrations"
php artisan migrate --force

# One by one, not optimize:clear, which would also flush the application cache.
echo "==> Rebuilding caches"
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan event:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

# This runs as root, PHP-FPM as www-data (see deploy.sh).
echo "==> Normalizing storage ownership"
chown -R www-data:www-data storage bootstrap/cache

# A deploy of the main install during this run would leave the two apart.
if [[ "$(git -C "$MAIN_DIR" rev-parse HEAD)" != "$(git rev-parse HEAD)" ]]; then
    echo "!! The main install has moved to another commit meanwhile." >&2
    exit 1
fi
echo "==> $APP_DIR is now on $(git rev-parse --short HEAD) ($(git log -1 --format=%s)), the same commit as the main install"
