<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GadgetResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GadgetResource;

class CreateGadget extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = GadgetResource::class;
}
