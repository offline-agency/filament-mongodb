<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use MongoDB\Laravel\Auth\User as Authenticatable;

class User extends Authenticatable implements FilamentUser
{
    protected $connection = 'mongodb';

    protected $fillable = ['name', 'email', 'password'];

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}
