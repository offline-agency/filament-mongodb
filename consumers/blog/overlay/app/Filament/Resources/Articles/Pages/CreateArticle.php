<?php

namespace App\Filament\Resources\Articles\Pages;

use App\Filament\Resources\Articles\ArticleResource;
use App\Services\ArticleWriter;
use App\Support\ArticleNumber;
use Filament\Resources\Pages\CreateRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;

class CreateArticle extends CreateRecord
{
    use CreatesWithMongoAutoSync;

    protected static string $resource = ArticleResource::class;

    /** The fields the user never types, derived as the blog's own ArticleWriter does. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $number = ArticleNumber::next();

        return [...$data, 'autoincrement_id' => $number, 'slug' => ArticleWriter::slug($data['title'], $number)];
    }
}
