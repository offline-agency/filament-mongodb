<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenArticleResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenArticleResource;

class CreateBrokenArticle extends CreateRecord
{
    protected static string $resource = BrokenArticleResource::class;
}
