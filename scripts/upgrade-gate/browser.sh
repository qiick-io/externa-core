#!/usr/bin/env bash
set -euo pipefail

root="$1"
evidence="$2"
cp -R "$root/public/build" public/
# shellcheck disable=SC2016 # PHP variables must reach the interpreter verbatim.
port="$(php -r '
    $socket = stream_socket_server("tcp://127.0.0.1:0");
    echo substr(strrchr(stream_socket_get_name($socket, false), ":"), 1);
')"
export APP_URL="http://127.0.0.1:$port"
export ASSET_URL="$APP_URL"
export SESSION_DRIVER=file
export UPGRADE_GATE_BROWSER_EVIDENCE="$evidence"

# Give this browser only the upgraded fixture database and bind HTTP to loopback.
(cd public && exec php -S "127.0.0.1:$port" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) \
    >"$evidence/browser-server.log" 2>&1 &
server_pid=$!
stop_server() {
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
}
trap stop_server EXIT

for (( attempt=0; attempt<25; attempt++ )); do
    if curl --silent --fail "$APP_URL/login" >/dev/null; then
        break
    fi
    kill -0 "$server_pid"
    sleep 1
done
curl --silent --show-error --fail "$APP_URL/login" >"$evidence/browser-login.html"
if ! grep -q 'data-page=' "$evidence/browser-login.html"; then
    printf 'Login did not render an Inertia page. Inspect browser-login.html.\n' >&2
    exit 1
fi
(cd "$root" && node --input-type=module <scripts/upgrade-gate/browser.mjs)
