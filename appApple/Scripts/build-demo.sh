#!/bin/bash
# Build the Debug app for a simulator (used by screenshots.sh). Usage: build-demo.sh <scheme> <destination>
set -euo pipefail
cd "$(dirname "$0")/.."
xcodebuild -project iHymns.xcodeproj -scheme "$1" -configuration Debug -destination "$2" \
  -derivedDataPath build/dd COMPILATION_CACHE_ENABLE_CACHING=NO CODE_SIGNING_ALLOWED=NO build 2>&1 | grep -E "error:|BUILD" | tail -5
