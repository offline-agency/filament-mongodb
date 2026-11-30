<?php

namespace App\Filament\Resources\Flagged\Pages;

use App\Filament\Resources\FlaggedNoteResource;
use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;

class CreateFlaggedNote extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = FlaggedNoteResource::class;
}
