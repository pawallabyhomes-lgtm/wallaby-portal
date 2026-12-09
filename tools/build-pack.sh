#!/bin/bash
# Build one install script for a change:
#   bash tools/build-pack.sh <NAME> <base commit> <head commit>
# base = the portal as it is live now; head = the portal with the change.
# Output: out/<NAME>-go.sh and its sha256. Give that sha256 in HANDOFF.md.
# Web checks: five standard ones, plus changes/<NAME>/checks.tsv if it exists
# (one check a line: path <TAB> allowed codes, comma separated <TAB> optional text the page must show;
#  lines that start with # are notes).
set -e -o pipefail
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(dirname "$HERE"); cd "$REPO"
NAME=${1:?name}; BASE=$(git rev-parse --short "${2:?base commit}^{commit}"); HEAD=$(git rev-parse --short "${3:?head commit}^{commit}")
echo "$NAME" | grep -qE '^[A-Za-z0-9][A-Za-z0-9._-]*$' || { echo "STOPPED: bad name (letters, digits, dot, dash, underscore only)"; exit 1; }
W=$(mktemp -d /tmp/build-pack.XXXXXX)
done_w(){ case "$W" in /tmp/build-pack.*) rm -rf "${W:?}";; esac; }
trap done_w EXIT
mkdir -p "$W/files"; : > "$W/MANIFEST.tsv"; skipped=0
# -z: names come out exactly as they are, never quoted by git
git -c core.quotepath=off diff -z --no-renames --name-status "$BASE" "$HEAD" -- portal/ > "$W/diff.bin"
while IFS= read -r -d '' st && IFS= read -r -d '' path; do
  rel=${path#portal/}
  case "$rel" in *[!A-Za-z0-9._/-]*|""|/*|*//*|*/) echo "STOPPED: the file name '$rel' has a character that is not allowed (use letters, digits, . _ - / only)"; exit 1;; esac
  b="-"; a="-"
  case "$st" in A|M|D) ;; *) echo "STOPPED: git reports '$st' for $rel, which this tool does not handle"; exit 1;; esac
  if [ "$st" != D ]; then
    mode=$(git ls-tree "$HEAD" -- "$path" | awk '{print $1}')
    case "$mode" in 100644|100755) ;; *) echo "STOPPED: $rel is not a plain file in the change (mode $mode: a link or a sub-repository)"; exit 1;; esac
  fi
  case "$st" in M|D) b=$(git cat-file blob "$BASE:$path" | sha256sum | cut -d' ' -f1);; esac
  case "$st" in A|M) mkdir -p "$W/files/$(dirname "$rel")"; git cat-file blob "$HEAD:$path" > "$W/files/$rel"; a=$(sha256sum "$W/files/$rel" | cut -d' ' -f1);; esac
  if [ "$st" = M ] && [ "$a" = "$b" ]; then skipped=$((skipped+1)); echo "note: $rel changed only its mode in git; the portal keeps its own file modes, so it is left out"; rm -f "${W:?}/files/${rel:?}"; continue; fi
  printf '%s\t%s\t%s\t%s\n' "$st" "$rel" "$b" "$a" >> "$W/MANIFEST.tsv"
done < "$W/diff.bin"
[ -s "$W/MANIFEST.tsv" ] || { echo "STOPPED: no portal files differ between $BASE and $HEAD"; exit 1; }
printf 'admin.php\t200,302,303\t\ntoday.php\t200,302,303\t\nmessages.php\t200,302,303\t\njob.php\t404\t\nsignin.php\t404\t\n' > "$W/STDCHECKS.tsv"
cp "$W/STDCHECKS.tsv" "$W/CHECKS.tsv"
if [ -f "changes/$NAME/checks.tsv" ]; then
  sed -e 's/\r$//' "changes/$NAME/checks.tsv" | { grep -vE '^[[:space:]]*(#|$)' || true; } > "$W/extra.tsv"
  while IFS=$'\t' read -r p c nd || [ -n "${p:-}" ]; do
    { [ -n "${p:-}" ] && echo "${c:-}" | grep -qE '^[0-9]{3}(,[0-9]{3})*$'; } || { echo "STOPPED: bad line in changes/$NAME/checks.tsv (want: path TAB codes TAB optional text): ${p:-}"; exit 1; }
    printf '%s\t%s\t%s\n' "$p" "$c" "${nd:-}" >> "$W/CHECKS.tsv"
  done < "$W/extra.tsv"
fi
mkdir -p out; O="out/$NAME-go.sh"
sed -e "s/@NAME@/$NAME/g" -e "s/@BASE@/$BASE/g" -e "s/@HEAD@/$HEAD/g" tools/portal-go.head.sh > "$O"
[ "$(grep -c '^__PAYLOAD__$' "$O")" = 1 ] || { echo "STOPPED: the head script is damaged"; exit 1; }
tar -cz -C "$W" MANIFEST.tsv CHECKS.tsv STDCHECKS.tsv files | base64 >> "$O"
bash -n "$O"
echo "$O  files: $(wc -l < "$W/MANIFEST.tsv")  web checks: $(wc -l < "$W/CHECKS.tsv")  sha256: $(sha256sum "$O" | cut -d' ' -f1)"
