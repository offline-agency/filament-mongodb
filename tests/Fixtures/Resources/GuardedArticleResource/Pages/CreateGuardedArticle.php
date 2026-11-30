<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedArticleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedArticleResource;

class CreateGuardedArticle extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = GuardedArticleResource::class;
}
