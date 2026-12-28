#!/bin/bash
# Mac App Store screenshots of the iHymns Debug app in demo mode (issue #2275).
# Usage: Scripts/screenshots-mac.sh <out-dir>   (needs Screen Recording permission for the terminal)
set -euo pipefail
cd "$(dirname "$0")/.."
OUT="$1"; mkdir -p "$OUT"
APP="$PWD/build/dd/Build/Products/Debug/iHymns.app"
TOOL=/tmp/ihymns-windowid; [ -x $TOOL ] || swiftc -O Scripts/windowid.swift -o $TOOL
shot() { # name, appearance, args...
  local name="$1" mode="$2"; shift 2
  pkill -x iHymns 2>/dev/null || true; sleep 1
  local extra=(); [ "$mode" = dark ] && extra=(-IHYMNS_DEMO_DARK)
  open -n "$APP" --args -IHYMNS_SCREENSHOT_DEMO ${extra[@]+"${extra[@]}"} "$@"; sleep 5
  osascript -e 'tell application "iHymns" to activate' 2>/dev/null || true; sleep 4
  screencapture -x -o -l "$($TOOL iHymns)" "$OUT/$name.png"
}
shot 01-home-light light
shot 02-songbooks-light light -IHYMNS_DEMO_SCREEN songbooks
shot 03-song-light light -IHYMNS_DEMO_SCREEN song -IHYMNS_DEMO_SONG HYM-0001
shot 04-search-light light -IHYMNS_DEMO_SCREEN search -IHYMNS_DEMO_QUERY the
shot 05-song-dark dark -IHYMNS_DEMO_SCREEN song -IHYMNS_DEMO_SONG HYM-0004
pkill -x iHymns 2>/dev/null || true
