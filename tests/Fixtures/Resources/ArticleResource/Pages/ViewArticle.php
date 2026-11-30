<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages;

use Filament\Resources\Pages\ViewRecord;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;

class ViewArticle extends ViewRecord
{
    protected static string $resource = ArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncedDeleteAction::make()];
    }
}
