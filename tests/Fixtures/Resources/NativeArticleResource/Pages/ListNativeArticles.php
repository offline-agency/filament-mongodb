<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource\Pages;

use Filament\Resources\Pages\ListRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource;

class ListNativeArticles extends ListRecords
{
    protected static string $resource = NativeArticleResource::class;
}
