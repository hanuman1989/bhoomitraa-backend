<?php

namespace App\Http\Requests\Account;

use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Validator;

class StoreFarmCropExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'farm_crop_cycle_id' => ['required', 'integer', Rule::exists('farm_crop_cycles', 'id')],
            'activity_id' => ['sometimes', 'nullable', 'integer', Rule::exists('farm_crop_activities', 'id')],
            'expense_category' => ['required', 'string', Rule::in(array_keys(config('expense_categories')))],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => ['required', 'file', File::types(['jpg', 'jpeg', 'png', 'webp', 'pdf'])->max('5mb'), 'extensions:jpg,jpeg,png,webp,pdf'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->integer('farm_crop_cycle_id') < 1) {
                return;
            }
            $userId = (int) $this->user('user')->id;
            $cycle = FarmCropCycle::query()->ownedBy($userId)->find($this->integer('farm_crop_cycle_id'));
            if ($cycle === null) {
                $validator->errors()->add('farm_crop_cycle_id', 'The selected crop cycle is not available.');

                return;
            }
            if ($this->filled('activity_id')) {
                $activity = FarmCropActivity::query()->find($this->integer('activity_id'));
                if ($activity === null || (int) $activity->farm_crop_cycle_id !== (int) $cycle->id) {
                    $validator->errors()->add('activity_id', 'The selected activity does not belong to this crop cycle.');
                }
            }
        }];
    }
}
