<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenArticleResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenArticleResource;

class EditBrokenArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = BrokenArticleResource::class;
}
