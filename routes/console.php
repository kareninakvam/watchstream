<?php

use App\Actions\Rewards\DemoCatalog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('chat:dispatch')->everyMinute();

if (app()->environment('local', 'testing')) {
    Artisan::command('demo:restock', function () {
        (new DemoCatalog)->restock();
        $this->info('Demo stock restored.');
    })->purpose('Restore the three simulator stock levels without changing wallets');
}
