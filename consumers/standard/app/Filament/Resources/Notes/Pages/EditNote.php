<?php

namespace App\Filament\Resources\Notes\Pages;

use App\Filament\Resources\NoteResource;
use Filament\Resources\Pages\EditRecord;

class EditNote extends EditRecord
{
    protected static string $resource = NoteResource::class;
}
