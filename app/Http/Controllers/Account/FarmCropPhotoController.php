<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\StoreFarmCropPhotoRequest;
use App\Http\Requests\Account\UpdateFarmCropPhotoRequest;
use App\Http\Resources\Account\FarmCropPhotoResource;
use App\Models\FarmCropActivity;
use App\Models\FarmCropCycle;
use App\Models\FarmCropPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class FarmCropPhotoController extends Controller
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
        ]);
        $query = FarmCropPhoto::query()->ownedBy((int) $request->user('user')->id);
        foreach (['farm_crop_cycle_id', 'activity_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $photos = $query->orderByDesc('photo_date')->orderByDesc('id')->paginate($request->integer('per_page', 15))->appends($filters);

        return response()->json([
            'status' => true, 'data' => FarmCropPhotoResource::collection($photos),
            'pagination' => [
                'current_page' => $photos->currentPage(),
                'last_page' => $photos->lastPage(),
                'per_page' => $photos->perPage(),
                'total' => $photos->total(),
                'from' => $photos->firstItem(),
                'to' => $photos->lastItem(),
                'next_page_url' => $photos->nextPageUrl(),
                'prev_page_url' => $photos->previousPageUrl(),
            ],
            'message' => __('photos.list'),
        ]);
    }

    public function store(StoreFarmCropPhotoRequest $request): JsonResponse
    {
        $userId = (int) $request->user('user')->id;
        $disk = Storage::disk(config('filesystems.expense_attachments_disk'));
        $paths = [];
        try {
            $photos = DB::transaction(function () use ($request, $disk, $userId, &$paths): array {
                $data = $request->validated();
                $cycle = FarmCropCycle::query()->ownedBy($userId)->lockForUpdate()->findOrFail($data['farm_crop_cycle_id']);
                abort_unless($cycle->status === 'active', 409, __('crop_timeline.errors.historical'));
                $activity = FarmCropActivity::query()->where('farm_crop_cycle_id', $cycle->id)->with('template')->lockForUpdate()->findOrFail($data['activity_id']);
                if (! $activity->template->allow_attachments) {
                    throw ValidationException::withMessages(['activity_id' => __('photos.disabled')]);
                }
                $photos = [];
                foreach ($data['photos'] as $item) {
                    $file = $item['image'];
                    $directory = 'users/'.$userId.'/farm-crop-photos/'.$cycle->id;
                    $filename = Str::uuid().'.'.$file->guessExtension();
                    $path = $directory.'/'.$filename;
                    $paths[] = $path;
                    if ($disk->putFileAs($directory, $file, $filename, ['visibility' => 'private']) === false) {
                        throw new RuntimeException('Unable to store crop photo.');
                    }
                    $photos[] = FarmCropPhoto::query()->create([
                        'farm_crop_cycle_id' => $cycle->id,
                        'activity_id' => $activity->id,
                        'image' => $path,
                        'photo_date' => $item['photo_date'],
                        'notes' => $item['notes'] ?? null,
                    ]);
                }

                return $photos;
            });
        } catch (Throwable $exception) {
            FarmCropPhoto::cleanupImages($disk, $paths, $userId);
            throw $exception;
        }

        return response()->json(['status' => true, 'data' => FarmCropPhotoResource::collection($photos), 'pagination' => null, 'message' => __('photos.created')], 201);
    }

    public function show(Request $request, string $photo): JsonResponse
    {
        $record = FarmCropPhoto::query()->ownedBy((int) $request->user('user')->id)->findOrFail($photo);

        return response()->json(['status' => true, 'data' => new FarmCropPhotoResource($record), 'pagination' => null, 'message' => __('photos.retrieved')]);
    }

    public function update(UpdateFarmCropPhotoRequest $request, string $photo): JsonResponse
    {
        $record = FarmCropPhoto::query()->ownedBy((int) $request->user('user')->id)->findOrFail($photo);
        $record->update($request->safe()->only(['photo_date', 'notes']));

        return response()->json(['status' => true, 'data' => new FarmCropPhotoResource($record), 'pagination' => null, 'message' => __('photos.updated')]);
    }

    public function destroy(Request $request, string $photo): JsonResponse
    {
        $userId = (int) $request->user('user')->id;
        $disk = Storage::disk(config('filesystems.expense_attachments_disk'));
        DB::transaction(function () use ($photo, $userId, $disk): void {
            $record = FarmCropPhoto::query()->ownedBy($userId)->lockForUpdate()->findOrFail($photo);
            $path = $record->image;
            $record->delete();
            DB::afterCommit(function () use ($disk, $path, $userId): void {
                FarmCropPhoto::cleanupImages($disk, [$path], $userId);
            });
        });

        return response()->json(['status' => true, 'data' => null, 'pagination' => null, 'message' => __('photos.deleted')]);
    }

    public function image(Request $request, string $photo): StreamedResponse
    {
        $record = FarmCropPhoto::query()->ownedBy((int) $request->user('user')->id)->findOrFail($photo);
        $disk = Storage::disk(config('filesystems.expense_attachments_disk'));
        abort_unless($disk->exists($record->image), 404, __('photos.file_missing'));
        $mime = match (strtolower(pathinfo($record->image, PATHINFO_EXTENSION))) {
            'jpg','jpeg' => 'image/jpeg','png' => 'image/png','webp' => 'image/webp',default => null
        };
        abort_if($mime === null, 404);

        return $disk->response($record->image, basename($record->image), [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
