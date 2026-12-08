<?php

/*
 * The behaviours shared by the two paths, run on the same assertions:
 * - native: PostResource, a plain mongodb/laravel-mongodb model, Filament's own pages and actions;
 * - synced: ArticleResource, an Auto Sync MDModel, the bridge traits and actions.
 * Every write is checked by reading the raw document back from MongoDB.
 */

use Filament\Actions\Testing\TestAction;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Post;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\PostResource;

use function Pest\Livewire\livewire;

dataset('paths', [
    'native' => [[
        'resource' => PostResource::class,
        'model' => Post::class,
        'collection' => 'posts',
        'list' => PostResource\Pages\ListPosts::class,
        'create' => PostResource\Pages\CreatePost::class,
        'edit' => PostResource\Pages\EditPost::class,
        'view' => PostResource\Pages\ViewPost::class,
    ]],
    'synced' => [[
        'resource' => ArticleResource::class,
        'model' => Article::class,
        'collection' => 'articles',
        'list' => ArticleResource\Pages\ListArticles::class,
        'create' => ArticleResource\Pages\CreateArticle::class,
        'edit' => ArticleResource\Pages\EditArticle::class,
        'view' => ArticleResource\Pages\ViewArticle::class,
    ]],
]);

beforeEach(fn () => editor());

it('creates a record from the create page', function (array $path) {
    livewire($path['create'])
        ->fillForm(['title' => 'First', 'body' => 'Body', 'status' => 'published', 'views' => 12, 'published_at' => '2026-03-04 05:06:07'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified()
        ->assertRedirect();

    $record = $path['model']::query()->sole();
    $document = rawDocument($path['collection'], $record->getKey());

    expect($document['title'])->toBe('First')
        ->and($document['body'])->toBe('Body')
        ->and($document['status'])->toBe('published')
        ->and($document['views'])->toBe(12)
        ->and($document['published_at'])->toBeInstanceOf(UTCDateTime::class)
        ->and($document['published_at']->toDateTime()->format('Y-m-d H:i:s'))->toBe('2026-03-04 05:06:07')
        ->and($document['_id'])->toBeInstanceOf(ObjectId::class);
})->with('paths');

it('rejects an invalid form without writing', function (array $path) {
    livewire($path['create'])
        ->fillForm(['title' => '', 'status' => 'draft', 'views' => -1])
        ->call('create')
        ->assertHasFormErrors(['title' => 'required', 'views' => 'min'])
        ->assertNotNotified();

    expect($path['model']::query()->count())->toBe(0);
})->with('paths');

it('resolves a record by its ObjectId in the URL', function (array $path) {
    [$record] = seedRecords($path['model'], [['title' => 'Routed', 'status' => 'draft', 'views' => 1]]);
    $slug = $path['resource']::getSlug();

    $this->get("/admin/{$slug}/{$record->getKey()}")->assertOk()->assertSee('Routed');
    $this->get("/admin/{$slug}/{$record->getKey()}/edit")->assertOk()->assertSee('Routed');
    $this->get("/admin/{$slug}/".new ObjectId)->assertNotFound();
    $this->get("/admin/{$slug}/not-an-object-id/edit")->assertNotFound();
})->with('paths');

it('shows a record on the view page', function (array $path) {
    [$record] = seedRecords($path['model'], [['title' => 'Shown', 'status' => 'published', 'views' => 7]]);

    livewire($path['view'], ['record' => (string) $record->getKey()])
        ->assertOk()
        ->assertSee('Shown')
        ->assertSee('published');
})->with('paths');

it('edits a field and keeps the others', function (array $path) {
    [$record] = seedRecords($path['model'], [['title' => 'Before', 'body' => 'Kept', 'status' => 'draft', 'views' => 5]]);

    livewire($path['edit'], ['record' => (string) $record->getKey()])
        ->assertSchemaStateSet(['title' => 'Before', 'body' => 'Kept'])
        ->fillForm(['title' => 'After'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $document = rawDocument($path['collection'], $record->getKey());
    expect($document['title'])->toBe('After')
        ->and($document['body'])->toBe('Kept')
        ->and($document['status'])->toBe('draft')
        ->and($document['views'])->toBe(5);
})->with('paths');

it('deletes a record from the edit page header action', function (array $path) {
    [$record, $other] = seedRecords($path['model'], [['title' => 'Gone', 'status' => 'draft'], ['title' => 'Stays', 'status' => 'draft']]);

    livewire($path['edit'], ['record' => (string) $record->getKey()])
        ->callAction('delete')
        ->assertNotified()
        ->assertRedirect();

    expect(rawDocument($path['collection'], $record->getKey()))->toBeNull()
        ->and(rawDocument($path['collection'], $other->getKey()))->not->toBeNull();
})->with('paths');

it('deletes a record from the table row action', function (array $path) {
    [$record] = seedRecords($path['model'], [['title' => 'Row', 'status' => 'draft']]);

    livewire($path['list'])
        ->callAction(TestAction::make('delete')->table($record))
        ->assertNotified();

    expect(rawDocument($path['collection'], $record->getKey()))->toBeNull();
})->with('paths');

it('deletes the selected records with the bulk action', function (array $path) {
    $records = seedRecords($path['model'], [['title' => 'A', 'status' => 'draft'], ['title' => 'B', 'status' => 'draft'], ['title' => 'C', 'status' => 'draft']]);

    livewire($path['list'])
        ->selectTableRecords([$records[0]->getKey(), $records[1]->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertNotified();

    expect($path['model']::query()->pluck('title')->all())->toBe(['C']);
})->with('paths');

it('searches, case-insensitively, on a searchable column', function (array $path) {
    $records = seedRecords($path['model'], [['title' => 'Alpha MongoDB', 'status' => 'draft'], ['title' => 'Beta', 'status' => 'draft'], ['title' => 'alphabet', 'status' => 'draft']]);

    livewire($path['list'])
        ->searchTable('ALPHA')
        ->assertCanSeeTableRecords([$records[0], $records[2]])
        ->assertCanNotSeeTableRecords([$records[1]])
        ->searchTable('a.*') // a regex in the search term is matched literally
        ->assertCountTableRecords(0);
})->with('paths');

it('distinguishes a quoted place name from separate words and resets the search', function (array $path) {
    [$exact, $separate, $other] = seedRecords($path['model'], [
        ['title' => 'Piazza San Marco', 'status' => 'draft'],
        ['title' => 'Marco a San Polo', 'status' => 'draft'],
        ['title' => 'Piazza delle Erbe', 'status' => 'draft'],
    ]);

    livewire($path['list'])
        ->searchTable('"San Marco"')
        ->assertCanSeeTableRecords([$exact])
        ->assertCanNotSeeTableRecords([$separate, $other])
        ->searchTable("San\u{00A0}Marco")
        ->assertCanSeeTableRecords([$exact, $separate])
        ->assertCanNotSeeTableRecords([$other])
        ->searchTable('')
        ->assertCanSeeTableRecords([$exact, $separate, $other]);
})->with('paths');

it('sorts by a column in both directions', function (array $path) {
    $records = seedRecords($path['model'], [['title' => 'm', 'status' => 'draft', 'views' => 20], ['title' => 'z', 'status' => 'draft', 'views' => 3], ['title' => 'a', 'status' => 'draft', 'views' => 100]]);

    livewire($path['list'])
        ->sortTable('views')
        ->assertCanSeeTableRecords([$records[1], $records[0], $records[2]], inOrder: true)
        ->sortTable('views', 'desc')
        ->assertCanSeeTableRecords([$records[2], $records[0], $records[1]], inOrder: true)
        ->sortTable('title')
        ->assertCanSeeTableRecords([$records[2], $records[0], $records[1]], inOrder: true);
})->with('paths');

it('filters with a select filter and a query filter', function (array $path) {
    $records = seedRecords($path['model'], [['title' => 'p1', 'status' => 'published', 'views' => 500], ['title' => 'd1', 'status' => 'draft', 'views' => 150], ['title' => 'p2', 'status' => 'published', 'views' => 1]]);

    livewire($path['list'])
        ->filterTable('status', 'published')
        ->assertCanSeeTableRecords([$records[0], $records[2]])
        ->assertCanNotSeeTableRecords([$records[1]])
        ->resetTableFilters()
        ->filterTable('popular')
        ->assertCanSeeTableRecords([$records[0], $records[1]])
        ->assertCanNotSeeTableRecords([$records[2]]);
})->with('paths');

it('paginates', function (array $path) {
    $records = seedRecords($path['model'], array_map(fn (int $i) => ['title' => sprintf('t%02d', $i), 'status' => 'draft', 'views' => $i], range(1, 7)));

    livewire($path['list'])
        ->sortTable('views')
        ->assertCountTableRecords(7)
        ->assertCanSeeTableRecords(array_slice($records, 0, 5), inOrder: true)
        ->assertCanNotSeeTableRecords(array_slice($records, 5))
        ->call('gotoPage', 2)
        ->assertCanSeeTableRecords(array_slice($records, 5), inOrder: true)
        ->assertCanNotSeeTableRecords(array_slice($records, 0, 5));
})->with('paths');

it('refuses writes to a user the policy denies', function (array $path) {
    [$record] = seedRecords($path['model'], [['title' => 'Protected', 'status' => 'draft']]);
    viewer();

    livewire($path['create'])->assertForbidden();
    livewire($path['edit'], ['record' => (string) $record->getKey()])->assertForbidden();
    $this->get('/admin/'.$path['resource']::getSlug().'/create')->assertForbidden();

    livewire($path['list'])
        ->assertActionHidden(TestAction::make('delete')->table($record));

    expect(rawDocument($path['collection'], $record->getKey())['title'])->toBe('Protected')
        ->and($path['model']::query()->count())->toBe(1);
})->with('paths');
