<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages;

use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;

class RenameArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = ArticleResource::class;

    /**
     * A page that edits the title only: the categories are absent from the state (omitted, not cleared).
     */
    public function form(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('title')->required()]);
    }
}
