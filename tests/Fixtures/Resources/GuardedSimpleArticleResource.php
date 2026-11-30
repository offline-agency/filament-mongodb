<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;

class GuardedSimpleArticleResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Article::class;

    protected static ?string $slug = 'guarded-simple-articles';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required(),
            Select::make('status')->options(['draft' => 'Draft', 'published' => 'Published'])->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('title')])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => GuardedSimpleArticleResource\Pages\ManageGuardedSimpleArticles::route('/'),
        ];
    }
}
