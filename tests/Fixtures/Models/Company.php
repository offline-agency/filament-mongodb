<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use MongoDB\Laravel\Eloquent\Model;

/**
 * The company of an author: the second hop of a referenced relationship path (author.company.name).
 *
 * @property string $name
 */
class Company extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'companies';

    protected $guarded = [];
}
