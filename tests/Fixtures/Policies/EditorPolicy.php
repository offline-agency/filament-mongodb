<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Policies;

use Illuminate\Database\Eloquent\Model;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\User;

/**
 * Everybody reads; only editors write.
 */
class EditorPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Model $record): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isEditor();
    }

    public function update(User $user, Model $record): bool
    {
        return $user->isEditor();
    }

    public function delete(User $user, Model $record): bool
    {
        return $user->isEditor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isEditor();
    }

    public function replicate(User $user, Model $record): bool
    {
        return $user->isEditor();
    }
}
