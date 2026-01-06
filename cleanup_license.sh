#!/bin/bash
CONTAINER_NAME="licensing_mariadb"

# Load credentials from .env
if [ -f .env ]; then
    export $(grep -v '^#' .env | xargs)
fi

# 1. Remove all non-Active entries
docker exec $CONTAINER_NAME mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -e "DELETE FROM licenses WHERE status != 'Active';"

# 2. Remove any records not synced for 90 days
docker exec $CONTAINER_NAME mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -e "DELETE FROM licenses WHERE last_sync < DATE_SUB(NOW(), INTERVAL 90 DAY);"

# 3. Optimize the database (MariaDB equivalent of VACUUM)
docker exec $CONTAINER_NAME mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -e "OPTIMIZE TABLE licenses;"

echo "Cleanup completed at $(date)"
