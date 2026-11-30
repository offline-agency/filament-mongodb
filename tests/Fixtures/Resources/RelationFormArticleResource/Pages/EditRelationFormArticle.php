<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\RelationFormArticleResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\RelationFormArticleResource;

class EditRelationFormArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = RelationFormArticleResource::class;
}
