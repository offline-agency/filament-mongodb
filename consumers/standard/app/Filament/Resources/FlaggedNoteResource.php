<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Flagged\Pages;
use App\Models\Note;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;

/** Asks for Auto Sync, which this installation does not have: every write must be refused with a diagnostic. */
class FlaggedNoteResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Note::class;

    protected static ?string $slug = 'flagged-notes';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('title')->required()]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('title')]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListFlaggedNotes::route('/'), 'create' => Pages\CreateFlaggedNote::route('/create')];
    }
}
