#!/usr/bin/env bash
#
# Arshida development bootstrap.
#
# Reproducibly prepares a fresh workspace for development:
#   - detects and reports required dependencies (PHP version from
#     backend/composer.json, Composer, PostgreSQL, Redis, Node/npm,
#     Docker/Docker Compose when available)
#   - installs Composer dependencies
#   - creates backend/.env from .env.example ONLY when safe (never
#     overwrites an existing .env or user changes)
#   - waits for PostgreSQL/Redis, then runs migrations
#   - runs the same validation the CI runs (Pint, PHPStan, PHPUnit,
#     architecture tests)
#
# Safe to run repeatedly. Never touches tracked source code, never
# commits, never overwrites .env or credentials.
#
# Usage:
#   scripts/bootstrap.sh [--check] [--docker|--native]
#                        [--skip-composer] [--skip-db] [--skip-frontend]
#                        [--skip-validation] [--help]
#
# Modes:
#   --check    Preflight only: report detected dependencies, then exit.
#              Hard-fails only on missing required tooling (PHP, Composer).
#              Database/Redis not yet running is reported as a warning,
#              because services may be started afterwards.
#   --native   Use locally installed tooling (default). Data services
#              (PostgreSQL, Redis) are expected on DB_HOST/REDIS_HOST
#              (default 127.0.0.1, ports 5432/6379).
#   --docker   Start PostgreSQL/Redis via docker compose and run all
#              other steps with native tooling against them (hybrid dev).
#
# Environment overrides: DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME,
# DB_PASSWORD, DB_CONNECTION, REDIS_HOST, REDIS_PORT, ARSHIDA_ROOT.

set -euo pipefail

# ---------------------------------------------------------------------------
# Configuration
# ---------------------------------------------------------------------------

REPO_ROOT="${ARSHIDA_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
BACKEND_DIR="$REPO_ROOT/backend"
COMPOSE_FILE="$REPO_ROOT/docker-compose.yml"

DB_CONNECTION="${DB_CONNECTION:-pgsql}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5432}"
DB_DATABASE="${DB_DATABASE:-arshida}"
DB_USERNAME="${DB_USERNAME:-arshida}"
# DB_PASSWORD intentionally never echoed.
DB_PASSWORD="${DB_PASSWORD:-secret}"
REDIS_HOST="${REDIS_HOST:-127.0.0.1}"
REDIS_PORT="${REDIS_PORT:-6379}"

MODE="native"
DO_CHECK=0
SKIP_COMPOSER=0
SKIP_DB=0
SKIP_FRONTEND=1
SKIP_VALIDATION=0

# ---------------------------------------------------------------------------
# Output helpers
# ---------------------------------------------------------------------------

if [[ -t 1 ]]; then
    C_OK=$'\033[32m'; C_WARN=$'\033[33m'; C_FAIL=$'\033[31m'; C_INFO=$'\033[36m'; C_OFF=$'\033[0m'
else
    C_OK=""; C_WARN=""; C_FAIL=""; C_INFO=""; C_OFF=""
fi

ok()   { printf '%s[ OK ]%s %s\n'   "$C_OK"   "$C_OFF" "$*"; }
warn() { printf '%s[WARN]%s %s\n'   "$C_WARN" "$C_OFF" "$*"; }
fail() { printf '%s[FAIL]%s %s\n'   "$C_FAIL" "$C_OFF" "$*" >&2; }
info() { printf '%s[INFO]%s %s\n'   "$C_INFO" "$C_OFF" "$*"; }
die()  { fail "$*"; exit 1; }

usage() {
    sed -n '2,40p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
    exit "${1:-0}"
}

# ---------------------------------------------------------------------------
# Argument parsing
# ---------------------------------------------------------------------------

while [[ $# -gt 0 ]]; do
    case "$1" in
        --check)          DO_CHECK=1 ;;
        --docker)         MODE="docker" ;;
        --native)         MODE="native" ;;
        --skip-composer)  SKIP_COMPOSER=1 ;;
        --skip-db)        SKIP_DB=1 ;;
        --frontend)       SKIP_FRONTEND=0 ;;
        --skip-validation) SKIP_VALIDATION=1 ;;
        -h|--help)        usage 0 ;;
        *) fail "Unknown option: $1 (see --help)"; exit 2 ;;
    esac
    shift
done

# ---------------------------------------------------------------------------
# Small utilities
# ---------------------------------------------------------------------------

# version_ge A B  -> true when A >= B (dotted numeric versions)
version_ge() {
    [[ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n1)" == "$2" ]]
}

# php_major_minor -> "8.4" from the php found on PATH
php_major_minor() {
    php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null \
        || php -v 2>/dev/null | sed -n 's/^PHP \([0-9][0-9]*\.[0-9][0-9]*\).*/\1/p' | head -n1
}

# required_php -> constraint from backend/composer.json, e.g. "^8.3"
required_php_constraint() {
    sed -n 's/.*"php":[[:space:]]*"\([^"]*\)".*/\1/p' "$BACKEND_DIR/composer.json" | head -n1
}

# php_satisfies CONSTRAINT INSTALLED -> true when INSTALLED satisfies ^X.Y
php_satisfies() {
    local constraint="$1" installed="$2"
    local min
    min="$(printf '%s' "$constraint" | grep -oE '[0-9]+\.[0-9]+' | head -n1)"
    [[ -n "$min" ]] || return 0 # unknown constraint shape: do not block
    local min_major next_major
    min_major="${min%%.*}"
    next_major="$((min_major + 1)).0"
    version_ge "$installed" "$min" && ! version_ge "$installed" "$next_major"
}

# tcp_reachable HOST PORT -> true when a TCP connection can be opened
tcp_reachable() {
    (exec 3<>"/dev/tcp/$1/$2") 2>/dev/null
}

postgres_ready() {
    if command -v pg_isready >/dev/null 2>&1; then
        pg_isready -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -t 2 >/dev/null 2>&1
    else
        tcp_reachable "$DB_HOST" "$DB_PORT"
    fi
}

redis_ready() {
    if command -v redis-cli >/dev/null 2>&1; then
        [[ "$(redis-cli -h "$REDIS_HOST" -p "$REDIS_PORT" ping 2>/dev/null)" == "PONG" ]]
    else
        tcp_reachable "$REDIS_HOST" "$REDIS_PORT"
    fi
}

wait_for() { # wait_for NAME TIMEOUT_SECONDS CHECK_FN
    local name="$1" timeout="$2" check_fn="$3" waited=0
    until "$check_fn"; do
        if [[ "$waited" -ge "$timeout" ]]; then
            return 1
        fi
        sleep 2; waited=$((waited + 2))
    done
    ok "$name is ready (after ${waited}s)"
}

have_ext() { # have_ext EXTENSION
    php -m 2>/dev/null | grep -qi "^$1\$"
}

# ---------------------------------------------------------------------------
# Preflight: detect and report dependencies
# Returns 0 when required tooling is present, 1 otherwise.
# ---------------------------------------------------------------------------

preflight() {
    local hard_errors=0
    local constraint installed

    info "Repository root: $REPO_ROOT"
    [[ -f "$BACKEND_DIR/composer.json" ]] \
        || { fail "backend/composer.json not found — run from the Arshida repository"; return 1; }

    # -- PHP (required, version from repository configuration) --
    constraint="$(required_php_constraint)"
    [[ -n "$constraint" ]] || constraint="(unparseable — check backend/composer.json)"
    if command -v php >/dev/null 2>&1; then
        installed="$(php_major_minor)"
        if php_satisfies "$constraint" "$installed"; then
            ok "PHP $installed (required: $constraint)"
        else
            fail "PHP $installed does not satisfy repository requirement $constraint"
            hard_errors=1
        fi
        if [[ "$DB_CONNECTION" == "pgsql" ]]; then
            if have_ext pdo_pgsql; then
                ok "PHP extension pdo_pgsql loaded"
            else
                warn "PHP extension pdo_pgsql not loaded — required for database migrations/tests"
            fi
        fi
    else
        fail "PHP not found on PATH (required: $constraint from backend/composer.json)"
        hard_errors=1
    fi

    # -- Composer (required) --
    if command -v composer >/dev/null 2>&1; then
        ok "Composer: $(composer --version 2>/dev/null | sed -n 's/^Composer version \([^ ]*\).*/\1/p' | head -n1)"
    else
        fail "Composer not found on PATH (https://getcomposer.org)"
        hard_errors=1
    fi

    # -- PostgreSQL (required for DB steps when DB_CONNECTION=pgsql) --
    if [[ "$DB_CONNECTION" == "pgsql" ]]; then
        if postgres_ready; then
            ok "PostgreSQL reachable at $DB_HOST:$DB_PORT (database: $DB_DATABASE)"
        else
            warn "PostgreSQL not reachable at $DB_HOST:$DB_PORT — start it via 'scripts/bootstrap.sh --docker' or install PostgreSQL"
        fi
    else
        info "DB_CONNECTION=$DB_CONNECTION — PostgreSQL check skipped"
    fi

    # -- Redis (optional but expected by the stack) --
    if redis_ready; then
        ok "Redis reachable at $REDIS_HOST:$REDIS_PORT"
    else
        warn "Redis not reachable at $REDIS_HOST:$REDIS_PORT — optional for the foundation, required later"
    fi

    # -- Node.js/npm (required only for frontend asset builds) --
    if [[ -f "$BACKEND_DIR/package.json" ]]; then
        if command -v node >/dev/null 2>&1 && command -v npm >/dev/null 2>&1; then
            ok "Node.js $(node --version) / npm $(npm --version) (frontend tooling present in backend/package.json)"
        else
            warn "Node.js/npm not found — only needed for frontend assets (use --frontend or skip)"
        fi
    fi

    # -- Docker / Docker Compose (optional) --
    if command -v docker >/dev/null 2>&1; then
        ok "Docker: $(docker --version 2>/dev/null | sed 's/Docker version //;s/,.*//')"
        if docker compose version >/dev/null 2>&1; then
            ok "Docker Compose: $(docker compose version 2>/dev/null | sed -n 's/.*version v\{0,1\}\([0-9][0-9.]*\).*/\1/p' | head -n1)"
        else
            warn "Docker Compose plugin not available — needed for --docker mode"
        fi
    else
        info "Docker not available — use --native mode (or install Docker for --docker mode)"
    fi

    return "$hard_errors"
}

# ---------------------------------------------------------------------------
# Setup steps (never destructive)
# ---------------------------------------------------------------------------

step_composer() {
    if [[ "$SKIP_COMPOSER" == "1" ]]; then info "Skipping Composer install (--skip-composer)"; return 0; fi
    (cd "$BACKEND_DIR" && composer install --prefer-dist --no-progress)
    ok "Composer dependencies installed"
}

step_env() {
    local created=0
    if [[ -f "$BACKEND_DIR/.env" ]]; then
        info "backend/.env already exists — leaving it untouched"
    else
        if [[ ! -f "$BACKEND_DIR/.env.example" ]]; then
            die "backend/.env.example missing — cannot create .env safely"
        fi
        cp "$BACKEND_DIR/.env.example" "$BACKEND_DIR/.env"
        created=1
        ok "Created backend/.env from .env.example"
    fi
    # Only ever generate a key into a .env we just created from the example.
    # An existing .env (and its credentials) is never modified.
    if [[ "$created" == "1" ]]; then
        if ! grep -q '^APP_KEY=.\+' "$BACKEND_DIR/.env"; then
            (cd "$BACKEND_DIR" && php artisan key:generate --force --ansi)
            ok "Generated APP_KEY"
        fi
    else
        if ! grep -q '^APP_KEY=.\+' "$BACKEND_DIR/.env" 2>/dev/null; then
            warn "Existing backend/.env has an empty APP_KEY — set it manually (php artisan key:generate) to avoid touching your file"
        fi
    fi
}

step_db() {
    if [[ "$SKIP_DB" == "1" ]]; then info "Skipping database setup (--skip-db)"; return 0; fi
    if [[ "$DB_CONNECTION" == "pgsql" ]] && ! have_ext pdo_pgsql; then
        die "PHP extension pdo_pgsql is required for migrations but is not loaded. Install it (e.g. docker-php-ext-install pdo_pgsql) or run with --docker."
    fi
    info "Waiting for PostgreSQL at $DB_HOST:$DB_PORT ..."
    if ! wait_for "PostgreSQL" 60 postgres_ready; then
        die "PostgreSQL not reachable at $DB_HOST:$DB_PORT. Start it (scripts/bootstrap.sh --docker), or pass --skip-db."
    fi
    if ! redis_ready; then
        warn "Redis not reachable — continuing (not required for migrations)"
    fi
    (
        cd "$BACKEND_DIR"
        export DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD REDIS_HOST REDIS_PORT
        php artisan migrate --force
    )
    ok "Migrations executed"
}

step_frontend() {
    if [[ "$SKIP_FRONTEND" == "1" ]]; then
        info "Skipping frontend assets (pass --frontend to build)"
        return 0
    fi
    command -v npm >/dev/null 2>&1 || die "npm not found — required for --frontend"
    (cd "$BACKEND_DIR" && npm install --ignore-scripts && npm run build)
    ok "Frontend assets built"
}

step_validation() {
    if [[ "$SKIP_VALIDATION" == "1" ]]; then info "Skipping validation (--skip-validation)"; return 0; fi
    local failed=0
    info "Running CI-equivalent validation ..."

    (cd "$BACKEND_DIR" && vendor/bin/pint --test) \
        && ok "Pint (code style)" || { fail "Pint (code style)"; failed=1; }

    (cd "$BACKEND_DIR" && vendor/bin/phpstan analyse --no-progress) \
        && ok "PHPStan (static analysis)" || { fail "PHPStan (static analysis)"; failed=1; }

    if postgres_ready; then
        (
            cd "$BACKEND_DIR"
            export DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD REDIS_HOST REDIS_PORT
            vendor/bin/phpunit
        ) && ok "PHPUnit (unit & feature)" || { fail "PHPUnit (unit & feature)"; failed=1; }
    else
        warn "PHPUnit (unit & feature) SKIPPED — database not reachable; not faking a pass"
    fi

    (cd "$BACKEND_DIR" && vendor/bin/phpunit -c "$REPO_ROOT/tests/phpunit.xml") \
        && ok "Architecture boundary tests" || { fail "Architecture boundary tests"; failed=1; }

    [[ "$failed" == "0" ]] || die "Validation failed — see messages above"
}

# ---------------------------------------------------------------------------
# Docker mode: start data services via compose, continue natively
# ---------------------------------------------------------------------------

step_docker_services() {
    command -v docker >/dev/null 2>&1 || die "Docker not available — cannot use --docker mode"
    docker compose version >/dev/null 2>&1 || die "Docker Compose plugin not available"
    [[ -f "$COMPOSE_FILE" ]] || die "docker-compose.yml not found at $COMPOSE_FILE"
    info "Starting PostgreSQL and Redis via Docker Compose ..."
    (cd "$REPO_ROOT" && docker compose up -d postgres redis)
    ok "Compose services started"
}

# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------

main() {
    if [[ "$DO_CHECK" == "1" ]]; then
        echo "== Arshida bootstrap preflight =="
        preflight || die "Preflight failed — resolve the [FAIL] items above"
        ok "Preflight passed"
        exit 0
    fi

    echo "== Arshida development bootstrap (mode: $MODE) =="

    if [[ "$MODE" == "docker" ]]; then
        step_docker_services
    fi

    preflight || die "Preflight failed — resolve the [FAIL] items above"
    step_composer
    step_env
    step_db
    step_frontend
    step_validation

    echo
    ok "Bootstrap complete."
    if [[ "$MODE" == "docker" ]]; then
        info "Data services are still running (docker compose ps). Full stack: docker compose up -d --build app nginx"
    fi
}

main
