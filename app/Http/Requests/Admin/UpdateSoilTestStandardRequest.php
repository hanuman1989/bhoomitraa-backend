<?php

namespace App\Http\Requests\Admin;

/** The same rules as create; the parameter must stay the saved one, because the code depends on it. */
class UpdateSoilTestStandardRequest extends StoreSoilTestStandardRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->mergeIfMissing(['parameter_code' => $this->standard()?->parameter_code]);
    }
}
