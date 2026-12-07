<?php

namespace App\Http\Requests\Admin;

class UpdateSoilProblemRequest extends StoreSoilProblemRequest
{
    protected function updating(): bool
    {
        return true;
    }
}
