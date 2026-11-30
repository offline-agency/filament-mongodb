<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\RelationFormArticleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\RelationFormArticleResource;

class CreateRelationFormArticle extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = RelationFormArticleResource::class;
}
