<?php

/*
 * The acceptance path in a real browser (Pest browser plugin, Playwright): log in to the Filament panel, create an
 * article with a category, change only its title, check the link and the title of the inverse copy on a fresh
 * MongoDB read, then delete it.
 */

use App\Models\Article;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;

function fresh(string $collection, string $id): ?array
{
    return DB::connection('mongodb')->getDatabase()->selectCollection($collection)->findOne(
        ['_id' => new ObjectId($id)],
        ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
    );
}

it('creates an article with a category, renames it and deletes it from the Filament panel', function () {
    $this->seedUser(); // test@test.com / demo
    $travel = $this->seedCategory('Travel');
    $categoryId = (string) $travel->getKey();

    $page = visit('/filament/login')
        ->fill('[id="form.email"]', 'test@test.com')
        ->fill('[id="form.password"]', 'demo')
        ->click('button[type="submit"]')
        ->waitForText('New article') // the panel has no dashboard: it opens on the articles list
        ->assertPathIs('/filament/articles')
        ->navigate('/filament/articles/create')
        ->fill('[id="form.title"]', 'Browser article')
        ->fill('[id="form.excerpt"]', 'Excerpt')
        ->fill('[id="form.content"]', 'Content')
        ->fill('[id="form.author"]', 'Jane Doe')
        ->fill('[id="form.media_path"]', 'dog.jpeg')
        ->fill('[id="form.publication_date"]', '2026-03-14 10:00:00');

    $page->click('.fi-fo-select .fi-select-input-btn')->click('Travel')
        ->click('[id="form.author"]') // a click outside closes the options panel, which covers the form actions
        ->click('button[type="submit"][wire\:target="create"]')
        ->waitForText('Created')
        ->assertNoJavaScriptErrors();

    $article = Article::query()->sole();
    $id = (string) $article->getKey();
    expect(array_column(fresh('articles', $id)['categories'], 'ref_id'))->toBe([$categoryId])
        ->and(array_column(fresh('categories', $categoryId)['articles'], 'ref_id'))->toBe([$id]);

    // change only the title
    $page->navigate("/filament/articles/{$id}/edit")
        ->assertValue('[id="form.title"]', 'Browser article')
        ->clear('[id="form.title"]')
        ->fill('[id="form.title"]', 'Renamed in the browser')
        ->click('button[type="submit"][wire\:target="save"]')
        ->waitForText('Saved');

    $stored = fresh('articles', $id);
    $copy = fresh('categories', $categoryId)['articles'];
    expect($stored['title']['en'])->toBe('Renamed in the browser')
        ->and($stored['excerpt']['en'])->toBe('Excerpt')
        ->and(array_column($stored['categories'], 'ref_id'))->toBe([$categoryId])
        ->and(array_column($copy, 'ref_id'))->toBe([$id])
        ->and($copy[0]['title']['en'])->toBe('Renamed in the browser', 'inverse copy title');

    // delete from the edit page header
    $page->click('.fi-header .fi-ac-btn-action')
        ->click('.fi-modal-footer-actions button.fi-color-danger')
        ->waitForText('Deleted')
        ->assertPathIs('/filament/articles')
        ->assertNoJavaScriptErrors();

    expect(fresh('articles', $id))->toBeNull()
        ->and(fresh('categories', $categoryId)['articles'])->toBe([]);
});
