<?php

/*
 * The conversion from Filament form state to Auto Sync request data, checked against what Auto Sync stores.
 */

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\FilamentMongoDB\AutoSync\RelationshipPayload;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource;

beforeEach(function () {
    $this->news = Category::query()->create(['name' => 'News', 'slug' => 'news', 'featured_at' => '2026-05-06 07:08:09']);
});

it('keeps plain fields and turns selected ids into the mini documents of the stored targets', function () {
    $data = RelationshipPayload::build(new Article, [
        'title' => 'T',
        'categories' => [(string) $this->news->getKey(), (string) $this->news->getKey()],
        'primary_category' => (string) $this->news->getKey(),
    ], creating: true);

    $expected = [['ref_id' => (string) $this->news->getKey(), 'name' => 'News', 'slug' => 'news', 'featured_at' => '2026-05-06T07:08:09+00:00']];

    expect($data['title'])->toBe('T')
        ->and(json_decode($data['categories'], true))->toBe($expected) // duplicates removed
        ->and(json_decode($data['primary_category'], true))->toBe($expected) // a list of one document
        ->and($data)->not->toHaveKey('comments'); // no target: absent stays absent
});

it('adds the omitted relationships with targets on creation only', function () {
    expect(RelationshipPayload::build(new Article, ['title' => 'T'], creating: true))
        ->toBe(['title' => 'T', 'categories' => null, 'primary_category' => null])
        ->and(RelationshipPayload::build(new Article, ['title' => 'T'], creating: false))
        ->toBe(['title' => 'T']);
});

it('encodes an explicit clear', function (mixed $empty) {
    expect(RelationshipPayload::build(new Article, ['categories' => $empty, 'primary_category' => $empty, 'comments' => $empty], creating: false))
        ->toBe(['categories' => '[]', 'primary_category' => null, 'comments' => '[]']);
})->with(['empty list' => [[]], 'null' => [null], 'empty string' => ['']]);

it('passes an already encoded payload and a list of documents through', function () {
    $json = json_encode([['body' => 'hi']]);

    expect(RelationshipPayload::build(new Article, ['comments' => $json], creating: false)['comments'])->toBe($json)
        ->and(RelationshipPayload::build(new Article, ['comments' => ['uuid-1' => ['body' => 'a'], 'uuid-2' => ['body' => 'b']]], creating: false)['comments'])
        ->toBe('[{"body":"a"},{"body":"b"}]');
});

it('converts stored values to JSON-safe values', function () {
    $raw = Category::query()->create(['name' => new ObjectId('65a1b2c3d4e5f60718293a4b'), 'slug' => ['en' => 'x', 'at' => new UTCDateTime(1_700_000_000_000)], 'featured_at' => null]);

    $document = json_decode(RelationshipPayload::build(new Article, ['categories' => [(string) $raw->getKey()]], creating: false)['categories'], true)[0];

    expect($document['name'])->toBe('65a1b2c3d4e5f60718293a4b')
        ->and($document['slug'])->toBe(['en' => 'x', 'at' => '2023-11-14T22:13:20+00:00'])
        ->and($document['featured_at'])->toBeNull();
});

it('rejects a selected target that does not exist with a validation error on the field', function () {
    try {
        RelationshipPayload::build(new Article, ['categories' => [(string) $this->news->getKey(), (string) new ObjectId]], creating: false, statePath: 'form');
        $this->fail('No validation error');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['form.categories']);
    }

    expect(fn () => RelationshipPayload::build(new Article, ['categories' => [new stdClass]], creating: false))
        ->toThrow(ValidationException::class);
});

it('refuses values it cannot send to Auto Sync', function (array $data, string $message) {
    expect(fn () => RelationshipPayload::build(new Article, $data, creating: false))
        ->toThrow(AutoSyncConfigurationException::class, $message);
})->with([
    'unknown field' => [['nickname' => 'x'], 'neither in'],
    'ids for a relationship without target' => [['comments' => ['65a1b2c3d4e5f60718293a4b']], 'ids can only be resolved'],
    'several ids for an EmbedsOne' => [['primary_category' => ['a', 'b']], 'single value'],
]);

it('fills the form state with the ids of the embedded copies', function () {
    $article = new Article;
    $state = RelationshipPayload::fill($article, [
        'title' => 'T',
        'categories' => [['ref_id' => 'a', 'name' => 'A'], ['ref_id' => 'b', 'name' => 'B']],
        'primary_category' => ['ref_id' => 'c', 'name' => 'C'],
        'comments' => [['body' => 'x']],
    ]);

    expect($state)->toBe(['title' => 'T', 'categories' => ['a', 'b'], 'primary_category' => 'c', 'comments' => [['body' => 'x']]])
        ->and(RelationshipPayload::fill($article, ['primary_category' => null])['primary_category'])->toBeNull()
        ->and(RelationshipPayload::fill($article, ['title' => 'only']))->toBe(['title' => 'only']);
});

it('produces data that storeWithSync accepts and stores as the target copies', function () {
    $article = (new Article)->storeWithSync(new Request, RelationshipPayload::build(new Article, [
        'title' => 'Direct', 'status' => 'draft', 'categories' => [(string) $this->news->getKey()],
    ], creating: true), ['request_type' => 'partial']);

    expect(rawDocument('categories', $this->news->getKey())['articles'][0]['title'])->toBe('Direct')
        ->and(rawDocument('articles', $article->getKey())['categories'][0]['featured_at'])->toBeInstanceOf(UTCDateTime::class);
});

describe('references of a relationship with a target', function () {
    beforeEach(function () {
        $this->allowed = Category::query()->create(['name' => 'Allowed', 'slug' => 'allowed']);
        $this->excluded = Category::query()->create(['name' => 'Excluded', 'slug' => 'excluded']);
        // the same Resource query for every representation: the target Resource grants "allowed" only
        CategoryResource::$scope = fn ($query) => $query->where('slug', '!=', 'excluded');
    });

    afterEach(fn () => CategoryResource::$scope = null);

    $representations = [
        'id' => fn (Category $category) => (string) $category->getKey(),
        'list of ids' => fn (Category $category) => [(string) $category->getKey()],
        'document' => fn (Category $category) => ['ref_id' => (string) $category->getKey(), 'name' => 'Outdated'],
        'list of documents' => fn (Category $category) => [['ref_id' => (string) $category->getKey(), 'name' => 'Outdated']],
        'JSON list of documents' => fn (Category $category) => json_encode([['ref_id' => (string) $category->getKey(), 'name' => 'Outdated']]),
        'JSON document' => fn (Category $category) => json_encode(['ref_id' => (string) $category->getKey(), 'name' => 'Outdated']),
        'JSON list of ids' => fn (Category $category) => json_encode([(string) $category->getKey()]),
        'JSON id' => fn (Category $category) => json_encode((string) $category->getKey()),
        'documents keyed by item' => fn (Category $category) => ['item-1' => ['ref_id' => (string) $category->getKey(), 'name' => 'Outdated']],
    ];

    it('rebuilds a permitted target from its stored values', function (Closure $represent) {
        foreach (['categories', 'primary_category'] as $relationship) {
            $documents = json_decode(RelationshipPayload::build(new Article, [$relationship => $represent($this->allowed)], creating: false)[$relationship], true);

            expect($documents)->toBe([['ref_id' => (string) $this->allowed->getKey(), 'name' => 'Allowed', 'slug' => 'allowed', 'featured_at' => null]]);
        }
    })->with($representations);

    it('rejects an excluded or missing target with the same field error', function (Closure $represent) {
        foreach ([$this->excluded, (new Category)->forceFill(['id' => (string) new ObjectId])] as $target) {
            foreach (['categories', 'primary_category'] as $relationship) {
                try {
                    RelationshipPayload::build(new Article, [$relationship => $represent($target)], creating: false);
                    $this->fail("{$relationship} accepted");
                } catch (ValidationException $exception) {
                    expect(array_keys($exception->errors()))->toBe(["data.{$relationship}"]);
                }
            }
        }
    })->with($representations);

    it('rejects a malformed reference with the same field error', function (mixed $value) {
        try {
            RelationshipPayload::build(new Article, ['categories' => $value], creating: false);
            $this->fail('accepted');
        } catch (ValidationException $exception) {
            expect(array_keys($exception->errors()))->toBe(['data.categories']);
        }
    })->with([
        'document without ref_id' => [[['name' => 'Allowed']]],
        'single document without ref_id' => [['name' => 'Allowed']],
        'empty JSON object' => ['{}'],
        'JSON document without ref_id' => ['{"name": "Allowed"}'],
        'empty ref_id' => [[['ref_id' => '']]],
        'nested list' => [[[['x']]]],
        'JSON scalar' => ['true'],
        'object' => [[new stdClass]],
    ]);

    it('never reads the values of a document without ref_id as references', function () {
        foreach ([['name' => (string) $this->allowed->getKey()], json_encode(['name' => (string) $this->allowed->getKey()])] as $value) {
            expect(fn () => RelationshipPayload::build(new Article, ['categories' => $value], creating: false))->toThrow(ValidationException::class);
        }
    });

    it('keeps the order and removes duplicates across representations', function () {
        $other = Category::query()->create(['name' => 'Other', 'slug' => 'other']);
        $documents = json_decode(RelationshipPayload::build(new Article, ['categories' => [
            ['ref_id' => (string) $other->getKey()], (string) $this->allowed->getKey(), (string) $other->getKey(),
        ]], creating: false)['categories'], true);

        expect(array_column($documents, 'ref_id'))->toBe([(string) $other->getKey(), (string) $this->allowed->getKey()]);
    });

    it('checks the single value of an EmbedsOne after decoding', function (mixed $value) {
        expect(fn () => RelationshipPayload::build(new Article, ['primary_category' => $value], creating: false))
            ->toThrow(AutoSyncConfigurationException::class, 'single value');
    })->with([
        'JSON list of two documents' => fn () => json_encode([['ref_id' => (string) $this->allowed->getKey()], ['ref_id' => (string) $this->news->getKey()]]),
        'list of two documents' => fn () => [['ref_id' => (string) $this->allowed->getKey()], ['ref_id' => (string) $this->news->getKey()]],
    ]);

    it('accepts the same target twice in an EmbedsOne', function () {
        $documents = json_decode(RelationshipPayload::build(new Article, ['primary_category' => json_encode([['ref_id' => (string) $this->allowed->getKey()], (string) $this->allowed->getKey()])], creating: false)['primary_category'], true);

        expect($documents)->toHaveCount(1);
    });
});

it('refuses several values for an EmbedsOne relationship without a target', function () {
    $model = new class extends Article
    {
        protected $mongoRelation = ['address' => ['type' => 'EmbedsOne', 'model' => Category::class]];
    };

    expect(fn () => RelationshipPayload::build($model, ['address' => [['city' => 'Turin'], ['city' => 'Milan']]], creating: false))
        ->toThrow(AutoSyncConfigurationException::class, 'takes a single value');
});
