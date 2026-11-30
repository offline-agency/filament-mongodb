# Filament MongoDB

Filament 5 panels on MongoDB, with two paths:

- **Standard path.** Resources on `mongodb/laravel-mongodb` models use Filament's own Eloquent flow: forms, validation, policies, queries, notifications and the page lifecycle are Filament's. The package adds one class you opt into, `MongoSearch`, because Filament's table search builds a SQL `LIKE` clause. [`offline-agency/laravel-mongo-auto-sync`](https://github.com/offline-agency/laravel-mongo-auto-sync) is not required and is never loaded.
- **Sync path (opt-in).** A Resource that implements `SyncsWithMongoAutoSync`, in a panel with `FilamentMongoDBPlugin::make()->autoSync()`, writes through Auto Sync's `storeWithSync()`, `updateWithSync()` and `destroyWithSync()`, so the embedded copies on the target documents stay in sync. Only the write boundary changes. Every other Resource in the same panel keeps the standard path.

## Tested combination

The package is tested against exactly one combination. The CI runs it on every pull request.

| Component | Version |
| --- | --- |
| PHP | 8.4, 8.5 (package); 8.6 (blog consumer) |
| Laravel | 13.44 (lock), 12.74 (CI matrix) |
| Filament | 5.12.1 (lock), 5.12.2 (consumers) |
| Livewire | 4.4.10 |
| mongodb/laravel-mongodb | 5.12.2, `ext-mongodb` 2.5 |
| offline-agency/laravel-mongo-auto-sync | `dev-develop` at `2f7ce7aed0d8ee152ac1e29fe2757b74f2ee3166` |
| MongoDB server | 8.0 |

Anything outside this table is untested. The release notes name the exact Auto Sync commit of each release, and `manifest.json` attached to each release lists every resolved version.

## Installation

```bash
composer require offline-agency/filament-mongodb
```

The service provider is discovered automatically.

For the sync path, also install Auto Sync. It has no stable release with this API yet, so require its `develop` branch explicitly. A root requirement with an explicit `dev-` version is allowed under `"minimum-stability": "stable"`.

```bash
composer require offline-agency/laravel-mongo-auto-sync:dev-develop
```

To reproduce a tested state, pin the commit from the release notes, for example `dev-develop#2f7ce7aed0d8ee152ac1e29fe2757b74f2ee3166`.

### Panel registration

```php
use OfflineAgency\FilamentMongoDB\FilamentMongoDBPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->plugin(FilamentMongoDBPlugin::make()->autoSync()); // omit ->autoSync() on panels that only use the standard path
}
```

The panel needs Filament's default middleware, including `DispatchServingFilamentEvent`. The bridge checks the pages of the synchronised Resources while Filament is serving.

If `->autoSync()` is requested and Auto Sync is not installed, the panel refuses to register. A `SyncsWithMongoAutoSync` Resource refuses every write with a message that says what to install or configure:

- Auto Sync missing;
- plugin not enabled on the panel;
- model that is not an `MDModel`.

## Standard path

```php
use OfflineAgency\FilamentMongoDB\Tables\MongoSearch;

public static function table(Table $table): Table
{
    return $table
        ->columns([
            TextColumn::make('title')->searchable()->sortable(),
            TextColumn::make('author.name')->searchable(),
        ])
        ->searchUsing(MongoSearch::using()); // case-insensitive regex on the searchable columns
}
```

`MongoSearch` behaves like Filament's search:

- it uses the same word splitting and OR between columns;
- it skips hidden and non-searchable columns;
- a column's own `searchable(query: ...)` is kept;
- `relation.field` searches embedded relationships in place and referenced relationships with `whereHas`.

## Sync path: Article / Category

The models are Auto Sync models: `$items` and `$mongoRelation` as in Auto Sync's documentation.

```php
class Article extends MDModel
{
    protected $items = ['title' => [], 'body' => [], 'status' => []];

    protected $mongoRelation = [
        'categories' => [
            'type' => 'EmbedsMany', 'mode' => 'classic',
            'model' => MiniCategory::class,
            'modelTarget' => Category::class, 'methodOnTarget' => 'articles', 'modelOnTarget' => MiniArticle::class,
        ],
    ];

    public function categories() { return $this->embedsMany(MiniCategory::class); }
}

class Category extends MDModel
{
    protected $items = ['name' => [], 'slug' => []];

    protected $mongoRelation = [
        'articles' => [
            'type' => 'EmbedsMany', 'mode' => 'classic',
            'model' => MiniArticle::class,
            'modelTarget' => Article::class, 'methodOnTarget' => 'categories', 'modelOnTarget' => MiniCategory::class,
        ],
    ];

    public function articles() { return $this->embedsMany(MiniArticle::class); }
}
```

The Resource opts in with the contract, the pages use the two traits, and deletions use the synced actions.

```php
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteBulkAction;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tables\MongoSearch;

class ArticleResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Article::class;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required(),
            Textarea::make('body'),
            Select::make('status')->options(['draft' => 'Draft', 'published' => 'Published'])->required(),
            // a plain field holding ids: the bridge turns them into the MiniCategory copies
            Select::make('categories')->multiple()
                ->options(fn () => Category::query()->pluck('name', 'id')->all()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('title')->searchable(), TextColumn::make('categories.name')->searchable()])
            ->searchUsing(MongoSearch::using())
            ->recordActions([EditAction::make(), SyncedDeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([SyncedDeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListArticles::route('/'),
            'create' => CreateArticle::route('/create'),
            'edit' => EditArticle::route('/{record}/edit'),
        ];
    }
}

class CreateArticle extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = ArticleResource::class;
}

class EditArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = ArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncedDeleteAction::make()];
    }
}
```

- **Create** stores the article and adds a `MiniArticle` copy to each selected category.
- **Edit** updates the article and refreshes its copies. A selection change moves them.
- **Delete** removes the article and its copies.

`CategoryResource` is written the same way. A category rename propagates to the `MiniCategory` copies inside the articles.

### What the bridge does at the write boundary

Filament runs unchanged up to the write:

- form state and `mutateFormData*` hooks;
- validation (including Select `in` rules);
- authorisation;
- the tenancy `creating` observer;
- notifications and redirects.

The traits override only `handleRecordCreation()` and `handleRecordUpdate()`. The synced actions only set the action's `using()` process.

- **Partial requests.** Each create or update is a single Auto Sync call with `request_type: partial`.
- **Omitted key.** A field or relationship absent from the form state (another page, a hidden or non-dehydrated field) is kept as stored. Its target copies are still refreshed.
- **Unchanged.** Sending the same ids keeps the links.
- **Explicit clear.** `[]`, `null` or `''` clears the relationship and removes the copies.
- **Relationship values.** The form holds ids. The bridge reads the selected targets in one query and builds the mini documents Auto Sync expects. The query is the target Resource's `getEloquentQuery()` in the current panel (its tenant scope and your own restrictions), or the target model's query with its global scopes when the panel has no Resource for it. The target Resource is chosen with the same rule as above: a synchronised one wins over a native one. An id outside that query is a validation error on the field, even if the form's options listed it.
- **No double save.**
  - A form component with `->relationship()` on an Auto Sync relationship is refused before writing, because Filament would save it a second time outside Auto Sync.
  - A field that is neither in `$items` nor in `$mongoRelation` is refused, because Auto Sync would drop it silently.
- **Errors.** A failed write propagates. Filament shows no success notification.
- **Vetoed or failed delete.** At the tested commit `destroyWithSync()` removes the target copies and the referenced children before `delete()`, and ignores its result. The bridge therefore deletes in this order:
  1. It validates the `onParentDelete` policies, as `destroyWithSync()` does.
  2. It runs the record's own `delete()`. This fires the same events and Auto Sync observer jobs.
  3. Only if that succeeds, it calls `destroyWithSync()`, which removes the copies and the children. Its own `delete()` then finds the record gone.

  A vetoing or throwing `deleting` listener leaves the record, its copies and its children untouched. Filament reports a failure, or shows the exception.

  A `deleted` listener that throws after the record was deleted does not stop the cleanup: the copies and children are removed, then the exception is rethrown. A soft-deleted record (`SoftDeletes`) is deleted once.

  Soft deletes are covered only by this deletion test. Restore and force-delete actions are refused on synchronised Resources.
- **Tenancy.**
  - With a `BelongsTo` ownership, Filament's own `creating` observer keeps it and the tenant scope applies to the edit and delete lookups.
  - Any other ownership (for example `BelongsToMany`) is refused before the first write.
- **Nested resources.** A nested resource (parent record) is refused.
- **Upstream defect workaround.** At the tested Auto Sync commit, `EmbedsOneOrMany::match()` marks an eager-loaded parent (for example `with('categories')`, which Filament does for a `categories.name` column) as an embedded child. Its `delete()` then becomes a `$pull` on the whole collection and deletes nothing. Before writing, the bridge re-reads such a record by key. A regression test documents the defect.

### Entry points and limits

| Entry point on a synchronised Resource | Behaviour |
| --- | --- |
| Create / Edit pages with the traits | Auto Sync |
| `SyncedDeleteAction` (header, table row) | `destroyWithSync()` |
| `SyncedDeleteBulkAction` | `destroyWithSync()` per selected record. A partial failure is reported with Filament's bulk failure notification. Refused with `->fetchSelectedRecords(false)` (query delete). |
| Create / Edit pages without the traits | refused while the panel serves |
| Modal `CreateAction` / `EditAction` (ManageRecords, relation managers), `ReplicateAction`, plain `DeleteAction` / `DeleteBulkAction`, `ForceDelete*`, `Restore*` | refused when mounted or called, before writing |
| Inline-editable columns (`TextInputColumn`, `ToggleColumn`, `SelectColumn`, `CheckboxColumn`) | refused before saving |
| Relation managers of a synchronised Resource | their own record writes are not synchronised; their actions on a synchronised model are refused |
| Custom actions that call `save()` / `delete()` yourself | not intercepted: call Auto Sync yourself |

How the refusals are installed:

- **Actions.** Each guarded action's own action function is wrapped once the action is fully set up. Every way Filament runs an action ends there: modal or not, the exposed helpers such as `mountTableAction()`, nested actions and relation managers. The refusal runs after authorisation and before the write.
- **Columns.** Inline column edits are refused in Livewire's `call` hook before `updateTableColumnState()`.
- **Your own hooks.** Filament's `before()` and `beforeStateUpdated()` hooks stay yours: replacing them does not disable a refusal.
- **Your own write.** An action whose action function or `using()` you replace writes your own way. Call Auto Sync there yourself.

Outside a Resource page (relation managers, widgets), a model is treated as synchronised when any Resource of the current panel for that model implements the contract, even if a native Resource for the same model is registered first.

Embedded and referenced relationships:

- Tested: `EmbedsMany` and `EmbedsOne` with a target (ids in a Select), `HasMany` without target (managed by a native relation manager), a referenced `BelongsTo` on the standard path (`->relationship()`), and an embedded list through a Repeater.
- Not supported in the sync path: editing a target-less embedded relationship from the form (send documents yourself), and `->relationship()` fields on Auto Sync relationships.
- `updateWithSync()` may reorder the target copies, and it rewrites the copies even when nothing changed (a no-op save costs the same writes as an update; see the benchmark).

## Capabilities: native or bridge

Measured by the test suite on a real MongoDB, on both paths where the capability is shared.

| Capability | Standard path | Sync path |
| --- | --- | --- |
| Create, view, edit (form, validation, notifications) | native | bridge at the write (traits) |
| Delete: header, row, bulk | native | bridge (`Synced*` actions) |
| URL resolution with `ObjectId`, 404 on invalid or missing id | native | native |
| Custom string keys (`_id` = SKU) | native | native |
| Sort, filters (`SelectFilter`, query filters), pagination | native | native |
| Table search | bridge (`MongoSearch`) | bridge (`MongoSearch`) |
| Policies (viewAny, create, update, delete…) | native | native |
| Referenced `BelongsTo` with `->relationship()`, embedded list via Repeater | native | — |
| Relation managers (`HasMany`) | native | native (no sync) |
| Embedded copies on targets (`EmbedsMany` / `EmbedsOne`) | — | bridge (ids ↔ mini documents) |
| Tenancy with `BelongsTo` ownership | native | native observer + bridge guard |

## Tests and quality gates

The tests need a MongoDB server (`MONGODB_URI`, default `mongodb://127.0.0.1:27017`). Each test starts from an empty database.

```bash
composer validate --strict
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G      # Larastan, level max, all of src/, no baseline
vendor/bin/pest                                   # Unit, Feature, Release suites
vendor/bin/pest --coverage --coverage-clover=build/coverage/clover.xml   # needs PCOV or Xdebug
php scripts/verify-coverage.php build/coverage/clover.xml src            # exact 100% line coverage
```

- `verify-coverage.php` fails unless every PHP file under `src/` appears in the Clover report, including files no test loads.
- It also fails unless each file reports `covered == total` with no uncovered line, and the project totals equal the sum of the files.
- It never uses a rounded percentage.

Without a local PCOV, run the coverage job in `docker/php.Dockerfile`:

```bash
docker build -t filament-mongodb-php -f docker/php.Dockerfile docker
docker run --rm -v "$PWD":/app -e MONGODB_URI=mongodb://host.docker.internal:27017 filament-mongodb-php \
  sh -c 'vendor/bin/pest --coverage-clover=build/coverage/clover.xml && php scripts/verify-coverage.php build/coverage/clover.xml src'
```

### Consumers

- **`scripts/consumer-standard.sh [dir]`** installs the package with Composer into a minimal application without Auto Sync (`consumers/standard`).
  - It fails if Auto Sync appears in the resolved graph.
  - It tests panel boot, CRUD and search, and the diagnostics when a Resource or a panel asks for sync mode.
- **`consumers/blog/install.sh <dir> [blog-commit]`** installs the package into an isolated checkout of [`offline-agency/laravel-mongodb-blog`](https://github.com/offline-agency/laravel-mongodb-blog) and adds a Filament panel with an Article resource (`consumers/blog/overlay`).
  - Default commit: `12962e7`.
  - `TELESCOPE=installed|absent` adds Telescope as a dev dependency, or leaves it out.
  - It writes the resolved versions and commits to `consumer-versions.txt`.
- Then, in `<dir>/blog`:

  ```bash
  vendor/bin/pest tests/Feature/Filament tests/Browser   # Livewire + browser acceptance (Pest browser plugin)
  TELEMETRY_PROFILE=recording vendor/bin/pest tests/Telemetry
  TELESCOPE_ENABLED=false vendor/bin/pest tests/FilamentBenchmark
  ```

- **`consumers/blog/mutation-check.sh <dir>`** replaces the bridge's `updateWithSync()` with a plain save in a temporary copy.
  - The title-only scenarios must fail, and only on the inverse-copy title.
  - The original must pass.

### Benchmark

`tests/FilamentBenchmark` in the blog consumer:

- **Method.**
  - It runs the same operation through the direct Auto Sync call and through the Filament page: create, title change, no-op save and delete, with 1 and 25 references, in synchronous and background mode.
  - Every run starts from identical data.
  - The driver's command monitoring counts commands on the synchronised collections during the operation only. Writes are counted as batches and documents. Setup, login and telemetry are excluded.
  - In background mode it counts the dispatched `SyncTargetJob`s, then the worker's writes separately.
- **Gate.** The Filament path must send the same writes and dispatch the same jobs as the direct call.
- **Report.** Reads and timings (medians of 3 runs) are recorded in `storage/benchmark/filament-bridge.json`, without thresholds.
- **Telescope.** The benchmark refuses to run with Telescope recording.

### Telescope (blog consumer, dev dependency)

```bash
composer require --dev laravel/telescope
php artisan telescope:install
# Telescope keeps its entries in its own SQLite connection, not in the blog's MongoDB database:
php consumers/blog/telescope-patch.php .            # config/telescope.php -> connection "telescope"
touch database/telescope.sqlite
php artisan migrate --database=telescope --path=database/migrations/<timestamp>_create_telescope_entries_table.php
```

`App\Providers\TelescopeServiceProvider` (in `consumers/blog/overlay-telescope`) uses only Telescope's own APIs:

- it registers the SQLite connection;
- it hides sensitive parameters and headers;
- it redacts the same keys inside Livewire payloads (`components.*.updates`, `snapshot`), where dot-notation hiding cannot reach;
- it authorises `/telescope` through the `viewTelescope` gate (`TELESCOPE_VIEWERS`, comma-separated e-mails).

Locally, set `TELESCOPE_ENABLED=true` and open `/telescope/requests`. Saving an article in the Filament panel records a `POST /livewire…/update` request. With background sync, the `SyncTargetJob` it dispatched shows in the same batch as `pending`, then `processed` or `failed` once a worker runs it (`php artisan queue:work mongodb`).

`tests/Telemetry` checks three profiles:

- **recording:** request → job → worker outcome; a sentinel password absent from every stored entry, the Livewire login payload included; a failed job; the dashboard refused to a non-viewer;
- **installed but disabled:** nothing recorded, no routes;
- **absent:** Telescope not installed.

Boot, CRUD and the inverse copies run in every profile.

## Releases

A pull request merged into `main` is released by `.github/workflows/release.yml`.

1. **Trigger.** The workflow runs on `pull_request` `closed` into `main`. The job condition is `merged == true`.
2. **CI on the merge commit.** The full CI (`ci.yml`, as a reusable workflow) runs on `merge_commit_sha`. Only if it succeeds does the publish job (the only one with `contents: write`) create the tag and the GitHub release. The release has the notes and `manifest.json` (resolved versions and the exact Auto Sync Composer reference) attached.
3. **Version.**
   - Tags are `vMAJOR.MINOR.PATCH`. The first release is `v0.1.0`.
   - Otherwise the highest existing version tag is bumped by the pull request's label: `release:major`, `release:minor` or `release:patch`. Without a label the bump is patch.
   - Two different release labels fail the run with an explicit message.
   - Precedence: a tag already pointing at the merge commit (a rerun) wins over the label, and the label wins over the patch default.
4. **Safety.**
   - Tags are never moved or deleted.
   - The tag is created atomically: the API refuses an existing ref. After a refusal the tag is read again:
     - same commit: reused;
     - another commit: the next version is computed again, up to 5 attempts;
     - missing: the run fails as ambiguous.
   - A release that already exists is left as is. A rerun after a tag-only failure creates the missing release.
   - There is no workflow `concurrency` group, because it would cancel queued runs.
5. **Metadata.** Pull request title and body are read from the event file as data and written to a notes file. They never reach a shell command line.
6. **Forks.** A pull request from a fork gets a read-only `GITHUB_TOKEN` in `pull_request` workflows, so its merge cannot publish. Re-run the release for that merge from a branch of this repository: merge a follow-up pull request, or push the merge commit to a branch and open a pull request from it.

`vendor/bin/pest --testsuite=Release` exercises these rules with temporary git repositories and a local fake of the GitHub API:

- not merged, another branch, conflicting labels;
- first tag, bumps;
- rerun after only the tag, release already present;
- a race between two merges and two simultaneous runs;
- an ambiguous conflict;
- notes keeping the locked Auto Sync commit after `develop` moves.

Nothing is published by the tests.

`.github/workflows/compatibility.yml` runs weekly and on demand. It runs the blog consumer with Auto Sync updated to the current `develop` and records the tested commit. It is read-only and never releases.

## License

MIT
