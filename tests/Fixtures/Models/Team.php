<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Relations\HasMany;

/**
 * @property string $name
 * @property string $slug
 */
class Team extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'teams';

    protected $guarded = [];

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class, 'team_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(Note::class, 'team_id');
    }
}
