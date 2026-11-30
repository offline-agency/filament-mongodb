<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniCategory extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
        'slug' => [],
        'featured_at' => ['is-md' => true],
    ];
}
