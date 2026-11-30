<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use MongoDB\Laravel\Auth\User as Authenticatable;

/**
 * @property string $name
 * @property string $email
 * @property string $role editor | viewer
 * @property list<string> $team_ids
 */
class User extends Authenticatable implements FilamentUser, HasTenants
{
    protected $connection = 'mongodb';

    protected $table = 'users';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    /**
     * @return Collection<int, Team>
     */
    public function getTenants(Panel $panel): Collection
    {
        return Team::query()->whereIn('id', $this->team_ids ?? [])->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return in_array((string) $tenant->getKey(), $this->team_ids ?? [], true);
    }

    public function isEditor(): bool
    {
        return ($this->role ?? 'editor') === 'editor';
    }
}
