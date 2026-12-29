#!/usr/bin/env bash
# Runs test/contract_test.dart against the fake and against the real server on this computer.
#
#   tool/contract.sh [folder of the server, else backend/ of this repository]
#
# The database must be up and migrated (docs/runbooks/local-setup.md). Data is only added, except that the first
# administrator is made, or is reset if there is one with the number below. So use a local setup for development.
set -euo pipefail

package=$(cd "$(dirname "$0")/.." && pwd)
backend=$(cd "${1:-$package/../../../backend}" && pwd)
port=${MEDOVA_CONTRACT_PORT:-8123}
phone=0910000009
password=$(openssl rand -hex 16)
log=$(mktemp -d)
started=()

finish() {
    local status=$?
    for process in "${started[@]}"; do
        # The command and the server that it has started.
        pkill -P "$process" 2>/dev/null || true
        kill "$process" 2>/dev/null || true
    done
    if [ "$status" != 0 ]; then
        tail -n 20 "$log"/*.log
    fi
    rm -rf "$log"
}
trap finish EXIT

grep -qx 'APP_ENV=local' "$backend/.env" || { echo "Only for a local setup: $backend/.env" >&2; exit 1; }
if (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null; then
    echo "Something else uses port $port. Set MEDOVA_CONTRACT_PORT." >&2
    exit 1
fi

cd "$backend"
MEDOVA_PHONE=$phone MEDOVA_PASSWORD=$password python3 "$package/tool/administrator.py"

php artisan serve --host=127.0.0.1 --port="$port" --no-reload >"$log/serve.log" 2>&1 &
started+=($!)
php artisan queue:work --sleep=0.2 >"$log/queue.log" 2>&1 &
started+=($!)
curl --noproxy '*' -fsS -o /dev/null --retry 40 --retry-delay 1 --retry-connrefused "http://127.0.0.1:$port/api/v1/health"

cd "$package"
flutter test test/contract_test.dart \
    --dart-define=server="http://127.0.0.1:$port" \
    --dart-define=messages="$backend/storage/app/private/dev-codes.log" \
    --dart-define=phone="$phone" \
    --dart-define=password="$password"
