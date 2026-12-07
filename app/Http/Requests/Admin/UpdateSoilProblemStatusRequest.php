<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSoilProblemStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-soil-problems') ?? false;
    }

    public function rules(): array
    {
        return ['is_active' => ['required', 'boolean']];
    }
}
