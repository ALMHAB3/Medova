#!/usr/bin/env bash
# Creates .env (Compose) and backend/.env (Laravel) with random local passwords.
# For development and CI only. Never overwrites an existing file.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."

for file in .env backend/.env; do
    if [[ -e $file ]]; then
        echo "$file already exists; nothing was changed." >&2
        exit 1
    fi
done

postgres=$(openssl rand -hex 24)
owner=$(openssl rand -hex 24)
app=$(openssl rand -hex 24)
audit=$(openssl rand -hex 24)
redis=$(openssl rand -hex 24)
key=$(openssl rand -base64 32)
archive_key=$(openssl rand -base64 32)
backup_key=$(openssl rand -hex 32)

sed -e "s|^POSTGRES_PASSWORD=.*|POSTGRES_PASSWORD=$postgres|" \
    -e "s|^MEDOVA_OWNER_PASSWORD=.*|MEDOVA_OWNER_PASSWORD=$owner|" \
    -e "s|^MEDOVA_APP_PASSWORD=.*|MEDOVA_APP_PASSWORD=$app|" \
    -e "s|^MEDOVA_AUDIT_PASSWORD=.*|MEDOVA_AUDIT_PASSWORD=$audit|" \
    -e "s|^REDIS_PASSWORD=.*|REDIS_PASSWORD=$redis|" \
    -e "s|^BACKUP_CIPHER_KEY=.*|BACKUP_CIPHER_KEY=$backup_key|" \
    .env.example > .env

# The archive belongs to one database, so each clone has its own.
sed -e "s|^APP_KEY=.*|APP_KEY=base64:$key|" \
    -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$app|" \
    -e "s|^DB_OWNER_PASSWORD=.*|DB_OWNER_PASSWORD=$owner|" \
    -e "s|^DB_AUDIT_PASSWORD=.*|DB_AUDIT_PASSWORD=$audit|" \
    -e "s|^AUDIT_ARCHIVE_KEY=.*|AUDIT_ARCHIVE_KEY=base64:$archive_key|" \
    -e "s|^AUDIT_ARCHIVE_PATH=.*|AUDIT_ARCHIVE_PATH=$HOME/.local/share/medova/audit-archive-$(pwd -P | sha256sum | cut -c1-8)|" \
    -e "s|^REDIS_PASSWORD=.*|REDIS_PASSWORD=$redis|" \
    backend/.env.example > backend/.env

echo "Created .env and backend/.env."
