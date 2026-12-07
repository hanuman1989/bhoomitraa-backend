<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSoilProblemVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ($this->user()?->can('manage-soil-problems') ?? false)
            && $this->user()->can('verify-soil-problems');
    }

    public function rules(): array
    {
        return ['verification_status' => ['required', 'string', Rule::in(SoilProblem::VERIFICATION_STATUSES)]];
    }
}
