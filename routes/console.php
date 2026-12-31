<?php

use App\Actions\Rewards\DemoCatalog;
use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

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

if (app()->environment('local')) {
    Artisan::command('demo:admin', function () {
        $email = 'admin@watchstream.test';
        if (User::where('email', $email)->exists()) {
            $this->error('Demo administrator already exists. No changes made.');

            return 1;
        }
        $password = Str::password(24);
        $user = new User(['name' => 'Luna Admin', 'email' => $email, 'password' => $password]);
        $user->forceFill(['is_admin' => true])->save();
        $this->line("Email: {$email}");
        $this->line("Password: {$password}");
    })->purpose('Create a local administrator and print a random password once');
}
