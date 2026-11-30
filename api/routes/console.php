<?php

use App\Jobs\RecordQueueHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new RecordQueueHeartbeat)
    ->everyMinute();

Schedule::command('notifications:flush')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('trips:check-weather')
    ->hourly()
    ->withoutOverlapping(20);

Schedule::command('queue:work database --stop-when-empty --max-time=50 --tries=4 --timeout=300')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

Schedule::command('destinations:recover-stale-imports')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

Schedule::command('destinations:prewarm')
    ->dailyAt('02:30')
    ->withoutOverlapping(60);

Schedule::command('destinations:retry-enrichment')
    ->dailyAt('03:00')
    ->withoutOverlapping(60);

Schedule::command('bookings:prune-anonymised')
    ->dailyAt('04:00')
    ->withoutOverlapping(30);

/* Gap-fill licensed photos for seeded and activated cities that still have
   null imagery. Only looks up records that need a picture; Wikimedia first. */
Schedule::command('experience:backfill-imagery all --limit=40')
    ->dailyAt('03:30')
    ->withoutOverlapping(120);

/* Play refunds a purchase nobody acknowledges within three days. The webhook
   and refresh acknowledge on the spot but don't retry when Play fails, so
   this sweep is what catches those before the refund. */
Schedule::command('billing:acknowledge-google')
    ->hourly()
    ->withoutOverlapping(60);
