<?php

return [
    /*
     * A soil test older than this many months gets a warning line in the report ("A new test gives
     * better advice."). It is a product setting, not a scientific validity period: the test is still used.
     */
    'old_test_warning_months' => (int) env('SOIL_REPORT_OLD_TEST_WARNING_MONTHS', 24),
];
