#!/usr/bin/env bash
# Installs the package in an isolated consumer without laravel-mongo-auto-sync and runs its tests.
#   scripts/consumer-standard.sh [work-dir]
# FILAMENT_VERSION=5.x.y pins filament/filament to that exact version (the lowest advertised one, for instance).
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
work="${1:-$(mktemp -d)}"
rm -rf "$work/package" "$work/consumer"
mkdir -p "$work/package"
# the package as Composer would download it: tracked sources only, no vendor, no lock
rsync -a --exclude vendor --exclude build --exclude consumers --exclude composer.lock --exclude .git "$root/" "$work/package/"
cp -R "$root/consumers/standard" "$work/consumer"
cd "$work/consumer"
if [ -n "${FILAMENT_VERSION:-}" ]; then
    composer require --no-update --no-interaction "filament/filament:${FILAMENT_VERSION}"
fi
composer install --no-interaction --no-progress --prefer-dist
if composer show offline-agency/laravel-mongo-auto-sync >/dev/null 2>&1; then
    echo "Auto Sync is in the resolved graph of the standard consumer" >&2
    exit 1
fi
php "$root/scripts/resolved-versions.php" offline-agency/filament-mongodb filament/filament mongodb/laravel-mongodb laravel/framework livewire/livewire
vendor/bin/pest --parallel --processes=2
