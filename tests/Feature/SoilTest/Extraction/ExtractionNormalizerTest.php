<?php

use App\Models\SoilTest;
use App\Services\SoilTest\Extraction\Data\ExtractionFile;
use App\Services\SoilTest\Extraction\Data\ExtractionOutput;
use App\Services\SoilTest\Extraction\ExtractionFilePreparer;
use App\Services\SoilTest\Extraction\ExtractionNormalizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../../SoilTestFixtures.php';

beforeEach(function () {
    $this->travelTo('2026-11-24 06:00:00');
});

/** One answer about the given files, as a single-file provider (Mistral) returns it. */
function extractionRead(array $candidates, array $fileIds = ['file-1'], array $document = []): array
{
    return [
        'files' => array_map(fn (string $id): ExtractionFile => new ExtractionFile($id, 'image/jpeg', '', 1), $fileIds),
        'output' => new ExtractionOutput('mistral', 'mistral-ocr-2512', [
            'document_type' => 'soil_test_report', 'readable' => true, 'multiple_samples_detected' => false,
            'metadata' => [], 'candidates' => $candidates, 'not_reported' => [], 'warnings' => [], ...$document,
        ], ['pages' => 1, 'input_tokens' => null, 'output_tokens' => null, 'duration_ms' => 40]),
    ];
}

function extractionValue(string $code, ?string $value, ?string $unit = null, array $more = []): array
{
    return ['parameter_code' => $code, 'printed_parameter' => $code, 'reported_value' => $value, 'reported_unit' => $unit,
        'reporting_basis' => null, 'test_method' => null, 'reading_status' => 'clear', 'file_index' => 0, 'page' => 1,
        'evidence' => "$code $value", ...$more];
}

test('answers read one file at a time are merged: equal values once, different values marked, each with its file', function () {
    $reading = app(ExtractionNormalizer::class)->normalize([
        extractionRead([extractionValue('soil_ph', '7.4'), extractionValue('phosphorus', '18')], ['page-1']),
        extractionRead([extractionValue('soil_ph', '7.4'), extractionValue('phosphorus', '81'), extractionValue('zinc', '0.6', 'ppm')], ['page-2']),
    ]);
    $candidates = collect($reading['candidates'])->keyBy('parameter_code');

    expect($reading)->toMatchArray(['status' => 'review_required', 'model' => 'mistral-ocr-2512']);
    expect($reading['usage'])->toBe(['pages' => 2, 'input_tokens' => null, 'output_tokens' => null, 'duration_ms' => 80]);
    expect($candidates['soil_ph'])->toMatchArray(['reported_value' => '7.4', 'reading_status' => 'clear', 'issues' => []]);
    expect($candidates['soil_ph']['source']['file_id'])->toBe('page-1');
    expect($candidates['phosphorus'])->toMatchArray(['reported_value' => '18', 'reading_status' => 'ambiguous', 'issues' => ['conflicting_values']]);
    expect($candidates['zinc']['source']['file_id'])->toBe('page-2');
});

test('a printed basis becomes one of the parameter’s basis codes; anything else stays unknown', function (string $code, ?string $printed, ?string $basis) {
    $reading = app(ExtractionNormalizer::class)->normalize([extractionRead([extractionValue($code, '250', 'kg/ha', ['reporting_basis' => $printed])])]);

    expect($reading['candidates'][0]['reporting_basis'])->toBe($basis);
})->with([
    'available N' => ['nitrogen', 'Available N', 'available_n'],
    'available K' => ['potassium', 'available k', 'available_k'],
    'P₂O₅' => ['phosphorus', 'P₂O₅', 'p2o5'],
    'total N is not available N' => ['nitrogen', 'Total N', null],
    'a nutrient name alone' => ['nitrogen', 'Nitrogen', null],
    'not printed' => ['potassium', null, null],
]);

test('printed values are cleaned but never converted, and "not available" is never a value', function () {
    $reading = app(ExtractionNormalizer::class)->normalize([extractionRead([
        extractionValue('organic_carbon', '0.52%%', '%'),
        extractionValue('soil_ph', '६.९'),
        extractionValue('zinc', '< 0.1', 'mg/kg'),
        extractionValue('boron', 'Trace', 'ppm'),
        extractionValue('electrical_conductivity', '0.4', 'mmhos/cm'),
        extractionValue('copper', '1.2', 'kg/ha'),
        extractionValue('nitrogen', 'उपलब्ध नहीं है', 'kg/ha'),
        extractionValue('sulphur', 'NA'),
        extractionValue('potassium', '240', 'K2O kg/ha', ['reporting_basis' => 'K₂O']),
    ])]);
    $candidates = collect($reading['candidates'])->keyBy('parameter_code');

    expect($candidates['organic_carbon'])->toMatchArray(['reported_value' => '0.52%', 'unit_code' => 'percent', 'reading_status' => 'ambiguous', 'issues' => ['value_unclear']]);
    expect($candidates['soil_ph'])->toMatchArray(['reported_value' => '6.9', 'numeric_value' => '6.9', 'unit_code' => 'unitless']);
    expect($candidates['zinc'])->toMatchArray(['reported_value' => '< 0.1', 'numeric_value' => '0.1', 'qualifier' => 'lt', 'unit_code' => 'mg_kg']);
    expect($candidates['boron'])->toMatchArray(['reported_value' => 'Trace', 'numeric_value' => null, 'qualifier' => null, 'issues' => []]);
    expect($candidates['electrical_conductivity']['unit_code'])->toBe('ms_cm');
    // kg/ha is not a unit the registry allows for copper: unknown, never guessed.
    expect($candidates['copper'])->toMatchArray(['unit_code' => null, 'issues' => ['unit_unrecognized']]);
    expect($candidates['potassium'])->toMatchArray(['reporting_basis' => 'k2o', 'unit_code' => null]);
    expect($candidates->has('nitrogen'))->toBeFalse()->and($candidates->has('sulphur'))->toBeFalse();
    expect($reading['not_reported'])->toBe(['nitrogen', 'sulphur']);
});

test('report dates are read in Hindi and English, never in the future, and only listed details are kept', function () {
    $read = fn (array $metadata) => app(ExtractionNormalizer::class)->normalize([extractionRead([extractionValue('soil_ph', '7')], ['f'], [
        'metadata' => $metadata,
    ])]);

    $hindi = $read(['test_date' => '१५ मार्च २०२४', 'sample_collected_at' => '02.03.2024', 'laboratory_name' => '  District   Lab  ',
        'farmer_name' => 'Ram Singh', 'mobile' => '9876543210']);
    expect($hindi['metadata'])->toBe(['test_date' => '2024-03-15', 'sample_collected_at' => '2024-03-02', 'laboratory_name' => 'District Lab',
        'report_number' => null, 'sample_reference' => null, 'sample_depth_from_cm' => null, 'sample_depth_to_cm' => null]);
    expect($hindi['warnings'])->toBe([]);

    expect($read(['test_date' => 'April 24, 2024'])['metadata']['test_date'])->toBe('2024-04-24');
    $future = $read(['test_date' => '01/01/2030', 'sample_collected_at' => 'sometime']);
    expect([$future['metadata']['test_date'], $future['metadata']['sample_collected_at'], $future['warnings']])->toBe([null, null, ['date_invalid']]);
    $order = $read(['test_date' => '2024-03-01', 'sample_collected_at' => '2024-03-05']);
    expect([$order['metadata']['sample_collected_at'], $order['warnings']])->toBe([null, ['date_invalid']]);
});

test('evidence is kept short and a report without values, or not a soil report, fails', function () {
    $normalizer = app(ExtractionNormalizer::class);
    $long = $normalizer->normalize([extractionRead([extractionValue('soil_ph', '7', null, ['evidence' => str_repeat('a', 500)])])]);
    expect(mb_strlen($long['candidates'][0]['source']['text']))->toBe(200);

    expect($normalizer->normalize([extractionRead([extractionValue('soil_ph', null, null, ['reading_status' => 'unreadable'])])]))
        ->toMatchArray(['status' => 'failed', 'error' => 'no_values_found', 'candidates' => []]);
    expect($normalizer->normalize([extractionRead([], ['f'], ['document_type' => 'other'])]))->toMatchArray(['status' => 'failed', 'error' => 'not_a_soil_report']);
    expect($normalizer->normalize([extractionRead([], ['f'], ['readable' => false])]))->toMatchArray(['status' => 'failed', 'error' => 'unreadable']);
});

test('PDF pages are counted without a library, also inside compressed object streams', function () {
    expect(ExtractionFilePreparer::pdfPageCount(soilTestRealPdf(2)->getContent()))->toBe(2);

    $objects = gzcompress('3 0 obj << /Type /Page /Parent 2 0 R >> endobj 4 0 obj << /Type /Page /Parent 2 0 R >> endobj');
    $compressed = "%PDF-1.5\n5 0 obj << /Type /ObjStm /N 2 /First 9 /Filter /FlateDecode /Length ".strlen($objects)." >>stream\n$objects\nendstream\nendobj\n"
        ."2 0 obj << /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >> endobj\n%%EOF";
    expect(ExtractionFilePreparer::pdfPageCount($compressed))->toBe(2);
    expect(ExtractionFilePreparer::pdfPageCount('not a pdf'))->toBeNull();
});

test('photos are sent as JPEG at most 2000 px on the long edge', function () {
    Storage::fake('private');
    Storage::disk('private')->put('soil-tests/1/wide.png', UploadedFile::fake()->image('wide.png', 3000, 1200)->getContent());
    $test = new SoilTest;
    $test->report_files = [['id' => 'photo-1', 'storage_key' => 'soil-tests/1/wide.png', 'mime_type' => 'image/png', 'size' => 1, 'name' => 'wide.png']];

    [$file] = app(ExtractionFilePreparer::class)->prepare($test);
    $size = getimagesizefromstring(base64_decode($file->base64));

    expect([$file->fileId, $file->mimeType, $file->pageCount, $size[0], $size[1]])->toBe(['photo-1', 'image/jpeg', 1, 2000, 800]);
});
