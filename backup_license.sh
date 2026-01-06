#!/bin/bash
# Configuration
CONTAINER_NAME="licensing_mariadb"
BACKUP_DIR="./licensing_data/backups"
DATE=$(date +%Y-%m-%d_%H%M%S)
BACKUP_FILE="$BACKUP_DIR/license_backup_$DATE.sql"

# Load credentials from .env
if [ -f .env ]; then
    export $(grep -v '^#' .env | xargs)
fi

# Create backup directory if it doesn't exist
mkdir -p "$BACKUP_DIR"

# Run MariaDB dump via Docker
docker exec $CONTAINER_NAME mariadb-dump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" > "$BACKUP_FILE"

# Compress the backup
gzip "$BACKUP_FILE"

# Keep only the last 30 days of backups
find "$BACKUP_DIR" -type f -name "*.gz" -mtime +30 -delete

echo "Backup completed: $BACKUP_FILE.gz"
