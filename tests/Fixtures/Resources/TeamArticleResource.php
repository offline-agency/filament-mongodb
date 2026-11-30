<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;

class TeamArticleResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Article::class;

    protected static ?string $slug = 'articles';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required(),
            Select::make('status')->options(['draft' => 'Draft', 'published' => 'Published'])->required(),
            Select::make('categories')->multiple()->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('primary_category')->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'id')->all()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('title')])->recordActions([SyncedDeleteAction::make()]);
    }

    protected static ?string $tenantOwnershipRelationshipName = 'team';

    public static function getPages(): array
    {
        return [
            'index' => TeamArticleResource\Pages\ListTeamArticles::route('/'),
            'create' => TeamArticleResource\Pages\CreateTeamArticle::route('/create'),
            'edit' => TeamArticleResource\Pages\EditTeamArticle::route('/{record}/edit'),
        ];
    }
}
