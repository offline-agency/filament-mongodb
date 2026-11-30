<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource;

class CreateTeamArticle extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = TeamArticleResource::class;
}
