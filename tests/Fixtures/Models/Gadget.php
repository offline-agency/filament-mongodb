<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use MongoDB\Laravel\Eloquent\Model;

/**
 * A plain model used by a Resource that wrongly opts into Auto Sync: it has no *WithSync() methods.
 *
 * @property string $name
 */
class Gadget extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'gadgets';

    protected $guarded = [];
}
