<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A referenced child of Article (HasMany, deleted with its article by destroyWithSync()).
 *
 * @property string $body
 * @property string|null $article_id
 */
class Comment extends MDModel
{
    protected $table = 'comments';

    protected $guarded = [];

    protected $items = [
        'body' => [],
    ];
}
