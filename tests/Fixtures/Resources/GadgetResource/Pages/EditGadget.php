<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GadgetResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GadgetResource;

class EditGadget extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = GadgetResource::class;
}
