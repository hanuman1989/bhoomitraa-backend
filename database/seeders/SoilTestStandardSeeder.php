<?php

namespace Database\Seeders;

use App\Models\SoilTestStandard;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;

/**
 * One All India standard per soil test parameter, with the values of the former
 * config/soil_test_standards.php. Nitrogen and potassium are verified and active; the others wait
 * for scientific review. Only a code that does not exist yet is created: an existing standard,
 * with everything an admin may have changed on it, is never updated or deleted.
 */
class SoilTestStandardSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $existing = SoilTestStandard::query()->pluck('code')->all();
            foreach (self::standards() as $definition) {
                if (in_array($definition['code'], $existing, true)) {
                    continue;
                }
                $standard = new SoilTestStandard([...Arr::only($definition, ['parameter_code', 'unit_code', 'reporting_basis', 'test_method', 'review_notes']),
                    'region_scope' => 'all', 'knowledge_source_id' => null]);
                $standard->forceFill(['code' => $definition['code'], 'is_verified' => $definition['is_verified'], 'is_active' => $definition['is_active']])->save();
                foreach ($definition['ranges'] as $order => [$status, $min, $minOperator, $max, $maxOperator]) {
                    $standard->ranges()->create(['status_code' => $status, 'min_value' => $min, 'min_operator' => $minOperator,
                        'max_value' => $max, 'max_operator' => $maxOperator, 'sort_order' => $order]);
                }
                $standard->syncNutrientCodes($definition['nutrient_codes']);
            }
        });
        Once::flush();
    }

    /**
     * Ranges are [status, min, min operator, max, max operator]; null is no limit.
     *
     * @return list<array<string, mixed>>
     */
    private static function standards(): array
    {
        return [
            [
                'code' => 'nitrogen_in', 'parameter_code' => 'nitrogen', 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_n',
                'test_method' => 'alkaline_permanganate', 'nutrient_codes' => ['N'],
                'is_verified' => true, 'is_active' => true,
                'review_notes' => 'Source: Methods Manual: Soil Testing in India (Department of Agriculture & Cooperation, Government of India, 2011), Table 1, printed p. 33 https://agriculture.uk.gov.in/files/Soil_Testing_Method_by_Govt_of_India.pdf Reviewed against Table 1 and the mineralizable N method (printed pp. 89-90). Only reported available N in kg/ha by alkaline permanganate; total N and OC-derived estimates are incompatible. Broad national classes; local calibration and independent crop/context dose approval remain necessary. No measurement conversion or generated dose. Broad fertility rating only; review local calibration and soil mass/depth basis.',
                'ranges' => [
                    ['low', 0, '>=', 280, '<'],
                    ['medium', 280, '>=', 560, '<='],
                    ['high', 560, '>', null, null],
                ],
            ],
            [
                'code' => 'phosphorus_olsen_in', 'parameter_code' => 'phosphorus', 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_p',
                'test_method' => 'olsen', 'nutrient_codes' => ['P2O5'],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Methods Manual: Soil Testing in India (Department of Agriculture & Cooperation, Government of India, 2011), Table 1, printed p. 33 https://agriculture.uk.gov.in/files/Soil_Testing_Method_by_Govt_of_India.pdf Olsen ratings apply to alkaline soils only: the earlier configuration restricted this standard to alkaline soil (soil reaction from the same sample pH); that restriction is not modelled here, so review before activation. Confirm elemental P basis; do not compare P2O5 directly.',
                'ranges' => [
                    ['low', 0, '>=', 10, '<'],
                    ['medium', 10, '>=', 24.6, '<='],
                    ['high', 24.6, '>', null, null],
                ],
            ],
            [
                'code' => 'potassium_in', 'parameter_code' => 'potassium', 'unit_code' => 'kg_ha', 'reporting_basis' => 'available_k',
                'test_method' => 'neutral_ammonium_acetate', 'nutrient_codes' => ['K2O'],
                'is_verified' => true, 'is_active' => true,
                'review_notes' => 'Source: Methods Manual: Soil Testing in India (Department of Agriculture & Cooperation, Government of India, 2011), Table 1, printed p. 33 https://agriculture.uk.gov.in/files/Soil_Testing_Method_by_Govt_of_India.pdf Reviewed against Table 1 and neutral 1 M ammonium acetate extraction (printed pp. 99-100). Classify reported elemental available K in kg/ha. K2O identifies the independently approved dose basis, not the laboratory value. Broad national classes with local limitations; calibration and crop/context dose review remain necessary. No automatic conversion or farmer quantity calculation. Confirm elemental K basis and local calibration. Do not compare K2O directly.',
                'ranges' => [
                    ['low', 0, '>=', 108, '<'],
                    ['medium', 108, '>=', 280, '<='],
                    ['high', 280, '>', null, null],
                ],
            ],
            [
                'code' => 'organic_carbon_in', 'parameter_code' => 'organic_carbon', 'unit_code' => 'percent', 'reporting_basis' => 'organic_carbon',
                'test_method' => 'walkley_black', 'nutrient_codes' => [],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Methods Manual: Soil Testing in India (Department of Agriculture & Cooperation, Government of India, 2011), Table 1, p. 33; volumetric method, pp. 84–85 https://agriculture.uk.gov.in/files/Soil_Testing_Method_by_Govt_of_India.pdf Candidate linkage only: Table 1 does not explicitly identify the OC assay. Walkley-Black method is documented separately. Confirm calibration and correction factor before use. Not total organic matter or available nitrogen.',
                'ranges' => [
                    ['low', 0, '>=', 0.5, '<'],
                    ['medium', 0.5, '>=', 0.75, '<='],
                    ['high', 0.75, '>', 100, '<='],
                ],
            ],
            [
                'code' => 'sulphur_in', 'parameter_code' => 'sulphur', 'unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_s',
                'test_method' => 'cacl2_0_15_percent', 'nutrient_codes' => ['S'],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Deficiency of phyto-available sulphur, zinc, boron, iron, copper and manganese in soils of India (Shukla et al., Scientific Reports; ICAR-AICRP on MSPE, 2021), Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24 https://www.nature.com/articles/s41598-021-99040-2 0.15% calcium chloride extract; spectrophotometric determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
                'ranges' => [
                    ['acute_deficient', 0, '>=', 7.5, '<='],
                    ['deficient', 7.5, '>', 15, '<='],
                    ['latent_deficient', 15, '>', 22.5, '<='],
                    ['marginally_sufficient', 22.5, '>', 30, '<='],
                    ['adequate', 30, '>', 40, '<='],
                    ['high', 40, '>', null, null],
                ],
            ],
            [
                'code' => 'zinc_in', 'parameter_code' => 'zinc', 'unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_zn',
                'test_method' => 'dtpa', 'nutrient_codes' => ['Zn'],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Deficiency of phyto-available sulphur, zinc, boron, iron, copper and manganese in soils of India (Shukla et al., Scientific Reports; ICAR-AICRP on MSPE, 2021), Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24 https://www.nature.com/articles/s41598-021-99040-2 DTPA extract; atomic absorption determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
                'ranges' => [
                    ['acute_deficient', 0, '>=', 0.3, '<='],
                    ['deficient', 0.3, '>', 0.6, '<='],
                    ['latent_deficient', 0.6, '>', 0.9, '<='],
                    ['marginally_sufficient', 0.9, '>', 1.2, '<='],
                    ['adequate', 1.2, '>', 1.8, '<='],
                    ['high', 1.8, '>', null, null],
                ],
            ],
            [
                'code' => 'iron_in', 'parameter_code' => 'iron', 'unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_fe',
                'test_method' => 'dtpa', 'nutrient_codes' => ['Fe'],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Deficiency of phyto-available sulphur, zinc, boron, iron, copper and manganese in soils of India (Shukla et al., Scientific Reports; ICAR-AICRP on MSPE, 2021), Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24 https://www.nature.com/articles/s41598-021-99040-2 DTPA extract; atomic absorption determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
                'ranges' => [
                    ['acute_deficient', 0, '>=', 2.5, '<='],
                    ['deficient', 2.5, '>', 4.5, '<='],
                    ['latent_deficient', 4.5, '>', 6.5, '<='],
                    ['marginally_sufficient', 6.5, '>', 8.5, '<='],
                    ['adequate', 8.5, '>', 10.5, '<='],
                    ['high', 10.5, '>', null, null],
                ],
            ],
            [
                'code' => 'copper_in', 'parameter_code' => 'copper', 'unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_cu',
                'test_method' => 'dtpa', 'nutrient_codes' => ['Cu'],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Deficiency of phyto-available sulphur, zinc, boron, iron, copper and manganese in soils of India (Shukla et al., Scientific Reports; ICAR-AICRP on MSPE, 2021), Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24 https://www.nature.com/articles/s41598-021-99040-2 DTPA extract; atomic absorption determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
                'ranges' => [
                    ['acute_deficient', 0, '>=', 0.2, '<='],
                    ['deficient', 0.2, '>', 0.4, '<='],
                    ['latent_deficient', 0.4, '>', 0.6, '<='],
                    ['marginally_sufficient', 0.6, '>', 0.8, '<='],
                    ['adequate', 0.8, '>', 1, '<='],
                    ['high', 1, '>', null, null],
                ],
            ],
            [
                'code' => 'manganese_in', 'parameter_code' => 'manganese', 'unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_mn',
                'test_method' => 'dtpa', 'nutrient_codes' => ['Mn'],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Deficiency of phyto-available sulphur, zinc, boron, iron, copper and manganese in soils of India (Shukla et al., Scientific Reports; ICAR-AICRP on MSPE, 2021), Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24 https://www.nature.com/articles/s41598-021-99040-2 DTPA extract; atomic absorption determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
                'ranges' => [
                    ['acute_deficient', 0, '>=', 1, '<='],
                    ['deficient', 1, '>', 3, '<='],
                    ['latent_deficient', 3, '>', 5, '<='],
                    ['marginally_sufficient', 5, '>', 7, '<='],
                    ['adequate', 7, '>', 9, '<='],
                    ['high', 9, '>', null, null],
                ],
            ],
            [
                'code' => 'boron_in', 'parameter_code' => 'boron', 'unit_code' => 'mg_kg', 'reporting_basis' => 'extractable_b',
                'test_method' => 'hot_water', 'nutrient_codes' => ['B'],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Deficiency of phyto-available sulphur, zinc, boron, iron, copper and manganese in soils of India (Shukla et al., Scientific Reports; ICAR-AICRP on MSPE, 2021), Table 1 and Materials and methods; cross-checked with Healing Soils in India (2026), Table 3.6, p. 24 https://www.nature.com/articles/s41598-021-99040-2 Hot-water extract; azomethine-H colorimetric determination. Generalized Indian agricultural topsoil (0–15 cm) research ratings. Match full laboratory method and context; high is not a toxicity threshold. No fertilizer dose association; approval and explicit profile selection required.',
                'ranges' => [
                    ['acute_deficient', 0, '>=', 0.2, '<='],
                    ['deficient', 0.2, '>', 0.5, '<='],
                    ['latent_deficient', 0.5, '>', 0.7, '<='],
                    ['marginally_sufficient', 0.7, '>', 0.9, '<='],
                    ['adequate', 0.9, '>', 1.1, '<='],
                    ['high', 1.1, '>', null, null],
                ],
            ],
            [
                'code' => 'soil_ph_in', 'parameter_code' => 'soil_ph', 'unit_code' => 'unitless', 'reporting_basis' => 'water_suspension',
                'test_method' => 'ph_water_1_2', 'nutrient_codes' => [],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Methods Manual: Soil Testing in India (Department of Agriculture & Cooperation, Government of India, 2011), Table 14, printed p. 78 https://agriculture.uk.gov.in/files/Soil_Testing_Method_by_Govt_of_India.pdf Literal Table 14 values; no rounding. Values 5.55, 6.55, 6.95 and 7.05 fall in gaps and stay unclassified. 0-14 is the instrument domain. Resolve measurement precision and method compatibility before activation.',
                'ranges' => [
                    ['extremely_acidic', 0, '>=', 4.6, '<'],
                    ['strongly_acidic', 4.6, '>=', 5.5, '<='],
                    ['moderately_acidic', 5.6, '>=', 6.5, '<='],
                    ['slightly_acidic', 6.6, '>=', 6.9, '<='],
                    ['neutral', 7, '>=', 7, '<='],
                    ['moderately_alkaline', 7.1, '>=', 8.5, '<='],
                    ['strongly_alkaline', 8.5, '>', 14, '<='],
                ],
            ],
            [
                'code' => 'electrical_conductivity_in', 'parameter_code' => 'electrical_conductivity', 'unit_code' => 'ds_m', 'reporting_basis' => 'water_extract_25c',
                'test_method' => 'ec_saturated_paste', 'nutrient_codes' => [],
                'is_verified' => false, 'is_active' => false,
                'review_notes' => 'Source: Field Book for Describing and Sampling Soils, Version 4.0 (USDA Natural Resources Conservation Service, 2024), p. 2-91 (PDF page 141), Salinity Class https://www.nrcs.usda.gov/sites/default/files/2025-04/Field-Book-for-Describing-and-Sampling-Soils-v4.pdf ECe only, measured on saturated paste extract and reported at 25 C. Do not apply to 1:2, 1:5, apparent field EC, or irrigation water. New method identifier; integration approval required.',
                'ranges' => [
                    ['non_saline', 0, '>=', 2, '<'],
                    ['very_slightly_saline', 2, '>=', 4, '<'],
                    ['slightly_saline', 4, '>=', 8, '<'],
                    ['moderately_saline', 8, '>=', 16, '<'],
                    ['strongly_saline', 16, '>=', null, null],
                ],
            ],
        ];
    }
}
