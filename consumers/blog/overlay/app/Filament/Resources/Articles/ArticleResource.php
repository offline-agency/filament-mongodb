<?php

namespace App\Filament\Resources\Articles;

use App\Filament\Resources\Articles\Pages\CreateArticle;
use App\Filament\Resources\Articles\Pages\EditArticle;
use App\Filament\Resources\Articles\Pages\ListArticles;
use App\Filament\Resources\Articles\Pages\RenameArticle;
use App\Models\Article;
use App\Models\Category;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use MongoDB\BSON\Regex;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteBulkAction;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tables\MongoSearch;

class ArticleResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Article::class;

    /** A multilingual (is-ml) field is edited in the current locale; Auto Sync merges it into the stored translations. */
    private static function translated(TextInput|Textarea $field): TextInput|Textarea
    {
        return $field->formatStateUsing(fn (mixed $state) => is_array($state) ? getTranslatedContent($state) : $state);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            self::translated(TextInput::make('title'))->required()->maxLength(255),
            self::translated(Textarea::make('excerpt'))->required(),
            self::translated(Textarea::make('content'))->required(),
            TextInput::make('author')->required(),
            TextInput::make('media_path')->required(),
            DateTimePicker::make('publication_date')->required(),
            // ids in the form; the bridge turns them into the MiniCategory copies Auto Sync expects
            Select::make('categories')
                ->multiple()
                ->options(fn () => Category::query()->get()->mapWithKeys(fn (Category $c) => [(string) $c->getKey() => getTranslatedContent($c->name)])->all()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->formatStateUsing(fn (mixed $state) => is_array($state) ? getTranslatedContent($state) : $state)->searchable(query: fn ($query, string $search) => $query->where('title.'.app()->getLocale(), 'regex', new Regex(preg_quote($search), 'i'))),
                TextColumn::make('author')->searchable()->sortable(),
            ])
            ->searchUsing(MongoSearch::using())
            ->recordActions([EditAction::make(), SyncedDeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([SyncedDeleteBulkAction::make()])]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListArticles::route('/'),
            'create' => CreateArticle::route('/create'),
            'edit' => EditArticle::route('/{record}/edit'),
            'rename' => RenameArticle::route('/{record}/rename'),
        ];
    }
}
