<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\FilamentMongoDB\Tables\MongoSearch;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Post;

class PostResource extends Resource
{
    protected static ?string $model = Post::class;

    protected static ?string $slug = 'posts';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(100),
            Textarea::make('body'),
            Select::make('status')->options(['draft' => 'Draft', 'published' => 'Published'])->required(),
            TextInput::make('views')->numeric()->integer()->minValue(0),
            DateTimePicker::make('published_at'),
            Select::make('author_id')->relationship('author', 'name'),
            Repeater::make('links')->schema([TextInput::make('label')->required(), TextInput::make('url')->url()->required()])->defaultItems(0),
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
                TextInputColumn::make('status')->sortable(),
                TextColumn::make('views')->sortable(),
                TextColumn::make('published_at')->dateTime()->sortable(),
                TextColumn::make('author.name')->searchable(),
                // a referenced relationship of a referenced relationship
                TextColumn::make('author.company.name')->searchable(),
                // a raw BSON sub-document: no relationship
                TextColumn::make('metadata.city')->searchable(),
                TextColumn::make('body')->searchable(query: fn (Builder $query, string $search): Builder => $query->where('body', $search)),
                TextColumn::make('secret')->searchable()->hidden(),
            ])
            ->filters([
                SelectFilter::make('status')->options(['draft' => 'Draft', 'published' => 'Published']),
                Filter::make('popular')->query(fn (Builder $query): Builder => $query->where('views', '>=', 100)),
            ])
            ->searchUsing(MongoSearch::using())
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10, 25])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => PostResource\Pages\ListPosts::route('/'),
            'create' => PostResource\Pages\CreatePost::route('/create'),
            'view' => PostResource\Pages\ViewPost::route('/{record}'),
            'edit' => PostResource\Pages\EditPost::route('/{record}/edit'),
        ];
    }
}
