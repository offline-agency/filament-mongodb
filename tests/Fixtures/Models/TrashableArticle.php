<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use MongoDB\Laravel\Eloquent\SoftDeletes;

/** The Article document with soft deletes: Laravel keeps such an instance marked as existing after delete(). */
class TrashableArticle extends Article
{
    use SoftDeletes;

    protected $table = 'articles';
}
