<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenEditArticleResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\BrokenEditArticleResource;

class EditBrokenEditArticle extends EditRecord
{
    protected static string $resource = BrokenEditArticleResource::class;
}
