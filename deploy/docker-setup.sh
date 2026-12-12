#!/bin/bash
set -euo pipefail

cd /home/ubuntu/rs-machine/

# Ensure required directories exist
mkdir -p includes

# Preserve local files before wiping includes.
backup_dir="/tmp/rs-machine"
# Emptied each time, so that nothing preserved by an earlier run is restored again.
rm -Rf "$backup_dir"
mkdir -p "$backup_dir"
if [ -d includes ] && [ -n "$(ls -A includes 2>/dev/null)" ]; then
    # Always preserve settings.local.inc.php if it exists
    if [ -f "includes/settings.local.inc.php" ]; then
        cp "includes/settings.local.inc.php" "$backup_dir"/
    fi

    # Preserve class.*.php files modified by hand: those that differ from the richmondsunlight.com
    # checkout they were copied from (before it's updated, below).
    for file in includes/class.*.php; do
        [ -f "$file" ] || continue
        source_file="richmondsunlight.com/htdocs/includes/$(basename "$file")"
        if [ -f "$source_file" ] && ! cmp -s "$file" "$source_file"; then
            echo "Keeping $file, which differs from richmondsunlight.com's." >&2
            cp "$file" "$backup_dir"/
        fi
    done
fi

# Get all functions from the main repo (clone or update to avoid wasteful downloads)
if [ ! -d "richmondsunlight.com" ]; then
    git clone -b deploy https://github.com/openva/richmondsunlight.com.git
else
    # The checkout may belong to another user (e.g. cloned on the CI runner by
    # build_database.sh, outside this container), which git otherwise refuses to touch.
    git config --global --add safe.directory "$PWD/richmondsunlight.com"
    # In a subshell, so that a failure can't leave us in the wrong directory. Keep going with the
    # copy we have, rather than failing over a network blip.
    if ! (cd richmondsunlight.com && git pull --ff-only --quiet); then
        echo "Could not update richmondsunlight.com; using the copy already here." >&2
    fi
fi

rm -Rf includes
mkdir -p includes

includes_source=""
if [ -d "richmondsunlight.com/htdocs/includes" ]; then
    includes_source="richmondsunlight.com/htdocs/includes"
elif [ -d "richmondsunlight.com/includes" ]; then
    includes_source="richmondsunlight.com/includes"
else
    echo "Could not locate includes/ in richmondsunlight.com checkout." >&2
    exit 1
fi

cp "$includes_source"/*.php includes/

# Restore preserved files if any.
if [ -d "$backup_dir" ] && [ -n "$(ls -A "$backup_dir" 2>/dev/null)" ]; then
    cp "$backup_dir"/class.*.php includes/ 2>/dev/null || true
    cp "$backup_dir"/settings.local.inc.php includes/ 2>/dev/null || true
fi

# Install Composer dependencies (only if needed)
if [ ! -d "vendor" ] || [ ! -f "vendor/autoload.php" ] || [ "composer.lock" -nt "vendor/autoload.php" ]; then
    echo "Installing Composer dependencies..."
    composer install
else
    echo "Composer dependencies up to date, skipping install"
fi

# Move over the settings file.
cp deploy/settings-docker.inc.php includes/settings.inc.php

# Add test data
cp deploy/tests/data/bills.csv cron/bills.csv
