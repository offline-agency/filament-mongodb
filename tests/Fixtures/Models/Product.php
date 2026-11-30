<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use MongoDB\Laravel\Eloquent\Model;

/**
 * A plain model whose _id is a custom string (e.g. a SKU), not an ObjectId.
 *
 * @property string $id
 * @property string $name
 * @property float $price
 */
class Product extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'products';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['price' => 'float'];
}
