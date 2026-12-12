<?php

namespace App\Http\Requests\Account;

use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropExpense;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreFarmCropLabourRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    protected function prepareForValidation(): void
    {
        if (is_array($this->input('labour_contact'))) {
            $contact = $this->input('labour_contact');
            foreach (['name', 'mobile_number'] as $key) {
                if (is_string($contact[$key] ?? null)) {
                    $contact[$key] = trim($contact[$key]);
                }
            }
            $this->merge(['labour_contact' => $contact]);
        }
    }

    public function rules(): array
    {
        return [
            'farm_crop_cycle_id' => ['required', 'integer', Rule::exists('farm_crop_cycles', 'id')],
            'activity_id' => ['sometimes', 'nullable', 'integer', Rule::exists('farm_crop_activities', 'id')],
            'labour_contact_id' => ['sometimes', 'nullable', 'integer', 'prohibits:labour_contact', Rule::exists('labour_contacts', 'id')->where('user_id', $this->user('user')->id)],
            'labour_contact' => ['sometimes', 'array:name,mobile_number', 'prohibits:labour_contact_id'],
            'labour_contact.name' => [Rule::requiredIf($this->has('labour_contact')), 'string', 'max:150'],
            'labour_contact.mobile_number' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/\A[6-9][0-9]{9}\z/'],
            'farm_crop_expense_id' => ['sometimes', 'nullable', 'integer', Rule::exists('farm_crop_expenses', 'id')],
            'amount' => ['required_without:farm_crop_expense_id', Rule::prohibitedIf($this->filled('farm_crop_expense_id')), 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'payment_date' => ['required_without:farm_crop_expense_id', Rule::prohibitedIf($this->filled('farm_crop_expense_id')), 'date_format:Y-m-d'],
            'work_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $userId = (int) $this->user('user')->id;
            if (! FarmCropCycle::query()->ownedBy($userId)->whereKey($this->integer('farm_crop_cycle_id'))->exists()) {
                $validator->errors()->add('farm_crop_cycle_id', __('labour.invalid_cycle'));
            }
            if ($this->filled('activity_id') && ! FarmCropActivity::query()->where('farm_crop_cycle_id', $this->integer('farm_crop_cycle_id'))->whereKey($this->integer('activity_id'))->exists()) {
                $validator->errors()->add('activity_id', __('labour.invalid_activity'));
            }
            $date = $this->input('payment_date');
            if ($this->filled('farm_crop_expense_id')) {
                $expense = FarmCropExpense::query()->ownedBy($userId)->find($this->integer('farm_crop_expense_id'));
                if (! $expense || $expense->farm_crop_cycle_id != $this->integer('farm_crop_cycle_id') || $expense->activity_id != $this->input('activity_id') || $expense->expense_category !== 'labour' || $expense->labour()->exists()) {
                    $validator->errors()->add('farm_crop_expense_id', __('labour.invalid_expense'));

                    return;
                }
                $date = $expense->expense_date->toDateString();
            }
            if ($this->input('work_date') > $date) {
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
