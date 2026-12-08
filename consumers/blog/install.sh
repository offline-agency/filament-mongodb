#!/usr/bin/env bash
# Installs this package into an isolated checkout of offline-agency/laravel-mongodb-blog (the sync-path consumer)
# and adds the Filament integration of consumers/blog/overlay.
#
#   consumers/blog/install.sh <work-dir> [blog-ref]
#
# Environment: PHP (default php), COMPOSER (default composer), BLOG_REPOSITORY,
#   TELESCOPE=installed|absent (default installed): laravel/telescope as a dev dependency of the blog, or not at all,
#   AUTO_SYNC (default: the tested commit documented in the README): the Auto Sync version required by the blog.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
work="$1"
ref="${2:-12962e7053066fa7c7e89a2ea9d7bb96c72a88d1}"
php="${PHP:-php}"
composer=("$php" "$(command -v "${COMPOSER:-composer}")")
repository="${BLOG_REPOSITORY:-https://github.com/offline-agency/laravel-mongodb-blog}"

rm -rf "$work/blog" "$work/package"
mkdir -p "$work/package"
rsync -a --exclude vendor --exclude build --exclude consumers --exclude composer.lock --exclude .git "$root/" "$work/package/"

git clone --quiet "$repository" "$work/blog"
git -C "$work/blog" checkout --quiet "$ref"
cd "$work/blog"

"$php" -r '
    $file = "composer.json";
    $json = json_decode(file_get_contents($file), true);
    array_unshift($json["repositories"], ["type" => "path", "url" => $argv[1], "options" => ["symlink" => false, "versions" => ["offline-agency/filament-mongodb" => "0.0.0-dev"]]]);
    file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
' "$work/package"

"${composer[@]}" config --no-plugins allow-plugins.pestphp/pest-plugin true
"${composer[@]}" install --no-interaction --no-progress --quiet
"${composer[@]}" require --no-interaction --no-progress -W filament/filament:^5.0 offline-agency/filament-mongodb:0.0.0-dev "offline-agency/laravel-mongo-auto-sync:${AUTO_SYNC:-dev-develop#4083c96f5c64193189405c8d8110790a7364f3de} as 4.0.0"
"${composer[@]}" require --dev --no-interaction --no-progress -W "phpunit/phpunit:^13.4" pestphp/pest:^5.0 pestphp/pest-plugin-laravel:^5.0 pestphp/pest-plugin-livewire:^5.0 pestphp/pest-plugin-browser:^5.0

# the Filament integration, as an application developer would write it
cp -R "$root/consumers/blog/overlay/." .
[ -f .env ] || cp .env.example .env
grep -q '^APP_KEY=base64' .env || "$php" artisan key:generate --no-interaction >/dev/null
"$php" "$root/consumers/blog/patch.php" .

"$php" artisan filament:assets --no-interaction >/dev/null

if [ "${TELESCOPE:-installed}" = "installed" ]; then
    "${composer[@]}" require --dev --no-interaction --no-progress laravel/telescope:^5.29
    "$php" artisan telescope:install --no-interaction >/dev/null
    cp -R "$root/consumers/blog/overlay-telescope/." .
    "$php" "$root/consumers/blog/telescope-patch.php" .
    touch database/telescope.sqlite
    "$php" artisan migrate --no-interaction --force --database=telescope --path="$(ls database/migrations/*_create_telescope_entries_table.php)" >/dev/null
fi

# the browser driver of pestphp/pest-plugin-browser
npm install --no-save --no-audit --no-fund --silent "playwright@${PLAYWRIGHT_VERSION:-1.65.1}"
npx playwright install ${PLAYWRIGHT_INSTALL_FLAGS:-} chromium >/dev/null
"${composer[@]}" dump-autoload --quiet

# what was tested: the blog commit and the locked versions (with the exact commit of each VCS package)
{
    echo "blog $(git rev-parse HEAD)"
    "$php" -r '
        $lock = json_decode(file_get_contents("composer.lock"), true);
        foreach (array_merge($lock["packages"], $lock["packages-dev"]) as $p) {
            if (in_array($p["name"], ["offline-agency/filament-mongodb", "offline-agency/laravel-mongo-auto-sync", "filament/filament", "livewire/livewire", "laravel/framework", "mongodb/laravel-mongodb", "pestphp/pest", "laravel/telescope"], true)) {
                echo $p["name"], " ", $p["version"], " ", $p["source"]["reference"] ?? $p["dist"]["reference"] ?? "-", "\n";
            }
        }'
} | tee "$work/consumer-versions.txt"
