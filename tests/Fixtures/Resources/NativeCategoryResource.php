<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;

/** A native Resource of the target model, broader than the synchronised CategoryResource (registration order tests). */
class NativeCategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static ?string $slug = 'native-categories';

    public static function getPages(): array
    {
        return [];
    }
}
