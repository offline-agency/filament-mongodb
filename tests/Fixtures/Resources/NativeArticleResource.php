<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteBulkAction;
use OfflineAgency\FilamentMongoDB\Tables\MongoSearch;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;

class NativeArticleResource extends Resource
{
    protected static ?string $model = Article::class;

    protected static ?string $slug = 'native-articles';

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

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('title'),
            TextEntry::make('status'),
            TextEntry::make('views'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable()->sortable(),
                TextColumn::make('status')->sortable(),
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
            ->recordActions([ViewAction::make(), EditAction::make(), SyncedDeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([SyncedDeleteBulkAction::make(), SyncedDeleteBulkAction::make('deleteByQuery')->fetchSelectedRecords(false)])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => NativeArticleResource\Pages\ListNativeArticles::route('/'),
            'create' => NativeArticleResource\Pages\CreateNativeArticle::route('/create'),
            'view' => NativeArticleResource\Pages\ViewNativeArticle::route('/{record}'),
            'edit' => NativeArticleResource\Pages\EditNativeArticle::route('/{record}/edit'),
        ];
    }
}
