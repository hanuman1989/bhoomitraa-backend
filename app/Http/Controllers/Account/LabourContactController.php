<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\StoreLabourContactRequest;
use App\Http\Requests\Account\UpdateLabourContactRequest;
use App\Http\Resources\Account\LabourContactResource;
use App\Models\LabourContact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LabourContactController extends Controller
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
            'keyword' => [
                'sometimes',
                'nullable',
                'string',
                'max:150',
            ],
        ]);
        $query = LabourContact::query()->where('user_id', (int) $request->user('user')->id);
        if ($request->filled('keyword')) {
            $keyword = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['keyword']).'%';
            $query->where(function (Builder $query) use ($keyword): void {
                $query->whereRaw("name LIKE ? ESCAPE '!'", [$keyword])->orWhereRaw("mobile_number LIKE ? ESCAPE '!'", [$keyword]);
            });
        }
        $query->orderBy('name')->orderBy('id');
        $records = $query->paginate($request->integer('per_page', 15))->appends($filters);

        return response()->json([
            'status' => true,
            'data' => LabourContactResource::collection($records),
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
            'message' => __('labour.contacts_list'),
        ]);
    }

    public function show(Request $request, string $contact): JsonResponse
    {
        $record = LabourContact::query()->where('user_id', (int) $request->user('user')->id)->findOrFail($contact);

        return response()->json(['status' => true, 'data' => new LabourContactResource($record), 'pagination' => null, 'message' => __('labour.retrieved')], 200);
    }

    public function store(StoreLabourContactRequest $request): JsonResponse
    {
        $record = LabourContact::query()->create(['user_id' => $request->user('user')->id] + $request->safe()->only(['name', 'mobile_number']));

        return response()->json(['status' => true, 'data' => new LabourContactResource($record), 'pagination' => null, 'message' => __('labour.created')], 201);
    }

    public function update(UpdateLabourContactRequest $request, string $contact): JsonResponse
    {
        $record = LabourContact::query()->where('user_id', (int) $request->user('user')->id)->findOrFail($contact);
        $record->update($request->safe()->only(['name', 'mobile_number']));

        return response()->json(['status' => true, 'data' => new LabourContactResource($record), 'pagination' => null, 'message' => __('labour.updated')], 200);
    }

    public function destroy(Request $request, string $contact): JsonResponse
    {
        DB::transaction(function () use ($request, $contact): void {
            $record = LabourContact::query()->where('user_id', (int) $request->user('user')->id)->lockForUpdate()->findOrFail($contact);
            if ($record->labours()->exists()) {
                throw ValidationException::withMessages(['contact' => __('labour.contact_in_use')]);
            }
            $record->delete();
        });

        return response()->json(['status' => true, 'data' => null, 'pagination' => null, 'message' => __('labour.deleted')], 200);
    }
}
