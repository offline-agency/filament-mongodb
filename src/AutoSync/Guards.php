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
use Filament\Schemas\Schema;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteBulkAction;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;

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
     * Actions: every way Filament runs an action (modal or not, exposed helpers such as mountTableAction(),
     * nested and relation manager actions) ends in Action::call(), which evaluates the action function. The
     * refusal wraps the native function once the action is fully set up (an "important" configuration runs after
     * every setUp() and configureUsing()), so Filament's single-callback hooks such as before() stay the
     * application's. An application that replaces the action function itself writes its own way.
     *
     * Inline-editable columns: updateTableColumnState() is the only Livewire entry point that saves them; the
     * refusal runs in Livewire's `call` hook before it, leaving beforeStateUpdated() to the application.
     */
    public static function registerActionGuards(): void
    {
        foreach (self::GUARDED_ACTIONS as $class) {
            $class::configureUsing(static function (Action $action): void {
                $native = $action->getActionFunction();

                if ($native === null || $action instanceof SyncedDeleteAction || $action instanceof SyncedDeleteBulkAction) {
                    return;
                }

                $action->action(static function (Action $action, ?Schema $schema = null) use ($native): mixed {
                    self::refuseIfSynchronised($action);

                    return $action->evaluate($native, $schema === null ? [] : ['form' => $schema, 'schema' => $schema]);
                });
            }, isImportant: true);
        }

        on('call', static function (mixed $component, string $method, mixed $params): void {
            if ($method === 'updateTableColumnState' && $component instanceof HasTable) {
                self::refuseColumnUpdate($component, is_array($params) ? array_values($params) : []);
            }
        });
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
