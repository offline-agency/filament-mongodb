<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Relations\BelongsTo;
use MongoDB\Laravel\Relations\HasMany;

/**
 * A plain mongodb/laravel-mongodb model (native path).
 *
 * @property string $name
 */
class Author extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'authors';

    protected $guarded = [];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class, 'author_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'author_id');
    }
}
