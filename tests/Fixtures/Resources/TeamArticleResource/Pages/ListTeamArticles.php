<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource\Pages;

use Filament\Resources\Pages\ListRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource;

class ListTeamArticles extends ListRecords
{
    protected static string $resource = TeamArticleResource::class;
}
