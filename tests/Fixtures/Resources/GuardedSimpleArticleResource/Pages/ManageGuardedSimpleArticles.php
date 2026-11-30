<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedSimpleArticleResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedSimpleArticleResource;

class ManageGuardedSimpleArticles extends ManageRecords
{
    protected static string $resource = GuardedSimpleArticleResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
