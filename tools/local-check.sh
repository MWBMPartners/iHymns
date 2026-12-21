#!/usr/bin/env bash
#
# local-check.sh - run the repo's checks on THIS Mac, so GitHub Actions is only a backstop (#2272).
#
# ELI5: GitHub takes minutes to run the checks. This runs the same kinds of checks on your own computer,
# usually in seconds. `fast` only looks at files you changed. `full` looks at everything.
#
# DETAILED: every step is optional. If a tool is not installed the step says SKIP (never a silent pass) and the
# summary lists it, so a green result never hides a missing tool. Nothing here installs software, signs,
# uploads or pushes. Output per step goes to a log under $CHECK_LOG_DIR (default: <repo>/.local-check/, ignored by
# git), and each log is capped at 200 KB so a runaway tool cannot fill the disk (lesson of #2225).
# Works with the bash that ships with macOS (3.2).
#
# Usage:
#   tools/local-check.sh fast [base-ref]   changed files only (default base: origin/alpha); used by the pre-push hook
#   tools/local-check.sh full              everything
#   tools/local-check.sh list              show the steps and which tools are installed
#
# Replaces these GitHub jobs when it passes: Lint & Validate (PHP syntax/JS syntax/ESLint), the Node and PHP test
# suites, workflow lint, shell lint, secrets scan. Swift/Kotlin/SQL steps are listed but only run when their tool
# is installed. A local pass is not a replacement for CI on `main`.
set -uo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO"
MODE="${1:-fast}"
BASE="${2:-origin/alpha}"
LOG_DIR="${CHECK_LOG_DIR:-$REPO/.local-check}"
mkdir -p "$LOG_DIR"
PASS=""; FAIL=""; SKIP=""

have() { command -v "$1" >/dev/null 2>&1; }

# Files changed against the base, one per line (fast mode). Full mode uses every tracked file.
if [ "$MODE" = "fast" ]; then
    CHANGED="$( { git diff --name-only --diff-filter=ACMR "$BASE"...HEAD 2>/dev/null; git diff --name-only --diff-filter=ACMR HEAD 2>/dev/null; } | sort -u )"
else
    CHANGED="$(git ls-files)"
fi
of_type() { printf '%s\n' "$CHANGED" | grep -E "$1" || true; }

# step <name> <tool-needed|-> <command...>   (command runs via bash -c, reads $FILES if set)
step() {
    local name="$1" tool="$2"; shift 2
    local log="$LOG_DIR/$name.log"
    if [ "$tool" != "-" ] && ! have "$tool"; then
        SKIP="$SKIP $name($tool-missing)"; printf '  SKIP  %-22s (%s not installed)\n' "$name" "$tool"; return
    fi
    if [ "${NOFILES:-0}" = "1" ]; then
        SKIP="$SKIP $name(no-files)"; printf '  skip  %-22s (nothing changed)\n' "$name"; return
    fi
    if bash -c "$*" 2>&1 | head -c 200000 > "$log"; [ "${PIPESTATUS[0]}" -eq 0 ]; then
        PASS="$PASS $name"; printf '  ok    %s\n' "$name"
    else
        FAIL="$FAIL $name"; printf '  FAIL  %-22s see %s\n' "$name" "$log"
    fi
}

if [ "$MODE" = "list" ]; then
    for t in php node npx semgrep swiftlint swiftformat ktlint detekt sqlfluff actionlint shellcheck gitleaks stylelint phpstan; do
        if have "$t"; then printf '  have     %s\n' "$t"; else printf '  missing  %s\n' "$t"; fi
    done
    exit 0
fi
[ "$MODE" = "fast" ] || [ "$MODE" = "full" ] || { echo "Usage: $0 fast|full|list"; exit 2; }

echo "local-check ($MODE, base $BASE)"

PHP_FILES="$(of_type '\.php$' | grep -v '^appWeb/private_html/lib/' || true)"
JS_FILES="$(of_type '^appWeb/public_html/.*\.(js|mjs)$' | grep -v '/vendor/' || true)"
CSS_FILES="$(of_type '\.css$' | grep -v '/vendor/' || true)"
SWIFT_FILES="$(of_type '\.swift$' | grep -v '/\.build/' || true)"
KT_FILES="$(of_type '\.(kt|kts)$' || true)"
SQL_FILES="$(of_type '^appWeb/\.sql/.*\.sql$' || true)"
WF_FILES="$(of_type '^\.github/workflows/.*\.ya?ml$' || true)"
SH_FILES="$(of_type '\.sh$' | grep -v node_modules || true)"
export PHP_FILES JS_FILES CSS_FILES SWIFT_FILES KT_FILES SQL_FILES WF_FILES SH_FILES

# --- secrets (always, whole change) ---
step secrets gitleaks 'if [ "'"$MODE"'" = fast ]; then gitleaks git --no-banner --log-opts "'"$BASE"'..HEAD" -v; else gitleaks dir --no-banner .; fi'

# --- PHP ---
NOFILES=$([ -z "$PHP_FILES" ] && echo 1 || echo 0) step php-syntax php 'printf "%s\n" "$PHP_FILES" | while read -r f; do [ -n "$f" ] && php -l "$f" >/dev/null || { [ -z "$f" ] || { echo "syntax error: $f"; exit 1; }; }; done'
NOFILES=$([ -z "$PHP_FILES" ] && [ "$MODE" = fast ] && echo 1 || echo 0) step php-tests php 'php tools/run-php-tests.php'
NOFILES=$([ -z "$PHP_FILES" ] && echo 1 || echo 0) step php-static phpstan 'phpstan analyse --no-progress --memory-limit=1G $PHP_FILES'
NOFILES=$([ -z "$PHP_FILES" ] && echo 1 || echo 0) step php-semgrep semgrep 'semgrep scan --quiet --error --config p/php $PHP_FILES'

# --- JavaScript / CSS ---
NOFILES=$([ -z "$JS_FILES" ] && echo 1 || echo 0) step js-syntax node 'printf "%s\n" "$JS_FILES" | while read -r f; do [ -z "$f" ] || node --check "$f" || exit 1; done'
NOFILES=$([ -z "$JS_FILES" ] && echo 1 || echo 0) step js-eslint npx 'npx --no-install eslint $JS_FILES'
NOFILES=$([ -z "$JS_FILES$CSS_FILES" ] && [ "$MODE" = fast ] && echo 1 || echo 0) step node-tests node 'node tools/run-node-tests.js'
NOFILES=$([ -z "$CSS_FILES" ] && echo 1 || echo 0) step css-stylelint stylelint 'stylelint $CSS_FILES'

# --- Swift (the Apple app has its own full local check: appApple/Scripts/check.sh all) ---
NOFILES=$([ -z "$SWIFT_FILES" ] && echo 1 || echo 0) step swift-lint swiftlint 'swiftlint lint --quiet --strict $SWIFT_FILES'
NOFILES=$([ -z "$SWIFT_FILES" ] && echo 1 || echo 0) step swift-format swiftformat 'swiftformat --lint --quiet $SWIFT_FILES'

# --- Kotlin / SQL ---
NOFILES=$([ -z "$KT_FILES" ] && echo 1 || echo 0) step kotlin-ktlint ktlint 'ktlint $KT_FILES || { echo "(advisory: older Kotlin findings exist, #2272)"; exit 0; }'
NOFILES=$([ -z "$SQL_FILES" ] && echo 1 || echo 0) step sql-lint sqlfluff 'sqlfluff lint --dialect mysql $SQL_FILES'

# --- Workflows and shell scripts ---
NOFILES=$([ -z "$WF_FILES" ] && echo 1 || echo 0) step workflows actionlint 'actionlint $WF_FILES'
NOFILES=$([ -z "$SH_FILES" ] && echo 1 || echo 0) step shell shellcheck 'shellcheck -S warning $SH_FILES'

echo
echo "Passed:${PASS:- none}"
[ -n "$SKIP" ] && echo "Skipped:$SKIP"
if [ -n "$FAIL" ]; then echo "FAILED:$FAIL"; exit 1; fi
echo "All run steps passed. (Skipped steps did NOT run.)"
