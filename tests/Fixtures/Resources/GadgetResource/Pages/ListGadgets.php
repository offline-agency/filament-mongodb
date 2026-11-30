<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GadgetResource\Pages;

use Filament\Resources\Pages\ListRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GadgetResource;

class ListGadgets extends ListRecords
{
    protected static string $resource = GadgetResource::class;
}
