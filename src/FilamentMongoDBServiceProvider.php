<?php

namespace OfflineAgency\FilamentMongoDB;

use Filament\Facades\Filament;
use Illuminate\Support\ServiceProvider;
use OfflineAgency\FilamentMongoDB\AutoSync\Guards;
use OfflineAgency\FilamentMongoDB\Commands\ResumeDeletionsCommand;

/**
 * Installs the guards and the deletion recovery command: the native path needs no runtime code, and nothing here
 * loads Auto Sync.
 */
final class FilamentMongoDBServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Guards::registerActionGuards();

        if ($this->app->runningInConsole()) {
            $this->commands([ResumeDeletionsCommand::class]);
        }

        Filament::serving(static fn () => Guards::checkPages(Filament::getCurrentPanel()));
    }
}
