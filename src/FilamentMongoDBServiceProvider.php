<?php

namespace OfflineAgency\FilamentMongoDB;

use Filament\Facades\Filament;
use Illuminate\Support\ServiceProvider;
use OfflineAgency\FilamentMongoDB\AutoSync\Guards;

/**
 * Installs the guards only: the native path needs no runtime code, and nothing here loads Auto Sync.
 */
final class FilamentMongoDBServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Guards::registerActionGuards();

        Filament::serving(static fn () => Guards::checkPages(Filament::getCurrentPanel()));
    }
}
