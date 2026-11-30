<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource;

class EditAuthor extends EditRecord
{
    protected static string $resource = AuthorResource::class;
}
