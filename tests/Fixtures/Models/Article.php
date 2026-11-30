<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use Carbon\CarbonInterface;
use MongoDB\Laravel\Relations\BelongsTo;
use MongoDB\Laravel\Relations\HasMany;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Relationships\EmbedsMany;
use OfflineAgency\MongoAutoSync\Relationships\EmbedsOne;

/**
 * Synchronised source: embeds a MiniCategory copy of each category (EmbedsMany) and of its primary category
 * (EmbedsOne); every category embeds a MiniArticle copy back. Comments are referenced children.
 *
 * @property string $title
 * @property string|null $body
 * @property string $status
 * @property int|null $views
 * @property CarbonInterface|null $published_at
 * @property string|null $team_id
 * @property mixed $categories
 * @property mixed $primary_category
 */
class Article extends MDModel
{
    protected $table = 'articles';

    protected $guarded = [];

    protected $casts = ['published_at' => 'datetime', 'views' => 'integer'];

    protected $items = [
        'title' => [],
        'body' => [],
        'status' => [],
        'views' => [],
        'published_at' => ['is-md' => true],
    ];

    protected $mongoRelation = [
        'categories' => [
            'type' => 'EmbedsMany',
            'mode' => 'classic',
            'model' => MiniCategory::class,
            'modelTarget' => Category::class,
            'methodOnTarget' => 'articles',
            'modelOnTarget' => MiniArticle::class,
        ],
        'primary_category' => [
            'type' => 'EmbedsOne',
            'mode' => 'classic',
            'model' => MiniCategory::class,
            'modelTarget' => Category::class,
            'methodOnTarget' => 'primary_articles',
            'modelOnTarget' => MiniArticle::class,
        ],
        'comments' => [
            'type' => 'HasMany',
            'model' => Comment::class,
            'has-target' => false,
            'foreignKey' => 'article_id',
            'onParentDelete' => 'delete',
        ],
    ];

    public function categories(): EmbedsMany
    {
        return $this->embedsMany(MiniCategory::class);
    }

    public function primary_category(): EmbedsOne
    {
        return $this->embedsOne(MiniCategory::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'article_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'author_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'team_id');
    }
}
