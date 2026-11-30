<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Note;

class TeamNoteResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Note::class;

    protected static ?string $slug = 'notes';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('title')]);
    }

    protected static ?string $tenantOwnershipRelationshipName = 'teams';

    public static function getPages(): array
    {
        return [
            'index' => TeamNoteResource\Pages\ListTeamNotes::route('/'),
            'create' => TeamNoteResource\Pages\CreateTeamNote::route('/create'),
            'edit' => TeamNoteResource\Pages\EditTeamNote::route('/{record}/edit'),
        ];
    }
}
