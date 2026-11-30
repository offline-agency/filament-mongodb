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
