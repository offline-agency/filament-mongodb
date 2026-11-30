<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Author;

class AuthorResource extends Resource
{
    protected static ?string $model = Author::class;

    protected static ?string $slug = 'authors';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')]);
    }

    public static function getRelations(): array
    {
        return [AuthorResource\RelationManagers\PostsRelationManager::class, AuthorResource\RelationManagers\ArticlesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => AuthorResource\Pages\ListAuthors::route('/'),
            'create' => AuthorResource\Pages\CreateAuthor::route('/create'),
            'edit' => AuthorResource\Pages\EditAuthor::route('/{record}/edit'),
        ];
    }
}
