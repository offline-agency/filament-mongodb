<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Notes\Pages;
use App\Models\Note;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use OfflineAgency\FilamentMongoDB\Tables\MongoSearch;

/** A plain Filament Resource on a mongodb/laravel-mongodb model: no bridge class except table search. */
class NoteResource extends Resource
{
    protected static ?string $model = Note::class;

    /** Whether the conditionally visible `tag` column is shown (and therefore searched). */
    public static bool $showTag = false;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('title')->required(), TextInput::make('body')]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable()->sortable(),
                // hidden: never searched
                TextColumn::make('body')->searchable()->hidden(),
                // searched only while visible
                TextColumn::make('tag')->searchable()->visible(fn (): bool => static::$showTag),
            ])
            ->searchUsing(MongoSearch::using())
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNotes::route('/'),
            'create' => Pages\CreateNote::route('/create'),
            'edit' => Pages\EditNote::route('/{record}/edit'),
        ];
    }
}
