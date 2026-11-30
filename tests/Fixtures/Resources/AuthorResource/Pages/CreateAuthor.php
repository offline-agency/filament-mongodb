<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource;

class CreateAuthor extends CreateRecord
{
    protected static string $resource = AuthorResource::class;
}
