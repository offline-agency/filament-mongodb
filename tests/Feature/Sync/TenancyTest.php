<?php

/*
 * The tenant path: Filament scopes the record queries and associates a new record with the current tenant on
 * the first save (its creating() observer). The bridge keeps both and refuses an ownership it cannot keep.
 */

use Filament\Facades\Filament;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Note;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Team;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource\Pages\CreateTeamArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource\Pages\EditTeamArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamArticleResource\Pages\ListTeamArticles;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\TeamNoteResource\Pages\CreateTeamNote;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->red = Team::query()->create(['name' => 'Red', 'slug' => 'red']);
    $this->blue = Team::query()->create(['name' => 'Blue', 'slug' => 'blue']);
    $this->user = editor(['team_ids' => [(string) $this->red->getKey()]]);
    $this->news = Category::query()->create(['name' => 'News', 'slug' => 'news']);

    usePanel('team');
    Filament::setTenant($this->red);
});

it('creates a record owned by the current tenant and synchronises it', function () {
    livewire(CreateTeamArticle::class)
        ->fillForm(['title' => 'Red news', 'status' => 'draft', 'categories' => [(string) $this->news->getKey()]])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $article = Article::query()->withoutGlobalScopes()->sole();
    $document = rawDocument('articles', $article->getKey());

    expect((string) $document['team_id'])->toBe((string) $this->red->getKey())
        ->and(rawDocument('categories', $this->news->getKey())['articles'][0]['title'])->toBe('Red news');
});

it('keeps the ownership on update and propagates the change', function () {
    livewire(CreateTeamArticle::class)
        ->fillForm(['title' => 'Before', 'status' => 'draft', 'categories' => [(string) $this->news->getKey()]])
        ->call('create');
    $article = Article::query()->withoutGlobalScopes()->sole();

    livewire(EditTeamArticle::class, ['record' => (string) $article->getKey()])
        ->fillForm(['title' => 'After'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect((string) rawDocument('articles', $article->getKey())['team_id'])->toBe((string) $this->red->getKey())
        ->and(rawDocument('categories', $this->news->getKey())['articles'][0]['title'])->toBe('After');
});

it('does not resolve, list or update a record of another tenant', function () {
    // seeded outside the tenant: Filament's creating() observer would assign the current tenant
    Filament::setTenant(null);
    $foreign = Article::query()->create(['title' => 'Blue secret', 'status' => 'draft', 'team_id' => (string) $this->blue->getKey()]);
    Filament::setTenant($this->red);
    expect((string) rawDocument('articles', $foreign->getKey())['team_id'])->toBe((string) $this->blue->getKey());

    livewire(ListTeamArticles::class)->assertCanNotSeeTableRecords([$foreign]);
    livewire(EditTeamArticle::class, ['record' => (string) $foreign->getKey()])->assertNotFound();
    $this->get("/team/red/articles/{$foreign->getKey()}/edit")->assertNotFound();

    expect(rawDocument('articles', $foreign->getKey())['title'])->toBe('Blue secret');
});

it('refuses a tenant ownership that is not a BelongsTo before writing', function () {
    expect(fn () => livewire(CreateTeamNote::class)->fillForm(['title' => 'Shared'])->call('create'))
        ->toThrow(AutoSyncConfigurationException::class, 'not a BelongsTo relationship');

    expect(Note::query()->withoutGlobalScopes()->count())->toBe(0);
});
