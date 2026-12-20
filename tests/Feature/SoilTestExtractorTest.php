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
    // An unknown unit is never guessed, and a number without one is ambiguous.
    expect($candidates['potassium'])->toMatchArray(['reported_value' => '210', 'unit_code' => null, 'reading_status' => 'ambiguous']);
    // A range is ambiguous: no value is picked.
    expect($candidates['sulphur'])->toMatchArray(['reported_value' => null, 'reading_status' => 'ambiguous']);
    // A word has no unit to read: it stays clear.
    expect($candidates['boron'])->toMatchArray(['reported_value' => 'BDL', 'unit_code' => null, 'reading_status' => 'clear']);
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
    expect($candidates['zinc'])->toMatchArray(['reported_value' => '0.6', 'unit_code' => null, 'reading_status' => 'ambiguous']);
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

test('numbers without a recognized unit are ambiguous, pH and values with units stay clear', function () {
    $result = $this->extractor->parse(soilTestPartlyUnitlessText());
    $candidates = soilTestCandidates($result);

    expect($result['status'])->toBe('read');
    expect(collect($candidates)->map(fn (array $candidate): string => $candidate['reading_status'])->all())->toBe([
        'soil_ph' => 'clear', 'organic_carbon' => 'clear', 'nitrogen' => 'clear', 'zinc' => 'ambiguous', 'copper' => 'ambiguous',
    ]);
    // The value is still offered for the farmer to check.
    expect($candidates['zinc'])->toMatchArray(['reported_value' => '0.64', 'unit_code' => null]);
    expect($result['warnings'])->toBe([
        ['code' => 'unit_unrecognized', 'parameter_code' => 'zinc'],
        ['code' => 'unit_unrecognized', 'parameter_code' => 'copper'],
    ]);
});

test('a read where more than half of the values have no unit fails as low_quality and keeps no candidates', function () {
    expect($this->extractor->parse(soilTestUnitlessCardText()))->toMatchArray(['status' => 'failed', 'error' => 'low_quality',
        'candidates' => [], 'not_reported' => [], 'warnings' => []]);

    // Exactly half is still read.
    expect($this->extractor->parse("Nitrogen 210 kg/ha\nOrganic Carbon 0.45 %\nZinc 0.64\nCopper 0.60"))->toMatchArray(['status' => 'read']);

    config()->set('soil_test.extraction.max_unitless_share', 0.3);
    expect($this->extractor->parse(soilTestPartlyUnitlessText()))->toMatchArray(['status' => 'failed', 'error' => 'low_quality']);
});

test('extract reads a photo from a grayscale, enlarged copy with the configured language and psm, and deletes the copy', function () {
    Storage::fake('private');
    config()->set(['soil_test.extraction.language' => 'hin+eng', 'soil_test.extraction.psm' => 4]);
    $disk = Storage::disk('private');
    $disk->makeDirectory('scans');
    $path = $disk->path('scans/card.jpg');
    $red = imagecreatetruecolor(400, 300);
    imagefill($red, 0, 0, imagecolorallocate($red, 220, 30, 30));
    imagejpeg($red, $path);
    $prepared = null;
    LaravelOcr::shouldReceive('extract')->once()->with(Mockery::on(function (string $file) use ($path, &$prepared): bool {
        $prepared = $file;
        $image = imagecreatefrompng($file);
        $pixel = imagecolorsforindex($image, imagecolorat($image, 10, 10));

        return $file !== $path && str_ends_with($file, '.png') && getimagesize($file)[0] === 1000 && getimagesize($file)[1] === 750
            && $pixel['red'] === $pixel['green'] && $pixel['green'] === $pixel['blue'] && $pixel['red'] > 0;
    }), ['language' => 'hin+eng', 'psm' => 4])->andReturn(['text' => soilTestHindiCardText()]);

    $result = $this->extractor->extract($path);

    expect($result['status'])->toBe('read');
    expect(count($result['candidates']))->toBe(10);
    expect($prepared)->not->toBeNull();
    expect(file_exists($prepared))->toBeFalse();
    expect(file_exists($path))->toBeTrue();
});

test('the enlarged copy is capped at the maximum width and deleted when OCR fails', function () {
    Storage::fake('private');
    config()->set(['soil_test.extraction.upscale' => 2.5, 'soil_test.extraction.max_width' => 600]);
    $disk = Storage::disk('private');
    $path = $disk->path($disk->putFileAs('scans', UploadedFile::fake()->image('card.png', 400, 200), 'card.png'));
    $prepared = null;
    LaravelOcr::shouldReceive('extract')->once()->andReturnUsing(function (string $file) use (&$prepared): never {
        $prepared = [$file, getimagesize($file)[0]];

        throw new RuntimeException('Broken image.');
    });

    expect($this->extractor->extract($path))->toMatchArray(['status' => 'failed', 'error' => 'unreadable']);
    expect($prepared[1])->toBe(600);
    expect(file_exists($prepared[0]))->toBeFalse();
});

test('a WebP photo is read from a PNG copy like a JPG or PNG', function () {
    Storage::fake('private');
    $disk = Storage::disk('private');
    $disk->makeDirectory('scans');
    $path = $disk->path('scans/card.webp');
    $image = imagecreatetruecolor(400, 300);
    imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 40));
    imagewebp($image, $path);
    $prepared = null;
    LaravelOcr::shouldReceive('extract')->once()->with(Mockery::on(function (string $file) use (&$prepared): bool {
        $prepared = $file;

        return str_ends_with($file, '.png') && getimagesize($file)['mime'] === 'image/png' && getimagesize($file)[0] === 1000;
    }), Mockery::any())->andReturn(['text' => soilTestEnglishReportText()]);

    expect($this->extractor->extract($path)['status'])->toBe('read');
    expect(file_exists($prepared))->toBeFalse();
});

test('a PDF is read as stored, without preparing an image', function () {
    Storage::fake('private');
    config()->set('soil_test.extraction.language', 'hin+eng');
    $disk = Storage::disk('private');
    $pdf = $disk->path($disk->putFileAs('scans', soilTestRealPdf(), 'card.pdf'));
    LaravelOcr::shouldReceive('extract')->once()->with($pdf, ['language' => 'hin+eng', 'psm' => 6])->andReturn(['text' => soilTestEnglishReportText()]);

    expect($this->extractor->extract($pdf)['status'])->toBe('read');
});

test('extract turns OCR errors into failure codes', function () {
    Storage::fake('private');
    $disk = Storage::disk('private');
    $image = $disk->path($disk->putFileAs('scans', UploadedFile::fake()->image('card.jpg'), 'card.jpg'));

    LaravelOcr::shouldReceive('extract')->once()->andThrow(new OCRException('Tesseract extraction failed: Error! The command "tesseract" was not found.'));
    expect($this->extractor->extract($image))->toMatchArray(['status' => 'failed', 'error' => 'ocr_unavailable']);

    LaravelOcr::shouldReceive('extract')->once()->andThrow(new RuntimeException('Broken image.'));
    expect($this->extractor->extract($image))->toMatchArray(['status' => 'failed', 'error' => 'unreadable']);

    LaravelOcr::shouldReceive('extract')->once()->andThrow(new OCRException('Tesseract extraction failed: The process timed out.'));
    expect($this->extractor->extract($image))->toMatchArray(['status' => 'failed', 'error' => 'timeout']);

    // A text file is not read, and a missing file never reaches OCR.
    $text = $disk->path($disk->put('scans/card.txt', 'N 245') ? 'scans/card.txt' : '');
    expect($this->extractor->extract($text))->toMatchArray(['status' => 'failed', 'error' => 'unsupported_file']);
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
