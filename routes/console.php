<?php

use App\Jobs\RefreshExchangeRate;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new RefreshExchangeRate('LKR', 'USD'))->everyFourHours();

// Expired API tokens are already rejected; this just keeps the table small.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
