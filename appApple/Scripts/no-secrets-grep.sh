#!/usr/bin/env bash
#
# no-secrets-grep.sh — commit-time secret guard (#1395).
#
# Fails if an obvious secret literal is committed under appApple/. The iHymns
# Apple client holds NO secrets: the bearer token lives in the Keychain; Apple /
# App Store Connect keys are GitHub Actions secrets; the Sign-in-with-Apple
# native client is public by design. So a private-key block or a hard-coded
# high-entropy token assigned to a secret-named field is always a mistake.
#
# Deliberately conservative to avoid false positives on ordinary code (a
# variable *named* apiKey is fine; a private-key PEM block or an assigned long
# opaque literal is not).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"   # -> appApple/
hits=0

# WHERE grep's options go matters (#SECRETS): every option must come BEFORE the pattern. The old version put
# `--include` after `--`, where grep reads it as a file name; that file never exists, grep exits 2 ("error"), and
# `if grep …` treated that as "nothing found" — so this check could never fail. It also searched build/, including
# the log it was writing, until the disk filled.
#
# Only `file:line` is printed, never the matched text, so a real secret is not copied into a log.

# scan <grep options…> — sets hits=1 on a match, and fails outright if grep itself fails.
scan() {
    local out status=0
    out="$(grep -rInE --exclude-dir=build --exclude-dir=.build --exclude-dir=DerivedData "$@" "$ROOT")" || status=$?
    case "$status" in
        0) printf '%s\n' "$out" | cut -d: -f1,2; hits=1 ;;
        1) ;;
        *) echo "NO-SECRETS FAIL: the search itself failed (grep exit ${status}), so nothing was proved."; exit 1 ;;
    esac
}

# 1. Any PEM private-key block, in ANY text file (an App Store Connect `.p8` key is the likeliest leak). The one
#    exception is the header quoted between backticks, which is how a guide talks about it.
scan -e '(^|[^`])-----BEGIN([ A-Z]+)? PRIVATE KEY-----'

# 2. A secret-named field given a long opaque literal (>= 20 chars). `Tests/` is left out of this rule only: its
#    made-up tokens are the test data. NOT caught: a property list (name and value sit on separate lines).
NAMES='(secret|password|passwd|apikey|api_key|token|bearer|p8key)'
VALUE='[A-Za-z0-9/+_=.-]{20,}'

# 2a. Code and data files: the value must be a quoted literal, so `token: result.token` is not a hit. Covers
#     `let apiKey: String = "…"`, `{"apiKey": "…"}` and a hard-coded "Bearer …" header.
scan -i --exclude-dir=Tests --include='*.swift' --include='*.json' --include='*.plist' --include='*.entitlements' \
     -e "${NAMES}[\"']?([[:space:]]*:[[:space:]]*String[?]?)?[[:space:]]*[:=][[:space:]]*[\"']${VALUE}" \
     -e "[\"']Bearer ${VALUE}"

# 2b. Settings files, where a value needs no quotes.
scan -i --exclude-dir=Tests --include='*.yml' --include='*.yaml' --include='*.xcconfig' \
     -e "${NAMES}[\"' ]*[:=][\"' ]*${VALUE}"

if [ "$hits" -ne 0 ]; then
    echo "NO-SECRETS FAIL: a possible committed secret is shown above. Move it to Keychain / GitHub secrets."
    exit 1
fi
echo "no-secrets OK — no committed secret literals under appApple/."
