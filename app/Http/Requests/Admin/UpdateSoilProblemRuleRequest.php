<?php

namespace App\Http\Requests\Admin;

class UpdateSoilProblemRuleRequest extends StoreSoilProblemRuleRequest
{
    protected function updating(): bool
    {
        return true;
    }
}
