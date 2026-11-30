<?php

/*
 * Analysis-only file (listed in phpstan.neon.dist, not autoloaded): PHPStan analyses a trait only in the context
 * of a class that uses it.
 */

namespace OfflineAgency\FilamentMongoDB\PHPStan;

use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\CreatesWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Resources\Pages\Concerns\EditsWithMongoAutoSync;

final class AnalysedCreatePage extends CreateRecord
{
    use CreatesWithMongoAutoSync;
}

final class AnalysedEditPage extends EditRecord
{
    use EditsWithMongoAutoSync;
}
