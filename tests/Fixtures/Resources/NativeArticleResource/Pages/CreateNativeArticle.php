<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource;

class CreateNativeArticle extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = NativeArticleResource::class;
}
