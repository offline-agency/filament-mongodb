<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource;

class EditCategory extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncedDeleteAction::make()];
    }
}
