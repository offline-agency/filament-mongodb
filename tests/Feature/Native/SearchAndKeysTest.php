<?php

/*
 * Capabilities measured on the native path: what Filament + mongodb/laravel-mongodb do on their own, and the one
 * place (table search) where the bridge is needed.
 */

use Filament\Actions\Testing\TestAction;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Author;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Company;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Post;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Product;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\CreateArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\ListArticles;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource\Pages\EditAuthor;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource\RelationManagers\PostsRelationManager;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\PostResource\Pages\CreatePost;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\PostResource\Pages\EditPost;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\PostResource\Pages\ListPosts;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource\Pages\CreateProduct;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource\Pages\EditProduct;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ProductResource\Pages\ListProducts;

use function Pest\Livewire\livewire;

beforeEach(fn () => editor());

it('cannot search a MongoDB table with Filament alone (SQL whereRaw): the reason for MongoSearch', function () {
    Product::query()->create(['id' => 'SKU-1', 'name' => 'Lamp', 'price' => 10]);

    expect(fn () => livewire(ListProducts::class)->searchTable('Lamp'))
        ->toThrow(Exception::class); // the raw SQL clause reaches the MongoDB query compiler
});

it('searches a referenced relationship, a custom column query, split words, and skips hidden columns', function () {
    $ada = Author::query()->create(['name' => 'Ada Lovelace']);
    $alan = Author::query()->create(['name' => 'Alan Turing']);
    [$engine, $machine, $secret] = seedRecords(Post::class, [
        ['title' => 'Analytical engine', 'status' => 'draft', 'author_id' => (string) $ada->getKey(), 'body' => 'notes'],
        ['title' => 'Computing machinery', 'status' => 'draft', 'author_id' => (string) $alan->getKey(), 'body' => 'other notes'],
        ['title' => 'Other', 'status' => 'draft', 'secret' => 'hiddenvalue'],
    ]);

    livewire(ListPosts::class)
        ->searchTable('lovelace')
        ->assertCanSeeTableRecords([$engine])->assertCanNotSeeTableRecords([$machine, $secret])
        ->searchTable('notes') // body has searchable(query: exact match)
        ->assertCanSeeTableRecords([$engine])->assertCanNotSeeTableRecords([$machine, $secret])
        ->searchTable('note')
        ->assertCountTableRecords(0)
        ->searchTable('engine ada')
        ->assertCanSeeTableRecords([$engine])->assertCanNotSeeTableRecords([$machine, $secret])
        ->searchTable('hiddenvalue')
        ->assertCountTableRecords(0);
});

it('searches a raw BSON path and a relationship of a relationship by their full paths', function () {
    $acme = Company::query()->create(['name' => 'Acme (Labs)']);
    $globex = Company::query()->create(['name' => 'Globex']);
    $ada = Author::query()->create(['name' => 'Ada', 'company_id' => (string) $acme->getKey()]);
    $alan = Author::query()->create(['name' => 'Alan', 'company_id' => (string) $globex->getKey()]);
    [$turin, $milan, $none] = seedRecords(Post::class, [
        ['title' => 'One', 'status' => 'draft', 'author_id' => (string) $ada->getKey(), 'metadata' => ['city' => 'Turin']],
        ['title' => 'Two', 'status' => 'draft', 'author_id' => (string) $alan->getKey(), 'metadata' => ['city' => 'Milan.*']],
        ['title' => 'Three', 'status' => 'draft'],
    ]);

    $ids = fn (string $search) => livewire(ListPosts::class)->searchTable($search)->instance()->getTableRecords()->getCollection()->map->getKey()->sort()->values()->all();
    $keys = fn (Post ...$posts) => collect($posts)->map->getKey()->sort()->values()->all();

    expect($ids('turin'))->toBe($keys($turin))
        ->and($ids('acme'))->toBe($keys($turin))
        ->and($ids('globex'))->toBe($keys($milan))
        // regular expression metacharacters are literal
        ->and($ids('(labs)'))->toBe($keys($turin))
        ->and($ids('milan.*'))->toBe($keys($milan))
        ->and($ids('.*'))->toBe($keys($milan))
        // split words: every word must match a column
        ->and($ids('acme turin'))->toBe($keys($turin))
        ->and($ids('acme milan'))->toBe([]);
});

it('searches inside the embedded copies of a synchronised relationship', function () {
    $news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
    livewire(CreateArticle::class)->fillForm(['title' => 'Linked', 'status' => 'draft', 'categories' => [(string) $news->getKey()]])->call('create');
    livewire(CreateArticle::class)->fillForm(['title' => 'Alone', 'status' => 'draft'])->call('create');

    livewire(ListArticles::class)
        ->searchTable('NEWS')
        ->assertCanSeeTableRecords(Article::query()->where('title', 'Linked')->get())
        ->assertCanNotSeeTableRecords(Article::query()->where('title', 'Alone')->get());
});

it('supports custom string keys: create, URL resolution, edit, sort and delete', function () {
    livewire(CreateProduct::class)->fillForm(['id' => 'SKU-B', 'name' => 'Bulb', 'price' => 2.5])->call('create')->assertHasNoFormErrors();
    livewire(CreateProduct::class)->fillForm(['id' => 'SKU-A', 'name' => 'Lamp', 'price' => 10])->call('create')->assertHasNoFormErrors();

    expect(rawDocument('products', 'SKU-B'))->toMatchArray(['_id' => 'SKU-B', 'name' => 'Bulb', 'price' => 2.5]);

    $this->get('/admin/products/SKU-B/edit')->assertOk()->assertSee('Bulb');
    $this->get('/admin/products/SKU-404/edit')->assertNotFound();

    livewire(EditProduct::class, ['record' => 'SKU-B'])
        ->assertSchemaStateSet(['id' => 'SKU-B'])
        ->fillForm(['name' => 'Bulb 2'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect(rawDocument('products', 'SKU-B')['name'])->toBe('Bulb 2');

    livewire(ListProducts::class)
        ->sortTable('id')
        ->assertCanSeeTableRecords(Product::query()->orderBy('id')->get(), inOrder: true)
        ->callAction(TestAction::make('delete')->table(Product::query()->find('SKU-A')));

    expect(Product::query()->pluck('id')->all())->toBe(['SKU-B']);
});

it('saves a referenced BelongsTo through ->relationship() and an embedded list through a Repeater', function () {
    $ada = Author::query()->create(['name' => 'Ada']);

    livewire(CreatePost::class)
        ->fillForm([
            'title' => 'With links',
            'status' => 'draft',
            'author_id' => (string) $ada->getKey(),
            'links' => [['label' => 'Docs', 'url' => 'https://example.test/docs']],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $post = Post::query()->sole();
    $document = rawDocument('posts', $post->getKey());
    expect((string) $document['author_id'])->toBe((string) $ada->getKey())
        ->and(array_values($document['links']))->toBe([['label' => 'Docs', 'url' => 'https://example.test/docs']])
        ->and($post->author->name)->toBe('Ada');

    livewire(EditPost::class, ['record' => (string) $post->getKey()])
        ->fillForm(['links' => []])
        ->call('save')
        ->assertHasNoFormErrors();
    expect(rawDocument('posts', $post->getKey())['links'])->toBe([]);
});

it('runs a HasMany relation manager natively (create, edit, delete)', function () {
    $ada = Author::query()->create(['name' => 'Ada']);
    $page = ['ownerRecord' => $ada, 'pageClass' => EditAuthor::class];

    livewire(PostsRelationManager::class, $page)
        ->callAction(TestAction::make('create')->table(), ['title' => 'From RM', 'status' => 'draft'])
        ->assertHasNoActionErrors();
    $post = Post::query()->sole();
    expect((string) $post->author_id)->toBe((string) $ada->getKey());

    livewire(PostsRelationManager::class, $page)
        ->assertCanSeeTableRecords([$post])
        ->callAction(TestAction::make('edit')->table($post), ['title' => 'Edited', 'status' => 'published'])
        ->assertHasNoActionErrors();
    expect(rawDocument('posts', $post->getKey())['title'])->toBe('Edited');

    livewire(PostsRelationManager::class, $page)->callAction(TestAction::make('delete')->table($post));
    expect(Post::query()->count())->toBe(0);
});
