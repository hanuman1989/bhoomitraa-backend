<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\StoreFarmCropExpenseRequest;
use App\Http\Requests\Account\UpdateFarmCropExpenseRequest;
use App\Http\Resources\Account\FarmCropExpenseResource;
use App\Models\FarmCropExpense;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class FarmCropExpenseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $expenses = FarmCropExpense::query()
            ->ownedBy((int) $request->user('user')->id)
            ->with('attachments')
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))
            ->appends($filters);

        return response()->json([
            'status' => true,
            'data' => FarmCropExpenseResource::collection($expenses),
            'pagination' => [
                'current_page' => $expenses->currentPage(),
                'last_page' => $expenses->lastPage(),
                'per_page' => $expenses->perPage(),
                'total' => $expenses->total(),
                'from' => $expenses->firstItem(),
                'to' => $expenses->lastItem(),
                'next_page_url' => $expenses->nextPageUrl(),
                'prev_page_url' => $expenses->previousPageUrl(),
            ],
            'message' => 'Farm crop expenses retrieved successfully.',
        ]);
    }

    public function expenseCategories(Request $request): JsonResponse
    {
        $locale = App::getLocale();
        $categories = collect(config('expense_categories'))
            ->map(fn (array $category, string $key): array => [
                'key' => $key,
                'label' => $category['label'][$locale] ?? $category['label']['en'],
                'translations' => $category['label'],
                'icon' => $category['icon'],
                'color' => $category['color'],
                'sort_order' => $category['sort_order'],
            ])
            ->sortBy('sort_order')
            ->values()
            ->all();

        return response()->json([
            'status' => true,
            'data' => $categories,
            'pagination' => null,
            'message' => 'Expense categories retrieved successfully.',
        ]);
    }

    public function store(StoreFarmCropExpenseRequest $request): JsonResponse
    {
        $disk = Storage::disk(config('filesystems.expense_attachments_disk'));
        $paths = [];
        $expense = null;

        try {
            $expense = DB::transaction(function () use ($request, $disk, &$paths): FarmCropExpense {
                $validated = $request->safe()->only([
                    'farm_crop_cycle_id',
                    'activity_id',
                    'expense_category',
                    'amount',
                    'expense_date',
                    'notes',
                ]);
                $expense = FarmCropExpense::query()->create($validated);
                $expense = FarmCropExpense::query()->lockForUpdate()->findOrFail($expense->id);

                foreach ((array) $request->file('attachments', []) as $sortOrder => $file) {
                    $extension = $file->guessExtension() ?: $file->getClientOriginalExtension();
                    $filename = Str::uuid().'.'.$extension;
                    $directory = 'users/'.$request->user('user')->id.'/expenses/'.$expense->id;
                    $path = $directory.'/'.$filename;
                    $paths[] = $path;
                    if ($disk->putFileAs($directory, $file, $filename, ['visibility' => 'private']) === false) {
                        throw new RuntimeException('Unable to store expense attachment.');
                    }
                    $expense->attachments()->create([
                        'image' => $path,
                        'sort_order' => (int) $sortOrder,
                    ]);
                }

                return $expense->load('attachments');
            });
        } catch (Throwable $exception) {
            FarmCropExpense::cleanupAttachmentPaths($disk, $paths, $request->user('user')->id);
            throw $exception;
        }

        return response()->json([
            'status' => true,
            'data' => new FarmCropExpenseResource($expense),
            'pagination' => null,
            'message' => 'Farm crop expense created successfully.',
        ], 201);
    }

    public function show(Request $request, string $expense): JsonResponse
    {
        $expenseRecord = FarmCropExpense::query()
            ->ownedBy((int) $request->user('user')->id)
            ->with('attachments')
            ->findOrFail($expense);

        return response()->json([
            'status' => true,
            'data' => new FarmCropExpenseResource($expenseRecord),
            'pagination' => null,
            'message' => 'Farm crop expense retrieved successfully.',
        ]);
    }

    public function update(UpdateFarmCropExpenseRequest $request, string $expense): JsonResponse
    {
        $disk = Storage::disk(config('filesystems.expense_attachments_disk'));
        $newPaths = [];
        $removedPaths = [];

        try {
            $expenseRecord = DB::transaction(function () use ($request, $expense, $disk, &$newPaths, &$removedPaths): FarmCropExpense {
                $expenseRecord = FarmCropExpense::query()
                    ->ownedBy((int) $request->user('user')->id)
                    ->with('attachments')
                    ->lockForUpdate()
                    ->findOrFail($expense);

                $validated = $request->safe()->only([
                    'expense_category',
                    'amount',
                    'expense_date',
                    'notes',
                ]);
                $labour = $expenseRecord->labour()->first();
                if ($labour && (($validated['expense_category'] ?? 'labour') !== 'labour' || ($validated['expense_date'] ?? $expenseRecord->expense_date->toDateString()) < $labour->work_date->toDateString())) {
                    throw ValidationException::withMessages(['expense_date' => __('labour.payment_inconsistent')]);
                }
                if ($validated !== []) {
                    $expenseRecord->forceFill($validated)->save();
                }

                $removeIds = array_values(array_unique(array_merge(
                    (array) $request->input('remove_attachment_ids', []),
                    (array) $request->input('removed_attachment_ids', []),
                )));
                if ($removeIds !== []) {
                    $removed = $expenseRecord->attachments()->whereIn('id', $removeIds)->get();
                    foreach ($removed as $attachment) {
                        $removedPaths[] = $attachment->image;
                        $attachment->delete();
                    }
                }

                $remaining = $expenseRecord->attachments()->orderBy('sort_order')->orderBy('id')->get();
                foreach ($remaining->values() as $sortOrder => $attachment) {
                    if ((int) $attachment->sort_order !== $sortOrder) {
                        $attachment->update(['sort_order' => $sortOrder]);
                    }
                }

                foreach ((array) $request->file('attachments', []) as $file) {
                    $sortOrder = $expenseRecord->attachments()->count();
                    $extension = $file->guessExtension() ?: $file->getClientOriginalExtension();
                    $filename = Str::uuid().'.'.$extension;
                    $directory = 'users/'.$request->user('user')->id.'/expenses/'.$expenseRecord->id;
                    $path = $directory.'/'.$filename;
                    $newPaths[] = $path;
                    if ($disk->putFileAs($directory, $file, $filename, ['visibility' => 'private']) === false) {
                        throw new RuntimeException('Unable to store expense attachment.');
                    }
                    $expenseRecord->attachments()->create([
                        'image' => $path,
                        'sort_order' => $sortOrder,
                    ]);
                }

                return $expenseRecord->load('attachments');
            });
        } catch (Throwable $exception) {
            FarmCropExpense::cleanupAttachmentPaths($disk, $newPaths, $request->user('user')->id);
            throw $exception;
        }

        FarmCropExpense::cleanupAttachmentPaths($disk, $removedPaths, $request->user('user')->id);

        return response()->json([
            'status' => true,
            'data' => new FarmCropExpenseResource($expenseRecord),
            'pagination' => null,
            'message' => 'Farm crop expense updated successfully.',
        ]);
    }

    public function destroy(Request $request, string $expense): JsonResponse
    {
        $disk = Storage::disk(config('filesystems.expense_attachments_disk'));
        $paths = [];

        $expenseRecord = FarmCropExpense::query()
            ->ownedBy((int) $request->user('user')->id)
            ->with('attachments')
            ->findOrFail($expense);

        DB::transaction(function () use ($expenseRecord, &$paths): void {
            $expenseRecord = FarmCropExpense::query()->lockForUpdate()->findOrFail($expenseRecord->id);
            if ($expenseRecord->labour()->exists()) {
                throw ValidationException::withMessages(['expense' => __('labour.expense_in_use')]);
            }
            foreach ($expenseRecord->attachments as $attachment) {
                $paths[] = $attachment->image;
            }
            $expenseRecord->delete();
        });

        FarmCropExpense::cleanupAttachmentPaths($disk, $paths, $request->user('user')->id);

        return response()->json([
            'status' => true,
            'data' => null,
            'pagination' => null,
            'message' => 'Farm crop expense deleted successfully.',
        ]);
    }

    public function attachment(Request $request, string $expense, string $attachment): StreamedResponse
    {
        $expenseRecord = FarmCropExpense::query()
            ->ownedBy((int) $request->user('user')->id)
            ->findOrFail($expense);
        $record = $expenseRecord->attachments()->findOrFail($attachment);
        $disk = Storage::disk(config('filesystems.expense_attachments_disk'));
        abort_unless($disk->exists($record->image), 404);

        $extension = strtolower(pathinfo($record->image, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };

        return $disk->response($record->image, basename($record->image), [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
