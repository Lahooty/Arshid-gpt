#!/usr/bin/env bash
#
# Focused tests for scripts/bootstrap.sh.
#
# Runs the bootstrap against a throwaway fixture repository (never the
# real workspace) and asserts:
#   1. preflight --check hard-fails on missing PHP/Composer and reports
#      the required PHP version from the repository configuration
#   2. an existing backend/.env is never modified
#   3. backend/.env is created from .env.example only when missing
#   4. repeated runs are idempotent
#   5. --docker mode fails with a clear message when Docker is absent
#
# Usage: tests/bootstrap/test_bootstrap.sh

set -u

TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$TESTS_DIR/../.." && pwd)"
BOOTSTRAP="$REPO_ROOT/scripts/bootstrap.sh"

PASS=0
FAIL=0
TMP=""

cleanup() { [[ -n "$TMP" && -d "$TMP" ]] && rm -rf "$TMP"; }
trap cleanup EXIT

report() { # report NAME CONDITION(0/1) DETAIL
    if [[ "$2" == "0" ]]; then
        PASS=$((PASS + 1)); printf '[PASS] %s\n' "$1"
    else
        FAIL=$((FAIL + 1)); printf '[FAIL] %s — %s\n' "$1" "$3"
    fi
}

# ---------------------------------------------------------------------------
# Fixture: a minimal fake repository with a stub toolchain.
# ---------------------------------------------------------------------------

make_fixture() {
    TMP="$(mktemp -d)"
    mkdir -p "$TMP/repo/backend" "$TMP/bin" "$TMP/repo/scripts"
    cp "$BOOTSTRAP" "$TMP/repo/scripts/bootstrap.sh"

    cat > "$TMP/repo/backend/composer.json" <<'JSON'
{
    "name": "arshida/backend",
    "require": { "php": "^8.3" }
}
JSON

    cat > "$TMP/repo/backend/.env.example" <<'ENV'
APP_NAME=Arshida
APP_KEY=
DB_CONNECTION=pgsql
DB_DATABASE=arshida
DB_USERNAME=arshida
DB_PASSWORD=secret
ENV

    # Stub php: answers -v and -r, simulates "artisan key:generate".
    cat > "$TMP/bin/php" <<'SH'
#!/usr/bin/env bash
case "${1:-}" in
    -v|-V|--version) echo "PHP 8.3.9 (cli) (stub)"; exit 0 ;;
    -r) echo "8.3"; exit 0 ;; # PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION
    artisan)
        if [[ "${2:-}" == "key:generate" ]]; then
            if ! grep -q '^APP_KEY=.' .env 2>/dev/null; then
                echo "APP_KEY=stub-generated-key" >> .env
            fi
        fi
        exit 0 ;;
esac
exit 0
SH

    # Stub composer.
    cat > "$TMP/bin/composer" <<'SH'
#!/usr/bin/env bash
if [[ "${1:-}" == "--version" || "${1:-}" == "-V" ]]; then
    echo "Composer version 2.10.3 2026-01-01 00:00:00"
fi
exit 0
SH

    chmod +x "$TMP/bin/php" "$TMP/bin/composer"
    STUB_PATH="$TMP/bin:/usr/bin:/bin"
}

run_bootstrap() { # run_bootstrap FIXTURE_REPO PATH [ARGS...]
    local repo="$1"; local path="$2"; shift 2
    (cd "$repo" && env ARSHIDA_ROOT="$repo" PATH="$path" bash scripts/bootstrap.sh "$@")
}

BASE_PATH="/usr/bin:/bin"

make_clean_path() {
    local clean="$TMP/clean-bin"
    mkdir -p "$clean"
    for tool in bash cat cp cut dirname grep head md5sum mkdir mktemp pwd rm sed sleep sort; do
        ln -s "$(command -v "$tool")" "$clean/$tool"
    done
    CLEAN_PATH="$clean"
}

# ---------------------------------------------------------------------------
# 1. --check hard-fails without PHP/Composer and reports required version
# ---------------------------------------------------------------------------

make_fixture
make_clean_path
OUT="$(run_bootstrap "$TMP/repo" "$CLEAN_PATH" --check 2>&1)"
RC=$?
report "preflight fails without PHP/Composer" "$([[ $RC -ne 0 ]] && echo 0 || echo 1)" "expected non-zero exit, got $RC"
report "preflight reports required PHP version from composer.json" \
    "$(printf '%s' "$OUT" | grep -q 'required: \^8.3' && echo 0 || echo 1)" \
    "missing '^8.3' in output"
report "preflight names missing Composer" \
    "$(printf '%s' "$OUT" | grep -qi 'Composer not found' && echo 0 || echo 1)" \
    "missing 'Composer not found' in output"

# ---------------------------------------------------------------------------
# 2. Existing .env is never modified
# ---------------------------------------------------------------------------

make_fixture
printf 'APP_NAME=Custom\nSENTINEL_KEEP=1\n' > "$TMP/repo/backend/.env"
BEFORE="$(md5sum "$TMP/repo/backend/.env" | cut -d' ' -f1)"
run_bootstrap "$TMP/repo" "$STUB_PATH" --skip-composer --skip-db --skip-validation >/dev/null 2>&1
RC=$?
AFTER="$(md5sum "$TMP/repo/backend/.env" | cut -d' ' -f1)"
report "existing .env left untouched" \
    "$([[ "$BEFORE" == "$AFTER" && $RC -eq 0 ]] && echo 0 || echo 1)" \
    "rc=$RC, hash changed or run failed"
report "no key injected into existing .env" \
    "$(grep -q 'SENTINEL_KEEP=1' "$TMP/repo/backend/.env" && ! grep -q 'APP_KEY=stub' "$TMP/repo/backend/.env" && echo 0 || echo 1)" \
    ".env content unexpected"

# ---------------------------------------------------------------------------
# 3. .env created from .env.example when missing (then keyed)
# ---------------------------------------------------------------------------

make_fixture
run_bootstrap "$TMP/repo" "$STUB_PATH" --skip-composer --skip-db --skip-validation >/dev/null 2>&1
RC=$?
report ".env created from .env.example" \
    "$([[ $RC -eq 0 && -f "$TMP/repo/backend/.env" ]] && grep -q 'DB_DATABASE=arshida' "$TMP/repo/backend/.env" && echo 0 || echo 1)" \
    ".env missing or not derived from example"
report "APP_KEY generated after safe creation" \
    "$(grep -q '^APP_KEY=stub-generated-key' "$TMP/repo/backend/.env" && echo 0 || echo 1)" \
    "key:generate stub was not invoked"

# ---------------------------------------------------------------------------
# 4. Idempotency: second run changes nothing
# ---------------------------------------------------------------------------

AFTER_FIRST="$(md5sum "$TMP/repo/backend/.env" | cut -d' ' -f1)"
run_bootstrap "$TMP/repo" "$STUB_PATH" --skip-composer --skip-db --skip-validation >/dev/null 2>&1
RC=$?
AFTER_SECOND="$(md5sum "$TMP/repo/backend/.env" | cut -d' ' -f1)"
report "second run is idempotent" \
    "$([[ $RC -eq 0 && "$AFTER_FIRST" == "$AFTER_SECOND" ]] && echo 0 || echo 1)" \
    "rc=$RC, .env changed on re-run"

# ---------------------------------------------------------------------------
# 5. --docker mode fails clearly when Docker is absent
# ---------------------------------------------------------------------------

make_fixture
make_clean_path
OUT="$(run_bootstrap "$TMP/repo" "$CLEAN_PATH" --docker --skip-composer --skip-db --skip-validation 2>&1)"
RC=$?
report "--docker fails clearly without Docker" \
    "$([[ $RC -ne 0 ]] && printf '%s' "$OUT" | grep -qi 'Docker not available' && echo 0 || echo 1)" \
    "expected clear Docker failure, rc=$RC"

# ---------------------------------------------------------------------------
# Summary
# ---------------------------------------------------------------------------

echo
echo "Bootstrap tests: $PASS passed, $FAIL failed"
[[ "$FAIL" == "0" ]]
