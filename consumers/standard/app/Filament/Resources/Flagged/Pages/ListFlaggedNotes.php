<?php

namespace App\Filament\Resources\Flagged\Pages;

use App\Filament\Resources\FlaggedNoteResource;
use Filament\Resources\Pages\ListRecords;

class ListFlaggedNotes extends ListRecords
{
    protected static string $resource = FlaggedNoteResource::class;
}
