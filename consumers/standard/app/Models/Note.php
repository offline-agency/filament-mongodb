<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Note extends Model
{
    protected $connection = 'mongodb';

    protected $fillable = ['title', 'body', 'tag'];
}
