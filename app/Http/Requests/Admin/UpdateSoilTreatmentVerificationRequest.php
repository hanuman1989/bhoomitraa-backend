<?php

namespace App\Http\Requests\Admin;

use App\Models\SoilProblem;
use Illuminate\Validation\Rule;

class UpdateSoilTreatmentVerificationRequest extends SoilTreatmentWriteRequest
{
    public function authorize(): bool
    {
        return parent::authorize() && $this->user()->can('verify-soil-treatments');
    }

    public function rules(): array
    {
        return [...parent::rules(), 'verification_status' => ['required', 'string', Rule::in(SoilProblem::VERIFICATION_STATUSES)]];
    }
}
