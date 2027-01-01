#!/bin/zsh
# Keep the household's free Personal Team installs opening.
#
# Until a paid developer account is approved, the apps on the household's iPhone and iPad
# (Novarr, and any other listed below) are signed with the free Personal Team, whose
# provisioning profile lasts 7 days: after that an app no longer opens and has to be
# installed again from this Mac. This script does that before it happens. Run once a day by
# launchd, it looks at when each install runs out and, from day 5 on (2 days or less left),
# builds the app with a fresh 7-day profile and installs it on every device that is due.
#
# A device has to be reachable for the install: on the same Wi-Fi as this Mac (or plugged in)
# and unlocked at least once since it was switched on. One that is not is tried again on the
# next run, and a notification on this Mac says so.
#
# Install or update the copy launchd runs. It must not live on the external volume (launchd
# jobs are not allowed to read it), so the copy, its clones of the repositories and its state
# sit in ~/Library:
#   dir=~/Library/Application\ Support/novarr-ios-renew
#   mkdir -p $dir && cp ios/Scripts/renew-installs.sh $dir/ && chmod 755 $dir/renew-installs.sh
#   cp ios/Scripts/au.com.atomicinsights.novarr-ios-renew.plist ~/Library/LaunchAgents/
#   launchctl bootstrap gui/$(id -u) ~/Library/LaunchAgents/au.com.atomicinsights.novarr-ios-renew.plist
#
# Two lists in $dir say what is kept installed where ("#" starts a comment line):
#   devices   one device per line: <UDID> <name>   (`xcrun devicectl list devices` shows UDIDs)
#   apps      one app per line, fields separated by "|":
#             name | bundle id | git remote (https) | branch | folder of project.yml in the
#             repository ("." for its root) | scheme | UDIDs it is kept on, comma-separated
#             e.g.  Novarr|au.com.atomicinsights.novarr|https://github.com/RaihaX/novarr.git|master|ios|Novarr|<UDID>,<UDID>
# Each app is an XcodeGen project whose scheme builds <scheme>.app. Files a build needs that
# are not in its repository (a git-ignored signing xcconfig, say) go in
# $dir/overlay/<bundle id>/ and are copied over the project folder before each build.
#
# Usage: renew-installs.sh [--force] [--dry-run] [--status] [--app <bundle id>]
#   --force     treat every install as due
#   --dry-run   fetch and build, but move no profile, install nothing and record nothing
#   --status    print when each install runs out, and stop
#   --app       only this app
#
# Env (all optional): NOVARR_RENEW_DIR, NOVARR_RENEW_LEFT_DAYS (renew with this many days or
# fewer left, default 2).
set -uo pipefail
setopt null_glob extended_glob
export PATH="/opt/homebrew/bin:/usr/bin:/bin:/usr/sbin:/sbin"

force=0 dry_run=0 show_status=0 only_app=""
while (( $# )); do
  case "$1" in
    --force) force=1 ;;
    --dry-run) dry_run=1 ;;
    --status) show_status=1 ;;
    --app) shift; only_app="${1:-}" ;;
    *) print -u2 "Unknown option: $1"; exit 2 ;;
  esac
  shift
done

dir="${NOVARR_RENEW_DIR:-$HOME/Library/Application Support/novarr-ios-renew}"
left_days="${NOVARR_RENEW_LEFT_DAYS:-2}"
log_file="$dir/renew.log"
profiles_dir="$HOME/Library/Developer/Xcode/UserData/Provisioning Profiles"
day=86400
# The app built last time is used again while at least this much is left on its profile
# (a device that could not be reached yesterday gets the same build today).
fresh_for=$(( (7 - left_days - 1) * day ))

mkdir -p "$dir/state" || exit 1

log() { print -r -- "$(date '+%Y-%m-%d %H:%M:%S') $*" | tee -a "$log_file"; }

notify() {
  # A notification on this Mac; never a reason to fail.
  osascript -e "display notification \"${1//\"/\\\"}\" with title \"iPhone and iPad apps\"" >/dev/null 2>&1 || true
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

# Whether a profile's app identifier is the app's or one of its extensions'.
belongs() { [[ "$1" == "$2" || "$1" == "$2".* ]]; }

when() { date -r "$1" '+%a %-d %b %H:%M'; }

trim() { local value="$1"; value="${value##[[:space:]]#}"; print -r -- "${value%%[[:space:]]#}"; }

[[ -r "$dir/devices" ]] || { log "No device list at $dir/devices."; exit 1; }
[[ -r "$dir/apps" ]] || { log "No app list at $dir/apps."; exit 1; }

typeset -A device_names
while read -r udid name; do
  [[ -z "$udid" || "$udid" == \#* ]] && continue
  device_names[$udid]="${name:-$udid}"
done < "$dir/devices"

now=$(date +%s)
typeset -a done_notes failed_notes

# One app: its installs that are due get a build with a fresh enough profile.
renew_app() {
  local name="$1" bundle_id="$2" remote="$3" branch="$4" folder="$5" scheme="$6" on="$7"
  local state_dir="$dir/state/$bundle_id" clone="$dir/repos/$bundle_id" derived="$dir/builds/$bundle_id"
  local app="$derived/Build/Products/Debug-iphoneos/$scheme.app" old="$dir/old-profiles"
  local udid expiry device app_expiry=0 build_log build_plist profile app_id project listed rc=0
  local -a udids due due_names
  for udid in ${(s:,:)on}; do udids+=("$(trim "$udid")"); done
  mkdir -p "$state_dir"

  for udid in $udids; do
    device="${device_names[$udid]:-$udid}"
    expiry="$(cat "$state_dir/$udid.expiry" 2>/dev/null || true)"
    if [[ "$expiry" != <-> ]]; then
      (( show_status )) && print "$name on $device: no install recorded"
      due+=("$udid")
    else
      (( show_status )) && print "$name on $device: runs out $(when $expiry), $(( (expiry - now) / day )) full days left"
      (( force || expiry - now <= left_days * day )) && due+=("$udid")
    fi
  done
  (( show_status )) && return 0
  if (( ! ${#due} )); then
    log "$name: nothing due."
    return 0
  fi
  for udid in $due; do due_names+=("${device_names[$udid]:-$udid}"); done
  log "$name: due on ${(j:, :)due_names}$( (( dry_run )) && print ' (dry run)')"

  [[ -f "$app/embedded.mobileprovision" ]] && app_expiry="$(profile_expiry "$app/embedded.mobileprovision" || print 0)"
  # The last build is used again only while the branch has not moved since: an
  # install must never put an older version of the app back on a device.
  local built_commit head_commit moved=0
  built_commit="$(cat "$derived.commit" 2>/dev/null || true)"
  head_commit="$(git ls-remote "$remote" "refs/heads/$branch" 2>>"$log_file" | cut -f1)"
  if [[ -n "$head_commit" && "$head_commit" != "$built_commit" ]]; then
    moved=1
    log "$name: $branch has moved since the last build, so it is built again."
  fi
  if (( dry_run || moved || app_expiry - now < fresh_for )); then
    if [[ ! -d "$clone/.git" ]]; then
      log "$name: cloning $remote."
      mkdir -p "$dir/repos"
      if [[ "$folder" == "." ]]; then
        git clone -q --depth 1 --branch "$branch" "$remote" "$clone" >>"$log_file" 2>&1
      else
        git clone -q --depth 1 --filter=blob:none --sparse --branch "$branch" "$remote" "$clone" >>"$log_file" 2>&1 \
          && git -C "$clone" sparse-checkout set "$folder" >>"$log_file" 2>&1
      fi
      if [[ ! -d "$clone/.git" ]]; then
        log "$name: could not clone the repository."
        failed_notes+=("$name: could not download its source")
        return 1
      fi
    fi
    if git -C "$clone" fetch -q --depth 1 origin "$branch" >>"$log_file" 2>&1; then
      git -C "$clone" checkout -q -f FETCH_HEAD >>"$log_file" 2>&1
    else
      log "$name: could not fetch; building what was fetched last time."
    fi
    project="$clone/$folder"
    [[ -d "$dir/overlay/$bundle_id" ]] && cp -R "$dir/overlay/$bundle_id/." "$project/"
    log "$name: building $(git -C "$clone" rev-parse --short HEAD 2>/dev/null) from $branch."

    # With the profiles Xcode keeps for the app moved away, it has to ask for new 7-day ones.
    if (( ! dry_run )); then
      mkdir -p "$old"
      find "$old" -name '*.mobileprovision' -mtime +30 -delete 2>/dev/null
      for profile in "$profiles_dir"/*.mobileprovision; do
        app_id="$(profile_app "$profile")" || continue
        belongs "$app_id" "$bundle_id" || continue
        mv -f "$profile" "$old/" && log "$name: moved away the profile for $app_id."
      done
    fi

    if ! ( cd "$project" && xcodegen generate >>"$log_file" 2>&1 ); then
      log "$name: xcodegen failed."
      failed_notes+=("$name: could not prepare the build")
      return 1
    fi
    mkdir -p "$dir/builds"
    build_log="$dir/builds/$bundle_id.log"
    if ! ( cd "$project" && xcodebuild -project *.xcodeproj -scheme "$scheme" -configuration Debug \
          -destination 'generic/platform=iOS' -derivedDataPath "$derived" -allowProvisioningUpdates build ) >"$build_log" 2>&1; then
      log "$name: the build failed: $(grep -m 3 -E 'error:' "$build_log" | tr '\n' ' ')"
      # Put the old profiles back: they are still better than none.
      if (( ! dry_run )); then
        for profile in "$old"/*.mobileprovision; do
          app_id="$(profile_app "$profile")" || continue
          belongs "$app_id" "$bundle_id" && cp -n "$profile" "$profiles_dir/" 2>/dev/null
        done
      fi
      failed_notes+=("$name: the build failed")
      return 1
    fi
    git -C "$clone" rev-parse HEAD > "$derived.commit" 2>/dev/null || rm -f "$derived.commit"
    app_expiry="$(profile_expiry "$app/embedded.mobileprovision" || print 0)"
    log "$name: built. Its profile runs out $(when $app_expiry)."
    (( app_expiry - now < fresh_for )) && log "$name: warning: Xcode reused an older profile, so this build is not good for a full 7 days."
  else
    log "$name: using the build from last time (its profile runs out $(when $app_expiry))."
  fi

  build_plist="$(security cms -D -i "$app/embedded.mobileprovision" 2>/dev/null || true)"
  if (( dry_run )); then
    for udid in $due; do
      listed="not listed by this Mac"
      xcrun devicectl list devices 2>/dev/null | grep -F "$udid" | grep -qE 'available|connected' && listed="reachable"
      [[ "$build_plist" == *"$udid"* ]] || listed+=", and not in the build's profile"
      log "$name: dry run: ${device_names[$udid]:-$udid} is $listed; nothing installed."
    done
    return 0
  fi

  for udid in $due; do
    device="${device_names[$udid]:-$udid}"
    if [[ "$build_plist" != *"$udid"* ]]; then
      log "$name: $device is not in the build's profile: install it once by hand with the device as the build's destination."
      failed_notes+=("$name on $device: needs one install by hand")
      rc=1
      continue
    fi
    if xcrun devicectl device install app --device "$udid" --timeout 180 "$app" >>"$log_file" 2>&1; then
      print -r -- "$app_expiry" > "$state_dir/$udid.expiry"
      log "$name: installed on $device; good until $(when $app_expiry)."
      done_notes+=("$name on $device")
    else
      log "$name: could not install on $device (not reachable, or locked since it was switched on)."
      failed_notes+=("$name on $device: could not reach it")
      rc=1
    fi
  done
  return $rc
}

# One run at a time (not needed to read the dates).
if (( ! show_status )); then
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
fi

seen=0 failed=0
# On descriptor 3: the commands a build runs must not read the list.
while IFS='|' read -r -u 3 name bundle_id remote branch folder scheme on; do
  name="$(trim "$name")"
  [[ -z "$name" || "$name" == \#* ]] && continue
  bundle_id="$(trim "$bundle_id")"
  [[ -n "$only_app" && "$only_app" != "$bundle_id" ]] && continue
  seen=1
  if [[ -z "$(trim "${on:-}")" ]]; then
    log "$name: its line in $dir/apps is incomplete."
    failed=1
    continue
  fi
  renew_app "$name" "$bundle_id" "$(trim "$remote")" "$(trim "$branch")" "$(trim "$folder")" "$(trim "$scheme")" "$(trim "$on")" || failed=1
done 3< "$dir/apps"
(( seen )) || { log "No app to look at${only_app:+ (none with the bundle id $only_app)}."; exit 1; }

(( ${#done_notes} )) && notify "Reinstalled: ${(j:, :)done_notes}."
(( ${#failed_notes} )) && notify "Not reinstalled: ${(j:; :)failed_notes}. Unlock the device on the home Wi-Fi, or plug it into this Mac; the next try is tomorrow."
exit $failed
