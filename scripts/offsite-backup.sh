#!/bin/bash
# Novarr's nightly offsite backup to the Hetzner Storage Box (restic, encrypted client-side).
# Installed on the Novarr LXC (CT 109) as /usr/local/bin/novarr-offsite-backup, run by
# novarr-offsite-backup.timer. Restores: readme.md › Backup and restore › Offsite (Hetzner, restic).
#
# What goes offsite (only what changed since last night is uploaded):
#   - the database, as a consistent mariadb-dump (NOT /mnt/manga/mysql: copying a live datadir
#     gives a torn, unrestorable copy). Written UNCOMPRESSED so restic can dedup night to night.
#   - /mnt/manga: manga + comic pages, audiobooks, books (the library itself)
#   - /var/www/novarr/storage: covers, uploads, EPUB builds, the Android APKs
#   - /var/www/novarr/.env: keys and passwords (the repository is encrypted)
# Left out: Novarr's own local copies (/mnt/manga/backups, storage/backups: offsite is restic's job),
# caches, logs, the CBZ cache - all rebuildable.
#
# Repository  sftp:hetzner-backup:novarr  (ssh alias in /root/.ssh/config: u732311, port 23)
# Passphrase  /root/.restic-hetzner.pass (also in the owner's password manager)
#
# Told when it goes wrong: the owner by email (through Novarr, so not when Novarr or its database
# is what failed), and a monitor that needs neither: with NOVARR_BACKUP_PING_URL set (environment,
# or Novarr's .env; a healthchecks.io check, say) that address is requested after a clean run and
# <address>/fail after a failed one. No request at all is what tells the monitor the machine is off.
# Exit codes: 0 clean, 1 failed, 2 backed up but the old snapshots could not be tidied.

set -uo pipefail

export RESTIC_REPOSITORY="sftp:hetzner-backup:novarr"
export RESTIC_PASSWORD_FILE="/root/.restic-hetzner.pass"
export RESTIC_CACHE_DIR="/root/.cache/restic"
APP=/var/www/novarr
DUMP_DIR=/mnt/manga/.offsite-dump
LOG=/var/log/novarr-offsite-backup.log
METRICS_DIR=/var/lib/prometheus/node-exporter
START=$(date +%s)

WARNINGS=""
PING_URL=${NOVARR_BACKUP_PING_URL:-$(sed -n 's/^NOVARR_BACKUP_PING_URL=//p' "$APP/.env" 2>/dev/null | tail -n 1 | tr -d "\"'\r")}

log() { echo "$(date -Is) $*" | tee -a "$LOG"; }

# Tell the monitor: "" = clean, "/fail" = not. The address is a secret: it goes to curl on stdin
# (not in the process list) and never to the log. A monitor that is down fails nothing.
ping_monitor() {
  [ -n "$PING_URL" ] || return 0
  printf 'url = "%s"\n' "${PING_URL%/}$1" | curl -K - -fsS --max-time 10 --retry 2 -o /dev/null >/dev/null 2>&1 \
    || log "the backup monitor could not be reached"
}

# Email to the owner through Novarr's own mailer (the address is never in this file): $1 subject, $2 text.
mail_owner() {
  sudo -u www-data HOME=/tmp php "$APP/artisan" tinker --execute='
    $owner = App\User::find(App\Support\CurrentReader::ownerId());
    if ($owner && $owner->email) {
        Illuminate\Support\Facades\Mail::raw(
            "'"${2//\"/}"'\n\nLog: '"$LOG"' on the Novarr server.",
            fn ($m) => $m->to($owner->email)->subject("'"$1"'")
        );
    }' >/dev/null 2>&1 || true
}

fail() {
  log "FAILED: $1"
  ping_monitor /fail
  mail_owner "Novarr backup failed" "Novarr's offsite backup to Hetzner failed: $1${WARNINGS:+ (before that: $WARNINGS)}"
  write_metrics 0
  exit 1
}

# Something went wrong after the snapshot was saved: the run goes on and is reported at the end.
warn() {
  log "WARNING: $1"
  WARNINGS="${WARNINGS:+$WARNINGS; }$1"
}

write_metrics() {
  [ -d "$METRICS_DIR" ] || return 0
  local out="$METRICS_DIR/novarr_offsite_backup.prom" tmp
  tmp=$(mktemp "$out.XXXXXX")
  {
    echo "novarr_offsite_backup_last_run_timestamp_seconds $(date +%s)"
    if [ "$1" = 1 ]; then echo "novarr_offsite_backup_last_success_timestamp_seconds $(date +%s)"
    elif [ -f "$out" ]; then grep '^novarr_offsite_backup_last_success_timestamp_seconds ' "$out" || true; fi
    echo "novarr_offsite_backup_duration_seconds $(( $(date +%s) - START ))"
  } > "$tmp" && chmod 644 "$tmp" && mv "$tmp" "$out"
}

[ -s "$RESTIC_PASSWORD_FILE" ] || fail "the restic passphrase file is missing"
restic cat config >/dev/null 2>>"$LOG" || fail "the Hetzner repository could not be opened"
restic unlock >>"$LOG" 2>&1 || true
log "=== start ==="

# ---- database ---------------------------------------------------------------
mkdir -p "$DUMP_DIR"; chmod 700 "$DUMP_DIR"
DB=$(sed -n 's/^DB_DATABASE=//p' "$APP/.env" | tr -d '"')
DB=${DB:-novarr}
if ! mariadb-dump --single-transaction --quick --routines --triggers --events \
       --skip-dump-date "$DB" > "$DUMP_DIR/$DB.sql.tmp" 2>>"$LOG"; then
  rm -f "$DUMP_DIR/$DB.sql.tmp"; fail "the database dump failed"
fi
mv "$DUMP_DIR/$DB.sql.tmp" "$DUMP_DIR/$DB.sql"
log "database dumped ($(du -h "$DUMP_DIR/$DB.sql" | cut -f1))"

# ---- files ------------------------------------------------------------------
# restic exits 3 when it saved the snapshot but could not read some source files. A file
# removed while the backup ran (a cover replaced by the nightly cover jobs) is that and is
# no failed backup: it is logged and the run goes on. Any other unreadable file (a
# permission, a disk error) still fails the run, as does every other exit code.
RESTIC_OUT=$(mktemp)
restic backup --host novarr --tag novarr --compression auto -q \
  --exclude /mnt/manga/mysql --exclude /mnt/manga/backups \
  --exclude "$APP/storage/backups" --exclude "$APP/storage/framework" --exclude "$APP/storage/logs" \
  --exclude "$APP/storage/app/backup-temp" --exclude "$APP/storage/app/cbz-cache" \
  --exclude "$APP/storage/app/private/Novarr" \
  --exclude "$APP/storage/backup-webp-*" --exclude '.DS_Store' \
  /mnt/manga "$APP/storage" "$APP/.env" >"$RESTIC_OUT" 2>&1
RC=$?
cat "$RESTIC_OUT" >>"$LOG"
if [ "$RC" -eq 3 ]; then
  UNREADABLE=$(grep -c '^error: ' "$RESTIC_OUT" || true)
  VANISHED=$(grep '^error: ' "$RESTIC_OUT" | grep -c 'no such file or directory' || true)
  rm -f "$RESTIC_OUT"
  if [ "$UNREADABLE" -eq 0 ] || [ "$UNREADABLE" -ne "$VANISHED" ]; then
    fail "restic could not read some files (the snapshot was saved without them)"
  fi
  log "backed up; skipped $VANISHED file(s) removed while the backup ran"
elif [ "$RC" -ne 0 ]; then
  rm -f "$RESTIC_OUT"
  fail "restic backup failed (exit $RC)"
else
  rm -f "$RESTIC_OUT"
  log "backed up"
fi

# ---- retention: 7 daily, 4 weekly, 6 monthly; prune on Sundays ------------------
restic forget --host novarr --keep-daily 7 --keep-weekly 4 --keep-monthly 6 >>"$LOG" 2>&1 || warn "old snapshots could not be removed (restic forget)"
if [ "$(date +%u)" = 7 ]; then
  restic prune --max-unused 10% >>"$LOG" 2>&1 || warn "unused data could not be freed (restic prune)"
  restic check --read-data-subset=2% >>"$LOG" 2>&1 || fail "the weekly integrity check failed"
  log "prune and check finished"
fi

if [ -n "$WARNINGS" ]; then
  ping_monitor /fail
  mail_owner "Novarr backup warning" "Novarr's offsite backup to Hetzner was saved, but: $WARNINGS. Left alone, the Storage Box fills up."
  write_metrics 0
  log "=== done with warnings in $(( ($(date +%s) - START) / 60 ))m ==="
  exit 2
fi

ping_monitor ""
write_metrics 1
log "=== done in $(( ($(date +%s) - START) / 60 ))m ==="
