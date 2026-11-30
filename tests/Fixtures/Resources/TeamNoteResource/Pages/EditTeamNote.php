<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamNoteResource\Pages;

use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamNoteResource;

class EditTeamNote extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = TeamNoteResource::class;
}
