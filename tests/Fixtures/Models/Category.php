<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use Carbon\CarbonInterface;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Relationships\EmbedsMany;

/**
 * Synchronised target (and source): embeds a MiniArticle copy of each article that links to it.
 *
 * @property string $name
 * @property string $slug
 * @property CarbonInterface|null $featured_at
 * @property mixed $articles
 * @property mixed $primary_articles
 */
class Category extends MDModel
{
    protected $table = 'categories';

    protected $guarded = [];

    protected $casts = ['featured_at' => 'datetime'];

    protected $items = [
        'name' => [],
        'slug' => [],
        'featured_at' => ['is-md' => true],
    ];

    protected $mongoRelation = [
        'articles' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => MiniArticle::class,
            'modelTarget' => Article::class,
            'methodOnTarget' => 'categories',
            'modelOnTarget' => MiniCategory::class,
        ],
        'primary_articles' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => MiniArticle::class,
            'modelTarget' => Article::class,
            'methodOnTarget' => 'primary_category',
            'modelOnTarget' => MiniCategory::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    public function articles(): EmbedsMany
    {
        return $this->embedsMany(MiniArticle::class);
    }

    public function primary_articles(): EmbedsMany
    {
        return $this->embedsMany(MiniArticle::class);
    }
}
