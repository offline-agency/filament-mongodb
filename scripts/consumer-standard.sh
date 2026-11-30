#!/usr/bin/env bash
# Installs the package in an isolated consumer without laravel-mongo-auto-sync and runs its tests.
#   scripts/consumer-standard.sh [work-dir]
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
work="${1:-$(mktemp -d)}"
rm -rf "$work/package" "$work/consumer"
mkdir -p "$work/package"
# the package as Composer would download it: tracked sources only, no vendor, no lock
rsync -a --exclude vendor --exclude build --exclude consumers --exclude composer.lock --exclude .git "$root/" "$work/package/"
cp -R "$root/consumers/standard" "$work/consumer"
cd "$work/consumer"
composer install --no-interaction --no-progress --prefer-dist
if composer show offline-agency/laravel-mongo-auto-sync >/dev/null 2>&1; then
    echo "Auto Sync is in the resolved graph of the standard consumer" >&2
    exit 1
fi
composer show --format=json | php -r '$p = array_column(json_decode(stream_get_contents(STDIN), true)["installed"], "version", "name"); foreach (["offline-agency/filament-mongodb", "filament/filament", "mongodb/laravel-mongodb", "laravel/framework", "livewire/livewire"] as $n) echo "$n {$p[$n]}\n";'
vendor/bin/pest
