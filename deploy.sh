#!/usr/bin/env bash
# Prod deploy script — run on the prod box (root@192.168.1.34) as /var/www/novarr/deploy.sh.
# Usually invoked from a dev machine via the repo-local alias: `git deploy`.
#
#   deploy.sh                 deploy the latest master
#   deploy.sh --rollback      undo the last deploy (asks first)
#   deploy.sh --rollback --yes
#
# Safe to re-run: every step is idempotent. Order matters:
#   While the site keeps serving (a failure here changes nothing):
#     fetch -> check that the fast-forward will go through -> build the new
#     release in $STAGE_DIR (code, composer, yarn, assets) -> DB backup, only
#     when the new code has migrations or some are pending -> record the
#     rollback point
#   In maintenance mode (nothing here needs the network):
#     fast-forward the code -> swap in vendor/, node_modules/ and
#     public/build -> package:discover -> config:clear -> migrate -> clear +
#     rebuild caches -> queue:restart -> ownership -> php-fpm reload -> up
#   Live again: health probe -> the reviewers' copy, when there is one (its
#     failure never fails the deploy).
# New code never serves against the old schema, nor against the old vendor/
# or assets: everything from the fast-forward to the cache rebuild happens
# while the app is down.
#
# A failure in maintenance mode brings the site back up and exits non-zero:
# with the previous release put back, or, once new migrations have all run,
# with the new code (which is what the schema fits by then). One exception: a
# --rollback that stops while the database is being replaced stays down, as
# the app would serve a half-empty database (without accounts, unprotected).
#
# Rollback: before the code changes, the current commit and this run's DB dump
# are written to $PENDING_STATE_FILE, promoted to $STATE_FILE just before the
# migrations, once HEAD has actually moved (a no-op deploy, or one that fails
# earlier, keeps the previous rollback point). `--rollback` goes back to that
# point in the same way: built aside first, then swapped in.
set -euo pipefail

APP_DIR=/var/www/novarr
# The second install Google's reviewers sign in to (readme.md, "A sign-in for
# Google's reviewers"): brought to the same commit after a successful deploy.
# NOVARR_SKIP_REVIEW_COPY=1 leaves it alone.
REVIEW_COPY_DIR="${NOVARR_REVIEW_COPY_DIR:-/var/www/novarr-demo}"

# The new release is built here, beside the app: on the same disk, so that
# swapping it in is a rename. Outside storage/, which www-data can write to:
# this script runs what it builds as root. Removed at the end of every run.
STAGE_DIR="$APP_DIR.next"
# What the running release had before the swap, until the run is over.
PREVIOUS_DIR="$STAGE_DIR/.previous"
# The built parts of a release: ignored by git, so the fast-forward does not
# bring them.
RELEASE_PATHS=(vendor node_modules public/build)

# Every checkout has this file, but it always deploys $APP_DIR: started from
# another copy it would deploy the main install by mistake. Checked before the
# re-exec below only, as the private copy lives in a temp directory. A symlink
# to the script counts as the script itself.
if [[ "${NOVARR_DEPLOY_COPY:-}" != 1 ]]; then
    own_file="$(readlink -f "${BASH_SOURCE[0]}" 2>/dev/null || echo "${BASH_SOURCE[0]}")"
    own_dir="$(CDPATH='' cd -- "$(dirname -- "$own_file")" && pwd -P)"
    if [[ "$own_dir" != "$(CDPATH='' cd -- "$APP_DIR" 2>/dev/null && pwd -P)" ]]; then
        echo "!! This copy of Novarr is at $own_dir, but deploy.sh deploys $APP_DIR. Nothing was changed." >&2
        echo "!! To update another copy, use its scripts/update-review-copy.sh." >&2
        exit 2
    fi
fi

# bash reads its script lazily from the open file, and the fast-forward below
# rewrites deploy.sh — so run from a private copy, or a deploy could execute
# a mix of the old and new script.
if [[ "${NOVARR_DEPLOY_COPY:-}" != 1 ]]; then
    tmp="$(mktemp)"
    cp "${BASH_SOURCE[0]}" "$tmp"
    chmod +x "$tmp"
    NOVARR_DEPLOY_COPY=1 exec bash "$tmp" "$@"
fi
SCRIPT_COPY="${BASH_SOURCE[0]}"

# Pre-deploy dumps and the rollback point. DEPLOY_BACKUP_DIR in .env (an
# absolute path) moves them off the app's disk, e.g. onto the library disk.
# Read with grep, not phpdotenv: this must work before vendor/ is usable and
# must give --rollback the same answer whatever commit is checked out.
BACKUP_DIR="$APP_DIR/storage/backups"
if [[ -f "$APP_DIR/.env" ]]; then
    custom_backup_dir="$(grep -E '^DEPLOY_BACKUP_DIR=' "$APP_DIR/.env" | tail -n 1 || true)"
    custom_backup_dir="${custom_backup_dir#DEPLOY_BACKUP_DIR=}"
    custom_backup_dir="${custom_backup_dir%$'\r'}"
    custom_backup_dir="${custom_backup_dir#[\"\']}"
    custom_backup_dir="${custom_backup_dir%[\"\']}"
    if [[ "$custom_backup_dir" == /?* ]]; then
        BACKUP_DIR="${custom_backup_dir%/}"
    elif [[ -n "$custom_backup_dir" ]]; then
        echo "!! DEPLOY_BACKUP_DIR in .env must be an absolute path (got '$custom_backup_dir'). Nothing was changed." >&2
        rm -f -- "$SCRIPT_COPY"
        exit 2
    fi
    unset custom_backup_dir
fi
KEEP_BACKUPS=5
# Rollback point of the last run: previous commit + the dump taken before it.
STATE_FILE="$BACKUP_DIR/last-deploy.state"
# This run's rollback point until the new code is in place.
PENDING_STATE_FILE="$STATE_FILE.pending"
IN_MAINTENANCE=0
MAINTENANCE_SECRET=""
# Set once this run starts changing code (deploy) or begins undoing (rollback).
CHANGED=0
# Set once $STAGE_DIR is this run's, to be removed at the end.
STAGED=0
# The commit the site serves when this run starts.
START_COMMIT=""
# Tracked files edited on the server, if any (git status lines).
LOCAL_EDITS=""
# Whether a failure may put the previous release back: not once the database
# fits only the new one.
RESTORABLE=1
# Set while --rollback replaces the database: the site then stays down.
DB_RESTORING=0
# Set when the previous release was put back after a failure.
RESTORED=0
# Whether this deploy brings (or finds) migrations to run.
NEW_MIGRATIONS=0
# Set while the migrations run.
MIGRATING=0
MODE=deploy
MODE_LABEL=Deploy
ASSUME_YES=0
# auto: dump the database only when this deploy brings database migrations
# (or some are still pending); always / never: --backup / --no-backup.
BACKUP_MODE="${NOVARR_DEPLOY_BACKUP:-auto}"
PREV_COMMIT=""
LAST_BACKUP=""

usage() {
    cat <<'USAGE'
Usage: deploy.sh [--backup | --no-backup] [--rollback [--yes]]

  (no option)   Deploy the latest master. The database is backed up first
                only when the new code has database migrations (or some are
                still pending): a code-only deploy is undone by its code.
                The nightly backup runs either way.
  --backup      Back up the database whatever the new code holds.
  --no-backup   Never back up (a deploy with migrations then cannot restore
                the database on --rollback).
  --rollback    Return to the commit (and the database dump, when that
                deploy took one) recorded by the last deploy
                (last-deploy.state in storage/backups, or in DEPLOY_BACKUP_DIR
                when .env sets it). With a dump the database is restored:
                anything written since is lost.
  --yes, -y     Do not ask for confirmation (--rollback only).
  --help, -h    Show this help.

After a successful deploy the reviewers' copy, if there is one, is updated to
the same commit (NOVARR_REVIEW_COPY_DIR, default /var/www/novarr-demo).
NOVARR_SKIP_REVIEW_COPY=1 skips that.
USAGE
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --rollback) MODE=rollback; MODE_LABEL=Rollback ;;
        --yes|-y) ASSUME_YES=1 ;;
        --backup) BACKUP_MODE=always ;;
        --no-backup) BACKUP_MODE=never ;;
        --help|-h) usage; rm -f -- "$SCRIPT_COPY"; exit 0 ;;
        *) echo "!! Unknown option: $1" >&2; usage >&2; rm -f -- "$SCRIPT_COPY"; exit 2 ;;
    esac
    shift
done

# The MySQL/MariaDB client used to load a dump back in.
db_client() {
    command -v mariadb || command -v mysql || echo mysql
}

# Prints the copy-pasteable recipe that returns the app to $1 (commit) with
# the database from $2 (gzipped dump; empty = database untouched).
print_rollback_recipe() {
    local commit="$1" backup="$2" units
    {
        echo "!!"
        echo "!! To roll back to $commit, run:"
        echo "!!     $APP_DIR/deploy.sh --rollback"
        echo "!! or by hand:"
        echo "    cd $APP_DIR"
        [[ $IN_MAINTENANCE -eq 1 ]] || echo "    php artisan down --retry=15"
        echo "    git reset --hard $commit"
        echo "    composer install --no-dev --no-interaction"
        echo "    yarn install --frozen-lockfile"
        echo "    yarn build"
        echo "    php artisan config:clear"
        if [[ -n "$backup" ]]; then
            case "${DB_CONNECTION:-}" in
                sqlite)
                    echo "    gunzip -c '$backup' > '${DB_DATABASE:-$APP_DIR/database/database.sqlite}'"
                    ;;
                *)
                    echo "    php artisan db:wipe --force"
                    echo "    gunzip -c '$backup' | $(db_client) -h '${DB_HOST:-127.0.0.1}' -P '${DB_PORT:-3306}' -u '${DB_USERNAME:-}' -p '${DB_DATABASE:-}'   # prompts for DB_PASSWORD"
                    ;;
            esac
        else
            echo "    # (database untouched: the failure came before migrations)"
        fi
        echo "    php artisan route:clear && php artisan view:clear && php artisan event:clear"
        echo "    php artisan config:cache && php artisan route:cache && php artisan view:cache"
        echo "    php artisan queue:restart"
        echo "    chown -R www-data:www-data storage bootstrap/cache"
        units="$(fpm_units)"
        [[ -n "$units" ]] && echo "    systemctl reload $units"
        echo "    php artisan up"
    } >&2
}

# Puts back the code, vendor/, node_modules/, public/build and the framework
# caches that were in place when this run started. For the exit trap, where
# `set -e` is off: every step is checked by hand.
restore_previous_release() {
    local path
    # --hard also repairs a fast-forward that stopped part-way; --keep when
    # there are edits made on the server, which --hard would throw away.
    if [[ -z "$LOCAL_EDITS" ]]; then
        git reset --quiet --hard "$START_COMMIT" || return 1
    else
        git reset --quiet --keep "$START_COMMIT" || return 1
    fi
    for path in "${RELEASE_PATHS[@]}"; do
        [[ -e "$PREVIOUS_DIR/$path" ]] || continue
        if [[ -e "$path" ]]; then
            mv -- "$path" "$STAGE_DIR/$path" || return 1
        fi
        mv -- "$PREVIOUS_DIR/$path" "$path" || return 1
    done
    if [[ -d "$PREVIOUS_DIR/bootstrap-cache" ]]; then
        rm -f -- bootstrap/cache/*.php
        cp -a "$PREVIOUS_DIR/bootstrap-cache/." bootstrap/cache/ || return 1
    fi
    # Compiled from the new templates; made again on the first request.
    php artisan view:clear || true
}

# After a failure in maintenance mode: bring the site back up, with the
# previous release when that is safe. Returns non-zero when it has to stay down.
recover() {
    local units
    [[ $DB_RESTORING -eq 0 ]] || return 1

    if [[ $CHANGED -eq 1 ]]; then
        if [[ $RESTORABLE -eq 1 ]]; then
            echo "==> Putting the previous release back ($START_COMMIT)" >&2
            if restore_previous_release; then
                RESTORED=1
            else
                echo "!! The previous release could not be put back completely." >&2
                echo "!! What is left of it is kept in $PREVIOUS_DIR until the next run." >&2
                STAGED=0
            fi
        fi
        if [[ $RESTORED -eq 0 ]]; then
            # No half-built caches: the app runs without them, only slower.
            php artisan config:clear
            php artisan route:clear
            php artisan view:clear
            php artisan event:clear
        fi
        php artisan queue:restart
        chown -R www-data:www-data storage bootstrap/cache
        units="$(fpm_units)"
        # shellcheck disable=SC2086 # word-splitting the unit list is intended
        [[ -z "$units" ]] || systemctl reload $units
    fi

    echo "==> Leaving maintenance mode" >&2
    if ! php artisan up; then
        # What `up` does with the default (file) driver, for when PHP cannot.
        echo "!! 'php artisan up' failed; removing the maintenance files instead." >&2
        rm -f -- storage/framework/down storage/framework/maintenance.php || return 1
    fi
    IN_MAINTENANCE=0
}

on_exit() {
    local status=$? was_down=$IN_MAINTENANCE
    # Nothing may interrupt the way back up, a closed terminal (or an SSH
    # connection that dropped) included.
    trap '' INT TERM HUP PIPE
    set +e
    rm -f -- "$SCRIPT_COPY"

    if [[ $status -ne 0 && $was_down -eq 1 ]]; then
        echo "!! $MODE_LABEL failed while the app is in maintenance mode." >&2
        recover
    fi

    # A failure between recording the rollback point and promoting it: promote
    # only if HEAD moved (and stayed there), else drop it.
    if [[ $MODE == deploy ]]; then
        settle_pending_state
        # The code is back but migrations may have run: the dump of this run is
        # the one --rollback has to load.
        if [[ $RESTORED -eq 1 && -n "${ROLLBACK_BACKUP:-}" ]]; then
            write_state "$STATE_FILE"
        fi
    fi
    if [[ $STAGED -eq 1 ]]; then
        rm -rf -- "$STAGE_DIR"
    fi
    [[ $status -ne 0 ]] || return 0

    if [[ $IN_MAINTENANCE -eq 1 ]]; then
        echo "!! The app is STILL in maintenance mode." >&2
        echo "!! Bypass to inspect: /$MAINTENANCE_SECRET — run 'php artisan up' once fixed" >&2
        echo "!! (the pre-deploy DB backups are in $BACKUP_DIR)." >&2
    elif [[ $was_down -eq 1 && $CHANGED -eq 0 ]]; then
        echo "!! The site is back up. Nothing was changed." >&2
        return 0
    elif [[ $RESTORED -eq 1 ]]; then
        echo "!! The site is back up with the release it had before ($(git rev-parse --short HEAD))." >&2
        if [[ $MODE == deploy && $MIGRATING -eq 1 ]]; then
            echo "!! The migrations failed: some of them may have changed the database, which was left as it is." >&2
            if [[ -n "${ROLLBACK_BACKUP:-}" ]]; then
                echo "!! To put back the database from before this deploy (what was written since is lost):" >&2
                echo "!!     $APP_DIR/deploy.sh --rollback" >&2
            fi
        fi
        return 0
    elif [[ $CHANGED -eq 1 ]]; then
        echo "!! $MODE_LABEL failed, but the app is back up: it is serving $(git -C "$APP_DIR" rev-parse --short HEAD 2>/dev/null || echo 'the new code')." >&2
    elif [[ $STAGED -eq 1 ]]; then
        echo "!! $MODE_LABEL failed before maintenance mode: the site was not touched and keeps running." >&2
    fi

    if [[ $CHANGED -eq 1 && -n "$PREV_COMMIT" ]]; then
        if [[ $MODE == rollback ]]; then
            echo "!! Rollback stopped part-way; finish these steps by hand:" >&2
            print_rollback_recipe "$PREV_COMMIT" "$LAST_BACKUP"
        else
            # The database only needs restoring once migrate has run.
            print_rollback_recipe "$PREV_COMMIT" "${ROLLBACK_BACKUP:-}"
        fi
    fi
    return 0
}
trap on_exit EXIT
# So that these end the script through the trap above, too.
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 141' PIPE
trap 'exit 143' TERM

# One run at a time: two would build in the same $STAGE_DIR. The lock is on the
# app directory itself and goes away with this process, however it ends.
if command -v flock >/dev/null 2>&1; then
    exec 9<"$APP_DIR"
    if ! flock -n 9; then
        echo "!! Another deploy.sh is running. Nothing was changed." >&2
        exit 1
    fi
fi

cd "$APP_DIR"

# DB_* and APP_URL exactly as Laravel sees them: parsed by phpdotenv itself,
# so quoting, escapes (\" \\) and ${VAR} references behave identically. Needs
# a working vendor/ (deploy: the previous deploy's, as this runs before the
# swap). Sets plain shell variables DB_CONNECTION, DB_HOST, DB_PORT,
# DB_DATABASE, DB_USERNAME, DB_PASSWORD and APP_URL.
load_db_env() {
    local out key i=0
    local keys=(DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD APP_URL)
    out="$(mktemp)"
    if ! php -r '
        require "vendor/autoload.php";
        $v = Dotenv\Dotenv::createArrayBacked(getcwd())->load();
        foreach (array_slice($argv, 1) as $k) { echo $v[$k] ?? "", "\0"; }
    ' -- "${keys[@]}" > "$out"; then
        rm -f "$out"
        return 1
    fi
    while IFS= read -r -d '' value; do
        printf -v "${keys[$i]}" '%s' "$value"
        i=$((i + 1))
    done < "$out"
    rm -f "$out"
    [[ $i -eq ${#keys[@]} ]]
}

# Writes a private MySQL option file with the DB credentials and prints its
# path. Credentials go through this file, never argv (which any local user
# could read from the process list). Option-file values are double-quoted:
# escape \ and " inside.
write_db_defaults() {
    local defaults password
    password="${DB_PASSWORD}"
    password="${password//\\/\\\\}"
    password="${password//\"/\\\"}"
    defaults="$(mktemp)"
    chmod 600 "$defaults"
    {
        echo "[client]"
        echo "host=${DB_HOST:-127.0.0.1}"
        echo "port=${DB_PORT:-3306}"
        echo "user=${DB_USERNAME}"
        echo "password=\"$password\""
    } > "$defaults"
    echo "$defaults"
}

# Gzipped dump of the app database into $BACKUP_DIR, keeping the newest
# $KEEP_BACKUPS. Returns non-zero (and leaves no partial file) on any failure.
# Sets LAST_BACKUP to the file written.
backup_database() {
    local stamp target tmp dump_bin defaults
    stamp="$(date +%Y%m%d-%H%M)"
    target="$BACKUP_DIR/novarr-$stamp.sql.gz"
    tmp="$target.partial"

    mkdir -p "$BACKUP_DIR"
    chmod 700 "$BACKUP_DIR"

    case "${DB_CONNECTION}" in
        mysql|mariadb)
            dump_bin="$(command -v mysqldump || command -v mariadb-dump || true)"
            if [[ -z "$dump_bin" ]]; then
                echo "!! mysqldump / mariadb-dump not found (apt install mariadb-client)" >&2
                return 1
            fi

            defaults="$(write_db_defaults)"
            if ! (umask 077 && "$dump_bin" --defaults-extra-file="$defaults" \
                    --single-transaction --quick --routines --triggers --no-tablespaces \
                    "${DB_DATABASE}" | gzip -c > "$tmp"); then
                rm -f "$defaults" "$tmp"
                return 1
            fi
            rm -f "$defaults"
            ;;
        sqlite)
            local db_file="${DB_DATABASE:-$APP_DIR/database/database.sqlite}"
            if [[ ! -f "$db_file" ]]; then
                echo "!! SQLite database $db_file not found" >&2
                return 1
            fi
            if ! (umask 077 && gzip -c "$db_file" > "$tmp"); then
                rm -f "$tmp"
                return 1
            fi
            ;;
        *)
            echo "!! Don't know how to back up DB_CONNECTION='${DB_CONNECTION}'" >&2
            return 1
            ;;
    esac

    # An empty or corrupt archive is a failed backup.
    if [[ ! -s "$tmp" ]] || ! gzip -t "$tmp"; then
        rm -f "$tmp"
        return 1
    fi
    mv -f "$tmp" "$target"
    LAST_BACKUP="$target"
    echo "    Backup written: $target ($(du -h "$target" | cut -f1))"

    # Keep only the newest $KEEP_BACKUPS dumps.
    local old=() file
    while IFS= read -r file; do
        old+=("$file")
    done < <(ls -1t "$BACKUP_DIR"/novarr-*.sql.gz 2>/dev/null | tail -n +$((KEEP_BACKUPS + 1)))
    for file in ${old[@]+"${old[@]}"}; do
        rm -f -- "$file"
    done
}

# Replaces the app database with a gzipped dump made by backup_database:
# every table is dropped first (db:wipe, using the app's own config) so
# tables a newer migration created do not linger.
restore_database() {
    local file="$1" client defaults
    if ! gzip -t "$file"; then
        echo "!! $file is not a readable gzip file" >&2
        return 1
    fi
    case "${DB_CONNECTION}" in
        mysql|mariadb)
            client="$(command -v mariadb || command -v mysql || true)"
            if [[ -z "$client" ]]; then
                echo "!! mariadb / mysql client not found (apt install mariadb-client)" >&2
                return 1
            fi
            # From here until the dump is in, the app has no usable database.
            DB_RESTORING=1
            php artisan db:wipe --force
            defaults="$(write_db_defaults)"
            if ! gunzip -c "$file" | "$client" --defaults-extra-file="$defaults" "${DB_DATABASE}"; then
                rm -f "$defaults"
                return 1
            fi
            rm -f "$defaults"
            DB_RESTORING=0
            ;;
        sqlite)
            local db_file="${DB_DATABASE:-$APP_DIR/database/database.sqlite}"
            gunzip -c "$file" > "$db_file.restoring"
            mv -f "$db_file.restoring" "$db_file"
            ;;
        *)
            echo "!! Don't know how to restore DB_CONNECTION='${DB_CONNECTION}'" >&2
            return 1
            ;;
    esac
}

# Active php-fpm units (php8.3-fpm, php-fpm, …), space separated; empty when
# there are none or no systemd. Never fails: in a container / LXC without
# systemd as PID 1, `systemctl list-units` exits non-zero, and under
# `set -euo pipefail` that would abort the deploy inside maintenance mode.
fpm_units() {
    command -v systemctl >/dev/null 2>&1 || return 0
    systemctl list-units --type=service --state=active --plain --no-legend 'php*-fpm.service' 2>/dev/null \
        | awk '{print $1}' | xargs echo || true
}

# Whether deploying $1 (a commit) runs migrations: it brings changes in
# database/migrations, or the server has migrations not run yet.
has_migrations() {
    if [[ -n "$(git diff --name-only HEAD "$1" -- database/migrations)" ]]; then
        echo "    The new code has database migrations"
        return 0
    fi
    # Not grep -q: it stops reading at the first match, and with pipefail PHP's
    # broken pipe would then count as "none pending".
    if php artisan migrate:status --pending 2>/dev/null | grep 'Pending' >/dev/null; then
        echo "    Migrations are pending"
        return 0
    fi
    return 1
}

# Whether this deploy backs up the database: --backup / --no-backup, else only
# when it runs migrations.
needs_backup() {
    case "$BACKUP_MODE" in
        always) return 0 ;;
        never) return 1 ;;
    esac
    [[ $NEW_MIGRATIONS -eq 1 ]]
}

# Fetches, and sets TARGET_COMMIT to the commit to deploy. Checks here, while
# the site is up, that the fast-forward will go through in maintenance mode.
find_target() {
    echo "==> Fetching the latest code"
    git fetch --quiet
    TARGET_COMMIT="$(git rev-parse --verify '@{u}^{commit}')"
    if git merge-base --is-ancestor "$TARGET_COMMIT" HEAD; then
        # Nothing new (or commits made here): deploy what is checked out.
        TARGET_COMMIT="$(git rev-parse HEAD)"
        return 0
    fi
    if ! git merge-base --is-ancestor HEAD "$TARGET_COMMIT"; then
        echo "!! This install has commits of its own and cannot be fast-forwarded. Nothing was changed." >&2
        return 1
    fi
    # A dry run of the fast-forward: files edited or added here that the new
    # code would overwrite.
    git update-index -q --refresh >/dev/null || true
    if ! git read-tree -n -m -u HEAD "$TARGET_COMMIT"; then
        echo "!! The files above were changed on this server and are in the way of the new code. Nothing was changed." >&2
        return 1
    fi
}

# The rollback point: plain key=value lines, parsed (never sourced: storage/
# is www-data's, and this script runs as root).
# write_state writes this run's point to $PENDING_STATE_FILE (or the file
# given); settle_pending_state promotes it to $STATE_FILE only when HEAD has
# moved off PREV_COMMIT, so a run that changed no code keeps the real point.
write_state() {
    local target="${1:-$PENDING_STATE_FILE}"
    local tmp="$target.partial"
    # A deploy without a dump may be the first to need the folder.
    mkdir -p "$BACKUP_DIR"
    chmod 700 "$BACKUP_DIR"
    (umask 077 && {
        echo "PREV_COMMIT=$PREV_COMMIT"
        echo "BACKUP_FILE=$LAST_BACKUP"
        echo "STARTED_AT=$(date '+%Y-%m-%d %H:%M:%S')"
    } > "$tmp")
    mv -f "$tmp" "$target"
}

# Returns 0 when the pending point was promoted, 1 when HEAD hadn't moved
# (pending file removed, $STATE_FILE untouched) or there was nothing pending.
settle_pending_state() {
    [[ -f "$PENDING_STATE_FILE" ]] || return 1
    local head
    head="$(git -C "$APP_DIR" rev-parse HEAD 2>/dev/null || true)"
    if [[ -n "$PREV_COMMIT" && -n "$head" && "$head" != "$PREV_COMMIT" ]]; then
        mv -f "$PENDING_STATE_FILE" "$STATE_FILE"
        return 0
    fi
    rm -f -- "$PENDING_STATE_FILE"
    return 1
}

read_state() {
    local key value
    PREV_COMMIT="" LAST_BACKUP=""
    while IFS='=' read -r key value; do
        case "$key" in
            PREV_COMMIT) PREV_COMMIT="$value" ;;
            BACKUP_FILE) LAST_BACKUP="$value" ;;
            STARTED_AT) STATE_STARTED_AT="$value" ;;
        esac
    done < "$STATE_FILE"

    if [[ ! "$PREV_COMMIT" =~ ^[0-9a-f]{40}$ ]] || ! git cat-file -e "$PREV_COMMIT^{commit}" 2>/dev/null; then
        echo "!! $STATE_FILE has no usable PREV_COMMIT" >&2
        return 1
    fi
    # No dump: that deploy had no migrations, the database is left alone.
    if [[ -n "$LAST_BACKUP" ]] && [[ "${LAST_BACKUP%/*}" != "$BACKUP_DIR" || "${LAST_BACKUP##*/}" != novarr-*.sql.gz || ! -f "$LAST_BACKUP" ]]; then
        echo "!! The backup named in $STATE_FILE ('$LAST_BACKUP') is missing" >&2
        return 1
    fi
}

enter_maintenance() {
    # The secret lets the operator still open the site (https://<host>/<secret>).
    LOCAL_EDITS="$(git status --porcelain --untracked-files=no)"
    MAINTENANCE_SECRET="${NOVARR_MAINTENANCE_SECRET:-$(php -r 'echo bin2hex(random_bytes(16));')}"
    echo "==> Entering maintenance mode (bypass: /$MAINTENANCE_SECRET)"
    # Set first: if `down` fails half-way, the exit trap still brings it up.
    IN_MAINTENANCE=1
    php artisan down --retry=15 --secret="$MAINTENANCE_SECRET"
}

# Builds the release of $1 (a commit) in $STAGE_DIR, while the site keeps
# serving: everything that is slow or needs the network. Composer's own scripts
# start the new code there, so a release that cannot boot fails here too.
build_release() {
    local commit="$1" edits
    edits="$(git status --porcelain --untracked-files=no)"
    if [[ -n "$edits" ]]; then
        echo "!! These files were edited on this server; the build uses the committed versions:" >&2
        echo "$edits" >&2
    fi

    echo "==> Building $(git rev-parse --short "$commit") in $STAGE_DIR (the site stays up)"
    # May hold what an interrupted run left.
    rm -rf -- "$STAGE_DIR"
    STAGED=1
    # Private: it gets a copy of .env.
    mkdir -m 700 -- "$STAGE_DIR"
    git archive "$commit" | tar -x -f - -C "$STAGE_DIR"
    if [[ -f .env ]]; then
        cp -p .env "$STAGE_DIR/.env"
    fi

    (
        cd "$STAGE_DIR"
        echo "==> Installing PHP dependencies"
        composer install --no-dev --no-interaction

        echo "==> Installing JS dependencies + building assets"
        yarn install --frozen-lockfile
        yarn build
    )
}

# Puts the built parts of $STAGE_DIR in place of the current ones, which are
# kept in $PREVIOUS_DIR for restore_previous_release. Renames only. A part the
# build did not make leaves the current one.
swap_in_release() {
    local path
    echo "==> Swapping in the new dependencies and assets"
    mkdir -p -- "$PREVIOUS_DIR/public"
    if [[ -d bootstrap/cache ]]; then
        cp -a bootstrap/cache "$PREVIOUS_DIR/bootstrap-cache"
    fi
    for path in "${RELEASE_PATHS[@]}"; do
        [[ -e "$STAGE_DIR/$path" ]] || continue
        if [[ -e "$path" ]]; then
            mv -- "$path" "$PREVIOUS_DIR/$path"
        fi
        mv -- "$STAGE_DIR/$path" "$path"
    done

    # What composer does after an install in place: these files describe the
    # old vendor/, and the new one may not start with them.
    rm -f -- bootstrap/cache/packages.php bootstrap/cache/services.php bootstrap/cache/config.php
    php artisan package:discover
}

# Prod runs with cached config/routes/views/events — these are mandatory after
# every pull, or code changes silently don't apply. Cleared one by one rather
# than optimize:clear, which would also flush the application cache and with
# it the scheduler's withoutOverlapping locks (a running sweep could start a
# second copy).
rebuild_caches() {
    echo "==> Rebuilding caches"
    php artisan config:clear
    php artisan route:clear
    php artisan view:clear
    php artisan event:clear
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
}

# Probe /api/health (503 when the database, cache, storage or Redis is down).
# It goes to this box: the APP_URL host is pinned to 127.0.0.1, so nginx gets
# the right Host/SNI without depending on outside DNS. NOVARR_HEALTH_URL
# overrides the URL (requested as is).
probe_health() {
    local url resolve=() rest hostport host port proto code body attempt
    if ! command -v curl >/dev/null 2>&1; then
        echo "!! curl not found — skipping the health probe" >&2
        return 0
    fi
    if [[ -n "${NOVARR_HEALTH_URL:-}" ]]; then
        url="$NOVARR_HEALTH_URL"
    else
        url="${APP_URL:-http://localhost}"
        url="${url%/}/api/health"
        proto="${url%%://*}"
        rest="${url#*://}"
        hostport="${rest%%/*}"
        host="${hostport%%:*}"
        if [[ "$hostport" == *:* ]]; then
            port="${hostport##*:}"
        elif [[ "$proto" == https ]]; then
            port=443
        else
            port=80
        fi
        resolve=(--resolve "$host:$port:127.0.0.1")
    fi

    echo "==> Probing $url"
    body="$(mktemp)"
    for attempt in 1 2 3 4 5; do
        code="$(curl -sS -o "$body" -w '%{http_code}' --max-time 15 \
            ${resolve[@]+"${resolve[@]}"} "$url" 2>/dev/null || true)"
        if [[ "$code" == 200 ]]; then
            echo "    Healthy (HTTP 200)"
            rm -f "$body"
            return 0
        fi
        sleep 3
    done
    # APP_URL is often an HTTPS origin terminated in front of this box (a
    # reverse proxy, Tailscale Serve), which 127.0.0.1 does not answer on.
    # A connection failure there says nothing about the app, so ask the local
    # web server directly before calling it unhealthy.
    if [[ -z "${NOVARR_HEALTH_URL:-}" && ( -z "$code" || "$code" == 000 ) ]]; then
        echo "    $url is not reachable from this host; trying http://127.0.0.1/api/health"
        code="$(curl -sS -o "$body" -w '%{http_code}' --max-time 15 \
            http://127.0.0.1/api/health 2>/dev/null || true)"
        if [[ "$code" == 200 ]]; then
            echo "    Healthy (HTTP 200)"
            rm -f "$body"
            return 0
        fi
        url="http://127.0.0.1/api/health"
    fi
    echo "!! $url answered HTTP ${code:-000} after 5 attempts, not 200:" >&2
    head -c 600 "$body" >&2 || true
    echo >&2
    echo "!! The app is up but reports unhealthy. Not rolling back automatically;" >&2
    echo "!! check storage/logs/laravel.log, then fix forward or roll back." >&2
    rm -f "$body"
    return 1
}

# Shared tail of a deploy and a rollback, from the rebuilt caches onwards.
finish_release() {
    local units

    echo "==> Restarting queue worker"
    php artisan queue:restart

    # Deploys run as root; the queue worker and PHP-FPM run as www-data.
    # Anything root leaves behind in storage/ (epub runs, cover downloads,
    # caches, backups) breaks later www-data writes with Permission denied —
    # normalize every deploy, before the app serves again.
    echo "==> Normalizing storage ownership"
    chown -R www-data:www-data storage bootstrap/cache

    # opcache may still hold the previous code (validate_timestamps / revalidate_freq).
    units="$(fpm_units)"
    if [[ -n "$units" ]]; then
        echo "==> Reloading $units"
        # shellcheck disable=SC2086 # word-splitting the unit list is intended
        systemctl reload $units || echo "!! php-fpm reload failed — the health probe will tell" >&2
    fi

    echo "==> Leaving maintenance mode"
    php artisan up
    IN_MAINTENANCE=0

    probe_health
}

# Brings the reviewers' copy to the commit just deployed. The deploy is over and
# good by now, so this always returns 0: a failure is a warning with the
# command to run by hand.
update_review_copy() {
    local script="$APP_DIR/scripts/update-review-copy.sh"
    if [[ "${NOVARR_SKIP_REVIEW_COPY:-}" == 1 ]]; then
        echo "==> Reviewers' copy: skipped (NOVARR_SKIP_REVIEW_COPY=1)"
        return 0
    fi
    # .git, not a git command: one that git refuses to read (e.g. for its
    # owner) must end in the warning, not pass for absent.
    if [[ ! -e "$REVIEW_COPY_DIR/.git" ]]; then
        echo "==> Reviewers' copy: none at $REVIEW_COPY_DIR"
        return 0
    fi
    echo "==> Updating the reviewers' copy at $REVIEW_COPY_DIR"
    if NOVARR_REVIEW_COPY_DIR="$REVIEW_COPY_DIR" "$script" --assets-from "$APP_DIR"; then
        echo "==> Reviewers' copy: updated ($REVIEW_COPY_DIR)"
        return 0
    fi
    {
        echo "!! Reviewers' copy: NOT updated ($REVIEW_COPY_DIR). The deploy itself succeeded."
        echo "!! Fix the error above, then run:"
        printf '    NOVARR_REVIEW_COPY_DIR=%q %q --assets-from %q\n' "$REVIEW_COPY_DIR" "$script" "$APP_DIR"
    } >&2
    return 0
}

if [[ $MODE == rollback ]]; then
    if [[ ! -f "$STATE_FILE" ]]; then
        echo "!! No rollback point: $STATE_FILE does not exist (it is written by a deploy, and consumed by a rollback)." >&2
        exit 1
    fi
    STATE_STARTED_AT=""
    read_state
    # For the confirmation text and the recipe if this stops part-way.
    load_db_env || true

    echo "==> Rollback point (deploy started ${STATE_STARTED_AT:-at an unknown time}):"
    echo "    code:     $(git log -1 --format='%h %s' "$PREV_COMMIT")  (now at $(git rev-parse --short HEAD))"
    if [[ -n "$LAST_BACKUP" ]]; then
        echo "    database: $LAST_BACKUP"
        echo "    The database is REPLACED by that dump: everything written since is lost."
    else
        echo "    database: left as it is (that deploy had no database migrations)"
    fi
    if [[ $ASSUME_YES -ne 1 ]]; then
        if [[ ! -t 0 ]]; then
            echo "!! Not a terminal: pass --yes to roll back without asking." >&2
            exit 1
        fi
        read -r -p "Type 'rollback' to continue: " answer
        if [[ "$answer" != rollback ]]; then
            echo "Cancelled. Nothing was changed."
            exit 1
        fi
    fi

    START_COMMIT="$(git rev-parse HEAD)"
    build_release "$PREV_COMMIT"

    enter_maintenance
    CHANGED=1

    echo "==> Resetting code to $(git rev-parse --short "$PREV_COMMIT")"
    git reset --hard "$PREV_COMMIT"
    swap_in_release

    php artisan config:clear
    # DB_* from the restored .env/vendor (the .env itself is untracked).
    if ! load_db_env; then
        echo "!! Could not read DB_* from .env" >&2
        exit 1
    fi
    if [[ -n "$LAST_BACKUP" ]]; then
        echo "==> Restoring the database from $LAST_BACKUP"
        restore_database "$LAST_BACKUP"
        # The database is that of the old code now.
        RESTORABLE=0
    else
        echo "==> Database left as it is (no dump: no migrations in that deploy)"
    fi

    rebuild_caches
    finish_release

    # Consumed: a second --rollback must not restore this dump again.
    mv -f "$STATE_FILE" "$STATE_FILE.rolled-back"
    CHANGED=0
    echo "==> Rolled back to $(git rev-parse --short HEAD) ($(git log -1 --format=%s))"
    exit 0
fi

if ! load_db_env; then
    echo "!! Could not read DB_* from .env — refusing to deploy. Nothing was changed." >&2
    exit 1
fi
find_target
START_COMMIT="$(git rev-parse HEAD)"
if has_migrations "$TARGET_COMMIT"; then
    NEW_MIGRATIONS=1
fi

build_release "$TARGET_COMMIT"

# After the build, so that as little as possible is written to the database
# between the dump and maintenance mode.
if needs_backup; then
    echo "==> Backing up the database"
    if ! backup_database; then
        echo "!! Database backup failed — refusing to deploy. Nothing was changed." >&2
        exit 1
    fi
else
    echo "==> No database backup (the nightly backup still runs; --backup forces one)"
fi

# Rollback point, recorded before anything changes (pending until the new code
# is in place; the exit trap's recipe uses these in-memory values either way).
PREV_COMMIT="$START_COMMIT"
write_state

# Maintenance mode for the whole code + schema change.
enter_maintenance

CHANGED=1
echo "==> Moving the code to $(git rev-parse --short "$TARGET_COMMIT")"
git merge --ff-only --quiet "$TARGET_COMMIT"
swap_in_release

if settle_pending_state; then
    NEW_ROLLBACK_POINT=1
else
    NEW_ROLLBACK_POINT=0
    echo "==> Already at $(git rev-parse --short HEAD): no new code, the previous rollback point is kept"
fi

# Drop the cached config first so migrate reads the freshly pulled config +
# .env rather than the previous deploy's cache.
echo "==> Clearing cached config"
php artisan config:clear

echo "==> Running migrations"
# From here the schema may have changed: a rollback must restore the dump.
ROLLBACK_BACKUP="$LAST_BACKUP"
MIGRATING=1
php artisan migrate --force
MIGRATING=0
if [[ $NEW_MIGRATIONS -eq 1 ]]; then
    # The schema is the new code's now: a later failure keeps that code.
    RESTORABLE=0
else
    ROLLBACK_BACKUP=""
fi

rebuild_caches
finish_release

CHANGED=0
echo "==> Deployed $(git rev-parse --short HEAD) ($(git log -1 --format=%s))"
if [[ $NEW_ROLLBACK_POINT -eq 1 ]]; then
    echo "    Undo with: $APP_DIR/deploy.sh --rollback (back to $(git rev-parse --short "$PREV_COMMIT"))"
fi

update_review_copy
