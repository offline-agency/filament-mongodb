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
| Filament | 5.12.1 (lock and declared minimum), latest 5.x (standard consumer) |
| Livewire | 4.4.10 |
| mongodb/laravel-mongodb | 5.12.2, `ext-mongodb` 2.5 |
| offline-agency/laravel-mongo-auto-sync | `dev-develop#4083c96f5c64193189405c8d8110790a7364f3de` (the typed integer keys fix of [laravel-mongo-auto-sync#102](https://github.com/offline-agency/laravel-mongo-auto-sync/pull/102), not yet in `develop`) |
| MongoDB server | 8.0 |

Composer requires `filament/filament: ^5.12.1`. Every earlier 5.x release is affected by the Filament security advisories of 28 November 2026 (among them a mounted action authorization bypass), and Composer refuses to install those releases by default. The standard consumer runs on 5.12.1 and on the latest 5.x release, and checks that 5.12.0 is rejected by the constraint itself.

Anything outside this table is untested. The release notes name the exact Auto Sync commit of each release, and `manifest.json` attached to each release lists every resolved version.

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
- **Relationship values.** The form holds ids. The bridge reads the selected targets in one query and builds the mini documents Auto Sync expects. For an `EmbedsOne` / `EmbedsMany` relationship with a target, every representation is accepted and resolved the same way: a list of ids (strings, integers or `ObjectId`), one id, a document with `ref_id`, a list of such documents (also keyed by item, as a Repeater holds them), or any of these as a JSON string (a JSON list, object or single id). Only the `ref_id` of a document is read: its other fields are ignored and the copy is rebuilt from the stored target. Duplicates are removed keeping the first occurrence; an `EmbedsOne` with more than one distinct id, an empty or non-scalar reference, and a document without `ref_id` (including an empty JSON object) are errors: the values of such a document are never read as references. A relationship without a target (for example `HasMany` comments) keeps its documents or JSON as sent. The query is the target Resource's `getEloquentQuery()` in the current panel (its tenant scope and your own restrictions), or the target model's query with its global scopes when the panel has no Resource for it. The target Resource is chosen with the same rule as above: a synchronised one wins over a native one. An id outside that query is a validation error on the field, even if the form's options listed it.

  Keys keep their BSON type: the integer `123` and the string `"123"` are two targets, and the copy stores the `ref_id` with the type of the stored target (an `ObjectId` is shown in the form as its hexadecimal string, as before). In JSON (a JSON list, object or string), each id has its own type and is resolved as typed. In form state it has none: Filament's `Select` turns a decimal string without leading zeros into an integer, and the browser sends strings. Such a value therefore matches both the integer and the string key; when the target query holds only one of them, that one is selected, with its stored type (this also repairs a copy that an earlier version stored with the string form of an integer key); when it holds both, the value is ambiguous and refused before writing, with a validation error on the field. Exclude one twin from the target Resource's query, or send JSON, to select it. A string with a leading zero (`"0123"`) is always a string.
- **No double save.**
  - A form component with `->relationship()` on an Auto Sync relationship is refused before writing, because Filament would save it a second time outside Auto Sync.
  - A field that is neither in `$items` nor in `$mongoRelation` is refused, because Auto Sync would drop it silently.
- **Errors.** A failed write propagates. Filament shows no success notification.
- **Vetoed or failed delete.** At the tested commit `destroyWithSync()` removes the target copies and the referenced children before `delete()`, and ignores its result. The bridge therefore deletes in this order:
  1. It validates the `onParentDelete` policies, as `destroyWithSync()` does.
  2. It journals the deletion (see below).
  3. It runs the record's own `delete()`. This fires the same events and Auto Sync observer jobs.
  4. Only if that succeeds, it calls `destroyWithSync()`, which removes the copies and the children. Its own `delete()` then finds the record gone.
  5. It checks that no referenced child that the relationship deletes with the record is left (Auto Sync deletes children one by one and ignores a child's `delete()` that a `deleting` listener vetoed). Then it removes the journal entry.

  A child that is still there makes the deletion incomplete: the record is gone, the bridge throws `IncompleteDeletionException` naming the relationship and the keys of the children left, and the journal entry stays `failed` until a resume completes the cleanup (the bulk action counts that record as failed).

  A vetoing or throwing `deleting` listener leaves the record, its copies and its children untouched, and the journal entry is removed. Filament reports a failure, or shows the exception.

  A `deleted` listener that throws after the record was deleted does not stop the cleanup: the copies and children are removed, then the exception is rethrown. A soft-deleted record (`SoftDeletes`) is deleted once.

  Soft deletes are covered only by this deletion test. Restore and force-delete actions are refused on synchronised Resources.
- **Recovering an incomplete delete.** Deleting the record is irreversible, and the cleanup after it can still fail (a child's listener, the queue in background mode, the server, a stopped process). Before `delete()`, the bridge writes an entry to the `filament_mongodb_pending_deletions` collection of the record's own MongoDB connection: model class, key, connection, Resource, stored attributes, `status` (`deleting`, `cleaning`, `resuming`, `failed` or `not deleted`; `pending` for an entry written by an earlier version), `error`, `attempts`, the `operation` that owns it with its `lease_until`, `created_at` and `updated_at`. The entry is removed when the cleanup completes. An entry that remains is a deletion to finish:

  ```bash
  php artisan filament-mongodb:resume-deletions --dry-run            # list: Model [key] (status, attempts: N) — error
  php artisan filament-mongodb:resume-deletions                      # finish them, oldest first
  php artisan filament-mongodb:resume-deletions --connection=tenant  # another MongoDB connection
  php artisan filament-mongodb:resume-deletions --tenant=acme --tenant=globex  # Auto Sync context_resolver: each tenant's database
  php artisan filament-mongodb:resume-deletions --forget-not-deleted # also drop the entries kept as `not deleted`
  ```

  With an Auto Sync `context_resolver` (a database per tenant behind one connection name), the entry is written in the tenant's database with the context Auto Sync captures for its jobs (connection, database, tenant), and it is resumed inside that context. The command reads only the databases it is pointed at: without `--tenant` it warns that other tenants are not read.

  - Ownership. Each entry is owned by one operation at a time, the deletion that wrote it or the resume that claimed it, for a lease of `filament-mongodb.deletion_lease_seconds` (600 by default; set it in `config/filament-mongodb.php` above the longest deletion you expect, cleanup included). A resume claims an entry with one conditional update, only if the entry is still the one it listed and its lease has expired; otherwise it reports `in progress` (a deletion or another resume is running) or `changed, skipped` (another worker took or finished it). A deletion or resume only closes, or marks as failed, an entry it still owns, so a late worker cannot close a newer operation's entry (it reports `finished, taken over`). Several workers can therefore run the command at the same time. An entry written by an earlier version has no lease and is claimed at once. A deletion takes the entry the same way: while another deletion of the same record, or a resume of its entry, holds the lease, a second deletion is refused before anything is deleted, with `DeletionInProgressException` (in a bulk deletion, that record counts as failed). Without that, a second deletion that a listener vetoes would remove the first one's entry, and leave its cleanup with nothing to resume. A deletion that takes over an entry left by an earlier operation (its lease expired) and is then vetoed keeps that entry as `not deleted` instead of removing it, since the earlier deletion may still delete the record. A deletion that deletes its record after more than half of its lease takes its entry back only if it is still its own, gone, or left by an operation whose lease expired. An operation that holds the entry keeps it. The late deletion still runs the same idempotent cleanup, but it neither closes nor fails the entry.
  - Identity. The entry's `_id` is the record's class and stored key, with the key's BSON type, so MongoDB's unique `_id` index keeps a single entry per record even when several processes delete the same record at once; an `ObjectId` and its hexadecimal string, or `123` and `"123"`, get separate entries. An entry written by an earlier version keeps its `ObjectId` `_id` and is resumed by it.
  - `deleting`, `cleaning` or `resuming` with no error, past its lease: the process stopped between the journal and the end of the cleanup. If the record is gone, the cleanup runs again. If it is still stored, it was not deleted, and the entry is kept as `not deleted`, without a lease: a stored record is not proof that the deletion will never happen, since a deletion paused for longer than its lease may still delete it, and stop before its cleanup. Later runs read the record and write nothing while it is stored. Once it is gone, they finish the cleanup. Deleting the record again from the panel replaces the entry. Delete it again if you still want it gone, or run the command with `--forget-not-deleted` to drop these entries, once no deletion of these records can still be paused. A deletion that has deleted its record after more than half of its lease also writes its entry again, as `cleaning`, before its cleanup, unless another operation holds it (see Ownership).
  - `failed`: the cleanup threw; `error` holds the exception class and message. Fix the cause (for example start the queue), then resume.
  - Background mode: once the `SyncTargetJob` removals are dispatched, the entry is complete. A job that fails later is in Laravel's failed jobs (`php artisan queue:failed`) and is finished with `php artisan queue:retry`. This needs durable failed-job storage (`queue.failed.driver` other than `null`); the command warns when background sync is on without it, because such a job is then lost. The job reloads the source, so for a deleted record it only removes the copies, and a duplicate retry changes nothing. A dispatch that fails keeps the entry as `failed`.
  - Resuming rebuilds the record from the journaled attributes, so it works after a restart and with the record gone. It runs `destroyWithSync()` again and, in background mode, dispatches the `SyncTargetJob` removals again. Both are idempotent: Auto Sync removes only the copies and children that still reference the record, and a job for a deleted source only removes copies. A failure keeps the entry, with the new error, and the command exits non-zero. Schedule it (for example hourly) or run it after an incident.
  - An incomplete deletion (a vetoed child) is resumed like any other failure: while the veto holds, the resume fails again with the same error; once it is lifted, the resume deletes the child and closes the entry.
  - Cost: one upsert before and one delete after every synchronised deletion, one more upsert when the deletion took more than half of its lease, one upsert when a resume keeps an entry as `not deleted`, and one read per `HasMany` / `HasOne` relationship whose children are deleted with the record (the check that none is left). See the benchmark.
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
| `SyncedDeleteBulkAction` | `destroyWithSync()` per selected record. A partial failure is reported with Filament's bulk failure notification. Refused with `->fetchSelectedRecords(false)` (query delete). On a Resource without Auto Sync, `->fetchSelectedRecords(false)` deletes the selection with Filament's selected records query, as `DeleteBulkAction` does. The notification counts only what was deleted: a count returned by the query (a custom `onDelete()` handler's included) is used within the selection, `false` or an exception is a failure of the whole selection, and any other return value (`true`, `null`) is checked by counting the selected records that remain; if that count fails too, nothing is reported as deleted. |
| Create / Edit pages without the traits | refused while the panel serves |
| Modal `CreateAction` / `EditAction` (ManageRecords, relation managers), `ReplicateAction`, plain `DeleteAction` / `DeleteBulkAction`, `ForceDelete*`, `Restore*` | refused when mounted or called, before writing |
| Edit page `save()` and `saveFormComponentOnly()`, modal `EditAction`, when the form has a component with `->relationship()` on an Auto Sync relationship | refused before Filament saves any relationship |
| Relation manager `AssociateAction`, `DissociateAction`, `DissociateBulkAction` (also with `->fetchSelectedRecords(false)`) on a synchronised model | refused before writing the foreign key |
| Inline-editable columns (`TextInputColumn`, `ToggleColumn`, `SelectColumn`, `CheckboxColumn`) | refused before saving, for every scalar record key (`ObjectId` string, integer, leading-zero string) |
| Relation managers of a synchronised Resource | their own record writes are not synchronised; their actions on a synchronised model are refused |
| Custom actions that call `save()` / `delete()` yourself | not intercepted: call Auto Sync yourself |

How the refusals are installed:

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
- **Deletion journal.** The bridge's own bookkeeping on `filament_mongodb_pending_deletions` (one upsert before and one delete after each synchronised deletion) is reported separately, not inside the Auto Sync writes, so the gate still compares like with like.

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

Every pull request merged into `main` becomes one `vMAJOR.MINOR.PATCH` tag and GitHub release on its exact merge commit, in the order of the merges into `main` and only after CI succeeded on that commit. `.github/workflows/release.yml` does it in three steps.

1. **Plan.** `pull_request_target` `closed` into `main`, `merged == true`: the merge commit is `merge_commit_sha`.
2. **CI and record.** The full CI (`ci.yml`, as a reusable workflow) runs on the merge commit. Its result is stored as the `release/ci` commit status of that commit (`success` or `failure`). Statuses are never updated in place: the effective state is derived from every `release/ci` status of the commit, whatever order concurrent runs posted them in. A maintainer's supersede wins, then any success (a passing rerun is final, and a slow failed run that posts after it changes nothing), then the newest state.
3. **Reconcile.** One publisher at a time (`concurrency: release-publish`, a running publisher is never cancelled; a newer pending run replaces an older pending one and reconciles its merges too). Dry runs use their own group, so they never replace a pending publisher. It walks `main`'s first-parent history after the last released commit (the highest version tag in `main`; the anchor is `v0.1.0`):
   - a commit that is not the merge commit of a pull request merged into `main` (a direct push, a pull request into another branch) is skipped;
   - a merge commit the maintainers superseded (`release/ci` = `error`, see below) is never released and the walk goes past it;
   - a merge commit whose `release/ci` is not `success` stops the walk: it and every later merge wait, and the run reports `blocked=…` with a `::warning::` annotation;
   - otherwise it is tagged with the next version for its label (`release:major`, `release:minor`, `release:patch`; patch without a label; two different labels block the walk with an explicit reason), and the release is created with the notes and `manifest.json` (resolved versions and the exact Auto Sync Composer reference).

   A run for a later merge therefore releases the earlier ones first, or waits for them. Queue arrival order never decides.

**Safety.**

- Tags are never moved or deleted. A commit that is an ancestor of an already released commit is never released, so a higher version never lands on an older commit.
- Tag creation is atomic: the API refuses an existing ref. After a refusal the tag is read again: same commit, reused; another commit, a competing publisher advanced and the walk restarts from the new last release (up to 5 attempts); missing, the run fails as ambiguous.
- A duplicate event (the same merge delivered twice) finds the commit already tagged and only completes what is missing.
- An interrupted publication (tag created, release or `manifest.json` missing) is completed by the next run.

**Forks.** `pull_request_target` gives the run this repository's token also for a pull request from a fork. It only checks out commits that are already in `main` (the accepted merge commit, then `main` itself), never the pull request head, and pull request title and body are read from the event file as data: they never reach a shell command line.

**Recovery and dry run.** Actions → Release → Run workflow (`workflow_dispatch`):

- `sha` = a merge commit: runs CI on it, records the result, then reconciles. Use it when an event was missed or CI failed for a transient reason.
- `sha` empty: only reconciles. Use it after an interrupted publication.
- `sha` = a merge commit and `supersede` = true: no CI runs; the merge is recorded as superseded and never released, and the walk continues with the merges after it. Use it when CI fails deterministically on that commit and a later merge fixes `main`: CI on the old commit can never pass, so without this decision every later merge would wait.
- `dry_run` = true: records nothing and creates nothing; it lists `vX.Y.Z=<sha> #N (dry run)` for each merge that would be released and the `blocked=` reason, if any.

Locally, against the GitHub API (`GITHUB_REPOSITORY`, `GITHUB_TOKEN`):

```bash
git fetch origin main
php scripts/release/release.php reconcile --history .git --main origin/main --dry-run
```

**Reading a pending release.** `blocked=#N <sha>: CI on the merge commit has not reported yet` means the CI of that merge is still running or its event was missed: wait, or dispatch with that `sha`. `… is failure` means CI failed: if it was transient, re-run the failed run; once `release/ci` is `success`, the next run (or a dispatch without `sha`) releases it and every merge after it, in order. If the failure is real, merge the fix, then dispatch with the failed merge's `sha` and `supersede`: that merge gets no version, the fix and the merges after it are released in order. A labels reason means fixing the labels of that pull request, then dispatching without `sha`.

`vendor/bin/pest --testsuite=Release` exercises these rules with temporary git repositories and a local fake of the GitHub API: anchor at `v0.1.0`, merge order, two concurrent publishers, CI failing then passing, statuses posted in any order (also through the API), a superseded merge, duplicate delivery, interrupted publication, mixed labels, unmerged pull requests and other base branches, a fork-origin pull request, the dry run and the recovery dispatch. Nothing is published by the tests.

`.github/workflows/compatibility.yml` runs weekly and on demand. It runs the blog consumer with Auto Sync updated to the current `develop` and records the tested commit. It is read-only and never releases.

## License

MIT
