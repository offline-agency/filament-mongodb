<?php

/*
 * The blog's Article through Filament and the bridge, checked on fresh MongoDB reads (SeedsBlog::rawDocument):
 * the Article document and the MiniArticle copy inside each Category.
 */

use App\Filament\Resources\Articles\Pages\CreateArticle;
use App\Filament\Resources\Articles\Pages\EditArticle;
use App\Filament\Resources\Articles\Pages\RenameArticle;
use App\Models\Article;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->actingAs($this->seedUser());
    Filament::setCurrentPanel('filament');
    $this->travel = $this->seedCategory('Travel');
    $this->food = $this->seedCategory('Food');
});

/**
 * The stored document, read straight from MongoDB (no model, no cache).
 */
function stored(string $collection, string $id): ?array
{
    return DB::connection('mongodb')->getDatabase()->selectCollection($collection)->findOne(
        ['_id' => new ObjectId($id)],
        ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
    );
}

function form(string $title, array $categories): array
{
    return [
        'title' => $title, 'excerpt' => 'Excerpt', 'content' => 'Content', 'author' => 'Jane Doe',
        'media_path' => 'dog.jpeg', 'publication_date' => '2026-03-14 10:00:00',
        'categories' => array_map(fn ($c) => (string) $c->getKey(), $categories),
    ];
}

function copies($category): array
{
    return array_map(fn (array $mini) => [$mini['ref_id'], $mini['title']['en']], stored('categories', (string) $category->getKey())['articles'] ?? []);
}

function createThroughFilament(string $title, array $categories): Article
{
    livewire(CreateArticle::class)->fillForm(form($title, $categories))->call('create')->assertHasNoFormErrors()->assertNotified();

    return Article::query()->get()->first(fn (Article $a) => getTranslatedContent($a->title) === $title);
}

it('creates an article with its categories and the inverse copies', function () {
    $article = createThroughFilament('Hello Mongo', [$this->travel, $this->food]);
    $id = (string) $article->getKey();
    $stored = stored('articles', $id);

    expect($stored['title'])->toBe(['en' => 'Hello Mongo'])
        ->and($stored['slug']['en'])->toBe('hello-mongo-'.$stored['autoincrement_id'])
        ->and(array_column($stored['categories'], 'ref_id'))->toBe([(string) $this->travel->getKey(), (string) $this->food->getKey()])
        ->and($stored['categories'][0]['name'])->toBe(['en' => 'Travel'])
        ->and(copies($this->travel))->toBe([[$id, 'Hello Mongo']])
        ->and(copies($this->food))->toBe([[$id, 'Hello Mongo']]);
});

it('renames with the categories omitted from the form: links kept, copies renamed', function () {
    $id = (string) createThroughFilament('Before', [$this->travel])->getKey();

    livewire(RenameArticle::class, ['record' => $id])->assertSchemaStateSet(['title' => 'Before'])
        ->fillForm(['title' => 'After'])->call('save')->assertHasNoFormErrors()->assertNotified();

    $stored = stored('articles', $id);
    expect($stored['title']['en'])->toBe('After')
        ->and($stored['excerpt']['en'])->toBe('Excerpt')
        ->and(array_column($stored['categories'], 'ref_id'))->toBe([(string) $this->travel->getKey()])
        ->and(copies($this->travel))->toBe([[$id, 'After']], 'inverse copy title');
});

it('changes only the title with the categories unchanged in the form', function () {
    $id = (string) createThroughFilament('Before', [$this->travel, $this->food])->getKey();

    livewire(EditArticle::class, ['record' => $id])
        ->assertSchemaStateSet(['categories' => [(string) $this->travel->getKey(), (string) $this->food->getKey()]])
        ->fillForm(['title' => 'After'])->call('save')->assertHasNoFormErrors();

    expect(array_column(stored('articles', $id)['categories'], 'ref_id'))->toBe([(string) $this->travel->getKey(), (string) $this->food->getKey()])
        ->and(copies($this->travel))->toBe([[$id, 'After']], 'inverse copy title')
        ->and(copies($this->food))->toBe([[$id, 'After']], 'inverse copy title');
});

it('clears the categories explicitly and removes the inverse copies', function () {
    $id = (string) createThroughFilament('Linked', [$this->travel, $this->food])->getKey();

    livewire(EditArticle::class, ['record' => $id])->fillForm(['categories' => []])->call('save')->assertHasNoFormErrors();

    expect(stored('articles', $id)['categories'])->toBe([])
        ->and(copies($this->travel))->toBe([])
        ->and(copies($this->food))->toBe([]);
});

it('deletes the article and its inverse copies', function () {
    $id = (string) createThroughFilament('Doomed', [$this->travel])->getKey();
    $keep = (string) createThroughFilament('Kept', [$this->travel])->getKey();

    livewire(EditArticle::class, ['record' => $id])->callAction('delete');

    expect(stored('articles', $id))->toBeNull()
        ->and(copies($this->travel))->toBe([[$keep, 'Kept']]);
});
