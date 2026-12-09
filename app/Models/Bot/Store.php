<?php

declare(strict_types=1);

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

final class Store extends Model
{
    protected $table = 'bot_stores';

    public $incrementing = false;

    public $timestamps = false;
}
