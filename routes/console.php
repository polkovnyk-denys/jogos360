<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(static fn (): int => Artisan::call('bot:tick'))
    ->name('bot:tick')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(static fn (): int => Artisan::call('bot:sync-currencies'))
    ->name('bot:sync-currencies')
    ->everySixHours()
    ->withoutOverlapping();
