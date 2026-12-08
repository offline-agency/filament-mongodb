<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

/** Articles are tenant-local. The Category model declares a separate catalog connection. */
class TenantArticle extends Article
{
    protected $connection = 'article_tenant';
}
