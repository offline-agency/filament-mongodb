# Standard path

Use ordinary Filament resources with `mongodb/laravel-mongodb` Eloquent models. Forms, validation, policies and notifications work as in any Filament app. Auto Sync is not needed.

## Table search with MongoSearch

Pass `MongoSearch::using()` to `searchUsing()`. It builds a MongoDB query for the searchable columns.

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

`MongoSearch` behaves like Filament's own search:

- It splits words and combines columns with OR, as Filament does.
- It skips hidden and non-searchable columns.
- It keeps a column's own `searchable(query: ...)`.
- It matches the search term literally. Regular expression characters such as `.`, `*` and `(` are escaped.

## Column paths

Relationships are detected with Filament's `getRelationshipName()`.

| Column | Query |
| --- | --- |
| `title` | The field |
| `metadata.city` (a raw sub-document, no relationship method) | The full dotted path in the document |
| `categories.name` (embedded relationship) | The path inside the stored copies |
| `author.name` (referenced relationship) | `whereHas('author', …)` on `name` |
| `author.company.name` (chain of referenced relationships) | Nested `whereHas('author.company', …)` on `name` |

## Bulk delete by query

On a standard Resource, `SyncedDeleteBulkAction::make()->fetchSelectedRecords(false)` deletes with Filament's selected-records query:

- An integer result is the deleted count.
- `false` or an exception reports a failure.
- For any other result, the bridge counts the selected records that are left to work out how many were deleted.
