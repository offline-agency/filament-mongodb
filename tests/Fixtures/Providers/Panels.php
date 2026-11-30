<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Providers;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use OfflineAgency\FilamentMongoDB\FilamentMongoDBPlugin;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Team;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

/**
 * The panels of the test application:
 * - admin: mixed panel, Auto Sync enabled, synchronised and native Resources side by side;
 * - plain: no plugin, the synchronised ArticleResource must be refused;
 * - broken: Auto Sync enabled, synchronised Resources whose pages do not use the traits;
 * - team: tenancy on Team, Auto Sync enabled.
 */
final class Panels
{
    public static function admin(Panel $panel): Panel
    {
        return self::base($panel->id('admin')->path('admin')->default())
            ->plugin(FilamentMongoDBPlugin::make()->autoSync())
            ->resources([
                Resources\ArticleResource::class,
                Resources\CategoryResource::class,
                Resources\PostResource::class,
                Resources\AuthorResource::class,
                Resources\ProductResource::class,
                Resources\NativeArticleResource::class,
                Resources\GuardedArticleResource::class,
                Resources\GadgetResource::class,
                Resources\RelationFormArticleResource::class,
                Resources\GuardedSimpleArticleResource::class,
            ]);
    }

    public static function plain(Panel $panel): Panel
    {
        return self::base($panel->id('plain')->path('plain'))
            ->resources([
                Resources\ArticleResource::class,
                Resources\PostResource::class,
            ]);
    }

    public static function broken(Panel $panel): Panel
    {
        return self::base($panel->id('broken')->path('broken'))
            ->plugin(FilamentMongoDBPlugin::make()->autoSync())
            ->resources([Resources\BrokenArticleResource::class]);
    }

    public static function brokenEdit(Panel $panel): Panel
    {
        return self::base($panel->id('broken-edit')->path('broken-edit'))
            ->plugin(FilamentMongoDBPlugin::make()->autoSync())
            ->resources([Resources\BrokenEditArticleResource::class]);
    }

    public static function team(Panel $panel): Panel
    {
        return self::base($panel->id('team')->path('team'))
            ->tenant(Team::class, slugAttribute: 'slug')
            ->plugin(FilamentMongoDBPlugin::make()->autoSync())
            ->resources([
                Resources\TeamArticleResource::class,
                Resources\TeamNoteResource::class,
            ]);
    }

    private static function base(Panel $panel): Panel
    {
        return $panel
            ->login()
            // the middleware of Filament's generated panel provider (CSRF is disabled by the test runner)
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
