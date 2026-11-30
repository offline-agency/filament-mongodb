<?php

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\User;
use OfflineAgency\FilamentMongoDB\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

function editor(array $attributes = []): User
{
    $user = User::query()->create([
        'name' => 'Editor',
        'email' => uniqid('editor').'@example.test',
        'password' => bcrypt('secret'),
        'role' => 'editor',
        ...$attributes,
    ]);

    test()->actingAs($user);

    return $user;
}

function viewer(): User
{
    return editor(['role' => 'viewer']);
}

function usePanel(string $id): void
{
    Filament::setCurrentPanel(Filament::getPanel($id));
    Filament::bootCurrentPanel();
}

/**
 * @return array<string, mixed>|null
 */
function rawDocument(string $collection, mixed $id): ?array
{
    $id = $id instanceof ObjectId || ! preg_match('/^[0-9a-f]{24}$/', (string) $id) ? $id : new ObjectId((string) $id);
    $document = DB::connection('mongodb')->getDatabase()->selectCollection($collection)
        ->findOne(['_id' => $id], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return $document === null ? null : (array) $document;
}

/**
 * @param  class-string<Model>  $model
 */
function seedRecords(string $model, array $rows): array
{
    return array_map(fn (array $row) => $model::query()->create($row), $rows);
}
