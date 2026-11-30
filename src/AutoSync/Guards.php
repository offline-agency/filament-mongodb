<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Panel;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Resource;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Illuminate\Database\Eloquent\Model;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteBulkAction;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;

/**
 * Refuses, before anything is written, the Filament entry points that would write a record of a synchronised
 * Resource without Auto Sync. Records of the other Resources are never affected.
 *
 * Public so that a Resource which passes its own ->before() / ->beforeStateUpdated() hook to a guarded action or
 * column (replacing the guard) can call refuseIfSynchronised() / refuseColumnIfSynchronised() from that hook.
 */
final class Guards
{
    /**
     * Native write actions that do not go through the page traits.
     *
     * @var list<class-string<Action>>
     */
    public const GUARDED_ACTIONS = [
        CreateAction::class,
        EditAction::class,
        ReplicateAction::class,
        DeleteAction::class,
        DeleteBulkAction::class,
        ForceDeleteAction::class,
        ForceDeleteBulkAction::class,
        RestoreAction::class,
        RestoreBulkAction::class,
    ];

    /**
     * Inline-editable table columns: they set the attribute and call save() on the record.
     *
     * @var list<class-string<Column>>
     */
    public const GUARDED_COLUMNS = [
        CheckboxColumn::class,
        SelectColumn::class,
        TextInputColumn::class,
        ToggleColumn::class,
    ];

    public static function registerActionGuards(): void
    {
        foreach (self::GUARDED_COLUMNS as $class) {
            $class::configureUsing(static function (CheckboxColumn|SelectColumn|TextInputColumn|ToggleColumn $column): void {
                // installed as the beforeStateUpdated() hook: it runs before the column saves the record
                $column->beforeStateUpdated(static fn (Column $column) => self::refuseColumnIfSynchronised($column));
            });
        }

        foreach (self::GUARDED_ACTIONS as $class) {
            $class::configureUsing(static function (Action $action): void {
                if ($action instanceof SyncedDeleteAction || $action instanceof SyncedDeleteBulkAction) {
                    return;
                }

                // installed as the before() hook: it runs after authorisation and before the action writes
                $action->before(static fn (Action $action) => self::refuseIfSynchronised($action));
            });
        }
    }

    public static function refuseIfSynchronised(Action $action): void
    {
        $record = $action->getRecord();
        $model = $record instanceof Model ? $record : $action->getModel();

        if ($model === null) {
            return;
        }

        $resource = MongoAutoSyncDriver::resourceFor($action->getLivewire(), $model);

        if ($resource !== null && MongoAutoSyncDriver::isSynchronised($resource)) {
            throw AutoSyncConfigurationException::unsupportedEntryPoint($resource, $action::class);
        }
    }

    public static function refuseColumnIfSynchronised(Column $column): void
    {
        $record = $column->getRecord();

        if (! $record instanceof Model) {
            return;
        }

        $resource = MongoAutoSyncDriver::resourceFor($column->getLivewire(), $record);

        if ($resource !== null && MongoAutoSyncDriver::isSynchronised($resource)) {
            throw AutoSyncConfigurationException::unsupportedEntryPoint($resource, $column::class);
        }
    }

    /**
     * The create and edit pages of every synchronised Resource of the panel must use the page traits.
     */
    public static function checkPages(?Panel $panel): void
    {
        foreach ($panel?->getResources() ?? [] as $resource) {
            if (! is_a($resource, Resource::class, true) || ! MongoAutoSyncDriver::isSynchronised($resource)) {
                continue;
            }

            foreach ($resource::getPages() as $registration) {
                $page = $registration->getPage();
                $traits = class_uses_recursive($page);

                if (is_subclass_of($page, CreateRecord::class) && ! in_array(CreatesWithMongoAutoSync::class, $traits, true)) {
                    throw AutoSyncConfigurationException::pageWithoutSync($resource, $page, CreatesWithMongoAutoSync::class);
                }

                if (is_subclass_of($page, EditRecord::class) && ! in_array(EditsWithMongoAutoSync::class, $traits, true)) {
                    throw AutoSyncConfigurationException::pageWithoutSync($resource, $page, EditsWithMongoAutoSync::class);
                }
            }
        }
    }
}
