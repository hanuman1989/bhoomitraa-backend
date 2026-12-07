<?php

namespace App\Http\Requests\Admin;

class UpdateSoilTreatmentStatusRequest extends SoilTreatmentWriteRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'is_active' => ['required', 'boolean']];
    }
}
