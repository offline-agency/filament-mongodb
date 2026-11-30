<?php

namespace OfflineAgency\FilamentMongoDB\Actions;

use Filament\Actions\DeleteBulkAction;
use Illuminate\Database\Eloquent\Model;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use Throwable;

/**
 * Filament's DeleteBulkAction where each selected record of a synchronised Resource is deleted with
 * destroyWithSync(), one by one, and reported to Filament's bulk notifications (success, partial, none) as the
 * native action does. Records of a Resource on the native path are deleted with delete().
 */
class SyncedDeleteBulkAction extends DeleteBulkAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->using(static function (DeleteBulkAction $action, iterable $records, mixed $livewire): void {
            $model = $action->getModel();
            $resource = $model === null ? null : MongoAutoSyncDriver::resourceFor($livewire, $model);
            $driver = $resource === null ? null : MongoAutoSyncDriver::forResource($resource);

            if ($driver !== null && ! $action->shouldFetchSelectedRecords()) {
                throw AutoSyncConfigurationException::bulkDeleteWithoutRecords((string) $resource);
            }

            $isFirstException = true;

            foreach ($records as $record) {
                /** @var Model $record */
                try {
                    /** @var MDModel $record when a driver exists */
                    $deleted = $driver === null ? (bool) $record->delete() : $driver->delete($record);
                    $deleted || $action->reportBulkProcessingFailure();
                } catch (Throwable $exception) {
                    $action->reportBulkProcessingFailure();

                    if ($isFirstException) {
                        report($exception);
                        $isFirstException = false;
                    }
                }
            }
        });
    }
}
