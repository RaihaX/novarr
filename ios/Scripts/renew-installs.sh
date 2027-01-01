#!/bin/zsh
# Keep the free Personal Team installs of Novarr opening.
#
# Until the paid developer account is approved, Novarr on the household's iPhone and iPad is
# signed with the free Personal Team, whose provisioning profile lasts 7 days: after that the
# app no longer opens and has to be installed again from this Mac. This script does that
# before it happens. Run once a day by launchd, it looks at when each device's install runs
# out and, from day 5 on (2 days or less left), builds the app with a fresh 7-day profile
# and installs it on every device that is due.
#
# A device has to be reachable for the install: on the same Wi-Fi as this Mac (or plugged in)
# and unlocked at least once since it was switched on. One that is not is tried again on the
# next run, and a notification on this Mac says so.
#
# Install or update the copy launchd runs. It must not live on the external volume (launchd
# jobs are not allowed to read it), so the copy, its clone of the repository and its state
# sit in ~/Library:
#   dir=~/Library/Application\ Support/novarr-ios-renew
#   mkdir -p $dir && cp ios/Scripts/renew-installs.sh $dir/ && chmod 755 $dir/renew-installs.sh
#   cp ios/Scripts/au.com.atomicinsights.novarr-ios-renew.plist ~/Library/LaunchAgents/
#   launchctl bootstrap gui/$(id -u) ~/Library/LaunchAgents/au.com.atomicinsights.novarr-ios-renew.plist
# Then list the devices, one per line, in $dir/devices as "<UDID> <name>"
# (`xcrun devicectl list devices` shows the UDIDs).
#
# Usage: renew-installs.sh [--force] [--dry-run] [--status]
#   --force     treat every device as due
#   --dry-run   fetch and build, but move no profile, install nothing and record nothing
#   --status    print when each device's install runs out, and stop
#
# Env (all optional): NOVARR_RENEW_DIR, NOVARR_IOS_REMOTE, NOVARR_IOS_BRANCH,
# NOVARR_RENEW_LEFT_DAYS (renew with this many days or fewer left, default 2).
set -uo pipefail
setopt null_glob
export PATH="/opt/homebrew/bin:/usr/bin:/bin:/usr/sbin:/sbin"

force=0 dry_run=0 show_status=0
for arg in "$@"; do
  case "$arg" in
    --force) force=1 ;;
    --dry-run) dry_run=1 ;;
    --status) show_status=1 ;;
    *) print -u2 "Unknown option: $arg"; exit 2 ;;
  esac
done

dir="${NOVARR_RENEW_DIR:-$HOME/Library/Application Support/novarr-ios-renew}"
remote="${NOVARR_IOS_REMOTE:-https://github.com/RaihaX/novarr.git}"
branch="${NOVARR_IOS_BRANCH:-master}"
left_days="${NOVARR_RENEW_LEFT_DAYS:-2}"
bundle_id="au.com.atomicinsights.novarr"
devices_file="$dir/devices"
state_dir="$dir/state"
clone="$dir/repo"
derived="$dir/build"
app="$derived/Build/Products/Debug-iphoneos/Novarr.app"
log_file="$dir/renew.log"
profiles_dir="$HOME/Library/Developer/Xcode/UserData/Provisioning Profiles"
day=86400

mkdir -p "$state_dir" || exit 1

log() { print -r -- "$(date '+%Y-%m-%d %H:%M:%S') $*" | tee -a "$log_file"; }

notify() {
  # A notification on this Mac; never a reason to fail.
  osascript -e "display notification \"${1//\"/\\\"}\" with title \"Novarr on iPhone and iPad\"" >/dev/null 2>&1 || true
}

# Expiry (epoch seconds) of a .mobileprovision file; nothing when it can't be read.
profile_expiry() {
  local plist expires
  plist="$(security cms -D -i "$1" 2>/dev/null)" || return 1
  expires="$(print -r -- "$plist" | plutil -extract ExpirationDate raw -o - - 2>/dev/null)" || return 1
  date -j -u -f '%Y-%m-%dT%H:%M:%SZ' "$expires" +%s 2>/dev/null
}

# App identifier of a .mobileprovision file, without the team id.
profile_app() {
  local plist app_id
  plist="$(security cms -D -i "$1" 2>/dev/null)" || return 1
  app_id="$(print -r -- "$plist" | plutil -extract Entitlements.application-identifier raw -o - - 2>/dev/null)" || return 1
  print -r -- "${app_id#*.}"
}

when() { date -r "$1" '+%a %-d %b %H:%M'; }

[[ -r "$devices_file" ]] || { log "No device list at $devices_file."; exit 1; }
typeset -a udids
typeset -A names
while read -r udid name; do
  [[ -z "$udid" || "$udid" == \#* ]] && continue
  udids+=("$udid")
  names[$udid]="${name:-$udid}"
done < "$devices_file"
(( ${#udids} )) || { log "The device list is empty."; exit 1; }

now=$(date +%s)
typeset -a due
for udid in $udids; do
  expiry="$(cat "$state_dir/$udid.expiry" 2>/dev/null || true)"
  if [[ "$expiry" != <-> ]]; then
    (( show_status )) && print "${names[$udid]}: no install recorded"
    due+=("$udid")
  else
    (( show_status )) && print "${names[$udid]}: runs out $(when $expiry), $(( (expiry - now) / day )) full days left"
    (( force || expiry - now <= left_days * day )) && due+=("$udid")
  fi
done
(( show_status )) && exit 0

if (( ! ${#due} )); then
  log "Nothing due."
  exit 0
fi
typeset -a due_names
for udid in $due; do due_names+=("${names[$udid]}"); done
log "Due: ${(j:, :)due_names}$( (( dry_run )) && print ' (dry run)')"

# One run at a time.
lock="$dir/lock"
if ! mkdir "$lock" 2>/dev/null; then
  # A lock older than two hours is from a run that died.
  if [[ -n "$(find "$lock" -maxdepth 0 -mmin +120 2>/dev/null)" ]]; then
    rmdir "$lock" 2>/dev/null; mkdir "$lock" || exit 1
  else
    log "Another run is going. Stopping."
    exit 0
  fi
fi
trap 'rmdir "$lock" 2>/dev/null' EXIT

# The app built last time is used again while its profile is fresh (a device that could
# not be reached yesterday gets the same build today). Otherwise: a new build, with the
# profiles Xcode keeps for the app moved away so that it has to ask for new 7-day ones.
fresh_for=$(( (7 - left_days - 1) * day ))   # at least this long must be left on a build
app_expiry=0
[[ -f "$app/embedded.mobileprovision" ]] && app_expiry="$(profile_expiry "$app/embedded.mobileprovision" || print 0)"

if (( dry_run || app_expiry - now < fresh_for )); then
  if [[ ! -d "$clone/.git" ]]; then
    log "Cloning $remote (ios/ only)."
    git clone -q --depth 1 --filter=blob:none --sparse --branch "$branch" "$remote" "$clone" >>"$log_file" 2>&1 \
      && git -C "$clone" sparse-checkout set ios >>"$log_file" 2>&1 \
      || { log "Could not clone the repository."; notify "Could not download the app's source. See renew.log."; exit 1; }
  fi
  if git -C "$clone" fetch -q --depth 1 origin "$branch" >>"$log_file" 2>&1; then
    git -C "$clone" checkout -q -f FETCH_HEAD >>"$log_file" 2>&1
  else
    log "Could not fetch; building what was fetched last time."
  fi
  log "Building $(git -C "$clone" rev-parse --short HEAD 2>/dev/null) from $branch."

  if (( ! dry_run )); then
    old="$dir/old-profiles"
    mkdir -p "$old"
    find "$old" -name '*.mobileprovision' -mtime +30 -delete 2>/dev/null
    for profile in "$profiles_dir"/*.mobileprovision; do
      app_id="$(profile_app "$profile")" || continue
      [[ "$app_id" == "$bundle_id" || "$app_id" == "$bundle_id".* ]] || continue
      mv -f "$profile" "$old/" && log "Moved away the profile for $app_id."
    done
  fi

  ( cd "$clone/ios" && xcodegen generate >>"$log_file" 2>&1 ) \
    || { log "xcodegen failed."; notify "Could not prepare the build. See renew.log."; exit 1; }
  build_log="$dir/build.log"
  if ! ( cd "$clone/ios" && xcodebuild -project Novarr.xcodeproj -scheme Novarr -configuration Debug \
        -destination 'generic/platform=iOS' -derivedDataPath "$derived" -allowProvisioningUpdates build ) >"$build_log" 2>&1; then
    log "The build failed: $(grep -m 3 -E 'error:' "$build_log" | tr '\n' ' ')"
    # Put the old profiles back: they are still better than none.
    (( dry_run )) || for profile in "$dir/old-profiles"/*.mobileprovision; do cp -n "$profile" "$profiles_dir/" 2>/dev/null; done
    notify "The build failed, so nothing was reinstalled. See renew.log."
    exit 1
  fi
  app_expiry="$(profile_expiry "$app/embedded.mobileprovision" || print 0)"
  log "Built. Its profile runs out $(when $app_expiry)."
  (( app_expiry - now < fresh_for )) && log "Warning: Xcode reused an older profile, so this build is not good for a full 7 days."
else
  log "Using the build from last time (its profile runs out $(when $app_expiry))."
fi

if (( dry_run )); then
  for udid in $due; do
    line="$(xcrun devicectl list devices 2>/dev/null | grep -F "$udid" || true)"
    log "Dry run: ${names[$udid]} is ${${line:+listed: ${(j: :)${=line}}}:-not listed}; nothing installed."
  done
  exit 0
fi

typeset -a done_names failed_names
build_plist="$(security cms -D -i "$app/embedded.mobileprovision" 2>/dev/null || true)"
for udid in $due; do
  name="${names[$udid]}"
  if [[ "$build_plist" != *"$udid"* ]]; then
    log "$name is not in the build's profile: install it once by hand with the device as the build's destination."
    failed_names+=("$name")
    continue
  fi
  if xcrun devicectl device install app --device "$udid" --timeout 180 "$app" >>"$log_file" 2>&1; then
    print -r -- "$app_expiry" > "$state_dir/$udid.expiry"
    log "Installed on $name; good until $(when $app_expiry)."
    done_names+=("$name")
  else
    log "Could not install on $name (not reachable, or locked since it was switched on)."
    failed_names+=("$name")
  fi
done

(( ${#done_names} )) && notify "Reinstalled on ${(j:, :)done_names}. Good until $(when $app_expiry)."
if (( ${#failed_names} )); then
  notify "Could not reach ${(j:, :)failed_names}. Unlock it on the home Wi-Fi, or plug it into this Mac; the next try is tomorrow."
  exit 1
fi
exit 0
