<?php

return [
    /*
     * A soil test older than this many months gets a warning line in the report ("A new test gives
     * better advice."). It is a product setting, not a scientific validity period: the test is still used.
     */
    'old_test_warning_months' => (int) env('SOIL_REPORT_OLD_TEST_WARNING_MONTHS', 24),

    /*
     * Fertilizers (by their unique, language-independent `fertilizers.slug`) that are urea applied to
     * the soil: when one is shown, the report adds the urea precautions. Nano urea is a foliar spray,
     * so the soil-moisture and lime lines do not apply to it.
     */
    'urea_fertilizer_slugs' => ['urea', 'neem-coated-urea'],

    /*
     * Treatments (by `soil_treatments.slug`) that apply lime: with urea shown, the report adds
     * "Do not apply urea together with lime".
     */
    'lime_treatment_slugs' => ['agricultural-liming'],
];
