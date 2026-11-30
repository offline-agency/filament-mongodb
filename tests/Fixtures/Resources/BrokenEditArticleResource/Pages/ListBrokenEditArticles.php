<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenEditArticleResource\Pages;

use Filament\Resources\Pages\ListRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenEditArticleResource;

class ListBrokenEditArticles extends ListRecords
{
    protected static string $resource = BrokenEditArticleResource::class;
}
