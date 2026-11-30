<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedArticleResource\Pages;

use Filament\Resources\Pages\ListRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedArticleResource;

class ListGuardedArticles extends ListRecords
{
    protected static string $resource = GuardedArticleResource::class;
}
