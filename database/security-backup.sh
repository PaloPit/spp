#!/usr/bin/env bash
# Run only on a trusted backup machine outside the public web root.
# Arguments: private MySQL defaults file, database name, private backup directory.
set -euo pipefail
umask 077
if [[ $# != 3 ]]; then
  echo "Usage: $0 /private/mysql-backup.cnf database_name /private/backups" >&2
  exit 2
fi
config=$1
database=$2
destination=$3
[[ -f "$config" && "$database" =~ ^[A-Za-z0-9_]+$ ]] || exit 2
mkdir -p -- "$destination"
chmod 700 -- "$destination"
file="$destination/spp-$(date -u +%Y%m%d-%H%M%S).sql.gz"
temp=$(mktemp "$destination/.spp-backup.XXXXXX")
trap 'rm -f -- "$temp"' EXIT
mysqldump --defaults-extra-file="$config" --single-transaction --quick --skip-lock-tables --no-tablespaces --databases "$database" | gzip > "$temp"
gzip -t "$temp"
mv -- "$temp" "$file"
# Retain the most recent 30 days only after a fresh backup has succeeded.
find "$destination" -maxdepth 1 -type f -name 'spp-*.sql.gz' -mtime +30 -delete
printf 'Backup saved privately: %s\n' "$file"
