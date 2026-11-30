<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource;

class EditNativeArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = NativeArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncedDeleteAction::make()];
    }
}
