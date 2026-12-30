#!/usr/bin/env bash
# shellcheck disable=SC2329 # Stage functions are invoked by the stage logger.
# Each case owns a checkout and database. Evidence survives failed cases.
set -euo pipefail
umask 077

root="$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)"
gate="$root/scripts/upgrade-gate"
engine="${1:-}"
evidence="${2:-}"
mode="${3:---focused}"
shift "$(( $# < 3 ? $# : 3 ))"
if [[ ! "$engine" =~ ^(sqlite|mysql|pgsql)$ || "$evidence" != /* || ! "$mode" =~ ^--(focused|full)$ ]]; then
    printf 'Usage: %s sqlite|mysql|pgsql /absolute/evidence-directory [--focused|--full] [v1.x.y ...]\n' "$0" >&2
    exit 2
fi

if (( $# == 0 )); then
    set -- v1.0.0 v1.2.3 v1.3.0 v1.4.0 v1.5.3 v1.5.8 v1.5.10 v1.5.18
fi
for source in "$@"; do
    [[ "$source" =~ ^v1\.[0-9]+\.[0-9]+$ ]]
    git -C "$root" rev-parse --verify "refs/tags/$source^{commit}" >/dev/null
done

destination="$(git -C "$root" rev-parse HEAD)"
scratch="$(mktemp -d)"
control_repository="$scratch/repository.git"
# Keep scratch worktree registrations out of the developer's repository so the
# local PHP environment does not provision these short-lived checkouts.
git clone --quiet --shared --bare "$root" "$control_repository"
mkdir -p "$evidence/$engine"
evidence="$(cd "$evidence/$engine" && pwd -P)"
printf '%s\n' "$destination" >"$evidence/destination.txt"
printf 'source\tstage\tstatus\n' >"$evidence/stages.tsv"
checkout=''
export DB_HOST=127.0.0.1 DB_URL='' DB_SOCKET=''
export DB_USERNAME="${UPGRADE_GATE_DB_USER:-root}" DB_PASSWORD="${UPGRADE_GATE_DB_PASSWORD:-}"
export APP_ENV=local APP_DEBUG=false APP_URL=http://localhost CACHE_STORE=database SESSION_DRIVER=array
export QUEUE_CONNECTION=database BROADCAST_CONNECTION=null MAIL_MAILER=array PULSE_ENABLED=false
export LIGHTHOUSE_SCHEMA_CACHE_ENABLE=false TELESCOPE_ENABLED=false INERTIA_SSR_ENABLED=false
export NIGHTWATCH_ENABLED=false MCP_OAUTH_ENABLED=false BCRYPT_ROUNDS=4 API_KEY_RATE_LIMIT=0
unset APP_KEY APP_CONFIG_CACHE APP_ROUTES_CACHE APP_EVENTS_CACHE APP_SERVICES_CACHE APP_PACKAGES_CACHE
unset DB_PORT DB_DATABASE DB_CONNECTION

database=''
cleanup_case() {
    local failed=0
    if [[ -n "$database" && "$engine" != sqlite ]]; then
        php "$gate/database.php" drop "$engine" "$database" || failed=1
    fi
    database=''
    if [[ -n "$checkout" && -d "$checkout" ]]; then
        git -C "$control_repository" worktree remove --force "$checkout" || failed=1
    fi
    checkout=''
    return "$failed"
}
cleanup() {
    local result=$?
    cleanup_case || result=1
    rm -rf -- "$scratch" || result=1
    exit "$result"
}
trap cleanup EXIT

stage() {
    local name="$1" result=0
    shift
    printf '%s %s %s\n' "$engine" "$source" "$name"
    "$@" >"$case_evidence/$name.log" 2>&1 || result=$?
    printf '%s\t%s\t%s\n' "$source" "$name" "$result" >>"$evidence/stages.tsv"
    if (( result != 0 )); then
        tail -n 12 "$case_evidence/$name.log" >&2
        return "$result"
    fi
}

source_worktree() {
    git -C "$control_repository" worktree add --quiet --detach "$checkout" "refs/tags/$source" || return
    git -C "$checkout" rev-parse HEAD >"$case_evidence/source.txt"
}

install_source() (
    cd "$checkout" || exit
    # The installer always picks SQLite without a terminal. Select the disposable
    # network database afterwards and replay the installer's migrate/seed path.
    DB_CONNECTION=sqlite DB_DATABASE="$checkout/database/database.sqlite" \
        php artisan externa:install --force --no-interaction --no-npm || exit
    php artisan migrate --force --no-interaction || exit
    if [[ "$engine" != sqlite ]]; then
        php artisan db:seed --force --no-interaction
    fi
)

in_checkout() (
    cd "$checkout" || exit
    "$@"
)

install_dependencies() (
    cd "$checkout" || exit
    composer install --prefer-dist --no-interaction --no-progress --no-scripts || exit
    rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
    php artisan package:discover --no-interaction
)

rehearse() {
    local failed=0
    stage checkout source_worktree || return
    export DB_CONNECTION="$engine"
    if [[ "$engine" == mysql ]]; then
        export DB_CHARSET=utf8mb4 DB_COLLATION=utf8mb4_unicode_ci
    else
        export DB_CHARSET=utf8 DB_COLLATION=''
    fi
    if [[ "$engine" == sqlite ]]; then
        database="$checkout/database/database.sqlite"
        export DB_PORT=''
    else
        export DB_PORT="${UPGRADE_GATE_DB_PORT:-$([[ "$engine" == mysql ]] && echo 3306 || echo 5432)}"
        local candidate
        candidate="externa_gate_$(php -r 'echo bin2hex(random_bytes(8));')"
        stage create-database php "$gate/database.php" create "$engine" "$candidate" || return
        database="$candidate"
    fi
    export DB_DATABASE="$database"

    stage source-dependencies install_dependencies || return
    stage install install_source || return
    stage seed in_checkout php "$gate/probe.php" seed "$case_evidence" "$root" || return
    stage before in_checkout env LIGHTHOUSE_QUERY_CACHE_ENABLE=false php "$gate/probe.php" before "$case_evidence" "$root" || failed=1
    stage switch git -C "$checkout" switch --quiet --detach "$destination" || return
    stage destination-dependencies install_dependencies || return
    stage upgrade in_checkout php "$gate/probe.php" upgrade "$case_evidence" "$root" || return
    stage after in_checkout env LIGHTHOUSE_QUERY_CACHE_ENABLE=false php "$gate/probe.php" after "$case_evidence" "$root" || failed=1
    stage ui in_checkout php "$gate/probe.php" ui "$case_evidence" "$root" || failed=1

    if [[ "$mode" == --full || ( "${UPGRADE_GATE_BROWSER:-1}" == 1 && -f "$root/public/build/manifest.json" ) ]]; then
        stage browser in_checkout bash "$gate/browser.sh" "$root" "$case_evidence" || failed=1
    fi
    return "$failed"
}

test_fresh_installation() {
    git -C "$control_repository" worktree add --quiet --detach "$checkout" "$destination" || return
    install_dependencies || return
    if [[ "$engine" == sqlite ]]; then
        export DB_DATABASE=:memory:
    else
        local candidate
        candidate="externa_gate_$(php -r 'echo bin2hex(random_bytes(8));')"
        php "$gate/database.php" create "$engine" "$candidate" || return
        database="$candidate"
        export DB_DATABASE="$database"
    fi

    cp "$checkout/.env.example" "$checkout/.env" || return
    in_checkout php artisan key:generate --no-interaction || return

    if [[ -d "$root/public/build" ]]; then
        cp -R "$root/public/build" "$checkout/public/" || return
    fi

    # PHPUnit owns its database lifecycle, as it does in the ordinary CI suite.
    local tests=()
    if [[ "$mode" == --focused ]]; then
        tests=(
            tests/Feature/Console/UpgradeCommandTest.php
            tests/Unit/Upgrade/UpgradeCacheWorkflowTest.php
            tests/Feature/Api/ApiKeyOwnerBindingTest.php
            tests/Feature/Api/ApiKeyServicePrincipalReplacementTest.php
        )
    elif [[ "${CI:-}" == true ]]; then
        # CI's parallel test databases are derived from this disposable name.
        export LARAVEL_PARALLEL_TESTING_DROP_DATABASES=1
        tests=(--parallel --processes=4)
    fi
    # The upgrade needs a store with shared locks; a file cache would leak between these tests.
    in_checkout env APP_ENV=testing QUEUE_CONNECTION=sync CACHE_STORE=array vendor/bin/pest "${tests[@]}"
}

status=0
for source in "$@"; do
    case_evidence="$evidence/$source"
    checkout="$scratch/installation-$source"
    # Require a fresh evidence path, so reruns cannot accidentally read an old snapshot.
    mkdir "$case_evidence"
    rehearse || status=1
    cleanup_case || status=1
done

source=fresh
case_evidence="$evidence/$source"
checkout="$scratch/installation-$source"
mkdir "$case_evidence"
stage suite test_fresh_installation || status=1
cleanup_case || status=1

# The frozen migration audit is independent of the database run.
stage migration-audit php "$gate/audit.php" "$root" || status=1
cp "$case_evidence/migration-audit.log" "$evidence/migration-audit.log"
exit "$status"
