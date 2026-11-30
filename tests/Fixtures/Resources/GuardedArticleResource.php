<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tables\MongoSearch;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;

class GuardedArticleResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Article::class;

    protected static ?string $slug = 'guarded-articles';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(100),
            Textarea::make('body'),
            Select::make('status')->options(['draft' => 'Draft', 'published' => 'Published'])->required(),
            TextInput::make('views')->numeric()->integer()->minValue(0),
            DateTimePicker::make('published_at'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable()->sortable(),
                TextInputColumn::make('status')->sortable(), // inline edit: saves the record directly
                // a hook of its own replaces the one Filament holds: the refusal must not depend on it
                TextInputColumn::make('body')->beforeStateUpdated(fn () => null),
                TextColumn::make('views')->sortable(),
                TextColumn::make('published_at')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(['draft' => 'Draft', 'published' => 'Published']),
                Filter::make('popular')->query(fn (Builder $query): Builder => $query->where('views', '>=', 100)),
            ])
            ->searchUsing(MongoSearch::using())
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10, 25])
            ->recordActions([
                ViewAction::make(), EditAction::make(), DeleteAction::make(), ReplicateAction::make(),
                DeleteAction::make('deleteHooked')->before(fn () => null),
                DeleteAction::make('deleteNow')->requiresConfirmation(false)->before(fn () => null), // runs from mountAction
            ])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => GuardedArticleResource\Pages\ListGuardedArticles::route('/'),
            'create' => GuardedArticleResource\Pages\CreateGuardedArticle::route('/create'),
            'edit' => GuardedArticleResource\Pages\EditGuardedArticle::route('/{record}/edit'),
        ];
    }
}
