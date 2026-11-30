<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource;

class CreateCategory extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = CategoryResource::class;
}
