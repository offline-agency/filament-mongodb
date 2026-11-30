<?php

namespace App;

use App\Filament\Resources\FlaggedNoteResource;
use App\Filament\Resources\NoteResource;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use OfflineAgency\FilamentMongoDB\FilamentMongoDBPlugin;

class AdminPanelProvider extends PanelProvider
{
    /** Set by the test that asks for sync mode on a panel without Auto Sync installed. */
    public static bool $requestAutoSync = false;

    public function panel(Panel $panel): Panel
    {
        return $panel->default()->id('admin')->path('admin')->login()
            ->plugin(FilamentMongoDBPlugin::make()->autoSync(self::$requestAutoSync))
            ->resources([NoteResource::class, FlaggedNoteResource::class])
            ->middleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, SubstituteBindings::class, DisableBladeIconComponents::class, DispatchServingFilamentEvent::class])
            ->authMiddleware([Authenticate::class]);
    }
}
