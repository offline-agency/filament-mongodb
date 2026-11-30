<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource;

class EditTeamArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = TeamArticleResource::class;
}
