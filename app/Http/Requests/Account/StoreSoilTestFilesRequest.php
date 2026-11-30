<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Adds report pages or files to an existing report (multipart `files[]`). A shared report (the
 * farm's or another crop's) needs `confirm_shared_correction`. An `Idempotency-Key` header (UUID)
 * is required so a repeated submit adds the files only once.
 */
class StoreSoilTestFilesRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity and report lookups (404 for other farmers). */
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
        return [
            'idempotency_key' => ['required', 'uuid'],
            ...StoreSoilTestRequest::fileRules(required: true),
            'confirm_shared_correction' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [...StoreSoilTestRequest::fileMessages(), 'idempotency_key' => __('soil_test.validation.idempotency_key')];
    }
}
