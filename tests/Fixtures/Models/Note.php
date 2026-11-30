<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use MongoDB\Laravel\Relations\BelongsToMany;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A synchronised model owned by its tenants through a BelongsToMany: the bridge refuses to create it.
 *
 * @property string $title
 */
class Note extends MDModel
{
    protected $table = 'notes';

    protected $items = [
        'title' => [],
    ];

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class);
    }
}
