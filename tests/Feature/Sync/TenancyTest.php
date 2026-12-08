<?php

/*
 * The tenant path: Filament scopes the record queries and associates a new record with the current tenant on
 * the first save (its creating() observer). The bridge keeps both and refuses an ownership it cannot keep.
 */

use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use OfflineAgency\FilamentMongoDB\AutoSync\RelationshipPayload;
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

it('refuses a target of another tenant in every representation', function () {
    $own = Article::query()->create(['title' => 'Red article', 'status' => 'draft', 'team_id' => (string) $this->red->getKey()]);
    // Filament's creating() observer assigns the current tenant
    Filament::setTenant($this->blue);
    $foreign = Article::query()->create(['title' => 'Blue article', 'status' => 'draft']);
    Filament::setTenant($this->red);
    expect((string) rawDocument('articles', $foreign->getKey())['team_id'])->toBe((string) $this->blue->getKey());
    $category = new Category;

    foreach ([(string) $foreign->getKey(), [['ref_id' => (string) $foreign->getKey()]], json_encode([['ref_id' => (string) $foreign->getKey(), 'title' => 'Blue article']])] as $value) {
        expect(fn () => RelationshipPayload::build($category, ['articles' => $value], creating: false))->toThrow(ValidationException::class);
    }

    $documents = json_decode(RelationshipPayload::build($category, ['articles' => json_encode([['ref_id' => (string) $own->getKey(), 'title' => 'Stale']])], creating: false)['articles'], true);
    expect($documents[0])->toMatchArray(['ref_id' => (string) $own->getKey(), 'title' => 'Red article']);
});
