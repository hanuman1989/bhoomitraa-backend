<?php

namespace App\Http\Requests\Account;

use App\Models\FarmCropLabour;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateFarmCropLabourRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    public function rules(): array
    {
        return [
            'labour_contact_id' => ['sometimes', 'nullable', 'integer', Rule::exists('labour_contacts', 'id')->where('user_id', $this->user('user')->id)],
            'work_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'payment_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'farm_crop_cycle_id' => ['prohibited'], 'activity_id' => ['prohibited'], 'farm_crop_expense_id' => ['prohibited'], 'labour_contact' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $labour = FarmCropLabour::query()->ownedBy((int) $this->user('user')->id)->with('expense')->find($this->route('labour'));
            if ($labour && $this->input('work_date', $labour->work_date->toDateString()) > $this->input('payment_date', $labour->expense->expense_date->toDateString())) {
                $validator->errors()->add('work_date', __('labour.invalid_work_date'));
            }
        }];
    }

    public function messages(): array
    {
        $messages = [];
        foreach (array_keys($this->rules()) as $field) {
            $messages[$field.'.*'] = __('labour.invalid_field', ['field' => $field]);
        }

        return $messages;
    }
}
