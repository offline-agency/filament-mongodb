<?php

namespace App\Filament\Resources\Articles\Pages;

use App\Filament\Resources\Articles\ArticleResource;
use App\Services\ArticleWriter;
use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;

class EditArticle extends EditRecord
{
    use EditsWithMongoAutoSync;

    protected static string $resource = ArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [SyncedDeleteAction::make()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('title', $data)) {
            $data['slug'] = ArticleWriter::slug($data['title'], (int) $this->getRecord()->getAttribute('autoincrement_id'));
        }

        return $data;
    }
}
