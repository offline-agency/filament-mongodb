<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenEditArticleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenEditArticleResource;

class CreateBrokenEditArticle extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = BrokenEditArticleResource::class;
}
