<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniArticle extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'title' => [],
        'status' => [],
    ];
}
