<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedArticleResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedArticleResource;

class EditGuardedArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = GuardedArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
