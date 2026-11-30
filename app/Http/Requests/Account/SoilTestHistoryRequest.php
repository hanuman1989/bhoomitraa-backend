<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The farm's soil test history: `filter` is all (default), farm or crop; `page` is the page number. */
class SoilTestHistoryRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped activity lookup (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'string', Rule::in(['all', 'farm', 'crop'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return ['filter' => __('soil_test.validation.filter')];
    }
}
