# Synchronised resources

A synchronised Resource writes through [laravel-mongo-auto-sync](https://github.com/offline-agency/laravel-mongo-auto-sync#readme). When an article embeds its categories, each category also keeps a copy of the article, and the bridge keeps both sides up to date.

## Setup

The panel needs the plugin with `->autoSync()` and Filament's default middleware, including `DispatchServingFilamentEvent`. The bridge checks the pages of synchronised Resources while Filament is serving.

If something is missing, the bridge refuses instead of writing silently:

- With `->autoSync()` and no Auto Sync installed, the panel refuses to register.
- A `SyncsWithMongoAutoSync` Resource refuses every write when Auto Sync is missing, when the plugin is not enabled on the panel, or when its model is not an `MDModel`. The message says what to install or configure.

## Models

Define `$items` and `$mongoRelation` on each Auto Sync model. Here an article embeds the selected categories, and each category holds a copy of the article.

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

## Resource and pages

The Resource implements the contract, the pages use the two traits, and deletes use the synced actions.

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

What happens:

- **Create** stores the article and adds a `MiniArticle` copy to each selected category.
- **Edit** updates the article and refreshes its copies. Changing the selection moves them.
- **Delete** removes the article and its copies. See [Deletions and recovery](deletions.md).

`CategoryResource` is written the same way. Renaming a category updates the `MiniCategory` copies inside the articles.

## Form values

Filament works as usual up to the write: form state, `mutateFormData*` hooks, validation (including Select `in` rules), authorisation, the tenancy `creating` observer, notifications and redirects. The page traits only replace `handleRecordCreation()` and `handleRecordUpdate()`.

- **One call.** Each create or update is a single Auto Sync call with `request_type: partial`.
- **Omitted fields are kept.** A field missing from the form state (another page, a hidden or non-dehydrated field) keeps its stored value. Its copies are still refreshed.
- **Same ids, same links.** Sending the ids again keeps the links.
- **Clearing.** `[]`, `null` or `''` clears the relationship and removes the copies.
- **No double save.** A form component with `->relationship()` on an Auto Sync relationship is refused before writing, because Filament would save it a second time. A field that is neither in `$items` nor in `$mongoRelation` is refused, because Auto Sync would drop it silently.
- **Errors.** A failed write is reported and no success notification is shown.

### Select values and embedded copies

For `EmbedsOne` and `EmbedsMany` with a target, a field can hold:

- a single id or a list of ids;
- a document with `ref_id`, or a list of them;
- the JSON form of these, or documents keyed by Repeater item.

Ids can be strings, integers or `ObjectId` values. The bridge loads all selected targets in one scoped query and rebuilds each copy from the stored target. Duplicate ids keep their first position.

These produce a field error: an id outside the target query, a missing or invalid `ref_id`, and several different ids for an `EmbedsOne`. Relationships without a target accept their documents or JSON as given.

The integer `123` and the string `"123"` are different targets. Typed JSON selects the matching type. Filament may turn a numeric select value into an integer, so a plain form value matches whichever type the target query allows. If both are visible, send typed JSON or narrow the Resource query. A key with a leading zero, such as `"0123"`, stays a string.

## Tenants and connections

- With `BelongsTo` tenant ownership, Filament applies its tenant scope to edits and deletes and fills the owner on creation. Other ownership types and nested resources with a parent record are refused.
- A target declared on the same connection as the source follows the source record's actual connection, including `setConnection()`. A target declared on its own connection stays there.
- If the panel has a Resource for the target, its `getEloquentQuery()` must use that same connection and collection. Otherwise the bridge raises `AutoSyncConfigurationException` before writing. Without a target Resource, the bridge applies the target model's global scopes on the right connection.
- Livewire 4 reloads a page's record on its model's default connection between requests. An edit page for a record loaded with `Model::on()` therefore needs the model's connection, or the default connection, to point at that tenant.

When a table column such as `categories.name` eager-loads an embedded relationship, Auto Sync marks the loaded records as embedded children. The bridge reloads them so the action writes the stored document.

## Supported and refused actions

| Entry point on a synchronised Resource | Behaviour |
| --- | --- |
| Create and Edit pages with the traits | Written through Auto Sync |
| `SyncedDeleteAction` (header, table row) | `destroyWithSync()` |
| `SyncedDeleteBulkAction` | Deletes each selected record and reports individual failures. Requires fetched records. |
| Create and Edit pages without the traits | Refused while the panel serves |
| Modal `CreateAction` and `EditAction` (ManageRecords, relation managers), `ReplicateAction`, plain `DeleteAction` and `DeleteBulkAction`, `ForceDelete*`, `Restore*` | Refused when mounted or called, before writing |
| Edit page `save()` and `saveFormComponentOnly()`, modal `EditAction`, when the form has `->relationship()` on an Auto Sync relationship | Refused before Filament saves any relationship |
| Relation manager `AssociateAction`, `DissociateAction`, `DissociateBulkAction` (also with `->fetchSelectedRecords(false)`) on a synchronised model | Refused before writing the foreign key |
| Inline-editable columns (`TextInputColumn`, `ToggleColumn`, `SelectColumn`, `CheckboxColumn`) | Refused before saving, for every key type |
| Relation managers of a synchronised Resource | Their own record writes are not synchronised. Their actions on a synchronised model are refused. |
| Custom actions that call `save()` or `delete()` themselves | Not intercepted. Call Auto Sync yourself. |

How the guards are installed:

- **Actions.** The bridge listens to Filament's `ActionCalling` event. Filament dispatches it after authorisation and validation, and before the action saves form relationships or runs. Every way of running an action goes through it, including modals, `mountTableAction()`, nested actions and relation managers.
- **Edit pages.** `EditsWithMongoAutoSync` checks the form in `save()` and `saveFormComponentOnly()`. If your page overrides one of them, call `parent::`.
- **Columns.** Inline column edits are refused in Livewire's `call` hook before `updateTableColumnState()`.
- **Your hooks stay yours.** Replacing `before()` or `beforeStateUpdated()` does not disable a refusal.
- **Your own write.** If you replace an action's function or `using()`, you write your own way. Call Auto Sync there yourself.

Outside a Resource page (relation managers, widgets), a model counts as synchronised when any Resource for it in the current panel implements the contract, even if a native Resource for the same model is registered first.

## Relationship support

- Tested: `EmbedsMany` and `EmbedsOne` with a target (ids in a Select), `HasMany` without a target (with a native relation manager), a referenced `BelongsTo` on the standard path (`->relationship()`), and an embedded list through a Repeater.
- Not supported on the synchronised path: editing an embedded relationship without a target from the form (send documents yourself), and `->relationship()` fields on Auto Sync relationships.
- `updateWithSync()` may reorder the copies and rewrites them even when nothing changed. A no-op save costs the same writes as an update.

## Comparison of the two paths

Measured by the test suite on a real MongoDB.

| Capability | Standard path | Synchronised path |
| --- | --- | --- |
| Create, view, edit (form, validation, notifications) | Native | Bridge at the write (traits) |
| Delete: header, row, bulk | Native | Bridge (`Synced*` actions) |
| URL resolution with `ObjectId`, 404 on an invalid or missing id | Native | Native |
| Custom string keys (`_id` = SKU) | Native | Native |
| Sort, filters, pagination | Native | Native |
| Table search | Bridge (`MongoSearch`) | Bridge (`MongoSearch`) |
| Policies | Native | Native |
| Referenced `BelongsTo` with `->relationship()`, embedded list via Repeater | Native | Use a plain field for an Auto Sync relationship |
| Relation managers (`HasMany`) | Native | Native (no sync) |
| Embedded copies on targets (`EmbedsMany`, `EmbedsOne`) | Managed by your application | The bridge converts form ids to copies and back |
| Tenancy with `BelongsTo` ownership | Native | Native observer plus bridge guard |
