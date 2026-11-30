<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use Carbon\CarbonInterface;
use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Relations\BelongsTo;

/**
 * A plain mongodb/laravel-mongodb model (native path): a referenced author and an embedded list of links stored
 * as a plain array attribute.
 *
 * @property string $title
 * @property string|null $body
 * @property string $status
 * @property int $views
 * @property CarbonInterface|null $published_at
 * @property string|null $author_id
 * @property list<array{label: string, url: string}>|null $links
 */
class Post extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'posts';

    protected $guarded = [];

    protected $casts = [
        'views' => 'integer',
        'published_at' => 'datetime',
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'author_id');
    }
}
