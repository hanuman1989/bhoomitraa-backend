<?php

namespace App\Http\Resources\Account;

use App\Models\SoilTest;
use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SoilTestExtractionResource extends JsonResource
{
    public function __construct(mixed $resource, private bool $writable = false)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var SoilTest $test */
        $test = $this->resource;

        return [
            'soil_test_id' => (int) $test->id,
            ...SoilTestExtractionService::summary($test, $this->writable),
        ];
    }
}
