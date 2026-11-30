<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Exceptions\ActionNotResolvableException;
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
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteBulkAction;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;
use ReflectionMethod;

use function Livewire\on;

/**
 * Refuses, before anything is written, the Filament entry points that would write a record of a synchronised
 * Resource without Auto Sync. Records of the other Resources are never affected.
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

    /**
     * The refusals run in Livewire's `call` hook, before the component method that would write: Filament's
     * single-callback hooks (before(), beforeStateUpdated()) are left to the application, which can replace
     * them without disabling a refusal.
     */
    public static function registerActionGuards(): void
    {
        on('call', static function (mixed $component, string $method, mixed $params): void {
            $params = is_array($params) ? array_values($params) : [];

            match (true) {
                $method === 'mountAction' && $component instanceof HasActions => self::refuseMountingAction($component, $params),
                $method === 'callMountedAction' && $component instanceof HasActions => self::refuseMountedAction(self::lastAction(method_exists($component, 'getMountedAction') ? [$component->getMountedAction()] : [])),
                $method === 'updateTableColumnState' && $component instanceof HasTable => self::refuseColumnUpdate($component, $params),
                default => null,
            };
        });
    }

    /**
     * An action without modal runs inside mountAction(): it is resolved here as Filament is about to mount it.
     *
     * @param  list<mixed>  $params
     */
    private static function refuseMountingAction(HasActions $component, array $params): void
    {
        $name = $params[0] ?? null;
        if (! is_string($name)) {
            return;
        }

        $mounted = is_array($component->mountedActions ?? null) ? $component->mountedActions : [];
        $mounted[] = ['name' => $name, 'arguments' => is_array($params[1] ?? null) ? $params[1] : [], 'context' => is_array($params[2] ?? null) ? $params[2] : []];

        try {
            // the resolution Filament's mountAction() performs (protected in InteractsWithActions)
            $actions = method_exists($component, 'resolveActions') ? (new ReflectionMethod($component, 'resolveActions'))->invoke($component, $mounted) : [];
        } catch (ActionNotResolvableException) {
            return; // Filament refuses it as well
        }

        self::refuseMountedAction(self::lastAction($actions));
    }

    private static function lastAction(mixed $actions): ?Action
    {
        $action = is_array($actions) ? Arr::last($actions) : null;

        return $action instanceof Action ? $action : null;
    }

    private static function refuseMountedAction(?Action $action): void
    {
        if ($action === null || $action instanceof SyncedDeleteAction || $action instanceof SyncedDeleteBulkAction) {
            return;
        }

        foreach (self::GUARDED_ACTIONS as $class) {
            if ($action instanceof $class) {
                self::refuseIfSynchronised($action);

                return;
            }
        }
    }

    /**
     * @param  list<mixed>  $params
     */
    private static function refuseColumnUpdate(HasTable $component, array $params): void
    {
        [$name, $key] = $params + [null, null];
        if (! is_string($name) || ! is_string($key)) {
            return;
        }

        $column = $component->getTable()->getColumn($name);
        $record = $component->getTableRecord($key);

        foreach (self::GUARDED_COLUMNS as $class) {
            if ($column instanceof $class && $record instanceof Model) {
                self::refuseColumnIfSynchronised($column->record($record));

                return;
            }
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
