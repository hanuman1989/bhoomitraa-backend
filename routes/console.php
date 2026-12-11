<?php

use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('soil-test:recover-extractions', function (SoilTestExtractionService $extractions) {
    $count = $extractions->recover();
    $this->info("Recovered or finalized {$count} soil test extraction attempt(s).");
})->purpose('Recover soil test extraction jobs that did not complete dispatch');

Schedule::command('soil-test:recover-extractions')->everyMinute()->withoutOverlapping(5);
