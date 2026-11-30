<?php

namespace OfflineAgency\FilamentMongoDB;

use Filament\Contracts\Plugin;
use Filament\Panel;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;

/**
 * Panel-level opt-in. Without ->autoSync() (or without the plugin) a panel never writes through Auto Sync, and a
 * Resource of that panel that implements SyncsWithMongoAutoSync is refused before it writes.
 */
final class FilamentMongoDBPlugin implements Plugin
{
    public const ID = 'filament-mongodb';

    private bool $autoSync = false;

    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return self::ID;
    }

    /**
     * Allow the Resources of this panel that implement SyncsWithMongoAutoSync to write through Auto Sync.
     */
    public function autoSync(bool $condition = true): self
    {
        $this->autoSync = $condition;

        return $this;
    }

    public function isAutoSyncEnabled(): bool
    {
        return $this->autoSync;
    }

    public function register(Panel $panel): void
    {
        if ($this->autoSync && ! MongoAutoSyncDriver::isInstalled()) {
            throw AutoSyncConfigurationException::notInstalled("panel [{$panel->getId()}]");
        }
    }

    public function boot(Panel $panel): void {}

    public static function enabledFor(?Panel $panel): bool
    {
        if ($panel === null || ! $panel->hasPlugin(self::ID)) {
            return false;
        }

        $plugin = $panel->getPlugin(self::ID);

        return $plugin instanceof self && $plugin->isAutoSyncEnabled();
    }
}
