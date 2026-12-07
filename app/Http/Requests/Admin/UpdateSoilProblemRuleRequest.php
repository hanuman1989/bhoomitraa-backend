<?php

namespace App\Http\Requests\Admin;

class UpdateSoilProblemRuleRequest extends StoreSoilProblemRuleRequest
{
    protected function updating(): bool
    {
        return true;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        // The updated_at the client loaded, so a save based on an older copy is refused.
        return [...parent::rules(), 'updated_at' => ['required', 'date']];
    }
}
