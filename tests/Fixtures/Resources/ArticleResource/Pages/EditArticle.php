<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;

class EditArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = ArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncedDeleteAction::make()];
    }
}
