<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Soil Test report readings left pending or stopped by a worker are dispatched again.
Schedule::command('soil-test:recover-extractions')->everyFiveMinutes()->withoutOverlapping();
