# Development

## Version matrix

| Component | Versions used by CI |
| --- | --- |
| PHP | 8.4, 8.5 and 8.6 for package tests (8.6 with Laravel 13 only: Pest 4, used for Laravel 12, stops at PHP 8.5), 8.6 for the blog consumer |
| Laravel and Pest | Laravel 13 with Pest 5 in parallel. Laravel 12 uses Pest 4 because of its Testbench dependencies. |
| Filament | 5.12.1 minimum. The standard consumer also tests the latest 5.x. |
| MongoDB | Server 8.0, PHP extension 2.5, `mongodb/laravel-mongodb` 5.12.2 |
| Livewire | 4.4 |
| Auto Sync | `dev-develop#4083c96f5c64193189405c8d8110790a7364f3de` |

[`composer.json`](../composer.json) holds the installable constraints. Each [published release](https://github.com/offline-agency/filament-mongodb/releases) includes a `manifest.json` with the exact versions it was tested with. The CI job summary lists the versions of each matrix run.

## Tests and quality checks

Run `composer install`, then point `MONGODB_URI` at a MongoDB test server (default `mongodb://127.0.0.1:27017`). The suite drops its own test databases, so do not use a server with real data. Parallel workers use separate databases.

| Check | Command | Passing result |
| --- | --- | --- |
| Composer manifest | `composer validate --strict` | The manifest and lock are valid. |
| Code style | `composer lint:check` | Laravel Pint finds nothing to change. |
| Static analysis | `composer stan` | Larastan reports zero errors at level 10. |
| Tests | `composer test` | All parallel workers pass. |
| Release tests | `vendor/bin/pest --testsuite=Release` | Version order, failed lookups, concurrency and recovery pass. |
| Coverage | `composer test:coverage` | Every executable line in `src/` is covered. |

Coverage needs PCOV or Xdebug. The 100% badge is the required threshold; the CI coverage job shows the measured line counts, and [`scripts/verify-coverage.php`](../scripts/verify-coverage.php) checks every source file.

To run coverage with the repository's [PHP image with PCOV](../docker/php.Dockerfile):

```bash
docker build -t filament-mongodb-php -f docker/php.Dockerfile docker
docker run --rm -v "$PWD":/app -e MONGODB_URI=mongodb://host.docker.internal:27017 filament-mongodb-php composer test:coverage
```

For PHP 8.6, build with `--build-arg PHP_VERSION=8.6` and run `composer test`. That image has no PCOV, which does not build on PHP 8.6 yet; coverage runs on 8.5.

## Consumer applications

These install the package the way a real application would.

- **Standard consumer:** `scripts/consumer-standard.sh [dir]` installs the package into a minimal app without Auto Sync (`consumers/standard`). It fails if Auto Sync appears in the dependencies, and tests panel boot, CRUD, search and the error messages for misconfigured sync. Set `FILAMENT_VERSION=5.12.1` to test the minimum Filament version.
- **Blog consumer:** `consumers/blog/install.sh <dir> [blog-commit]` installs the package into a checkout of [`laravel-mongodb-blog`](https://github.com/offline-agency/laravel-mongodb-blog) (default commit `12962e7`) with a Filament panel. `TELESCOPE=installed|absent` adds or leaves out Telescope. Resolved versions are written to `consumer-versions.txt`. Then, in `<dir>/blog`:

  ```bash
  vendor/bin/pest tests/Feature/Filament tests/Browser   # Livewire and browser tests
  TELEMETRY_PROFILE=recording vendor/bin/pest tests/Telemetry
  TELESCOPE_ENABLED=false vendor/bin/pest tests/FilamentBenchmark
  ```

- **Mutation check:** `consumers/blog/mutation-check.sh <dir>` replaces the bridge's `updateWithSync()` with a plain save in a temporary copy. The title-only scenarios must fail, only on the copy's title, and the original must pass.

## Benchmark

`tests/FilamentBenchmark` in the blog consumer compares the direct Auto Sync call with the Filament page for create, title change, no-op save and delete, with 1 and 25 references, in synchronous and background mode.

- Every run starts from the same data. MongoDB command monitoring counts only the commands on the synchronised collections during the operation.
- In background mode it counts the dispatched `SyncTargetJob`s, then the worker's writes separately.
- **Gate:** the Filament path must send the same writes and dispatch the same jobs as the direct call.
- Reads and timings (median of 3 runs) are saved to `storage/benchmark/filament-bridge.json`, without thresholds.
- A successful synchronised delete adds three journal writes (open, confirm, close), reported separately.
- The benchmark refuses to run while Telescope is recording.

## Telescope in the blog consumer

```bash
composer require --dev laravel/telescope
php artisan telescope:install
# keep Telescope's entries in SQLite, not in the blog's MongoDB database
php consumers/blog/telescope-patch.php .            # config/telescope.php -> connection "telescope"
touch database/telescope.sqlite
php artisan migrate --database=telescope --path=database/migrations/<timestamp>_create_telescope_entries_table.php
```

`App\Providers\TelescopeServiceProvider` (in `consumers/blog/overlay-telescope`) uses only Telescope's own APIs. It registers the SQLite connection, hides sensitive parameters and headers, redacts the same keys inside Livewire payloads, and limits `/telescope` to the `viewTelescope` gate (`TELESCOPE_VIEWERS`, comma-separated e-mails).

Locally, set `TELESCOPE_ENABLED=true` and open `/telescope/requests`. Saving an article records a `POST /livewire…/update` request. With background sync, its `SyncTargetJob` shows as `pending`, then `processed` or `failed` once a worker runs it (`php artisan queue:work mongodb`).

`tests/Telemetry` checks three profiles:

- **recording:** request, job and worker outcome; a test password never stored, including in the Livewire login payload; a failed job; the dashboard refused to a non-viewer.
- **installed but disabled:** nothing recorded and no routes.
- **absent:** Telescope not installed.

Boot, CRUD and the copies are tested in every profile.
