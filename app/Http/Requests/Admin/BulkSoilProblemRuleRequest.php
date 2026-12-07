<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkSoilProblemRuleRequest extends FormRequest
{
    public const ACTIONS = ['verify', 'activate', 'deactivate', 'outdated'];

    public function authorize(): bool
    {
        return ($this->user()?->can('manage-soil-problem-rules') ?? false)
            && $this->user()->can('verify-soil-problem-rules');
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(self::ACTIONS)],
            'ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
