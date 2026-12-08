#!/bin/bash
# @NAME@: one change to the Wallaby portal, made from the master copy (commits @BASE@ to @HEAD@).
# This is the standard install script (portal-go). Every change uses the same script; only the files differ.
#
#   Check only:  PORTAL_DRY=1 PORTAL_DIR=/var/www/portal bash @NAME@-go.sh
#   Install:     PORTAL_DIR=/var/www/portal bash @NAME@-go.sh
#
# What it does: checks that every file it will touch is exactly as the master copy expects (sha256); backs them
# up in wallaby-secure; puts the new files in; checks them (sha256, php -l, web checks); and puts everything
# back by itself if any step fails or the run is cut off. It never touches data/ or config.php.
# Settings (all optional): PORTAL_URL (default https://portal.wallabyhomes.com; empty = no web checks),
# PORTAL_SECURE (default /var/wallaby-secure), PORTAL_RELOAD=0 (do not reload php-fpm).
NAME="@NAME@"; BASEC="@BASE@"; HEADC="@HEAD@"
set -u; umask 077
say(){ printf '%s\n' "$*"; }
DRY="${PORTAL_DRY:-0}"; URL="${PORTAL_URL-https://portal.wallabyhomes.com}"; URL="${URL%/}"
T=""; B=""; STARTED=0; DONE=0; MADE_DIRS=""
cleanup(){ case "$T" in /tmp/portal-go.*) rm -rf "${T:?}";; esac; }
trap cleanup EXIT
sha(){ if [ -f "$1" ]; then sha256sum "$1" | cut -d' ' -f1; else echo "-"; fi; }
stop(){ say ""; say ">>> $NAME: STOPPED. $* Nothing was written to the portal."; exit 2; }

P="${PORTAL_DIR:-}"; P="${P%/}"
{ [ -n "$P" ] && [ -f "$P/lib.php" ] && [ -f "$P/admin.php" ]; } || stop "Run it again with PORTAL_DIR=/path/to/portal in front (no lib.php and admin.php found)."
P=$(readlink -f "$P") || stop "Could not resolve the portal folder."
[ -n "$P" ] && [ "$P" != "/" ] || stop "The portal folder is not valid."
PHP=$(command -v php) || stop "php was not found."
for tool in sha256sum base64 tar curl; do command -v $tool >/dev/null 2>&1 || stop "$tool was not found."; done
T=$(mktemp -d /tmp/portal-go.XXXXXX) || stop "Could not make a work folder in /tmp."
sed '1,/^__PAYLOAD__$/d' "$0" | base64 -d 2>/dev/null | tar -xz -C "$T" 2>/dev/null || stop "This script is damaged (its files could not be unpacked). Copy it again and compare its sha256."
[ -f "$T/MANIFEST.tsv" ] || stop "This script is damaged (no file list)."

# ---- 1. check: is every file exactly as the master copy expects?
say "$NAME (master copy $BASEC to $HEADC)"; say "Portal: $P"; say ""
n=0; nin=0; nok=0; bad=0
while IFS=$'\t' read -r act rel before after; do
  [ -n "$act" ] || continue; n=$((n+1))
  case "$rel" in ""|/*|*..*|data/*|config.php|*/config.php) say "  BAD  $rel: a change may never touch this path"; bad=$((bad+1)); continue;; esac
  live=$(sha "$P/$rel")
  case "$act" in
    A) if [ "$live" = "-" ] && [ ! -e "$P/$rel" ]; then nok=$((nok+1)); say "  OK   new file      $rel"
       elif [ "$live" = "$after" ]; then nin=$((nin+1)); say "  in   already there $rel"
       else bad=$((bad+1)); say "  BAD  $rel: a different file with this name is already there"; fi;;
    M) if [ "$live" = "$before" ]; then nok=$((nok+1)); say "  OK   will change   $rel"
       elif [ "$live" = "$after" ]; then nin=$((nin+1)); say "  in   already new   $rel"
       elif [ "$live" = "-" ]; then bad=$((bad+1)); say "  BAD  $rel: not on the portal"
       else bad=$((bad+1)); say "  BAD  $rel: it is not the file the master copy expects (changed on the server?)"; fi;;
    D) if [ "$live" = "$before" ]; then nok=$((nok+1)); say "  OK   will remove   $rel"
       elif [ "$live" = "-" ]; then nin=$((nin+1)); say "  in   already gone  $rel"
       else bad=$((bad+1)); say "  BAD  $rel: it is not the file the master copy expects"; fi;;
    *) bad=$((bad+1)); say "  BAD  unknown line in the file list";;
  esac
done < "$T/MANIFEST.tsv"
while IFS=$'\t' read -r act rel before after; do
  case "$act:$rel" in A:*.php|M:*.php) "$PHP" -l "$T/files/$rel" >/dev/null 2>&1 || { bad=$((bad+1)); say "  BAD  $rel: the new file has a PHP syntax error (php -l)"; };; esac
done < "$T/MANIFEST.tsv"
say ""
[ "$n" -gt 0 ] || stop "The file list is empty."
if [ "$bad" -eq 0 ] && [ "$nin" -eq "$n" ]; then say ">>> $NAME: ALREADY INSTALLED. All $n files are in. Nothing was written."; exit 0; fi
if [ "$bad" -eq 0 ] && [ "$nin" -gt 0 ]; then bad=1; say "  BAD  $nin of $n files are already new and $nok are not: the portal is half way. Ask Claude before doing anything."; fi
[ "$bad" -eq 0 ] || { say ">>> $NAME: STOPPED. $bad problem(s), see the BAD lines. Nothing was written to the portal."; exit 2; }
if [ "$DRY" = 1 ]; then say ">>> $NAME: CHECK ONLY. $n files would change. 0 problems. Nothing was written."; exit 0; fi

# ---- 2. backup, outside the portal folder
S="${PORTAL_SECURE:-/var/wallaby-secure}"; S=$(readlink -f "$S" 2>/dev/null) || stop "Could not resolve the wallaby-secure folder."
[ -n "$S" ] && [ -d "$S" ] || stop "The wallaby-secure folder was not found ($S)."
case "$S/" in "$P"/*) stop "wallaby-secure is inside the portal folder. That is never allowed.";; esac
B="$S/backup-$NAME-$(date +%Y%m%d-%H%M%S)"
if [ -e "$B" ]; then B="$B-$$"; fi
[ ! -e "$B" ] || stop "The backup folder $B is already there. Wait one second and run it again."
mkdir -p "$B/BEFORE" || stop "Could not make the backup folder $B."
cp "$T/MANIFEST.tsv" "$B/MANIFEST.tsv" || stop "Could not write to the backup folder."
while IFS=$'\t' read -r act rel before after; do
  case "$act" in M|D) { mkdir -p "$B/BEFORE/$(dirname "$rel")" && cp -p "$P/$rel" "$B/BEFORE/$rel"; } || stop "Could not back up $rel."
    [ "$(sha "$B/BEFORE/$rel")" = "$before" ] || stop "The backup of $rel does not match.";; esac
done < "$T/MANIFEST.tsv"
# The backed-up files keep their own owner, mode and date (cp -p), so a put-back is exact. Only the folder is locked.
chown --reference="$S" "$B" 2>/dev/null; chmod 700 "$B" 2>/dev/null

fpm=""; if [ "${PORTAL_RELOAD:-1}" != 0 ] && command -v systemctl >/dev/null 2>&1; then fpm=$(systemctl list-units --type=service --no-legend 2>/dev/null | awk '{print $1}' | grep -E '^php.*fpm' | head -1); fi
reload(){ [ -n "$fpm" ] && systemctl reload "$fpm" 2>/dev/null; return 0; }

restore(){
  trap '' INT TERM HUP PIPE
  local okr=1 act rel before after d
  while IFS=$'\t' read -r act rel before after; do
    [ -n "$rel" ] || continue
    case "$act" in
      M|D) cp -p "$B/BEFORE/$rel" "$P/$rel" 2>/dev/null; [ "$(sha "$P/$rel")" = "$before" ] || okr=0;;
      A) rm -f "${P:?}/${rel:?}"; [ ! -e "$P/$rel" ] || okr=0;;
    esac
  done < "$B/MANIFEST.tsv"
  for d in $MADE_DIRS; do rmdir "${P:?}/${d:?}" 2>/dev/null; done
  reload
  if [ "$okr" = 1 ]; then say ">>> $NAME: NOT INSTALLED. $1 Every file was put back and checked (sha256). Backup kept: $B"
  else say ">>> $NAME: NOT INSTALLED, AND THE PUT-BACK IS NOT COMPLETE. $1 Copy the files in $B/BEFORE back over $P by hand (cp -p), then reload php-fpm. Tell Claude."; fi
}
cut_off(){ if [ "$STARTED" = 1 ] && [ "$DONE" = 0 ]; then restore "The run was cut off."; fi; exit "$1"; }
trap 'cut_off 130' INT; trap 'cut_off 143' TERM; trap 'cut_off 129' HUP

# ---- 3. install
STARTED=1; k=0; fail=""
while IFS=$'\t' read -r act rel before after; do
  [ -n "$rel" ] || continue
  k=$((k+1))
  case "$act" in
    A|M) d=$(dirname "$rel")
         if [ ! -d "$P/$d" ]; then mkdir -p "$P/$d" || { fail="Could not make the folder $d."; break; }
           MADE_DIRS="$d $MADE_DIRS"; chown --reference="$P/lib.php" "$P/$d" 2>/dev/null; chmod 755 "$P/$d"; fi
         cp --no-preserve=all "$T/files/$rel" "$P/$rel" || { fail="Could not write $rel."; break; }
         if [ "$act" = A ]; then chown --reference="$P/lib.php" "$P/$rel" 2>/dev/null; chmod 644 "$P/$rel"; fi;;
    D)   rm -f "${P:?}/${rel:?}" || { fail="Could not remove $rel."; break; };;
  esac
  if [ "${PORTAL_GO_TEST_FAIL_AFTER:-0}" = "$k" ]; then fail="(test) a forced failure after file $k."; break; fi
  if [ "${PORTAL_GO_TEST_KILL_AFTER:-0}" = "$k" ]; then kill -TERM $$; sleep 1; fi
done < "$T/MANIFEST.tsv"
if [ -z "$fail" ]; then
  while IFS=$'\t' read -r act rel before after; do
    [ -n "$rel" ] || continue
    case "$act" in
      A|M) [ "$(sha "$P/$rel")" = "$after" ] || { fail="$rel is not right after the copy."; break; }
           case "$rel" in *.php) "$PHP" -l "$P/$rel" >/dev/null 2>&1 || { fail="$rel fails php -l on the portal."; break; };; esac;;
      D)   [ ! -e "$P/$rel" ] || { fail="$rel is still there."; break; };;
    esac
  done < "$T/MANIFEST.tsv"
fi
if [ -n "$fail" ]; then restore "$fail"; exit 1; fi
reload

# ---- 4. web checks (signed out)
webchecks(){
  local okw=1 path codes needle code u
  while IFS=$'\t' read -r path codes needle; do
    [ -n "$path" ] || continue
    case "$path" in *\?*) u="$URL/$path&pgo=$(date +%s)";; *) u="$URL/$path?pgo=$(date +%s)";; esac
    code=$(curl -s --max-time 20 -o "$T/body" -w '%{http_code}' "$u")
    case ",$codes," in *",$code,"*) ;; *) okw=0; say "  $path answered $code (wanted $codes)";; esac
    if grep -qE 'Parse error|Fatal error|Uncaught ' "$T/body" 2>/dev/null; then okw=0; say "  $path shows a PHP error"; fi
    if [ -n "${needle:-}" ] && ! grep -qF -- "$needle" "$T/body"; then okw=0; say "  $path does not show: $needle"; fi
  done < "$T/CHECKS.tsv"
  if [ "${PORTAL_GO_TEST_FAIL:-}" = webcheck ]; then okw=0; say "  (test) a forced web-check failure"; fi
  [ "$okw" = 1 ]
}
if [ -n "$URL" ]; then
  say "Web checks on $URL ..."
  if ! webchecks; then
    say "Trying once more after a short wait ..."; reload; sleep 3
    if ! webchecks; then restore "A web check failed."; exit 1; fi
  fi
else say "Web checks skipped (PORTAL_URL is empty)."; fi

DONE=1
echo "$NAME installed $(date -u +%Y-%m-%dT%H:%M:%SZ) master $BASEC to $HEADC" > "$B/INSTALLED.txt"
say ">>> $NAME: INSTALLED OK. $n files. Backup: $B"
exit 0
__PAYLOAD__
