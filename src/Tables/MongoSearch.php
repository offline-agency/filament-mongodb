<?php

namespace OfflineAgency\FilamentMongoDB\Tables;

use Closure;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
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
 * Column paths: a plain attribute (title), a path inside an embedded document or relationship (categories.name,
 * matched in the stored copy) and a referenced relationship (author.name, matched with whereHas()).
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
        $relationship = $column->getRelationshipName($model);

        foreach ($column->getSearchColumns($model) as $field) {
            $where = $isFirst ? 'where' : 'orWhere';
            $isFirst = false;

            if ($relationship === null) {
                $query->{$where}($field, 'regex', $regex);

                continue;
            }

            if (self::isEmbedded($model->{$relationship}())) {
                $query->{$where}("{$relationship}.{$field}", 'regex', $regex);

                continue;
            }

            $query->{"{$where}Has"}($relationship, static fn (Builder $query) => $query->where($field, 'regex', $regex));
        }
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
