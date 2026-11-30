<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenArticleResource\Pages;

use Filament\Resources\Pages\ListRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenArticleResource;

class ListBrokenArticles extends ListRecords
{
    protected static string $resource = BrokenArticleResource::class;
}
