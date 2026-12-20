<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use App\Services\SoilTest\SoilTestParameters;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Saves a new soil test report (multipart): report files and/or results, plus optional details.
 * Every detail is optional; the report needs at least one file or one result. Results are keyed by
 * parameter code: `results[nitrogen][reported_value]`. An `Idempotency-Key` header (UUID) is
 * required so a repeated submit saves only one report.
 */
class StoreSoilTestRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity lookup (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    public function rules(): array
    {
        $today = now(config('crop_timeline.timezone'))->toDateString();

        return [
            'idempotency_key' => ['required', 'uuid'],
            ...self::fileRules(required: false),
            'test_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'sample_collected_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'laboratory_name' => ['nullable', 'string', 'max:200'],
            'report_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:'.config('soil_test.notes_max_length')],
            ...SoilTestParameters::rules((array) $this->input('results', []), removable: false),
        ];
    }

    /**
     * At least one file or result, and a sample is not collected after it was tested. While report
     * reading is on, a single file saved without results must be readable (SoilTestService::fileBlocker()):
     * a file that is too large, a PDF with too many pages or a too-small photo is refused and nothing
     * is saved. Several files, or a file with results, save as before.
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->file('files', []) === [] && (array) $this->input('results', []) === []) {
                $validator->errors()->add('files', __('soil_test.validation.required'));
            }
            $tested = $this->input('test_date');
            $sampled = $this->input('sample_collected_at');
            if (is_string($tested) && is_string($sampled) && $sampled > $tested) {
                $validator->errors()->add('sample_collected_at', __('soil_test.validation.sample_date'));
            }
            $reason = $this->unreadableUpload();
            if ($reason !== null && ! $validator->errors()->hasAny(['files', 'files.0'])) {
                $validator->errors()->add('files', __("soil_test.extraction.reasons.$reason"));
            }
        }];
    }

    /** Why the only file of a file-only upload cannot be read, while reading is on; otherwise null. */
    private function unreadableUpload(): ?string
    {
        $files = $this->file('files', []);
        if (! config('soil_test.extraction.enabled') || ! is_array($files) || count($files) !== 1
            || (array) $this->input('results', []) !== [] || ! $files[0] instanceof UploadedFile || ! $files[0]->isValid()) {
            return null;
        }
        $mimeType = (string) $files[0]->getMimeType();

        return in_array($mimeType, config('soil_test.extraction.mime_types'), true)
            ? SoilTestService::fileBlocker($mimeType, (int) $files[0]->getSize(), $files[0]->getRealPath() ?: null)
            : null;
    }

    public function messages(): array
    {
        return [
            ...self::fileMessages(),
            ...SoilTestParameters::messages(),
            'idempotency_key' => __('soil_test.validation.idempotency_key'),
            'test_date' => __('soil_test.validation.test_date'),
            'sample_collected_at' => __('soil_test.validation.sample_date'),
            'laboratory_name' => __('soil_test.validation.laboratory_max', ['max' => 200]),
            'notes' => __('soil_test.validation.notes_max', ['max' => config('soil_test.notes_max_length')]),
        ];
    }

    /**
     * Report files: images or PDF, checked by their real content type and extension.
     * Also used when files are added to a report later.
     *
     * @return array<string, list<string>>
     */
    public static function fileRules(bool $required): array
    {
        return [
            'files' => [$required ? 'required' : 'sometimes', 'array', 'max:'.config('soil_test.files.max_files')],
            'files.*' => ['file', 'mimetypes:'.implode(',', config('soil_test.files.mime_types')),
                'extensions:'.implode(',', config('soil_test.files.extensions')), 'max:'.config('soil_test.files.max_kb')],
        ];
    }

    /** @return array<string, string> */
    public static function fileMessages(): array
    {
        return [
            'files.required' => __('soil_test.validation.files_required'),
            'files.max' => __('soil_test.validation.file_limit', ['max' => config('soil_test.files.max_files')]),
            'files.*.max' => __('soil_test.validation.file_size', ['max' => (int) config('soil_test.files.max_kb') / 1024]),
            'files.*' => __('soil_test.validation.file_invalid'),
        ];
    }
}
