<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource;

class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;
}
