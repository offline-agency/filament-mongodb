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
 * native action does. Records of a Resource on the native path are deleted with delete(), or with the selected
 * records query when the action does not fetch them (fetchSelectedRecords(false)), as Filament's own action does.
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

            if (! $action->shouldFetchSelectedRecords()) {
                // a synchronised record is deleted one by one; a native selection, as Filament does, in one query
                $driver === null || throw AutoSyncConfigurationException::bulkDeleteWithoutRecords((string) $resource);

                try {
                    $result = $action->getSelectedRecordsQuery()->delete();
                } catch (Throwable $exception) {
                    $action->reportCompleteBulkProcessingFailure();
                    report($exception);

                    return;
                }

                self::reportQueryDeletion($action, $result);

                return;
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

    /**
     * The MongoDB builder returns the deleted count; a custom onDelete() handler may return anything. false is a
     * failure of the whole selection, a count is taken as reported (within the selection), and any other value
     * (true, null) is indeterminate: the records of the selection that are gone are counted, never assumed.
     */
    private static function reportQueryDeletion(DeleteBulkAction $action, mixed $result): void
    {
        $total = $action->getTotalSelectedRecordsCount();

        if ($result === false) {
            $action->reportCompleteBulkProcessingFailure();

            return;
        }

        if (is_int($result)) {
            $action->reportBulkProcessingSuccessfulRecordsCount(min(max($result, 0), $total));

            return;
        }

        try {
            $left = $action->getSelectedRecordsQuery()->count();
        } catch (Throwable $exception) {
            // the outcome is unknown: no record is reported as deleted
            $action->reportCompleteBulkProcessingFailure();
            report($exception);

            return;
        }

        $action->reportBulkProcessingSuccessfulRecordsCount(min(max($total - $left, 0), $total));
    }
}
