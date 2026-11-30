<?php

namespace OfflineAgency\FilamentMongoDB\Actions;

use Filament\Actions\DeleteAction;
use Illuminate\Database\Eloquent\Model;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Filament's DeleteAction (modal, notification, authorisation, redirect) whose persistence step is
 * destroyWithSync() for a synchronised Resource and the native delete() otherwise.
 */
class SyncedDeleteAction extends DeleteAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->using(static function (Model $record, mixed $livewire): bool {
            $resource = MongoAutoSyncDriver::resourceFor($livewire, $record);
            $driver = $resource === null ? null : MongoAutoSyncDriver::forResource($resource);

            if ($driver === null) {
                return (bool) $record->delete();
            }

            /** @var MDModel $record forResource() checked the model class */
            return $driver->delete($record);
        });
    }
}
