<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLabourContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'mobile_number'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        return ['name' => ['sometimes', 'required', 'string', 'max:150'], 'mobile_number' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/\A[6-9][0-9]{9}\z/']];
    }

    public function messages(): array
    {
        return ['name.*' => __('labour.invalid_name'), 'mobile_number.*' => __('labour.invalid_mobile')];
    }
}
