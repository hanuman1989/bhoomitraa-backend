<?php

namespace App\Services\SoilAssessment;

/**
 * Where Soil Assessment was opened: a crop activity on the Crop Timeline, or a farm in the
 * Farm Manager (whole farm, no crop). The id comes from the route and is always owner-checked.
 */
final class SoilAssessmentTarget
{
    private function __construct(public readonly string $kind, public readonly string $id) {}

    public static function activity(string $id): self
    {
        return new self('activity', $id);
    }

    public static function farm(string $id): self
    {
        return new self('farm', $id);
    }

    public function isFarm(): bool
    {
        return $this->kind === 'farm';
    }
}
