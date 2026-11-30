<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource\Pages;

use Filament\Resources\Pages\ListRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;
}
