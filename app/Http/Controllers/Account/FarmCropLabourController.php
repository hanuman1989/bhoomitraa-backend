<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\StoreFarmCropLabourRequest;
use App\Http\Requests\Account\UpdateFarmCropLabourRequest;
use App\Http\Resources\Account\FarmCropLabourResource;
use App\Models\FarmCropExpense;
use App\Models\FarmCropLabour;
use App\Models\LabourContact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class FarmCropLabourController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],
            'farm_crop_cycle_id' => [
                'sometimes',
                'integer',
                'min:1',
            ],
            'activity_id' => [
                'sometimes',
                'integer',
                'min:1',
            ],
            'labour_contact_id' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ]);
        $query = FarmCropLabour::query()->ownedBy((int) $request->user('user')->id)->with(['labourContact', 'expense.attachments']);
        foreach (['farm_crop_cycle_id', 'activity_id', 'labour_contact_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $query->orderByDesc('work_date')->orderByDesc('id');
        $records = $query->paginate($request->integer('per_page', 15))->appends($filters);

        return response()->json([
            'status' => true,
            'data' => FarmCropLabourResource::collection($records),
            'pagination' => [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
                'from' => $records->firstItem(),
                'to' => $records->lastItem(),
                'next_page_url' => $records->nextPageUrl(),
                'prev_page_url' => $records->previousPageUrl(),
            ],
            'message' => __('labour.labours_list'),
        ]);
    }

    public function show(Request $request, string $labour): JsonResponse
    {
        $record = FarmCropLabour::query()->ownedBy((int) $request->user('user')->id)->with(['labourContact', 'expense.attachments'])->findOrFail($labour);

        return response()->json(['status' => true, 'data' => new FarmCropLabourResource($record), 'pagination' => null, 'message' => __('labour.retrieved')], 200);
    }

    public function store(StoreFarmCropLabourRequest $request): JsonResponse
    {
        $record = DB::transaction(function () use ($request): FarmCropLabour {
            $data = $request->validated();
            if (! empty($data['farm_crop_expense_id'])) {
                $expense = FarmCropExpense::query()->ownedBy((int) $request->user('user')->id)->lockForUpdate()->find($data['farm_crop_expense_id']);
                if (! $expense || $expense->farm_crop_cycle_id != $data[
                    'farm_crop_cycle_id'
                ] || $expense->activity_id != ($data[
                    'activity_id'
                ] ?? null) || $expense->expense_category !== 'labour' || $expense->labour()->exists()) {
                    throw ValidationException::withMessages(['farm_crop_expense_id' => __('labour.invalid_expense')]);
                }
            } else {
                $expense = FarmCropExpense::query()->create([
                    'farm_crop_cycle_id' => $data[
                        'farm_crop_cycle_id'
                    ],
                    'activity_id' => $data[
                       'activity_id'
                    ] ?? null,
                    'expense_category' => 'labour',
                    'amount' => $data[
                       'amount'
                    ],
                    'expense_date' => $data[
                       'payment_date'
                    ],
                    'notes' => null,
                ]);
            }
            if ($data['work_date'] > $expense->expense_date->toDateString()) {
                throw ValidationException::withMessages(['work_date' => __('labour.invalid_work_date')]);
            }
            $contactId = $data['labour_contact_id'] ?? null;
            if ($contactId) {
                $contactId = LabourContact::query()->where('user_id', $request->user('user')->id)->lockForUpdate()->findOrFail($contactId)->id;
            }
            if (isset($data['labour_contact'])) {
                $contactId = LabourContact::query()->create(['user_id' => $request->user('user')->id] + $data['labour_contact'])->id;
            }

            return FarmCropLabour::query()->create([
                'farm_crop_cycle_id' => $data[
                    'farm_crop_cycle_id'
                ],
                'activity_id' => $data[
                   'activity_id'
                ] ?? null,
                'labour_contact_id' => $contactId,
                'farm_crop_expense_id' => $expense->id,
                'work_date' => $data[
                   'work_date'
                ],
                'notes' => $data[
                   'notes'
                ] ?? null,
            ]);
        });
        $record->load(['labourContact', 'expense.attachments']);

        return response()->json(['status' => true, 'data' => new FarmCropLabourResource($record), 'pagination' => null, 'message' => __('labour.created')], 201);
    }

    public function update(UpdateFarmCropLabourRequest $request, string $labour): JsonResponse
    {
        $record = DB::transaction(function () use ($request, $labour): FarmCropLabour {
            $record = FarmCropLabour::query()->ownedBy((int) $request->user('user')->id)->findOrFail($labour);
            $expense = FarmCropExpense::query()->lockForUpdate()->findOrFail($record->farm_crop_expense_id);
            $record = FarmCropLabour::query()->lockForUpdate()->findOrFail($record->id);
            $data = $request->validated();
            if ($request->filled('labour_contact_id')) {
                LabourContact::query()->where('user_id', $request->user('user')->id)->lockForUpdate()->findOrFail($data['labour_contact_id']);
            }
            if (($data['work_date'] ?? $record->work_date->toDateString()) > ($data['payment_date'] ?? $expense->expense_date->toDateString())) {
                throw ValidationException::withMessages(['work_date' => __('labour.invalid_work_date')]);
            }
            $record->update($request->safe()->only(['labour_contact_id', 'work_date', 'notes']));
            $payment = $request->safe()->only(['amount']);
            if (isset($data['payment_date'])) {
                $payment['expense_date'] = $data['payment_date'];
            }
            $expense->update($payment);

            return $record;
        });
        $record->load(['labourContact', 'expense.attachments']);

        return response()->json(['status' => true, 'data' => new FarmCropLabourResource($record), 'pagination' => null, 'message' => __('labour.updated')], 200);
    }

    public function destroy(Request $request, string $labour): JsonResponse
    {
        $userId = (int) $request->user('user')->id;
        $disk = Storage::disk(config('filesystems.expense_attachments_disk'));
        DB::transaction(function () use ($labour, $userId, $disk): void {
            $record = FarmCropLabour::query()->ownedBy($userId)->findOrFail($labour);
            $expense = FarmCropExpense::query()->ownedBy($userId)
                ->lockForUpdate()->findOrFail($record->farm_crop_expense_id);
            $record = FarmCropLabour::query()->ownedBy($userId)->lockForUpdate()->findOrFail($labour);
            if ((int) $record->farm_crop_expense_id !== (int) $expense->id
                || (int) $expense->farm_crop_cycle_id !== (int) $record->farm_crop_cycle_id
                || $expense->activity_id !== $record->activity_id) {
                throw ValidationException::withMessages(['farm_crop_expense_id' => __('labour.invalid_expense')]);
            }
            $paths = $expense->attachments()->pluck('image')->all();
            $record->delete();
            $expense->delete();
            DB::afterCommit(function () use ($paths, $userId, $disk): void {
                FarmCropExpense::cleanupAttachmentPaths($disk, $paths, $userId);
            });
        });

        return response()->json(['status' => true, 'data' => null, 'pagination' => null, 'message' => __('labour.labour_deleted')], 200);
    }
}
