<?php

namespace App\Console\Commands;

use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use Illuminate\Console\Command;

/** Scheduled every 5 minutes (routes/console.php): restarts Soil Test readings that got stuck. */
class RecoverSoilTestExtractionsCommand extends Command
{
    protected $signature = 'soil-test:recover-extractions';

    protected $description = 'Dispatch Soil Test report readings left pending and retry readings whose worker stopped';

    public function handle(SoilTestExtractionService $extractions): int
    {
        $this->info("Recovered {$extractions->recover()} soil test reading(s).");

        return self::SUCCESS;
    }
}
