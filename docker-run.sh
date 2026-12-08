#!/bin/bash
set -e

# Ensure Docker daemon is running locally (skip in GitHub Actions)
if [ -z "${GITHUB_ACTIONS:-}" ]; then
    if ! docker info >/dev/null 2>&1; then
        echo "Docker is not running. Please start Docker and try again." >&2
        exit 1
    fi
fi

# Prepare data for the database

# Refresh includes/ from inside the container if missing, empty, or stale (>12h since newest file).
needs_includes_refresh=false
if [ ! -d "includes" ]; then
    needs_includes_refresh=true
else
    newest_epoch=$(find includes -type f -exec stat -f %m {} + 2>/dev/null | sort -n | tail -1)
    if [ -z "$newest_epoch" ]; then
        needs_includes_refresh=true
    else
        now_epoch=$(date +%s)
        age_seconds=$(( now_epoch - newest_epoch ))
        if [ "$age_seconds" -gt $((720 * 60)) ]; then
            needs_includes_refresh=true
        fi
    fi
fi

# Build the test database from richmondsunlight.com's current deploy branch. (An existing MariaDB
# volume keeps its data; see deploy/build_database.sh for how to reload it.)
./deploy/build_database.sh

# Stand it up (build only if needed, then start)
docker compose up -d --build

# Wait for MariaDB to be available inside the container
echo "Waiting for MariaDB (rs_machine_db) to report healthy..."
until docker exec rs_machine_db healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do
    sleep 1
done

# Run the setup script (handles includes refresh inside container if needed)
if [ "$needs_includes_refresh" = true ]; then
    echo "Refreshing includes/ inside container via deploy/docker-setup.sh"
fi
docker exec rs_machine /home/ubuntu/rs-machine/deploy/docker-setup.sh

# Verify includes were populated (fail fast if setup did not complete).
if [ ! -d "includes" ] || [ -z "$(ls -A includes 2>/dev/null)" ]; then
    echo "includes/ is missing or empty after docker-setup.sh; please check container logs."
    exit 1
fi
