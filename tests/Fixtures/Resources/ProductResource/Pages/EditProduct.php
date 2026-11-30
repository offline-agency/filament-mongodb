<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;
}
