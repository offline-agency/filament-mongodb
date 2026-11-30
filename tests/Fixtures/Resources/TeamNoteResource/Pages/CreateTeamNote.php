<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamNoteResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamNoteResource;

class CreateTeamNote extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = TeamNoteResource::class;
}
