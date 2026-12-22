#!/usr/bin/env bash
# check-store-text.sh
#
# ELI5: Reads the App Store text files and shouts if one is too long, is
# missing, or contains a word that could get the app rejected.
#
# DETAILED: Checks every locale folder under fastlane/metadata (or the folder
# given as the first argument) against Apple's limits (name 30, subtitle 30,
# keywords 100, promotional text 170, description 4000, release notes 4000
# characters) and a list of banned phrases (other platforms, test-channel
# words, unprovable claims, placeholders). Exit 0 = clean, exit 1 = problems.
# Run it before every release. Part of issue #2276.
# Reference: https://developer.apple.com/help/app-store-connect/reference/app-information/platform-version-information
set -u
export LC_ALL=en_US.UTF-8
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIR="${1:-$ROOT/fastlane/metadata}"
fail=0
bad() { echo "FAIL: $*"; fail=1; }

[ -d "$DIR" ] || { echo "FAIL: no metadata folder at $DIR"; exit 1; }

# Character count without the trailing newline.
count() { printf %s "$(cat "$1")" | wc -m | tr -d ' '; }

limit() { # file max
  local f="$1" max="$2" n
  [ -s "$f" ] || { bad "$f is missing or empty"; return; }
  n=$(count "$f")
  [ "$n" -le "$max" ] || bad "$f has $n characters (limit $max)"
}

# Whole-word, case-insensitive banned phrases. Add to the list, never remove.
BANNED='android|google play|play store|windows|beta|alpha|testflight|release candidate|free|lorem|ipsum|todo|tbd|fixme|placeholder|coming soon|xxx|best app|number one|#1'

locales=0
for loc in "$DIR"/*/; do
  [ -d "$loc" ] || continue
  locales=$((locales+1))
  loc="${loc%/}"
  limit "$loc/name.txt" 30
  limit "$loc/subtitle.txt" 30
  limit "$loc/keywords.txt" 100
  limit "$loc/promotional_text.txt" 170
  limit "$loc/description.txt" 4000
  limit "$loc/release_notes.txt" 4000
  for u in support_url marketing_url privacy_url; do
    limit "$loc/$u.txt" 255
    if [ -s "$loc/$u.txt" ] && ! grep -Eq '^https://[^ ]+$' "$loc/$u.txt"; then
      bad "$loc/$u.txt must be one https:// address"
    fi
  done
  for f in "$loc"/*.txt; do
    [ -s "$f" ] || continue
    case "$(basename "$f")" in *_url.txt) continue ;; esac
    if hit=$(grep -n -i -w -E "$BANNED" "$f"); then
      bad "$f has a banned phrase: $(echo "$hit" | head -3 | tr '\n' ' ')"
    fi
  done
done
[ "$locales" -ge 1 ] || bad "no locale folders in $DIR"

for f in primary_category secondary_category; do
  [ -s "$DIR/$f.txt" ] || bad "$DIR/$f.txt is missing"
done
if [ -s "$DIR/primary_category.txt" ] && [ "$(cat "$DIR/primary_category.txt")" != "MUSIC" ]; then
  bad "primary category must be MUSIC (decision D-015)"
fi

if [ "$fail" -eq 0 ]; then echo "OK: store text passes ($locales locales)"; fi
exit "$fail"
