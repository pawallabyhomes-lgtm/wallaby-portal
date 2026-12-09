#!/bin/bash
# @NAME@: one change to the Wallaby portal, made from the master copy (commits @BASE@ to @HEAD@).
# This is the standard install script (portal-go). Every change uses the same script; only the files differ.
#
#   Check only:  PORTAL_DRY=1 PORTAL_DIR=/var/www/portal bash @NAME@-go.sh
#   Install:     PORTAL_DIR=/var/www/portal bash @NAME@-go.sh
#
# What it does: checks that every file it will touch is exactly as the master copy expects (sha256); backs them
# up in wallaby-secure; puts the new files in; checks them (sha256, php -l, web checks); and puts everything
# back by itself if any step fails or the run is cut off. Before writing, it also checks that the live portal
# passes the standard web checks as it is now. It never touches data/ or a settings (config) file.
# Run it with bash, as root, one run at a time.
# Settings (all optional): PORTAL_URL (default https://portal.wallabyhomes.com; empty = no web checks),
# PORTAL_SECURE (default /var/wallaby-secure), PORTAL_RELOAD=0 (do not reload php-fpm).
# PORTAL_DRY: empty or 0 means install. ANY other value means check only.
# Exit codes: 0 done, already installed, or check-only clean. 1 not installed, everything put back.
#             2 refused or stopped before any change. 3 not installed AND the put-back is not complete.
NAME="@NAME@"; BASEC="@BASE@"; HEADC="@HEAD@"
[ -n "${BASH_VERSION:-}" ] || { echo ">>> $NAME: STOPPED. Run it with bash, not sh. Nothing was written to the portal."; exit 2; }
set -u; umask 077
trap '' PIPE
say(){ printf '%s\n' "$*" 2>/dev/null || true; }
case "$(printf '%s' "${PORTAL_DRY:-0}" | tr -d '[:space:]')" in ""|0) DRY=0;; *) DRY=1;; esac
URL="${PORTAL_URL-https://portal.wallabyhomes.com}"; URL="${URL%/}"
T=""; B=""; STARTED=0; DONE=0; LOCKDIR=""
cleanup(){ case "$T" in /tmp/portal-go.*) rm -rf "${T:?}";; esac; case "$LOCKDIR" in */portal-go.lock.d) rmdir "${LOCKDIR:?}" 2>/dev/null;; esac; }
trap cleanup EXIT
sha(){ if [ -f "$1" ] && [ ! -L "$1" ]; then sha256sum "$1" | cut -d' ' -f1; else echo "-"; fi; }
stop(){ say ""; say ">>> $NAME: STOPPED. $* Nothing was written to the portal."; exit 2; }
early_cut(){ say ""; say ">>> $NAME: STOPPED. The run was cut off before any portal file was changed. Nothing was written to the portal."; exit 2; }
trap early_cut INT TERM HUP

P="${PORTAL_DIR:-}"; P="${P%/}"
{ [ -n "$P" ] && [ -f "$P/lib.php" ] && [ -f "$P/admin.php" ]; } || stop "Run it again with PORTAL_DIR=/path/to/portal in front (no lib.php and admin.php found)."
P=$(readlink -f "$P") || stop "Could not resolve the portal folder."
{ [ -n "$P" ] && [ "$P" != "/" ]; } || stop "The portal folder is not valid."
PHP=$(command -v php) || stop "php was not found."
for tool in sha256sum base64 tar curl readlink; do command -v $tool >/dev/null 2>&1 || stop "$tool was not found."; done
T=$(mktemp -d /tmp/portal-go.XXXXXX) || stop "Could not make a work folder in /tmp."
sed '1,/^__PAYLOAD__$/d' "$0" | base64 -d 2>/dev/null | tar -xz -C "$T" 2>/dev/null || stop "This script is damaged (its files could not be unpacked). Copy it again and compare its sha256."
{ [ -s "$T/MANIFEST.tsv" ] && [ -f "$T/CHECKS.tsv" ]; } || stop "This script is damaged (no file list)."
: > "$T/made-dirs"; : > "$T/written"

# Web checks (signed out). Run on the portal as it is before the change (standard checks only), and after it.
webchecks(){   # webchecks <list file> [post]
  local okw=1 path codes needle code u IFS=$' \t\n'
  while IFS=$'\t' read -r path codes needle || [ -n "${path:-}" ]; do
    [ -n "${path:-}" ] || continue
    case "$path" in *\?*) u="$URL/$path&pgo=$(date +%s)";; *) u="$URL/$path?pgo=$(date +%s)";; esac
    : > "$T/body"
    code=$(curl -s --max-time 20 -o "$T/body" -w '%{http_code}' "$u" 9>&- 2>/dev/null); code=${code:-000}
    if [ "$code" = 000 ]; then okw=0; say "  $path: the portal could not be reached at $URL"; continue; fi
    case ",$codes," in *",$code,"*) ;; *) okw=0; say "  $path answered $code (wanted $codes)";; esac
    if grep -qE 'Parse error|Fatal error|Uncaught ' "$T/body" 2>/dev/null; then okw=0; say "  $path shows a PHP error"; fi
    if [ -n "${needle:-}" ] && ! grep -qF -- "$needle" "$T/body"; then okw=0; say "  $path does not show: $needle"; fi
  done < "$1"
  if [ "${2:-}" = post ] && [ "${PORTAL_GO_TEST_FAIL:-}" = webcheck ]; then okw=0; say "  (test) a forced web-check failure"; fi
  [ "$okw" = 1 ]
}

# One run at a time (install only; a check-only run takes no lock and writes nothing).
# The lock lives in /run, which only root can write, so no other user can block it or point it somewhere else.
if [ "$DRY" = 0 ]; then
  LOCKF="${PORTAL_LOCK:-/run/portal-go.lock}"
  if command -v flock >/dev/null 2>&1; then exec 9>>"$LOCKF" || stop "Could not open the lock file $LOCKF (run it as root)."; flock -n 9 || stop "Another install is running right now. Wait for it to end."
  else mkdir "$LOCKF.d" 2>/dev/null || stop "Another install is running right now (or $LOCKF.d was left by a killed run: remove it if no install is running)."; LOCKDIR="$LOCKF.d"; fi
  [ -z "${PORTAL_GO_TEST_HOLD:-}" ] || sleep "$PORTAL_GO_TEST_HOLD"
fi

# Why a path may not be touched. Prints the reason, or nothing when the path is fine.
whybad(){
  local rel="$1" low seg pre part
  case "$rel" in ""|/*|*//*|*/) echo "not a plain path inside the portal"; return;; esac
  case "$rel" in *[!A-Za-z0-9._/-]*) echo "the name has a character that is not allowed"; return;; esac
  low=$(printf '%s' "$rel" | tr 'A-Z' 'a-z')
  local IFS=/
  for seg in $rel; do case "$seg" in .|..|"") echo "not a plain path inside the portal"; return;; esac; done
  case "$low" in data|data/*) echo "data/ is never touched by a change"; return;; esac
  case "${low##*/}" in *config*) echo "a settings (config) file is never touched by a change"; return;; esac
  pre=""
  for part in $rel; do
    pre="${pre:+$pre/}$part"
    if [ -L "$P/$pre" ]; then echo "$pre is a link on the portal; links are never followed"; return; fi
  done
}
secure_problem(){   # prints why wallaby-secure cannot be used, or nothing
  local s="${PORTAL_SECURE:-/var/wallaby-secure}"
  s=$(readlink -f "$s" 2>/dev/null) || { echo "the wallaby-secure folder could not be resolved"; return; }
  { [ -n "$s" ] && [ -d "$s" ]; } || { echo "the wallaby-secure folder was not found (${PORTAL_SECURE:-/var/wallaby-secure})"; return; }
  case "$s/" in "$P"/*) echo "wallaby-secure is inside the portal folder, which is never allowed"; return;; esac
  [ -w "$s" ] || { echo "the wallaby-secure folder cannot be written to"; return; }
}

# ---- 1. check: is every file exactly as the master copy expects?
say "$NAME (master copy $BASEC to $HEADC)"; say "Portal: $P"
if [ "$DRY" = 1 ]; then say "Mode: CHECK ONLY"; else say "Mode: INSTALL"; fi
say ""
n=0; nin=0; nok=0; bad=0
while IFS=$'\t' read -r act rel before after || [ -n "${act:-}" ]; do
  [ -n "${act:-}" ] || continue; n=$((n+1))
  why=$(whybad "${rel:-}")
  if [ -n "$why" ]; then say "  BAD  ${rel:-?}: $why"; bad=$((bad+1)); continue; fi
  live=$(sha "$P/$rel")
  case "$act" in
    A) if [ ! -e "$P/$rel" ] && [ ! -L "$P/$rel" ]; then nok=$((nok+1)); say "  OK   new file      $rel"
       elif [ "$live" = "$after" ]; then nin=$((nin+1)); say "  in   already there $rel"
       else bad=$((bad+1)); say "  BAD  $rel: something else with this name is already there"; fi;;
    M) if [ "$live" = "$before" ]; then nok=$((nok+1)); say "  OK   will change   $rel"
       elif [ "$live" = "$after" ]; then nin=$((nin+1)); say "  in   already new   $rel"
       elif [ ! -e "$P/$rel" ]; then bad=$((bad+1)); say "  BAD  $rel: not on the portal"
       else bad=$((bad+1)); say "  BAD  $rel: it is not the file the master copy expects (changed on the server?)"; fi;;
    D) if [ "$live" = "$before" ]; then nok=$((nok+1)); say "  OK   will remove   $rel"
       elif [ ! -e "$P/$rel" ] && [ ! -L "$P/$rel" ]; then nin=$((nin+1)); say "  in   already gone  $rel"
       else bad=$((bad+1)); say "  BAD  $rel: it is not the file the master copy expects"; fi;;
    *) bad=$((bad+1)); say "  BAD  unknown line in the file list";;
  esac
done < "$T/MANIFEST.tsv"
while IFS=$'\t' read -r act rel before after || [ -n "${act:-}" ]; do
  case "${act:-}:${rel:-}" in A:*.php|M:*.php)
    if [ ! -f "$T/files/$rel" ]; then bad=$((bad+1)); say "  BAD  $rel: its new file is missing from this script"
    elif ! "$PHP" -l "$T/files/$rel" >/dev/null 2>&1; then bad=$((bad+1)); say "  BAD  $rel: the new file has a PHP syntax error (php -l)"; fi;;
  A:*|M:*) [ -f "$T/files/$rel" ] || { bad=$((bad+1)); say "  BAD  $rel: its new file is missing from this script"; };;
  esac
done < "$T/MANIFEST.tsv"
sp=$(secure_problem)
if [ -n "$sp" ]; then bad=$((bad+1)); say "  BAD  backup folder: $sp"; fi
S=$(readlink -f "${PORTAL_SECURE:-/var/wallaby-secure}" 2>/dev/null || true)
fpms=""
if [ "${PORTAL_RELOAD:-1}" != 0 ] && command -v systemctl >/dev/null 2>&1; then
  fpms=$(systemctl list-units --type=service --state=active --no-legend 2>/dev/null | awk '{print $1}' | grep -E '^php[0-9.]*-fpm\.service$' | tr '\n' ' ')
fi
say ""
[ "$n" -gt 0 ] || stop "The file list is empty."
if [ "$bad" -eq 0 ] && [ "$nin" -eq "$n" ]; then say ">>> $NAME: ALREADY INSTALLED. All $n files are in. Nothing was written."; exit 0; fi
if [ "$bad" -eq 0 ] && [ "$nin" -gt 0 ]; then bad=1; say "  BAD  $nin of $n files are already new and $nok are not: the portal is half way. Ask Claude before doing anything."; fi
if [ "$bad" -eq 0 ] && [ -n "$URL" ] && [ -s "$T/STDCHECKS.tsv" ]; then
  say "Web checks on the portal as it is now, before the change ($URL) ..."
  if webchecks "$T/STDCHECKS.tsv"; then say "  all answered as expected"
  else bad=$((bad+1)); say "  BAD  the portal does not pass the standard web checks even before the change, so they could not tell a good install from a bad one. Ask Claude."; fi
  say ""
fi
[ "$bad" -eq 0 ] || { say ">>> $NAME: STOPPED. $bad problem(s), see the BAD lines. Nothing was written to the portal."; exit 2; }
if [ "$DRY" = 1 ]; then
  if [ "${PORTAL_RELOAD:-1}" = 0 ]; then say "php-fpm: would not be reloaded (PORTAL_RELOAD=0)."
  elif [ -n "$fpms" ]; then say "php-fpm: would reload $fpms"; else say "php-fpm: no running php-fpm service was found, so none would be reloaded."; fi
  if [ -n "$URL" ]; then say "Web checks: would run on $URL"; else say "Web checks: would be skipped (PORTAL_URL is empty)."; fi
  say ">>> $NAME: CHECK ONLY. $n files would change. 0 problems. Nothing was written."; exit 0
fi

# ---- 2. backup, outside the portal folder
[ "${PORTAL_GO_TEST_KILL_EARLY:-0}" != 1 ] || { kill -s TERM $$; sleep 1; }
{ [ -n "$S" ] && [ -d "$S" ]; } || stop "The wallaby-secure folder was not found."
B="$S/backup-$NAME-$(date +%Y%m%d-%H%M%S)"
if [ -e "$B" ]; then B="$B-$$"; fi
[ ! -e "$B" ] || stop "The backup folder $B is already there. Wait one second and run it again."
mkdir -p "$B/BEFORE" || stop "Could not make the backup folder $B."
cp "$T/MANIFEST.tsv" "$B/MANIFEST.tsv" || stop "Could not write to the backup folder."
while IFS=$'\t' read -r act rel before after || [ -n "${act:-}" ]; do
  case "${act:-}" in M|D) { mkdir -p "$B/BEFORE/$(dirname "$rel")" && cp -p "$P/$rel" "$B/BEFORE/$rel"; } || stop "Could not back up $rel."
    [ "$(sha "$B/BEFORE/$rel")" = "$before" ] || stop "The backup of $rel does not match.";; esac
done < "$T/MANIFEST.tsv"
# The backed-up files keep their own owner, mode and date (cp -p), so a put-back is exact. Only the folder is locked.
chown --reference="$S" "$B" 2>/dev/null; chmod 700 "$B" 2>/dev/null

reload(){
  local u IFS=$' \t\n'
  [ "${PORTAL_RELOAD:-1}" != 0 ] || return 0
  if [ -z "$fpms" ]; then say "  Note: no running php-fpm service was found, so none was reloaded."; return 0; fi
  for u in $fpms; do systemctl reload "$u" 2>/dev/null || say "  WARNING: could not reload $u. Reload it by hand: systemctl reload $u"; done
  return 0
}

RESTORED=0
restore(){
  trap '' INT TERM HUP PIPE
  local okr=1 act rel before after d IFS=$' \t\n'
  [ "${PORTAL_GO_TEST_BREAK_BACKUP:-0}" != 1 ] || mv "$B/MANIFEST.tsv" "$B/MANIFEST.gone" 2>/dev/null
  if [ ! -r "$B/MANIFEST.tsv" ]; then okr=0
  else
    while IFS=$'\t' read -r act rel before after || [ -n "${act:-}" ]; do
      [ -n "${rel:-}" ] || continue
      grep -qxF -- "$rel" "$T/written" 2>/dev/null || continue   # never touch a file this run did not write
      case "$act" in
        M|D) if [ -L "$P/$rel" ]; then rm -f "${P:?}/${rel:?}"; fi
             cp -p "$B/BEFORE/$rel" "$P/$rel" 2>/dev/null || cp -p --remove-destination "$B/BEFORE/$rel" "$P/$rel" 2>/dev/null
             [ "$(sha "$P/$rel")" = "$before" ] || okr=0;;
        A) rm -f "${P:?}/${rel:?}"; { [ ! -e "$P/$rel" ] && [ ! -L "$P/$rel" ]; } || okr=0;;
      esac
    done < "$B/MANIFEST.tsv"
  fi
  if [ -s "$T/made-dirs" ]; then
    tac "$T/made-dirs" > "$T/made-dirs.rev"
    while IFS= read -r d; do [ -n "$d" ] || continue; rmdir "${P:?}/${d:?}" 2>/dev/null; [ ! -d "$P/$d" ] || okr=0; done < "$T/made-dirs.rev"
  fi
  reload
  RESTORED=$okr
  if [ "$okr" = 1 ]; then say ">>> $NAME: NOT INSTALLED. $1 Every file was put back and checked (sha256). Backup kept: $B"
  else say ">>> $NAME: NOT INSTALLED, AND THE PUT-BACK IS NOT COMPLETE. $1 Do this by hand: copy the files in $B/BEFORE back over $P (cp -p), remove the files this change added (the lines that start with A in $B/MANIFEST.tsv, or MANIFEST.gone), remove any new empty folder, then reload php-fpm. Tell Claude."; fi
}
finish_failed(){ restore "$1"; if [ "$RESTORED" = 1 ]; then exit 1; else exit 3; fi; }
cut_off(){ if [ "$STARTED" = 1 ] && [ "$DONE" = 0 ]; then finish_failed "The run was cut off."; fi; exit 2; }
trap cut_off INT TERM HUP

# Make the folders a new file needs, one level at a time, owned and readable like the rest of the portal.
mkparents(){
  local rel="$1" pre="" part dir; dir=$(dirname "$rel"); [ "$dir" != "." ] || return 0
  local IFS=/
  for part in $dir; do
    pre="${pre:+$pre/}$part"
    if [ -L "$P/$pre" ]; then return 1; fi
    if [ ! -d "$P/$pre" ]; then
      printf '%s\n' "$pre" >> "$T/made-dirs"      # written down first, so a cut-off can always remove it
      mkdir -m 755 "$P/$pre" || return 1
      [ "${PORTAL_GO_TEST_KILL_IN_MKDIR:-0}" != 1 ] || { kill -s TERM $$; sleep 1; }
      chown --reference="$P/lib.php" "$P/$pre" 2>/dev/null; chmod 755 "$P/$pre" || return 1
    fi
  done
}

# ---- 3. install
STARTED=1; k=0; fail=""
while IFS=$'\t' read -r act rel before after || [ -n "${act:-}" ]; do
  [ -n "${rel:-}" ] || continue
  k=$((k+1))
  if [ "${PORTAL_GO_TEST_TOUCH:-0}" = "$k" ] && [ -f "$P/$rel" ]; then echo "// hand" >> "$P/$rel"; fi
  # look again just before the write: the file must still be what the check saw
  case "$act" in
    M|D) if [ -L "$P/$rel" ] || [ "$(sha "$P/$rel")" != "$before" ]; then fail="$rel changed on the server during the run."; break; fi;;
    A)   if [ -e "$P/$rel" ] || [ -L "$P/$rel" ]; then fail="$rel appeared on the server during the run."; break; fi;;
  esac
  printf '%s\n' "$rel" >> "$T/written"
  case "$act" in
    A|M) mkparents "$rel" || { fail="Could not make the folder for $rel."; break; }
         cp --no-preserve=all "$T/files/$rel" "$P/$rel" || { fail="Could not write $rel."; break; }
         if [ "$act" = A ]; then chown --reference="$P/lib.php" "$P/$rel" 2>/dev/null; chmod 644 "$P/$rel" || { fail="Could not set the mode of $rel."; break; }; fi;;
    D)   rm -f "${P:?}/${rel:?}" || { fail="Could not remove $rel."; break; };;
  esac
  if [ "${PORTAL_GO_TEST_CORRUPT_AFTER:-0}" = "$k" ] && [ "$act" != D ]; then echo "x" >> "$P/$rel"; fi
  if [ "${PORTAL_GO_TEST_FAIL_AFTER:-0}" = "$k" ]; then fail="(test) a forced failure after file $k."; break; fi
  if [ "${PORTAL_GO_TEST_KILL_AFTER:-0}" = "$k" ]; then kill -s "${PORTAL_GO_TEST_KILL_SIG:-TERM}" $$; sleep 1; fi
done < "$T/MANIFEST.tsv"
if [ -z "$fail" ]; then
  while IFS=$'\t' read -r act rel before after || [ -n "${act:-}" ]; do
    [ -n "${rel:-}" ] || continue
    case "$act" in
      A|M) [ "$(sha "$P/$rel")" = "$after" ] || { fail="$rel is not right after the copy."; break; }
           case "$rel" in *.php) "$PHP" -l "$P/$rel" >/dev/null 2>&1 || { fail="$rel fails php -l on the portal."; break; };; esac;;
      D)   { [ ! -e "$P/$rel" ] && [ ! -L "$P/$rel" ]; } || { fail="$rel is still there."; break; };;
    esac
  done < "$T/MANIFEST.tsv"
fi
[ -z "$fail" ] || finish_failed "$fail"
reload

# ---- 4. web checks after the change (signed out). The test portal checks the signed-in pages before.
if [ -n "$URL" ]; then
  say "Web checks on $URL ..."
  if ! webchecks "$T/CHECKS.tsv" post; then
    say "Trying once more after a short wait ..."; reload; sleep 3
    webchecks "$T/CHECKS.tsv" post || finish_failed "A web check failed."
  fi
else say "Web checks skipped (PORTAL_URL is empty)."; fi

DONE=1; trap '' INT TERM HUP
echo "$NAME installed $(date -u +%Y-%m-%dT%H:%M:%SZ) master $BASEC to $HEADC" > "$B/INSTALLED.txt" 2>/dev/null
say ">>> $NAME: INSTALLED OK. $n files. Backup: $B"
exit 0
__PAYLOAD__
