<?php

namespace OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns;

use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\AutoSync\RelationshipPayload;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * For an EditRecord page, including saveFormComponentOnly(). Only the persistence step changes; the record keeps
 * the instance Filament resolved (and scoped to the tenant). The page record is replaced by the stored state
 * returned by updateWithSync().
 *
 * Filament saves the ->relationship() components of the form while it reads the form state, before
 * handleRecordUpdate(): a form that would save an Auto Sync relationship that way is refused before save() and
 * saveFormComponentOnly() read it. A page that redeclares one of these methods must call parent:: to keep it.
 *
 * @mixin EditRecord
 */
trait EditsWithMongoAutoSync
{
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        $this->refuseRelationshipComponents();

        parent::save($shouldRedirect, $shouldSendSavedNotification);
    }

    public function saveFormComponentOnly(Component $component): void
    {
        $this->refuseRelationshipComponents();

        parent::saveFormComponentOnly($component);
    }

    private function refuseRelationshipComponents(): void
    {
        $record = $this->getRecord();

        /** @var MDModel $record forResource() checks the model class first */
        MongoAutoSyncDriver::forResource(static::getResource())?->guardForm($record, $this->form);
    }

    /**
     * A select bound to an embedded relationship holds the ids of the embedded copies.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if (MongoAutoSyncDriver::forResource(static::getResource()) === null) {
            return parent::mutateFormDataBeforeFill($data);
        }

        /** @var MDModel $record forResource() checked the model class */
        return RelationshipPayload::fill($record, parent::mutateFormDataBeforeFill($data));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $driver = MongoAutoSyncDriver::forResource(static::getResource());

        if ($driver === null) {
            return parent::handleRecordUpdate($record, $data);
        }

        /** @var MDModel $record forResource() checked the model class */
        return $this->record = $driver->update($record, $data, $this->form);
    }
}
