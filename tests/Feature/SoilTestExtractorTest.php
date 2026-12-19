<?php

use App\Services\SoilTest\SoilTestExtractor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mayaram\LaravelOcr\Exceptions\OCRException;
use Mayaram\LaravelOcr\Facades\LaravelOcr;

require_once __DIR__.'/../SoilTestFixtures.php';
require_once __DIR__.'/../SoilTestExtractionFixtures.php';

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-19 06:00:00');
    $this->extractor = app(SoilTestExtractor::class);
});

/** @return array<string, array<string, mixed>> the candidates keyed by parameter code */
function soilTestCandidates(array $result): array
{
    return collect($result['candidates'])->keyBy('parameter_code')->all();
}

test('a Hindi Soil Health Card is read with Devanagari digits, units and bases, without ratings or the recommendation area', function () {
    $result = $this->extractor->parse(soilTestHindiCardText());
    $candidates = soilTestCandidates($result);

    expect($result['status'])->toBe('read');
    expect($result['error'])->toBeNull();
    expect(array_keys($candidates))->toBe(['soil_ph', 'electrical_conductivity', 'organic_carbon', 'nitrogen', 'phosphorus', 'potassium',
        'zinc', 'iron', 'copper', 'manganese']);
    expect($candidates['soil_ph'])->toMatchArray(['reported_value' => '8.2', 'unit_code' => 'unitless', 'reading_status' => 'clear', 'page' => 1]);
    expect($candidates['electrical_conductivity'])->toMatchArray(['reported_value' => '0.45', 'unit_code' => 'ds_m']);
    // `%%` is cleaned to `%`.
    expect($candidates['organic_carbon'])->toMatchArray(['reported_value' => '0.32', 'unit_code' => 'percent']);
    expect($candidates['nitrogen'])->toMatchArray(['reported_value' => '185', 'unit_code' => 'kg_ha', 'reporting_basis' => null]);
    expect($candidates['phosphorus'])->toMatchArray(['reported_value' => '35.00', 'unit_code' => 'kg_ha', 'reporting_basis' => 'p2o5',
        'test_method' => null, 'evidence' => '5 उपलब्ध फास्फोरस (P2O5) 35.00 kg/ha मध्यम']);
    expect($candidates['potassium'])->toMatchArray(['reported_value' => '290', 'reporting_basis' => 'k2o']);
    expect($candidates['zinc'])->toMatchArray(['reported_value' => '0.52', 'unit_code' => 'ppm', 'reading_status' => 'clear']);
    // "उपलब्ध नहीं है" and "-" are not reported: no candidate, never 0.
    expect($result['not_reported'])->toBe(['sulphur', 'boron']);
    expect($result['warnings'])->toBe([]);
    expect($result['metadata'])->toBe(['test_date' => '2026-11-15', 'laboratory_name' => 'मृदा परीक्षण प्रयोगशाला, दुर्गापुरा, जयपुर',
        'report_number' => 'RJ/JPR/2026/0457']);
});

test('an English lab report skips ratings and reference ranges, keeps only printed methods and flags unclear values', function () {
    addSoilStandards(['phosphorus_olsen' => soilStandard(['unit_code' => 'kg_ha', 'reporting_basis' => 'available_p', 'test_method' => 'olsen',
        'compatible_nutrient_codes' => ['P2O5']])]);

    $result = $this->extractor->parse(soilTestEnglishReportText(), null);
    $candidates = soilTestCandidates($result);

    expect($candidates['soil_ph'])->toMatchArray(['reported_value' => '7.6', 'reading_status' => 'clear']);
    expect($candidates['electrical_conductivity'])->toMatchArray(['reported_value' => '0.38', 'unit_code' => 'ds_m']);
    expect($candidates['nitrogen'])->toMatchArray(['reported_value' => '245', 'unit_code' => 'kg_ha']);
    // The method is kept because it is printed and offered; the basis is not printed, so it stays empty.
    expect($candidates['phosphorus'])->toMatchArray(['reported_value' => '18.5', 'test_method' => 'olsen', 'reporting_basis' => null]);
    expect($candidates['nitrogen']['test_method'])->toBeNull();
    // An unknown unit is never guessed.
    expect($candidates['potassium'])->toMatchArray(['reported_value' => '210', 'unit_code' => null, 'reading_status' => 'clear']);
    // A range is ambiguous: no value is picked.
    expect($candidates['sulphur'])->toMatchArray(['reported_value' => null, 'reading_status' => 'ambiguous']);
    expect($candidates['boron'])->toMatchArray(['reported_value' => 'BDL', 'unit_code' => null]);
    expect($result['not_reported'])->toBe(['iron']);
    expect($result['warnings'])->toBe([
        ['code' => 'unit_unrecognized', 'parameter_code' => 'potassium'],
        ['code' => 'value_range', 'parameter_code' => 'sulphur'],
    ]);
    expect($result['metadata'])->toBe(['test_date' => '2026-12-02', 'laboratory_name' => 'GreenLeaf Agri Testing Laboratory',
        'report_number' => 'GL-2026-1189']);
});

test('conflicting values, values outside the limits and units not allowed are flagged; a future date is dropped', function () {
    $result = $this->extractor->parse(soilTestMixedReportText());
    $candidates = soilTestCandidates($result);

    expect($candidates['soil_ph'])->toMatchArray(['reported_value' => null, 'unit_code' => 'unitless', 'reading_status' => 'ambiguous']);
    expect($candidates['nitrogen'])->toMatchArray(['reported_value' => '260', 'unit_code' => 'kg_ha', 'reading_status' => 'clear']);
    expect($candidates['organic_carbon'])->toMatchArray(['reported_value' => '120', 'unit_code' => 'percent', 'reading_status' => 'ambiguous']);
    // Zinc is not measured in kg/ha: the unit is left empty.
    expect($candidates['zinc'])->toMatchArray(['reported_value' => '0.6', 'unit_code' => null]);
    expect($candidates['phosphorus'])->toMatchArray(['reported_value' => '22', 'reporting_basis' => 'p2o5']);
    expect($result['warnings'])->toBe([
        ['code' => 'value_conflict', 'parameter_code' => 'soil_ph'],
        ['code' => 'value_out_of_range', 'parameter_code' => 'organic_carbon'],
        ['code' => 'unit_unrecognized', 'parameter_code' => 'zinc'],
    ]);
    expect($result['metadata']['test_date'])->toBeNull();
});

test('a basis is kept only when the parameter allows it', function () {
    config()->set('soil_test.parameters.phosphorus.lab_bases', ['p']);

    expect(soilTestCandidates($this->extractor->parse('Available Phosphorus (P2O5) 22 kg/ha'))['phosphorus']['reporting_basis'])->toBeNull();
});

test('no personal details are in the result', function () {
    $json = json_encode([$this->extractor->parse(soilTestHindiCardText()), $this->extractor->parse(soilTestEnglishReportText())], JSON_UNESCAPED_UNICODE);

    foreach (['रामलाल', 'मोहनलाल', '9876543210', '1234 5678', '245/2', 'कालवाड़', '26.9124', 'Suresh', '98290', 'Plot 12', '112/3', '26.91'] as $personal) {
        expect($json)->not->toContain($personal);
    }
});

test('empty text is unreadable and text without values finds nothing', function () {
    expect($this->extractor->parse("  \n \f "))->toMatchArray(['status' => 'failed', 'error' => 'unreadable', 'candidates' => []]);
    expect($this->extractor->parse("Soil Health Card\nउर्वरक संस्तुति\nनाइट्रोजन 120 kg/ha"))
        ->toMatchArray(['status' => 'failed', 'error' => 'no_values_found', 'candidates' => []]);
});

test('extract reads the file with the configured language and parses the text', function () {
    Storage::fake('private');
    config()->set('soil_test.extraction.language', 'hin+eng');
    $path = Storage::disk('private')->path(Storage::disk('private')->putFileAs('scans', UploadedFile::fake()->image('card.png'), 'card.png'));
    LaravelOcr::shouldReceive('extract')->once()->with($path, ['language' => 'hin+eng'])->andReturn(['text' => soilTestHindiCardText()]);

    $result = $this->extractor->extract($path);

    expect($result['status'])->toBe('read');
    expect(count($result['candidates']))->toBe(10);
});

test('extract turns OCR errors into failure codes', function () {
    Storage::fake('private');
    $disk = Storage::disk('private');
    $image = $disk->path($disk->putFileAs('scans', UploadedFile::fake()->image('card.jpg'), 'card.jpg'));
    $webp = $disk->path($disk->putFileAs('scans', UploadedFile::fake()->image('card.webp'), 'card.webp'));

    LaravelOcr::shouldReceive('extract')->once()->andThrow(new OCRException('Tesseract extraction failed: Error! The command "tesseract" was not found.'));
    expect($this->extractor->extract($image))->toMatchArray(['status' => 'failed', 'error' => 'ocr_unavailable']);

    LaravelOcr::shouldReceive('extract')->once()->andThrow(new RuntimeException('Broken image.'));
    expect($this->extractor->extract($image))->toMatchArray(['status' => 'failed', 'error' => 'unreadable']);

    LaravelOcr::shouldReceive('extract')->once()->andThrow(new OCRException('Tesseract extraction failed: The process timed out.'));
    expect($this->extractor->extract($image))->toMatchArray(['status' => 'failed', 'error' => 'timeout']);

    // WebP is not read by the package, and a missing file never reaches OCR.
    expect($this->extractor->extract($webp))->toMatchArray(['status' => 'failed', 'error' => 'unsupported_file']);
    expect($this->extractor->extract($disk->path('scans/missing.jpg')))->toMatchArray(['status' => 'failed', 'error' => 'unreadable']);
});

test('a scanned PDF without Imagick is ocr_unavailable', function () {
    if (extension_loaded('imagick')) {
        $this->markTestSkipped('Imagick is installed.');
    }
    Storage::fake('private');
    $disk = Storage::disk('private');
    $pdf = $disk->path($disk->putFileAs('scans', soilTestRealPdf(), 'card.pdf'));
    LaravelOcr::shouldReceive('extract')->once()->andThrow(new Error('Class "Imagick" not found'));

    expect($this->extractor->extract($pdf))->toMatchArray(['status' => 'failed', 'error' => 'ocr_unavailable']);
});
