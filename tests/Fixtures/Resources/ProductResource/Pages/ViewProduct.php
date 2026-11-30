<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource\Pages;

use Filament\Resources\Pages\ViewRecord;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource;

class ViewProduct extends ViewRecord
{
    protected static string $resource = ProductResource::class;
}
