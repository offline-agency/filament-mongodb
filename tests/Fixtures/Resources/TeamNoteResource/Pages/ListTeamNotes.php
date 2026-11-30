<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamNoteResource\Pages;

use Filament\Resources\Pages\ListRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamNoteResource;

class ListTeamNotes extends ListRecords
{
    protected static string $resource = TeamNoteResource::class;
}
