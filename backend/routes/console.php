<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('automation:buybox-patrol')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('automation:run-rules')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('automation:run-dayparting')->hourly()->withoutOverlapping();
Schedule::command('alerts:evaluate')->everyTenMinutes()->withoutOverlapping();
Schedule::command('reconciliation:run --mode=incremental')->everyThirtyMinutes()->withoutOverlapping();
