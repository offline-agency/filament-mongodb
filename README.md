# Filament MongoDB

Build Filament 5 panels on MongoDB with native Eloquent resources or opt into synchronised writes for resources that maintain embedded copies.

[![View continuous integration results for main](https://github.com/offline-agency/filament-mongodb/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/offline-agency/filament-mongodb/actions/workflows/ci.yml?query=branch%3Amain)
[![View automated release runs](https://github.com/offline-agency/filament-mongodb/actions/workflows/release.yml/badge.svg?branch=main)](https://github.com/offline-agency/filament-mongodb/actions/workflows/release.yml)
[![Pest 5 parallel tests](https://img.shields.io/badge/Pest_5-parallel-24445c)](#tests-and-quality-gates)
[![Required source line coverage is 100 percent](https://img.shields.io/badge/coverage_gate-100%25-24445c)](scripts/verify-coverage.php)
[![Larastan analysis at level 10](https://img.shields.io/badge/Larastan-level_10-24445c)](phpstan.neon.dist)
[![Laravel Pint code style](https://img.shields.io/badge/code_style-Laravel_Pint-24445c)](pint.json)

- [Install the package and register a Filament panel](#installation).
- [Use native MongoDB models](#standard-path) or [configure synchronised resources](#synchronised-resources).
- [Recover an interrupted deletion](#recover-an-interrupted-deletion).
- [Run the tests and quality checks](#tests-and-quality-gates) or [publish and recover releases](#releases).

## Package requirements and test matrix

| Component | Version used by the package or CI |
| --- | --- |
| PHP | 8.4 and 8.5 for package tests, 8.6 for the blog consumer |
| Laravel and Pest | Laravel 13 with Pest 5 in parallel. Laravel 12 uses Pest 4 for compatibility with its Testbench dependencies. |
| Filament | 5.12.1 minimum. The standard consumer also resolves the latest compatible 5.x. |
| MongoDB | MongoDB server 8.0, PHP extension 2.5 and Laravel driver 5.12.2 in the reviewed combination |
| Livewire | 4.4.10 in the reviewed combination |
| Optional Auto Sync integration | `dev-develop#4083c96f5c64193189405c8d8110790a7364f3de` supplies typed integer keys. |

Use the [Composer manifest](composer.json) for installable version constraints. Each [published release](https://github.com/offline-agency/filament-mongodb/releases) includes a `manifest.json` listing its resolved dependency versions and exact Auto Sync revision. The CI job summary records the versions from each matrix run.

## Installation

```bash
composer require offline-agency/filament-mongodb
```

The service provider is discovered automatically.

For the sync path, also install Auto Sync. It has no stable release with this API yet, so require its `develop` branch explicitly, pinned to the tested commit. A root requirement with an explicit `dev-` version is allowed under `"minimum-stability": "stable"`.

```bash
composer require "offline-agency/laravel-mongo-auto-sync:dev-develop#4083c96f5c64193189405c8d8110790a7364f3de"
```

That commit keeps the BSON type of integer keys ([laravel-mongo-auto-sync#102](https://github.com/offline-agency/laravel-mongo-auto-sync/pull/102)). Until it is merged, a plain `dev-develop` does not contain it: string and `ObjectId` keys work, but Auto Sync refuses an integer `ref_id` before writing, and does not sync records or targets with integer keys. Once it is merged, `dev-develop` (or a later commit from the release notes) is enough.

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

Use ordinary Filament resources with `mongodb/laravel-mongodb` Eloquent models for forms, validation, policies and notifications. To search a table, pass `MongoSearch::using()` to `searchUsing()`. This generates a MongoDB query for the searchable columns. The optional Auto Sync package is only needed for [synchronised resources](#synchronised-resources).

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
- the search term is matched literally: regular expression metacharacters (`.`, `*`, `(`…) are escaped.

Column paths, resolved with Filament's own relationship detection (`getRelationshipName()`):

| Column | Query |
| --- | --- |
| `title` | the field |
| `metadata.city` (a raw sub-document, no relationship method) | the full dotted path in the document |
| `categories.name` (embedded relationship) | the path inside the stored copies |
| `author.name` (referenced relationship) | `whereHas('author', …)` on `name` |
| `author.company.name` (chain of referenced relationships) | nested `whereHas('author.company', …)` on `name` |

## Synchronised resources

Define `$items` and `$mongoRelation` on each Auto Sync model. In this example an article embeds the selected categories, and each category holds an inverse copy of the article. [Auto Sync model documentation](https://github.com/offline-agency/laravel-mongo-auto-sync#readme)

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

### Form state and synchronised writes

Filament runs unchanged up to the write:

- form state and `mutateFormData*` hooks;
- validation (including Select `in` rules);
- authorisation;
- the tenancy `creating` observer;
- notifications and redirects.

The page traits use `handleRecordCreation()` and `handleRecordUpdate()` for persistence. The edit trait checks relationship components before Filament reads the form state. The synced actions set the action's `using()` process.

- **Partial requests.** Each create or update is a single Auto Sync call with `request_type: partial`.
- **Omitted key.** A field or relationship absent from the form state (another page, a hidden or non-dehydrated field) is kept as stored. Its target copies are still refreshed.
- **Unchanged.** Sending the same ids keeps the links.
- **Explicit clear.** `[]`, `null` or `''` clears the relationship and removes the copies.
- **No double save.**
  - A form component with `->relationship()` on an Auto Sync relationship is refused before writing, because Filament would save it a second time outside Auto Sync.
  - A field that is neither in `$items` nor in `$mongoRelation` is refused, because Auto Sync would drop it silently.
- **Errors.** A failed write propagates. Filament shows no success notification.
#### Select values and embedded copies

For `EmbedsOne` and `EmbedsMany` with a target, a form field can hold a single ID, a list of IDs, a document with `ref_id`, or a list of those documents. JSON representations and documents keyed by Repeater item are accepted. IDs may be strings, integers or `ObjectId` values.

The bridge resolves all selected IDs in one scoped query and rebuilds each mini-document from the stored target. Duplicate IDs keep their first position. An ID outside the target query, a missing or invalid `ref_id`, and multiple distinct IDs for an `EmbedsOne` produce a field error. Target-less relationships accept their documents or JSON as provided.

A BSON integer `123` and a BSON string `"123"` are distinct targets. Typed JSON selects the matching type. Filament may coerce a decimal select value to an integer, so an ordinary form value matches whichever type the target query grants. If both are visible, supply typed JSON or narrow the Resource query. A leading-zero key such as `"0123"` remains a string.

### Delete a synchronised record

The bridge checks the `onParentDelete` policies, loads the attributes required for cleanup and journals the deletion in the record's MongoDB database. This also applies when a Filament table only selects list columns such as `id` and `title`. The bridge calls the record's own `delete()` so model events, vetoes and Auto Sync queue settings apply.

After the source is deleted, the bridge records that fact in the journal. It removes the inverse copies and any referenced children configured to be deleted with the source. For example, deleting a category also clears `primary_category` on articles that still refer to that category. It closes the journal after checking the referenced children. In background mode, Laravel processes inverse removals through the queue.

- A `deleting` listener can veto the source deletion. Filament reports the failure and the original relationships are preserved.
- If a `deleted` listener throws after deleting the source, the bridge attempts cleanup before propagating the exception.
- If a child vetoes deletion, the bridge reports `IncompleteDeletionException` with the relationship and remaining keys. Bulk deletion counts the affected record as failed.
- The package supports soft deletion. The synchronized Resource refuses restore and force-delete actions.

### Recover an interrupted deletion

Run the preview first. It lists the model, key, status, attempt count and any recorded error.

```bash
php artisan filament-mongodb:resume-deletions --dry-run
```

When the cause of the interruption is resolved, resume pending operations in the current database. The command processes the oldest entries first. It reconstructs the source from the journal, so the source can already be gone.

```bash
php artisan filament-mongodb:resume-deletions
```

For a named connection, choose `--connection`. When a context resolver switches the database behind a connection name, pass `--tenant` for each database you want to scan. The journal stores the context captured for Auto Sync jobs and replays cleanup inside that context.

```bash
php artisan filament-mongodb:resume-deletions --connection=tenant
php artisan filament-mongodb:resume-deletions --tenant=acme --tenant=globex
```

| What the command reports | What to do |
| --- | --- |
| `in progress` or `changed, skipped` | Another operation owns or has updated the entry. Let it finish. |
| `failed` | Read the saved exception and correct its cause. Run the command again. A vetoed child must allow deletion before cleanup can finish. |
| `not deleted` | The source is still present after an interrupted operation. Check whether a paused worker can still delete it. Once all such workers are stopped, use `--forget-not-deleted` to discard confirmed abandoned entries. |
| `IncompleteDeletionException` reports a replacement document or a surviving BSON key twin | Cleanup retains its evidence. Compare the original snapshot, the current record, inverse references and children. Resolve ownership and make identities unambiguous before resuming. `--forget-not-deleted` also preserves a replacement conflict. |
| `finished` or `finished, taken over` | Cleanup ran. With `finished, taken over`, the newer operation still owns the entry. |

For background sync, configure durable failed-job storage. Once a removal job has been dispatched, Laravel handles subsequent failures. Use `php artisan queue:failed` to inspect failed jobs and `php artisan queue:retry` for the one you want to retry. A queue dispatch failure keeps the deletion journal available.

#### Journal identity and worker leases

`filament_mongodb_pending_deletions` stores the model class and raw BSON key, connection and tenant context, Resource, attributes, operation, status, lease expiry, attempts, timestamps and any error. A durable `source_deleted` marker distinguishes confirmed deletions. When a deletion takes over an entry left by an earlier operation that never confirmed its delete, the earlier snapshot is kept under `superseded`: that operation may have deleted a different generation of the same key before stopping, and the cleanup also removes that generation's copies once the key is gone. The class and typed key identify the entry. The integer `123` and string `"123"` have separate entries. Recovery reads the stored key type. The command also recognises journal entries created by previous versions.

Each operation conditionally claims its entry. An active lease protects it from another deletion or resume. An expired lease can be taken over, and only the owner can close the entry or mark it failed. Configure `filament-mongodb.deletion_lease_seconds` in `config/filament-mongodb.php` above your longest expected deletion, including cleanup. The default is 600 seconds. A duplicate bulk deletion during a valid lease is reported as a failed record.

MongoDB collections created by another client may contain both a BSON string made of 24 hexadecimal characters and a BSON `ObjectId` with that spelling. Synced updates and deletions refuse a literal string key in that format. They also refuse an `ObjectId` with an existing literal string twin because the inverse reference cannot identify which record owns it. Ordinary generated `ObjectId` values and unambiguous custom string keys remain supported.

### Tenant and model connections

With `BelongsTo` tenant ownership, Filament applies its tenant scope to edits and deletes and populates ownership on creation. The bridge refuses other ownership types and nested resources with a parent record.

An Auto Sync target declared on the same connection as the source model follows the source record's actual connection, including `setConnection()`. A target declared on a distinct connection uses its own database. If the panel has a Resource for the target, its `getEloquentQuery()` must select that effective connection and apply the Resource's visibility rules. A connection mismatch raises `AutoSyncConfigurationException` before a write. When the panel has no target Resource, the bridge applies the target model's global scopes on the effective connection. Livewire 4 reloads a page's record on its model's default connection between requests, so an edit page for a record loaded with `Model::on()` needs the model's connection, or the default connection, to resolve to that tenant.

The bridge also reloads records that Auto Sync marks as embedded children while eager-loading a table column such as `categories.name`. This lets the action address the stored parent document by key.

### Entry points and limits

| Entry point on a synchronised Resource | Behaviour |
| --- | --- |
| Create / Edit pages with the traits | Auto Sync |
| `SyncedDeleteAction` (header, table row) | `destroyWithSync()` |
| `SyncedDeleteBulkAction` | Deletes each selected record and reports individual failures. Synchronised Resources require fetched records. |
| Create / Edit pages without the traits | refused while the panel serves |
| Modal `CreateAction` / `EditAction` (ManageRecords, relation managers), `ReplicateAction`, plain `DeleteAction` / `DeleteBulkAction`, `ForceDelete*`, `Restore*` | refused when mounted or called, before writing |
| Edit page `save()` and `saveFormComponentOnly()`, modal `EditAction`, when the form has a component with `->relationship()` on an Auto Sync relationship | refused before Filament saves any relationship |
| Relation manager `AssociateAction`, `DissociateAction`, `DissociateBulkAction` (also with `->fetchSelectedRecords(false)`) on a synchronised model | refused before writing the foreign key |
| Inline-editable columns (`TextInputColumn`, `ToggleColumn`, `SelectColumn`, `CheckboxColumn`) | refused before saving, for every scalar record key (`ObjectId` string, integer, leading-zero string) |
| Relation managers of a synchronised Resource | their own record writes are not synchronised; their actions on a synchronised model are refused |
| Custom actions that call `save()` / `delete()` yourself | not intercepted: call Auto Sync yourself |

On a standard Resource, `SyncedDeleteBulkAction::make()->fetchSelectedRecords(false)` uses Filament's selected-records query. An integer result gives the deleted count. A `false` result or exception reports failure. For other results, the bridge counts remaining selected records to work out how many were deleted.

The bridge installs the guards at these Filament entry points.

- **Actions.** The bridge listens to Filament's `ActionCalling` event, which `callMountedAction()` dispatches after authorisation and validation and before the action saves its form relationships or runs its action function. Every way Filament runs an action passes there: modal or not, the exposed helpers such as `mountTableAction()`, nested actions and relation managers.
- **Edit pages.** `EditsWithMongoAutoSync` checks the form in `save()` and `saveFormComponentOnly()` before Filament's `getState()` saves the relationships. A page that redeclares one of these methods must call `parent::`.
- **Columns.** Inline column edits are refused in Livewire's `call` hook before `updateTableColumnState()`.
- **Your own hooks.** Filament's `before()` and `beforeStateUpdated()` hooks stay yours: replacing them does not disable a refusal.
- **Your own write.** An action whose action function or `using()` you replace writes your own way. Call Auto Sync there yourself.

Outside a Resource page (relation managers, widgets), a model is treated as synchronised when any Resource of the current panel for that model implements the contract, even if a native Resource for the same model is registered first.

Embedded and referenced relationships:

- Tested: `EmbedsMany` and `EmbedsOne` with a target (ids in a Select), `HasMany` without target (managed by a native relation manager), a referenced `BelongsTo` on the standard path (`->relationship()`), and an embedded list through a Repeater.
- Not supported in the sync path: editing a target-less embedded relationship from the form (send documents yourself), and `->relationship()` fields on Auto Sync relationships.
- `updateWithSync()` may reorder the target copies, and it rewrites the copies even when nothing changed (a no-op save costs the same writes as an update; see the benchmark).

## Supported operations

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
| Referenced `BelongsTo` with `->relationship()`, embedded list via Repeater | native | Use a plain field for an Auto Sync relationship. |
| Relation managers (`HasMany`) | native | native (no sync) |
| Embedded copies on targets (`EmbedsMany` / `EmbedsOne`) | Application-managed | The bridge converts form IDs to embedded copies and back. |
| Tenancy with `BelongsTo` ownership | native | native observer + bridge guard |

## Tests and quality gates

From the package checkout, install development dependencies with `composer install`. Use a MongoDB test instance. The suite clears its test databases. Set `MONGODB_URI` to the test server, or use the default `mongodb://127.0.0.1:27017`. The primary suite uses Pest 5 in parallel with separate MongoDB databases for its workers. The Laravel 12 compatibility jobs run the same tests with Pest 4.

| Check | Command | Passing result |
| --- | --- | --- |
| Composer manifest | `composer validate --strict` | Composer validates the manifest and lock. |
| Laravel Pint | `composer lint:check` | The code follows the project's formatting rules. |
| Larastan | `composer stan` | PHPStan with Larastan reports zero errors at level 10. |
| Unit, feature and release tests | `composer test` | All parallel workers complete successfully. |
| Exact source line coverage | `composer test:coverage` | The combined Clover report covers every executable line in `src/`. |

Coverage requires PCOV or Xdebug in coverage mode. The **100% badge states the required threshold**. The [CI runs on main](https://github.com/offline-agency/filament-mongodb/actions/workflows/ci.yml?query=branch%3Amain) provide the measured result for each commit. Open the coverage job for the covered and total line counts. The [Clover verifier](scripts/verify-coverage.php) checks each source file, its executable lines and the project totals before the workflow passes.

To use the repository's [PHP image with PCOV](docker/php.Dockerfile), build it and mount your checkout. The command below assumes that MongoDB is reachable at `host.docker.internal` from the container. Set `MONGODB_URI` to your test server if it uses another address.

```bash
docker build -t filament-mongodb-php -f docker/php.Dockerfile docker
docker run --rm -v "$PWD":/app -e MONGODB_URI=mongodb://host.docker.internal:27017 filament-mongodb-php composer test:coverage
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
- **Deletion journal.** A successful synchronised deletion normally performs three writes on `filament_mongodb_pending_deletions`. It opens the entry, records the source deletion and closes the entry. The benchmark reports these writes separately from the Auto Sync operations.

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

A pull request merged into `main` is eligible for one version tag and GitHub Release after CI passes on its exact merge commit. Each release includes the pull request notes and a `manifest.json` with the versions resolved on that commit. See the [package releases](https://github.com/offline-agency/filament-mongodb/releases).

### How automatic publication works

1. A push to `main` starts the [Release workflow](.github/workflows/release.yml). It runs CI against the pushed SHA and records its result in the `release/ci` commit status. When one push introduces several merged pull requests, a closed pull request event also validates each accepted merge below the tip of `main`. Fork contributions follow this process after their pull request is merged.
2. A single publisher walks the first-parent history of `main` after the highest existing version on that history. It confirms each merged pull request and checks its CI status. Direct pushes and pull requests merged into another branch are skipped. A missing check or an unsuccessful lookup stops publication at that commit.
3. For an eligible merge, the pull request label determines the next version. Use one of `release:major`, `release:minor` or `release:patch`. With no label the default is patch. Conflicting labels require correction before publication can continue.
4. For the current push, the workflow reserves the version on the tested SHA and invokes the [Offline Agency Conventional Release action](https://github.com/offline-agency/conventional-release-action/tree/ec74df5287edba2bd42e4a1f058948db4168bc2d). It checks the returned tag, completes the package release notes and attaches the manifest. Earlier eligible merges and interrupted publications are reconciled in merge order.

A duplicate run keeps an existing tag on its original commit and completes any missing release or asset. If two publishers encounter a tag conflict, the reconciler reads the tag again before allocating another version. The first release `v0.1.0` anchors the existing history.

### Preview or resume a release

Open the [Release runs and manual dispatch form](https://github.com/offline-agency/filament-mongodb/actions/workflows/release.yml) and select **Run workflow**.

| Operation | Inputs | Outcome |
| --- | --- | --- |
| Preview | Enable `dry_run` | Lists planned tags, merge SHAs and any reason for waiting. |
| Resume an interrupted publication | Leave `sha` empty | Reconciles pending merges and finishes missing release assets. |
| Recover a missed CI event or transient failure | Set `sha` to the merge commit | Runs CI on that commit, records its outcome and reconciles. |
| Skip a merge that a later merge fixes | Set `sha` to the failed merge and enable `supersede` | Marks the original merge permanently ineligible for a release so later eligible merges can proceed. |

A summary that contains `blocked=` identifies the merge and the reason. Wait for pending CI or re-run required checks. Correct conflicting release labels on the pull request, then dispatch with an empty SHA. An explicit maintainer supersede takes precedence over earlier CI outcomes. In its absence, any successful run for that SHA satisfies the CI status check.

To preview locally, set `GITHUB_REPOSITORY` and a read-only `GITHUB_TOKEN` that can read commits, pull requests, tags, releases and statuses.

```bash
git fetch origin main
php scripts/release/release.php reconcile --history .git --main origin/main --dry-run
```

The [release test suite](tests/Release) uses local Git repositories and a fake GitHub API. Run `vendor/bin/pest --testsuite=Release` to check version order, incomplete lookups, concurrent publication and recovery.

The [weekly compatibility workflow](.github/workflows/compatibility.yml) tests the blog consumer against Auto Sync's current `develop` branch and records its exact revision.

## License

This package uses the [MIT License](https://opensource.org/license/mit).
