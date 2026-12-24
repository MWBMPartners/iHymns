#!/usr/bin/env bash
#
# swift-test-isolated.sh
# Copyright © 2026 MWBM Partners Ltd. All rights reserved.
#
# ELI5: runs the Swift tests in a box with no way into your Keychain.
#
# DETAILED: the ONLY supported way to run the package tests from a script. It
# checks the sandbox in no-keychain.sb is in
# force, then runs the tests inside it. If any of that cannot be done it STOPS:
# there is no fallback to an unsandboxed `swift test`. Tests once filled a
# developer's Keychain with certificates, without limit.
#
# Usage: appApple/Scripts/swift-test-isolated.sh [extra `swift test` options]

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
KIT_DIR="$(cd "${SCRIPT_DIR}/../Packages/iHymnsKit" && pwd)"
export IHYMNS_DENY_KEYCHAIN=1

stop() {
    printf 'error: %s\nThe test run did not complete.\n' "$*" >&2
    exit 1
}

command -v sandbox-exec >/dev/null 2>&1 || stop "sandbox-exec is not available"
command -v cc >/dev/null 2>&1 || stop "no C compiler for the safety probe"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# Use the same private copy for the probe, compiler, manifest and test processes.
PROFILE="${WORK}/no-keychain.sb"
cp "${SCRIPT_DIR}/no-keychain.sb" "$PROFILE"
chmod 400 "$PROFILE"
cc -Wno-deprecated-declarations -o "${WORK}/probe" "${SCRIPT_DIR}/keychain-probe.c" || stop "the safety probe did not compile"
sandbox-exec -f "$PROFILE" "${WORK}/probe" || stop "the sandbox is not blocking the Keychain"

# Keep SwiftPM's manifest sandbox. Only compile here. Running SwiftPM inside
# sandbox-exec would require disabling its own sandbox, so launch Apple's
# Swift Testing helper under the tested profile for each declared test target.
if [[ ${1:-} == --recovery-core ]]; then
    KIT_DIR="${SCRIPT_DIR}/../../tools/keychain-recovery"
    shift
fi
cd "$KIT_DIR"
HELPER="$(dirname "$(xcrun -f swift)")/../libexec/swift/pm/swiftpm-testing-helper"
[[ -x "$HELPER" ]] || stop "missing Swift Testing helper"
swift package --disable-keychain dump-package > "$WORK/package.json"
python3 - "$WORK/package.json" > "$WORK/targets" <<'PYTHON'
import json, re, sys
with open(sys.argv[1], encoding="utf-8") as manifest:
    targets = [t["name"] for t in json.load(manifest)["targets"] if t["type"] == "test"]
if not targets or not all(re.fullmatch(r"[A-Za-z0-9_]+", t) for t in targets):
    sys.exit("Cannot identify every test target")
print(*targets, sep="\n")
PYTHON
swift build --build-tests --disable-keychain
BIN="$(swift build --show-bin-path --disable-keychain)"
DEV="$(xcrun --sdk macosx --show-sdk-platform-path)/Developer"
ran=0
while IFS= read -r target; do
    bundle="$BIN/$target.xctest/Contents/MacOS/$target"
    [[ -f "$bundle" ]] || stop "missing test bundle $target"
    # The SwiftPM helper accepts ONE bundle. A filtered run can have
    # empty targets (exit 69), but never accept an entirely empty run.
    result=0
    sandbox-exec -f "$PROFILE" /usr/bin/env DYLD_FRAMEWORK_PATH="$DEV/Library/Frameworks" DYLD_LIBRARY_PATH="$DEV/usr/lib" "$HELPER" --test-bundle-path "$bundle" --testing-library swift-testing "$@" 2>&1 | tee "$WORK/output" || result=$?
    case "$result" in
        0)
            # The helper can exit successfully without finding an entry point.
            grep -Eq 'Test run with [1-9][0-9]* test' "$WORK/output" || stop "no Swift Testing summary for $target"
            grep -E 'Test .* passed after' "$WORK/output" | grep -Ev 'Test run with' > /dev/null || stop "no test executed in $target"
            ran=1 ;;
        69) [[ " $* " == *" --filter "* ]] || exit 69 ;;
        *) exit "$result" ;;
    esac
done < "$WORK/targets"
[[ $ran == 1 ]] || stop "no matching tests"
