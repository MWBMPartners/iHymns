#!/usr/bin/env bash
# Copyright © 2026 MWBM Partners Ltd. All rights reserved.
# Validate checked-in native project inputs. Never regenerate or alter them.
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_APPLE_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
cd "$APP_APPLE_DIR"
plutil -lint iHymns.xcodeproj/project.pbxproj \
  Apps/iHymns/Generated/Info.plist \
  Apps/iHymns/Generated/iHymns.entitlements \
  Apps/iHymns/Generated/iHymns-macOS.entitlements \
  Apps/iHymnsWidgets/Generated/Info.plist \
  Apps/iHymnsTV/Info.plist
for scheme in iHymns iHymnsTV iHymnsWatch iHymnsWidgets; do
  test -f "iHymns.xcodeproj/xcshareddata/xcschemes/$scheme.xcscheme"
done
echo "Native project inputs are present. Open appApple/iHymns.xcodeproj."
