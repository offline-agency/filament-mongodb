<?php

namespace OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;

/**
 * For a CreateRecord page. Only the persistence step changes: authorisation, validation, mutateFormDataBeforeCreate(),
 * the lifecycle hooks, the notification and the redirect stay Filament's. A Resource that does not implement
 * SyncsWithMongoAutoSync keeps the native handleRecordCreation().
 *
 * @mixin CreateRecord
 */
trait CreatesWithMongoAutoSync
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $driver = MongoAutoSyncDriver::forResource(static::getResource());

        if ($driver === null) {
            return parent::handleRecordCreation($data);
        }

        return $driver->create($data, $this->form, $this->getParentRecord());
    }
}
