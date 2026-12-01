<?php

namespace App\Services\SoilTest\Extraction;

use App\Models\SoilTest;
use App\Services\SoilTest\Extraction\Data\ExtractionFile;
use App\Services\SoilTest\Extraction\Exceptions\ProviderPermanentException;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * The report's private files as a provider receives them, and whether they can be read at all.
 * Eligible: one PDF of at most `max_pages` pages, or at most `max_images` JPEG/PNG photos, each at
 * most `max_file_size_mb`. Photos are turned upright (EXIF) and resized; nothing is stored.
 */
final class ExtractionFilePreparer
{
    /**
     * Why these files cannot be read automatically (a reason code), or null when they can. The
     * report is still saved either way; the farmer then enters the values.
     *
     * @param  list<array{id: string, storage_key: string, mime_type: ?string, size: ?int, name: string}>  $refs
     */
    public function ineligibility(array $refs): ?string
    {
        if ($refs === []) {
            return 'no_files';
        }
        $limits = config('soil_test_extraction.limits');
        foreach ($refs as $ref) {
            if (! in_array($ref['mime_type'], config('soil_test_extraction.supported_mime_types'), true)) {
                return 'unsupported_file';
            }
            if (($ref['size'] ?? 0) > $limits['max_file_size_mb'] * 1024 * 1024) {
                return 'file_too_large';
            }
        }

        $pdfs = array_filter($refs, fn (array $ref): bool => $ref['mime_type'] === 'application/pdf');
        if ($pdfs === []) {
            return count($refs) > $limits['max_images'] ? 'too_many_images' : null;
        }
        // A PDF is read only on its own, never together with photos or another PDF.
        if (count($refs) > 1) {
            return 'unsupported_file';
        }
        $pages = self::pdfPageCount($this->contents($refs[0]) ?? '');

        return match (true) {
            $pages === null => 'unsupported_file',
            $pages > $limits['max_pages'] => 'too_many_pages',
            default => null,
        };
    }

    /** @return list<ExtractionFile> the files in report order */
    public function prepare(SoilTest $test): array
    {
        return array_map(function (array $ref): ExtractionFile {
            $bytes = $this->contents($ref) ?? throw new ProviderPermanentException('unsupported_file');
            if ($ref['mime_type'] === 'application/pdf') {
                return new ExtractionFile($ref['id'], 'application/pdf', base64_encode($bytes), self::pdfPageCount($bytes) ?? 1);
            }

            return new ExtractionFile($ref['id'], 'image/jpeg', base64_encode($this->uprightJpeg($bytes)), 1);
        }, $test->fileRefs());
    }

    /**
     * Identifies the set of files a reading was made from. Files are never changed or removed,
     * only added, so their ids are enough.
     *
     * @param  list<array{id: string}>  $refs
     */
    public static function fingerprint(array $refs): string
    {
        return 'sha256:'.hash('sha256', implode(',', array_column($refs, 'id')));
    }

    /**
     * Counts a PDF's pages without a library: the page objects in the file, including those inside
     * compressed object streams (PDF 1.5+). Null when none is found, so an unclear PDF is entered
     * by hand instead of being read with an unknown page count.
     */
    public static function pdfPageCount(string $pdf): ?int
    {
        $text = $pdf;
        if (preg_match_all('/\/Type\s*\/ObjStm\b.*?stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams) > 0) {
            foreach ($streams[1] as $stream) {
                $text .= @gzuncompress($stream) ?: '';
            }
        }
        $count = (int) preg_match_all('/\/Type\s*\/Page\b/', $text);

        return $count > 0 ? $count : null;
    }

    /** @param  array{storage_key: string}  $ref */
    private function contents(array $ref): ?string
    {
        $disk = Storage::disk(config('soil_test.files.disk'));

        return $disk->exists($ref['storage_key']) ? $disk->get($ref['storage_key']) : null;
    }

    /** A photo as JPEG: upright from its EXIF orientation and at most `image_max_edge` px on its long edge. */
    private function uprightJpeg(string $bytes): string
    {
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw new ProviderPermanentException('unsupported_file');
        }
        $angle = match ($this->orientation($bytes)) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0);
        }

        $maxEdge = (int) config('soil_test_extraction.limits.image_max_edge');
        $longEdge = max(imagesx($image), imagesy($image));
        if ($longEdge > $maxEdge) {
            $image = imagescale($image, (int) round(imagesx($image) * $maxEdge / $longEdge), (int) round(imagesy($image) * $maxEdge / $longEdge));
        }

        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    /** The EXIF orientation of a JPEG (1 = upright). */
    private function orientation(string $bytes): int
    {
        if (! str_starts_with($bytes, "\xFF\xD8") || ! function_exists('exif_read_data')) {
            return 1;
        }
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $bytes);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        return (int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1);
    }
}
