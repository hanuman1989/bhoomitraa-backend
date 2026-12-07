<?php

use App\Models\AdminUser;
use App\Models\Fertilizer;
use App\Models\SoilTreatment;

/** @return array<string, mixed> */
function treatmentBasicPayload(array $changes = []): array
{
    return array_replace(['slug' => 'example-treatment', 'treatment_type' => 'organic', 'application_timing' => 'condition_based'], $changes);
}

function treatmentAdminToken(bool $reviewer = false): string
{
    app('auth')->forgetGuards();
    $admin = $reviewer ? AdminUser::factory()->superUser()->create() : AdminUser::factory()->create();

    return $admin->createToken('treatment-test', ['admin'])->plainTextToken;
}

/** @return array<string, mixed> */
function treatmentWritePayload(SoilTreatment $treatment, array $changes = []): array
{
    return ['expected_updated_at' => $treatment->fresh()->updated_at->toISOString(), ...$changes];
}

/** @return array<string, array<string, string|null>> */
function treatmentTranslations(): array
{
    return ['en' => ['name' => 'Example treatment', 'description' => 'Example guidance for scientific review.', 'short_description' => 'Example summary.'],
        'hi' => ['name' => 'उदाहरण उपचार', 'description' => 'वैज्ञानिक समीक्षा के लिए उदाहरण विवरण।']];
}

function treatmentEligibleFertilizer(): Fertilizer
{
    return Fertilizer::factory()->completed()->create(['verification_status' => 'verified', 'is_active' => true, 'fertilizer_type' => 'organic']);
}
