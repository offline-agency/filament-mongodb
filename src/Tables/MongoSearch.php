<?php

namespace OfflineAgency\FilamentMongoDB\Tables;

use Closure;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use MongoDB\BSON\Regex;
use MongoDB\Laravel\Relations\EmbedsOneOrMany;

/**
 * The global search of a Filament table on MongoDB, for Table::searchUsing().
 *
 * Filament compiles a column search to SQL (whereRaw("col like ? escape '!'")), which mongodb/laravel-mongodb
 * cannot run. This callback keeps Filament's semantics (searchable columns, visible columns only, OR between
 * columns, AND between the words of a split search, case-insensitive "contains") with a regular expression
 * built from the literal search term. A column with its own searchable(query: ...) keeps its query.
 *
 * Column paths: a plain attribute (title), a raw BSON path (metadata.city, matched by its full path), a path inside
 * an embedded relationship (categories.name, matched in the stored copy) and a referenced relationship, also a
 * chain of them (author.name, author.company.name, matched with nested whereHas()).
 */
final class MongoSearch
{
    private const EMBEDDED_RELATIONS = [
        EmbedsOneOrMany::class,
        'OfflineAgency\MongoAutoSync\Relationships\EmbedsOneOrMany',
    ];

    public static function using(): Closure
    {
        return static function (Builder $query, string $search, Table $table): void {
            self::apply($query, $search, $table);
        };
    }

    /**
     * @param  Builder<Model>  $query
     */
    public static function apply(Builder $query, string $search, Table $table): void
    {
        foreach ($table->shouldSplitSearchTerms() ? self::words($search) : [$search] as $word) {
            $query->where(static function (Builder $query) use ($word, $table): void {
                $isFirst = true;

                foreach ($table->getColumns() as $column) {
                    // the table query is built before any row binds a record to the column: its visibility is
                    // evaluated without one, as Filament's own search does
                    if ($column->isHidden() || ! $column->isGloballySearchable()) {
                        continue;
                    }

                    self::applyColumn($column, $query, $word, $isFirst);
                }
            });
        }
    }

    /**
     * @param  Builder<Model>  $query
     */
    private static function applyColumn(Column $column, Builder $query, string $search, bool &$isFirst): void
    {
        // a column with searchable(query: ...) never reaches the SQL constraint: keep Filament's own path
        if ((fn (): ?Closure => $this->searchQuery)->call($column) !== null) {
            $column->applySearchConstraint($query, $search, $isFirst);

            return;
        }

        $model = $query->getModel();
        $regex = new Regex(preg_quote($search), 'i');
        // '' (a raw BSON path such as metadata.city) or a dotted chain such as author.company
        [$referenced, $embedded] = self::splitRelationship($model, (string) $column->getRelationshipName($model));

        foreach ($column->getSearchColumns($model) as $field) {
            $where = $isFirst ? 'where' : 'orWhere';
            $isFirst = false;
            // a path inside the stored document: the embedded relationships, then the field
            $path = implode('.', [...$embedded, $field]);

            if ($referenced === []) {
                $query->{$where}($path, 'regex', $regex);

                continue;
            }

            $query->{"{$where}Has"}(implode('.', $referenced), static fn (Builder $query) => $query->where($path, 'regex', $regex));
        }
    }

    /**
     * The referenced relationships of a column path (matched with whereHas(), nested for a chain) and the embedded
     * ones after them (matched in the stored document of the last referenced model, or of the record itself).
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function splitRelationship(Model $model, string $relationship): array
    {
        $referenced = [];
        $segments = $relationship === '' ? [] : explode('.', $relationship);

        foreach ($segments as $index => $segment) {
            $relation = $model->{$segment}();

            // Filament resolved the name through isRelation(): every segment is a relationship method
            if (self::isEmbedded($relation) || ! $relation instanceof Relation) {
                return [$referenced, array_slice($segments, $index)];
            }

            $referenced[] = $segment;
            $model = $relation->getRelated();
        }

        return [$referenced, []];
    }

    private static function isEmbedded(mixed $relation): bool
    {
        foreach (self::EMBEDDED_RELATIONS as $class) {
            if ($relation instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words of a search, split as Filament splits them (quoted phrases stay together).
     *
     * @return list<string>
     */
    private static function words(string $search): array
    {
        $words = array_values(array_filter(
            str_getcsv((string) preg_replace('/(\s|\x{3164}|\x{1160})+/u', ' ', $search), separator: ' ', escape: '\\'),
            static fn (?string $word): bool => filled($word),
        ));

        return count($words) > 50 ? [$search] : $words;
    }
}
