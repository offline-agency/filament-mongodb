<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;

class BrokenArticleResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Article::class;

    protected static ?string $slug = 'broken-articles';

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

    public static function getPages(): array
    {
        return [
            'index' => BrokenArticleResource\Pages\ListBrokenArticles::route('/'),
            'create' => BrokenArticleResource\Pages\CreateBrokenArticle::route('/create'),
            'edit' => BrokenArticleResource\Pages\EditBrokenArticle::route('/{record}/edit'),
        ];
    }
}
