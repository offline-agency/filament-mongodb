<?php

/*
 * The integer 123 and the string "123" are two different MongoDB keys. A synchronised write keeps that BSON type
 * end to end: the target a form selects, the ref_id of the stored copy, the inverse copy written on the target,
 * the value the form shows again, and the record a deletion journals, checks and cleans up.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\AutoSync\PendingDeletion;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\AutoSync\DatabasePerTenantResolver;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Comment;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\TrashableArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\CreateArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\EditArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource;

use function Pest\Livewire\livewire;

beforeEach(function () {
    editor();
});

/**
 * @return list<array<string, mixed>>
 */
function rawDocuments(string $collection, array $filter = []): array
{
    return DB::connection('mongodb')->getDatabase()->selectCollection($collection)
        ->find($filter, ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray();
}

/**
 * An article with an explicit key, linked to its categories through Auto Sync, and its comments.
 *
 * @param  list<Category>  $categories
 */
function keyedArticle(int|string $id, string $title, array $categories, Category $primary, int $comments, string $model = Article::class): Article
{
    $article = $model::query()->create(['id' => $id, 'title' => $title, 'status' => 'draft']);
    MongoAutoSyncDriver::forResource(ArticleResource::class)->update($article, [
        'categories' => array_map(fn (Category $category) => (string) $category->getKey(), $categories),
        'primary_category' => (string) $primary->getKey(),
    ]);

    for ($i = 1; $i <= $comments; $i++) {
        Comment::query()->create(['body' => "{$title} {$i}", 'article_id' => $id]);
    }

    return $model::query()->where('_id', $id)->sole();
}

/**
 * Every place the key is still referenced, compared with its BSON type (=== on the raw values).
 *
 * @return array{article: bool, comments: int, copies: list<string>}
 */
function typedTraces(int|string $id): array
{
    $copies = [];
    foreach (rawDocuments('categories') as $category) {
        foreach (['articles', 'primary_articles'] as $relation) {
            foreach ($category[$relation] ?? [] as $copy) {
                if (($copy['ref_id'] ?? null) === $id) {
                    $copies[] = "{$category['slug']}.{$relation}";
                }
            }
        }
    }
    sort($copies);

    return [
        'article' => array_filter(rawDocuments('articles', ['_id' => $id]), fn ($article) => ($article['deleted_at'] ?? null) === null) !== [],
        'comments' => count(rawDocuments('comments', ['article_id' => $id])),
        'copies' => $copies,
    ];
}

describe('recovering the deletion of the integer key while the string twin lives', function () {
    beforeEach(function () {
        $this->news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
        $this->tech = Category::query()->create(['name' => 'Tech', 'slug' => 'tech']);
    });

    it('cleans only the integer record, from a fresh process', function (string $model) {
        $number = keyedArticle(123, 'Number', [$this->news, $this->tech], $this->news, 2, $model);
        keyedArticle('123', 'Digits', [$this->news], $this->tech, 2);
        $digits = ['article' => true, 'comments' => 2, 'copies' => ['news.articles', 'tech.primary_articles']];
        expect(typedTraces(123))->toBe(['article' => true, 'comments' => 2, 'copies' => ['news.articles', 'news.primary_articles', 'tech.articles']])
            ->and(typedTraces('123'))->toBe($digits);

        Comment::deleting(fn (Comment $comment) => $comment->body === 'Number 2' ? throw new RuntimeException('cleanup interrupted') : null);
        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($number))->toThrow(RuntimeException::class, 'cleanup interrupted');

        expect(typedTraces(123)['article'])->toBeFalse()
            ->and(typedTraces('123'))->toBe($digits)
            ->and(PendingDeletion::pending())->toHaveCount(1)
            ->and(PendingDeletion::pending()[0]['key'])->toBe(123);

        test()->refreshApplication();
        usePanel('admin');
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();

        expect(typedTraces(123))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(typedTraces('123'))->toBe($digits)
            ->and(PendingDeletion::pending())->toBe([]);
        if ($model === TrashableArticle::class) {
            expect(rawDocuments('articles', ['_id' => 123])[0]['deleted_at'])->not->toBeNull();
        }
    })->with(['hard delete' => Article::class, 'soft delete' => TrashableArticle::class]);

    it('cleans only the integer record in its tenant database', function () {
        config()->set('laravel-mongo-auto-sync.context_resolver', DatabasePerTenantResolver::class);
        $resolver = new DatabasePerTenantResolver;

        try {
            $resolver->run('acme', function () {
                $news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
                $number = keyedArticle(123, 'Number', [$news], $news, 1);
                keyedArticle('123', 'Digits', [$news], $news, 1);
                Comment::deleting(fn () => throw new RuntimeException('cleanup interrupted'));
                expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($number))->toThrow(RuntimeException::class);
            });

            test()->refreshApplication();
            usePanel('admin');
            config()->set('laravel-mongo-auto-sync.context_resolver', DatabasePerTenantResolver::class);
            $this->artisan('filament-mongodb:resume-deletions', ['--tenant' => ['acme']])->expectsOutputToContain('finished')->assertSuccessful();

            $resolver->run('acme', fn () => expect(typedTraces(123))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
                ->and(typedTraces('123'))->toBe(['article' => true, 'comments' => 1, 'copies' => ['news.articles', 'news.primary_articles']])
                ->and(PendingDeletion::pending())->toBe([]));
        } finally {
            $resolver->run('acme', fn () => DB::connection('mongodb')->getDatabase()->drop());
        }
    });

    it('drops the entry of the integer record when only the integer record is still stored', function () {
        $number = keyedArticle(123, 'Number', [$this->news], $this->news, 1);
        PendingDeletion::open($number, ArticleResource::class);
        // the integer record is stored, its string twin is not: the twin does not stand for it, nor the reverse
        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('not deleted')->assertSuccessful();

        expect(typedTraces(123))->toBe(['article' => true, 'comments' => 1, 'copies' => ['news.articles', 'news.primary_articles']]);
    });
});

describe('a literal BSON string and its ObjectId twin', function () {
    beforeEach(function () {
        $this->oid = new ObjectId;
        $this->hex = (string) $this->oid;
        $this->collection = DB::connection('mongodb')->getDatabase()->selectCollection('articles');
        $this->collection->insertMany([
            ['_id' => $this->oid, 'title' => 'ObjectId', 'status' => 'draft'],
            ['_id' => $this->hex, 'title' => 'String', 'status' => 'draft'],
        ]);
        $this->stringDocument = Article::query()->where('title', 'String')->sole();
        $this->objectDocument = Article::query()->where('title', 'ObjectId')->sole();
    });

    it('preserves both journal entries and the live twin while downstream references are ambiguous', function (bool $keepString) {
        $kept = $keepString ? $this->stringDocument : $this->objectDocument;
        $removed = $keepString ? $this->objectDocument : $this->stringDocument;
        PendingDeletion::open($kept, ArticleResource::class);
        PendingDeletion::open($removed, ArticleResource::class);
        Comment::query()->create(['body' => 'Belongs to the live twin', 'article_id' => $this->hex]);
        $this->collection->deleteOne(['_id' => $removed->getAttributes()['id']]);

        expect(MongoAutoSyncDriver::isStored($kept))->toBeTrue()
            ->and(MongoAutoSyncDriver::isStored($removed))->toBeFalse();
        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('BSON key twin')->assertFailed();

        $entries = collect(PendingDeletion::pending())->keyBy(fn (array $entry) => get_debug_type($entry['key']));
        expect($entries)->toHaveCount(2)
            ->and($entries[$keepString ? 'string' : ObjectId::class]['status'])->toBe('not deleted')
            ->and($entries[$keepString ? ObjectId::class : 'string']['status'])->toBe('failed')
            ->and(rawDocuments('articles')[0]['title'])->toBe($kept->title)
            ->and(rawDocuments('comments')[0]['body'])->toBe('Belongs to the live twin');

        $this->collection->deleteOne(['_id' => $kept->getAttributes()['id']]);
        $this->artisan('filament-mongodb:resume-deletions')->assertSuccessful();
        expect(PendingDeletion::pending())->toBe([])->and(rawDocuments('comments'))->toBe([]);
    })->with(['literal string survives' => true, 'ObjectId survives' => false]);

    it('refuses writes which the MongoDB driver would direct at the ObjectId twin', function () {
        $driver = MongoAutoSyncDriver::forResource(ArticleResource::class);
        expect(fn () => $driver->update($this->stringDocument, ['title' => 'Changed']))
            ->toThrow(AutoSyncConfigurationException::class, 'literal BSON string')
            ->and(fn () => $driver->delete($this->stringDocument))
            ->toThrow(AutoSyncConfigurationException::class, 'literal BSON string')
            ->and(fn () => $driver->update($this->objectDocument, ['title' => 'Changed']))
            ->toThrow(AutoSyncConfigurationException::class, 'literal BSON string')
            ->and(fn () => $driver->delete($this->objectDocument))
            ->toThrow(AutoSyncConfigurationException::class, 'literal BSON string');

        expect(rawDocuments('articles', ['_id' => $this->oid])[0]['title'])->toBe('ObjectId')
            ->and(rawDocuments('articles', ['_id' => $this->hex])[0]['title'])->toBe('String')
            ->and(PendingDeletion::pending())->toBe([]);

        $this->collection->deleteOne(['_id' => $this->hex]);
        $driver->update($this->objectDocument, ['title' => 'Unambiguous']);
        expect(rawDocuments('articles', ['_id' => $this->oid])[0]['title'])->toBe('Unambiguous');
    });

    it('checks the presence of each BSON type exactly, with and without its twin', function (bool $string, bool $twin) {
        $kept = $string ? $this->stringDocument : $this->objectDocument;
        $other = $string ? $this->objectDocument : $this->stringDocument;
        if (! $twin) {
            $this->collection->deleteOne(['_id' => $other->getAttributes()['id']]);
        }

        expect(MongoAutoSyncDriver::isStored($kept))->toBeTrue()
            ->and(MongoAutoSyncDriver::hasKeyTwin($kept))->toBe($twin);

        $this->collection->deleteOne(['_id' => $kept->getAttributes()['id']]);

        expect(MongoAutoSyncDriver::isStored($kept))->toBeFalse()
            ->and(MongoAutoSyncDriver::isStored($other))->toBe($twin)
            ->and(MongoAutoSyncDriver::hasKeyTwin($kept))->toBe($twin)
            ->and(rawDocuments('articles'))->toHaveCount($twin ? 1 : 0);
    })->with(['literal string' => true, 'ObjectId' => false])->with(['with its twin' => true, 'alone' => false]);

    it('resumes the deletion of one type without its twin, and leaves the other type alone when it lives', function (bool $string, bool $twin) {
        $removed = $string ? $this->stringDocument : $this->objectDocument;
        $other = $string ? $this->objectDocument : $this->stringDocument;
        if (! $twin) {
            $this->collection->deleteOne(['_id' => $other->getAttributes()['id']]);
        }
        PendingDeletion::open($removed, ArticleResource::class);
        $this->collection->deleteOne(['_id' => $removed->getAttributes()['id']]);
        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();

        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain($twin ? 'BSON key twin' : 'finished')->assertExitCode($twin ? 1 : 0)->run();

        expect(PendingDeletion::pending())->toHaveCount($twin ? 1 : 0)
            ->and(array_column(rawDocuments('articles'), 'title'))->toBe($twin ? [$other->title] : []);
    })->with(['literal string' => true, 'ObjectId' => false])->with(['with its twin' => true, 'alone' => false]);

    it('refuses a write on a literal hexadecimal string key even without its twin, before rereading it', function () {
        $this->collection->deleteOne(['_id' => $this->oid]);

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->update($this->stringDocument, ['title' => 'Changed']))
            ->toThrow(AutoSyncConfigurationException::class, 'literal BSON string')
            ->and(rawDocuments('articles'))->toHaveCount(1)
            ->and(rawDocuments('articles')[0]['_id'])->toBe($this->hex)
            ->and(rawDocuments('articles')[0]['title'])->toBe('String');
    });
});

describe('selecting the integer or the string target', function () {
    beforeEach(function () {
        Category::query()->create(['id' => 123, 'name' => 'Integer', 'slug' => 'integer']);
        Category::query()->create(['id' => '123', 'name' => 'Digits', 'slug' => 'digits']);
        Category::query()->create(['id' => '0123', 'name' => 'Leading zero', 'slug' => 'leading-zero']);
    });

    afterEach(fn () => CategoryResource::$scope = null);

    /**
     * The categories of the stored article (raw ref_id and name), and the categories that hold its copy.
     */
    function storedLinks(string $title): array
    {
        $article = rawDocuments('articles', ['title' => $title])[0];
        $holders = [];
        foreach (rawDocuments('categories') as $category) {
            foreach (['articles', 'primary_articles'] as $relation) {
                foreach ($category[$relation] ?? [] as $copy) {
                    if ($copy['ref_id'] == $article['_id']) {
                        $holders[] = [$relation, $category['_id']];
                    }
                }
            }
        }

        return [
            'categories' => array_map(fn ($copy) => [$copy['ref_id'], $copy['name']], $article['categories'] ?? []),
            'primary' => isset($article['primary_category']) ? [$article['primary_category']['ref_id'], $article['primary_category']['name']] : null,
            'holders' => $holders,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    function createArticleWith(array $state): mixed
    {
        return livewire(CreateArticle::class)->fillForm(['status' => 'draft', ...$state])->call('create');
    }

    it('stores, synchronises and shows again the twin that the target Resource grants', function (string $excluded, int|string $stored, string $name, int|string $submitted) {
        CategoryResource::$scope = fn ($query) => $query->where('slug', '!=', $excluded);

        createArticleWith(['title' => 'Picked', 'categories' => [$submitted], 'primary_category' => $submitted])->assertHasNoFormErrors();

        expect(storedLinks('Picked'))->toBe([
            'categories' => [[$stored, $name]],
            'primary' => [$stored, $name],
            'holders' => [['articles', $stored], ['primary_articles', $stored]],
        ]);

        // reopened, the form shows the stored target; saved unchanged, it keeps it
        $article = Article::query()->where('title', 'Picked')->sole();
        $form = livewire(EditArticle::class, ['record' => (string) $article->getKey()]);
        expect($form->get('data.categories'))->toEqual([123])
            ->and($form->get('data.primary_category'))->toEqual(123);
        $form->call('save')->assertHasNoFormErrors();

        expect(storedLinks('Picked'))->toBe([
            'categories' => [[$stored, $name]],
            'primary' => [$stored, $name],
            'holders' => [['articles', $stored], ['primary_articles', $stored]],
        ]);
    })->with([
        'integer granted, integer submitted' => ['digits', 123, 'Integer', 123],
        'integer granted, string submitted' => ['digits', 123, 'Integer', '123'],
        'string granted, integer submitted' => ['integer', '123', 'Digits', 123],
        'string granted, string submitted' => ['integer', '123', 'Digits', '123'],
    ]);

    it('refuses before writing a form value that both granted twins match', function (int|string $submitted) {
        createArticleWith(['title' => 'Ambiguous', 'categories' => [$submitted]])
            ->assertHasFormErrors(['categories']);
        createArticleWith(['title' => 'Ambiguous', 'primary_category' => $submitted])
            ->assertHasFormErrors(['primary_category']);

        expect(rawDocuments('articles', ['title' => 'Ambiguous']))->toBe([])
            ->and(array_merge(...array_map(fn ($category) => [...$category['articles'] ?? [], ...$category['primary_articles'] ?? []], rawDocuments('categories'))))->toBe([]);
    })->with(['integer' => 123, 'string' => '123']);

    it('keeps a string key with a leading zero as a string', function () {
        createArticleWith(['title' => 'Zero', 'categories' => ['0123'], 'primary_category' => '0123'])->assertHasNoFormErrors();

        expect(storedLinks('Zero'))->toBe([
            'categories' => [['0123', 'Leading zero']],
            'primary' => ['0123', 'Leading zero'],
            'holders' => [['articles', '0123'], ['primary_articles', '0123']],
        ]);
        $article = Article::query()->where('title', 'Zero')->sole();
        livewire(EditArticle::class, ['record' => (string) $article->getKey()])->assertSet('data.categories', ['0123'])->call('save')->assertHasNoFormErrors();
        expect(storedLinks('Zero')['categories'])->toBe([['0123', 'Leading zero']]);
    });

    it('resolves the typed ref_id of JSON documents, also to both twins', function () {
        $driver = MongoAutoSyncDriver::forResource(ArticleResource::class);
        $article = $driver->create(['title' => 'Json', 'status' => 'draft', 'categories' => '[{"ref_id": 123}, {"ref_id": "123", "name": "Outdated"}, {"ref_id": 123}, "0123"]', 'primary_category' => '{"ref_id": "123"}']);

        expect(storedLinks('Json'))->toBe([
            'categories' => [[123, 'Integer'], ['123', 'Digits'], ['0123', 'Leading zero']],
            'primary' => ['123', 'Digits'],
            'holders' => [['articles', 123], ['articles', '123'], ['primary_articles', '123'], ['articles', '0123']],
        ]);

        $driver->update($article, ['primary_category' => '[123]', 'categories' => '["123"]']);
        expect(storedLinks('Json'))->toBe([
            'categories' => [['123', 'Digits']],
            'primary' => [123, 'Integer'],
            'holders' => [['primary_articles', 123], ['articles', '123']],
        ]);

        // the form then holds 123 for either twin: saving it unchanged is refused, nothing is rewritten
        livewire(EditArticle::class, ['record' => (string) $article->getKey()])->call('save')->assertHasFormErrors(['categories']);
        expect(storedLinks('Json')['categories'])->toBe([['123', 'Digits']]);
    });

    it('rejects the twin that the target Resource excludes, before writing', function () {
        CategoryResource::$scope = fn ($query) => $query->where('slug', '!=', 'digits');

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->create(['title' => 'Scoped', 'status' => 'draft', 'categories' => '["123"]']))
            ->toThrow(ValidationException::class);
        expect(rawDocuments('articles', ['title' => 'Scoped']))->toBe([]);
    });

    it('heals a copy that an earlier version stored with the string form of an integer key', function () {
        Category::query()->where('_id', '123')->delete();
        $article = Article::query()->create(['title' => 'Legacy', 'status' => 'draft', 'categories' => [['ref_id' => '123', 'name' => 'Integer', 'slug' => 'integer', 'featured_at' => null]]]);

        livewire(EditArticle::class, ['record' => (string) $article->getKey()])->call('save')->assertHasNoFormErrors();

        expect(storedLinks('Legacy')['categories'])->toBe([[123, 'Integer']])
            ->and(storedLinks('Legacy')['holders'])->toBe([['articles', 123]]);
    });
});
