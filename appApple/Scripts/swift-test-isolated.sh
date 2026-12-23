#!/usr/bin/env bash
#
# swift-test-isolated.sh
# Copyright © 2026 MWBM Partners Ltd. All rights reserved.
#
# ELI5: runs the Swift tests in a box with no way into your Keychain.
#
# DETAILED: the ONLY supported way to run the package tests from a script. It
# builds first (no test code runs), proves the sandbox in no-keychain.sb is in
# force, then runs the tests inside it. If any of that cannot be done it STOPS:
# there is no fallback to an unsandboxed `swift test`. Tests once filled a
# developer's Keychain with certificates, without limit.
#
# Usage: appApple/Scripts/swift-test-isolated.sh [extra `swift test` options]

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
KIT_DIR="$(cd "${SCRIPT_DIR}/../Packages/iHymnsKit" && pwd)"
PROFILE="${SCRIPT_DIR}/no-keychain.sb"

stop() {
    printf 'error: %s\nThe tests were NOT run.\n' "$*" >&2
    exit 1
}

command -v sandbox-exec >/dev/null 2>&1 || stop "sandbox-exec is not available"
command -v cc >/dev/null 2>&1 || stop "no C compiler for the safety probe"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

cc -Wno-deprecated-declarations -o "${WORK}/probe" "${SCRIPT_DIR}/keychain-probe.c" || stop "the safety probe did not compile"
sandbox-exec -f "$PROFILE" "${WORK}/probe" || stop "the sandbox is not blocking the Keychain"

cd "$KIT_DIR"
swift build --build-tests --disable-keychain
# --disable-sandbox: SwiftPM cannot start its own sandbox inside this one.
sandbox-exec -f "$PROFILE" swift test --skip-build --disable-sandbox --disable-keychain "$@"
