<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Providers;

use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Support\ServiceProvider;

final class TestPanelProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->resolving(PanelRegistry::class, function (PanelRegistry $registry): void {
            foreach (['admin', 'plain', 'broken', 'brokenEdit', 'team'] as $panel) {
                $registry->register(Panels::$panel(Panel::make()));
            }
        });
    }
}
