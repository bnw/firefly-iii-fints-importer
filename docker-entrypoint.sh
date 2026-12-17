#!/bin/sh
# Fix ownership of the mounted configuration volume at runtime.
# Bind mounts override the build-time chown, so data/configurations may be
# owned by the host user (often root) and not writable by www-data.
# This ensures the app (running as www-data under Apache) can write
# last-used.json and any user config files.

CONFIG_DIR="/opt/fints/firefly-iii-fints-importer/data/configurations"
APP_DIR="/opt/fints/firefly-iii-fints-importer/app/configurations"

# If running as root, fix ownership; otherwise ensure the dir exists & is writable.
if [ "$(id -u)" = "0" ]; then
    chown -R www-data:www-data "$CONFIG_DIR" "$APP_DIR" 2>/dev/null || true
else
    # Not root: create dirs if missing, best-effort
    mkdir -p "$CONFIG_DIR" "$APP_DIR" 2>/dev/null || true
fi

exec "$@"
