<?php

declare(strict_types=1);

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Model;

final class Customer extends Model
{
    protected $table = 'bot_subscribers';

    protected $primaryKey = 'user_id';

    protected $visible = ['user_id', 'lang', 'started_at'];

    public $incrementing = false;

    public $timestamps = false;
}
