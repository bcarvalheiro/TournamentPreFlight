<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The nightly import (M10): 03:30 Lisbon time, whatever the season; never two at
// once, and only one server runs it (its lock lives in the database cache).
Schedule::command('events:sync')
    ->dailyAt('03:30')
    ->timezone('Europe/Lisbon')
    ->withoutOverlapping()
    ->onOneServer();

// The yearly child refresh (M10): trainers who turn 13 or older this year lose
// is_child, and their parents are told how to give them their own account.
Schedule::command('profiles:refresh-children')
    ->yearlyOn(1, 1, '00:05')
    ->timezone('Europe/Lisbon')
    ->onOneServer();
