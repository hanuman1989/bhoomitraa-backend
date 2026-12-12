<?php

namespace App\Http\Requests\Account;

use App\Models\FarmCropExpense;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Validator;

class UpdateFarmCropExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('user') instanceof User;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'expense_category' => ['sometimes', 'required', 'string', Rule::in(array_keys(config('expense_categories')))],
            'amount' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'expense_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'attachments' => ['sometimes', 'array', 'max:5'],
            'attachments.*' => ['required', 'file', File::types(['jpg', 'jpeg', 'png', 'webp', 'pdf'])->max('5mb'), 'extensions:jpg,jpeg,png,webp,pdf'],
            'remove_attachment_ids' => ['sometimes', 'array'],
            'remove_attachment_ids.*' => ['integer', 'distinct'],
            'removed_attachment_ids' => ['sometimes', 'array'],
            'removed_attachment_ids.*' => ['integer', 'distinct'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $expense = FarmCropExpense::query()->ownedBy((int) $this->user('user')->id)
                ->withCount('attachments')->find($this->route('expense') ?? $this->route('id'));
            if ($expense === null) {
                return;
            }

            $removeIds = array_values(array_unique(array_merge(
                (array) $this->input('remove_attachment_ids', []),
                (array) $this->input('removed_attachment_ids', []),
            )));
            if ($removeIds !== []) {
                $validIds = $expense->attachments()->whereIn('id', $removeIds)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
                foreach ($removeIds as $removeId) {
                    if (! in_array((int) $removeId, $validIds, true)) {
                        $validator->errors()->add('remove_attachment_ids', 'A selected attachment does not belong to this expense.');
                        break;
                    }
                }
            }

            $newCount = is_array($this->file('attachments')) ? count($this->file('attachments')) : 0;
            $remainingCount = (int) $expense->attachments_count - count($removeIds);
            if ($remainingCount + $newCount > 5) {
                $validator->errors()->add('attachments', 'An expense may contain at most 5 attachments.');
            }
        }];
    }
}
