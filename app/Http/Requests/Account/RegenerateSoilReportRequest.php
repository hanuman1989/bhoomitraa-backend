<?php

namespace App\Http\Requests\Account;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/** "Update report": rebuilds a saved assessment's Soil Report from the same answers. Takes no input. */
class RegenerateSoilReportRequest extends FormRequest
{
    /** Ownership is enforced by the owner-scoped assessment lookup (404 for other farmers). */
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [];
    }
}
