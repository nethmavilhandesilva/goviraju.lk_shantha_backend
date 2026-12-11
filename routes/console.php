<?php

use App\Database\SafeSchemaBuilder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('migrate:safe', function () {
    Schema::swap(new SafeSchemaBuilder(DB::connection()));

    return $this->call('migrate', ['--force' => true]);
})->purpose('Run migrations, skipping tables and columns that already exist');

// Monthly loan balance SMS (text.lk). Also started by the loans page if the server cron does not run.
\Illuminate\Support\Facades\Schedule::command('loans:monthly-sms')
    ->dailyAt('09:00')   // sends only from the monthly day set in SMS settings, once per month
    ->timezone('Asia/Colombo')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/loan-sms.log'));
