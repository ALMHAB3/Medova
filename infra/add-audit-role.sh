#!/usr/bin/env bash
# For a local setup from before the role medova_audit: adds it, its password, and the key and place of the audit archive.
# Changes nothing that is there already, so it may run again. A new setup gets all of this from dev-env.sh.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."

add() { # file, name, value: only if the file has no value for the name yet
    grep -q "^$2=." "$1" && return
    sed -i "/^$2=\$/d" "$1"
    [ -z "$(tail -c 1 "$1")" ] || echo >> "$1" # The last line may have no end.
    printf '%s=%s\n' "$2" "$3" >> "$1"
}

add .env MEDOVA_AUDIT_PASSWORD "$(openssl rand -hex 24)"
password=$(sed -n 's/^MEDOVA_AUDIT_PASSWORD=//p' .env)
add backend/.env DB_AUDIT_PASSWORD "$password"
add backend/.env AUDIT_ARCHIVE_KEY "base64:$(openssl rand -base64 32)"
add backend/.env AUDIT_ARCHIVE_PATH "$HOME/.local/share/medova/audit-archive-$(pwd -P | sha256sum | cut -c1-8)"

# Through standard input, so that the password is in no list of processes.
{
    printf "\\\\set audit_password '%s'\n" "$password"
    cat infra/postgres/audit-role.sql
} | docker compose exec -T db psql -q -U postgres -v ON_ERROR_STOP=1

echo "The role medova_audit is ready."
