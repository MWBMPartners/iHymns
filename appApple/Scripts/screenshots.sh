#!/bin/bash
# Take App Store screenshots of the iHymns Debug app in demo mode (issue #2275).
# Usage: Scripts/screenshots.sh <simulator-udid> <out-dir> [scheme] [bundle-id]
# Uses a Debug build (demo mode does not exist in Release) and public-domain sample songs only.
#
# Optional: SIM_DISPLAY=<name> chooses which built-in screen to photograph (#2283).
#   iPhone Duo has TWO built-in screens, so plain "simctl io screenshot" refuses to pick one
#   ("Invalid argument"). Use SIM_DISPLAY=primary for the OUTER screen (1398 x 2034) and
#   SIM_DISPLAY=primary-1 for the INNER screen (2007 x 2853). The phone must already be open
#   for the inner screen. Leave it unset on every other device. (Not called DISPLAY, because
#   that name is already used by other programs on some machines.)
set -euo pipefail
cd "$(dirname "$0")/.."
UDID="$1"; OUT="$2"; SCHEME="${3:-iHymns}"; BID="${4:-app.ihymns}"
mkdir -p "$OUT"
xcrun simctl boot "$UDID" 2>/dev/null || true
xcrun simctl bootstatus "$UDID" -b >/dev/null 2>&1
xcrun simctl status_bar "$UDID" override --time 9:41 --batteryState charged --batteryLevel 100 --cellularBars 4 --wifiBars 3 2>/dev/null || true
case "$SCHEME" in iHymnsTV) PLAT=appletvsimulator;; *) PLAT=iphonesimulator;; esac
[ -n "${XROS:-}" ] && PLAT=xrsimulator
APP=$(ls -d build/dd/Build/Products/Debug-$PLAT/*.app | head -1)
xcrun simctl uninstall "$UDID" "$BID" 2>/dev/null || true
xcrun simctl install "$UDID" "$APP"
DISPLAY_ARG=()
[ -n "${SIM_DISPLAY:-}" ] && DISPLAY_ARG=("--display=$SIM_DISPLAY")
shot() { # name, appearance, extra args...
  local name="$1" mode="$2"; shift 2
  xcrun simctl ui "$UDID" appearance "$mode" 2>/dev/null || true
  xcrun simctl launch --terminate-running-process "$UDID" "$BID" -IHYMNS_SCREENSHOT_DEMO "$@" >/dev/null
  sleep 6
  xcrun simctl io "$UDID" screenshot ${DISPLAY_ARG[@]+"${DISPLAY_ARG[@]}"} --type=png "$OUT/$name.png" >/dev/null 2>&1
}
if [ "$SCHEME" = iHymnsTV ]; then
  shot 01-songs light
  shot 02-songbooks light -IHYMNS_DEMO_SCREEN songbooks
  exit 0
fi
shot 01-home-light light
shot 02-songbooks-light light -IHYMNS_DEMO_SCREEN songbooks
shot 03-song-light light -IHYMNS_DEMO_SCREEN song -IHYMNS_DEMO_SONG HYM-0001
shot 04-search-light light -IHYMNS_DEMO_SCREEN search -IHYMNS_DEMO_QUERY the
shot 05-song-dark dark -IHYMNS_DEMO_SCREEN song -IHYMNS_DEMO_SONG HYM-0004
shot 06-home-dark dark
xcrun simctl ui "$UDID" appearance light 2>/dev/null || true
xcrun simctl terminate "$UDID" "$BID" 2>/dev/null || true
