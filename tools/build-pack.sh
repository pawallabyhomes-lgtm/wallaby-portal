#!/bin/bash
# Build one install script for a change:
#   bash tools/build-pack.sh <NAME> <base commit> <head commit>
# base = the portal as it is live now; head = the portal with the change.
# Output: out/<NAME>-go.sh and its sha256. Give that sha256 in HANDOFF.md.
# Web checks: the three standard pages, plus changes/<NAME>/checks.tsv if it exists
# (one check a line: path <TAB> allowed codes, comma separated <TAB> optional text the page must show).
set -e
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(dirname "$HERE"); cd "$REPO"
NAME=${1:?name}; BASE=$(git rev-parse --short "${2:?base commit}"); HEAD=$(git rev-parse --short "${3:?head commit}")
echo "$NAME" | grep -qE '^[A-Za-z0-9][A-Za-z0-9._-]*$' || { echo "bad name"; exit 1; }
W=$(mktemp -d /tmp/build-pack.XXXXXX); mkdir -p "$W/files"; : > "$W/MANIFEST.tsv"
git diff --no-renames --name-status "$BASE" "$HEAD" -- portal/ > "$W/diff.txt"
while IFS=$'\t' read -r st path; do
  rel=${path#portal/}; b="-"; a="-"
  case "$st" in M|D) b=$(git show "$BASE:$path" | sha256sum | cut -d' ' -f1);; esac
  case "$st" in A|M) a=$(git show "$HEAD:$path" | sha256sum | cut -d' ' -f1); mkdir -p "$W/files/$(dirname "$rel")"; git show "$HEAD:$path" > "$W/files/$rel";; esac
  printf '%s\t%s\t%s\t%s\n' "$st" "$rel" "$b" "$a" >> "$W/MANIFEST.tsv"
done < "$W/diff.txt"
[ -s "$W/MANIFEST.tsv" ] || { echo "no portal files differ between $BASE and $HEAD"; exit 1; }
printf 'admin.php\t200,302,303\t\ntoday.php\t200,302,303\t\nmessages.php\t200,302,303\t\n' > "$W/CHECKS.tsv"
if [ -f "changes/$NAME/checks.tsv" ]; then cat "changes/$NAME/checks.tsv" >> "$W/CHECKS.tsv"; fi
mkdir -p out; O="out/$NAME-go.sh"
sed -e "s/@NAME@/$NAME/g" -e "s/@BASE@/$BASE/g" -e "s/@HEAD@/$HEAD/g" tools/portal-go.head.sh > "$O"
tar -cz -C "$W" MANIFEST.tsv CHECKS.tsv files | base64 >> "$O"
echo "$O  files: $(wc -l < "$W/MANIFEST.tsv")  sha256: $(sha256sum "$O" | cut -d' ' -f1)"
