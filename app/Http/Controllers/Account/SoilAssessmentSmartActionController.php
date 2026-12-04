<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\FinalizeSoilAssessmentRequest;
use App\Http\Requests\Account\SaveSoilAssessmentStepRequest;
use App\Http\Requests\Account\SoilAssessmentHistoryRequest;
use App\Http\Requests\Account\StoreSoilAssessmentPhotoRequest;
use App\Http\Requests\Account\UpdateSoilAssessmentProgressRequest;
use App\Http\Resources\Account\FarmCropActivityResource;
use App\Http\Resources\Account\SoilAssessmentDraftResource;
use App\Http\Resources\Account\SoilAssessmentResource;
use App\Http\Resources\Account\SoilAssessmentSmartActionResource;
use App\Http\Resources\SoilAssessmentTypeResource;
use App\Models\SoilAssessmentType;
use App\Services\SoilAssessment\SoilAssessmentContextResolver;
use App\Services\SoilAssessment\SoilAssessmentDraftService;
use App\Services\SoilAssessment\SoilAssessmentService;
use App\Services\SoilAssessment\SoilAssessmentTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Soil Assessment, opened from a Crop Timeline activity (`{activity}` routes) or from the Farm
 * Manager for a whole farm (`{farm}` routes); both route groups share these methods. Every lookup
 * follows farmer → farm → crop → activity → draft (404 for another farmer, 422 when the template
 * does not offer the action). Reads work for any status; writes on a completed or cancelled crop,
 * or an inactive farm, return 409.
 */
class SoilAssessmentSmartActionController extends Controller
{
    public function __construct(private SoilAssessmentContextResolver $contexts, private SoilAssessmentService $assessments,
        private SoilAssessmentDraftService $drafts) {}

    public function masterData(Request $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => SoilAssessmentTypeResource::collection(SoilAssessmentType::query()->published()->get()),
            'pagination' => null, 'message' => __('soil_assessment.messages.retrieved')]);
    }

    public function show(Request $request): JsonResponse
    {
        $context = $this->contexts->resolve($this->userId($request), $this->target($request));

        return $this->respond(new SoilAssessmentSmartActionResource($context), 'retrieved');
    }

    public function startDraft(Request $request): JsonResponse
    {
        [$context, $draft, $created] = $this->drafts->start($this->userId($request), $this->target($request));

        return $this->respond(new SoilAssessmentDraftResource($draft, $context), $created ? 'draft_started' : 'draft_resumed', $created ? 201 : 200);
    }

    public function saveStep(SaveSoilAssessmentStepRequest $request): JsonResponse
    {
        [$context, $record] = $this->drafts->saveStep($this->userId($request), $this->target($request), $this->draftId($request),
            (int) $request->route('step'), $request->validated());

        $data = (new SoilAssessmentDraftResource($record, $context))->resolve($request);
        $index = (int) $request->route('step') - 1;
        $data['steps'][$index]['reused_previous'] = $request->boolean('reused_previous');
        $data['steps'][$index]['condition_confirmed'] = $request->has('condition_confirmed') ? $request->boolean('condition_confirmed') : null;

        return response()->json(['status' => true, 'data' => $data, 'pagination' => null,
            'message' => __('soil_assessment.messages.step_saved')]);
    }

    public function saveProgress(UpdateSoilAssessmentProgressRequest $request): JsonResponse
    {
        [$context, $record] = $this->drafts->checkpoint($this->userId($request), $this->target($request), $this->draftId($request),
            $request->validated());

        $data = (new SoilAssessmentDraftResource($record, $context))->resolve($request);
        $data['current_step'] = $request->integer('current_step');
        $data['selection'] = $request->filled('selection') ? ['step' => $data['current_step'], 'answer' => $request->validated('selection')] : null;
        $data['step_label'] = __('soil_assessment.step_progress', ['step' => $data['current_step'], 'total' => 7]);

        return response()->json(['status' => true, 'data' => $data, 'pagination' => null,
            'message' => __('soil_assessment.messages.progress_saved')]);
    }

    public function storePhoto(StoreSoilAssessmentPhotoRequest $request): JsonResponse
    {
        [$context, $record] = $this->drafts->addPhoto($this->userId($request), $this->target($request), $this->draftId($request),
            $request->validated('expected_updated_at') ?? $request->validated('revision'), $request->file('photo'));

        return $this->respond(new SoilAssessmentDraftResource($record, $context), 'photo_added', 201);
    }

    public function draftPhoto(Request $request): StreamedResponse
    {
        $context = $this->contexts->resolve($this->userId($request), $this->target($request));

        $draft = $this->contexts->draft($context, $this->draftId($request));
        abort_unless($draft->isOpen(), 404);

        return $this->stream($draft->photoRefs(), (string) $request->route('photo'));
    }

    public function destroyPhoto(Request $request): JsonResponse
    {
        [$context, $record] = $this->drafts->removePhoto($this->userId($request), $this->target($request), $this->draftId($request),
            (string) $request->route('photo'));

        return $this->respond(new SoilAssessmentDraftResource($record, $context), 'photo_removed');
    }

    /**
     * From the Crop Timeline: the ActivityMutationData (activity, stats, current_stage_id, section)
     * plus the saved assessment. From the Farm Manager: the saved assessment only.
     */
    public function finalize(FinalizeSoilAssessmentRequest $request): JsonResponse
    {
        [$context, $assessment] = $this->assessments->finalize($this->userId($request), $this->target($request),
            $this->draftId($request), $request->validated('expected_updated_at') ?? $request->validated('revision'));
        $saved = (new SoilAssessmentResource($assessment, $context))->resolve($request);
        $data = $context->activity === null ? ['soil_assessment' => $saved]
            : [...(new FarmCropActivityResource($context->activity))->resolve($request), 'soil_assessment' => $saved];

        return response()->json(['status' => true, 'data' => $data, 'pagination' => null,
            'message' => __('soil_assessment.messages.finalized')]);
    }

    /** Returns the refreshed dialog payload (the saved summary or a new assessment). */
    public function discard(Request $request): JsonResponse
    {
        $context = $this->drafts->discard($this->userId($request), $this->target($request), $this->draftId($request));

        return $this->respond(new SoilAssessmentSmartActionResource($context), 'discarded');
    }

    public function history(SoilAssessmentHistoryRequest $request): JsonResponse
    {
        $context = $this->contexts->resolve($this->userId($request), $this->target($request));
        $question = $request->validated('question');
        $items = $this->assessments->history($context)->appends($request->only('question'));

        return response()->json(['status' => true,
            'data' => $items->getCollection()->map(fn ($assessment): array => (new SoilAssessmentResource($assessment, $context, $question))->resolve($request))->all(),
            'pagination' => ['current_page' => $items->currentPage(), 'last_page' => $items->lastPage(), 'per_page' => $items->perPage(),
                'total' => $items->total(), 'from' => $items->firstItem(), 'to' => $items->lastItem(),
                'next_page_url' => $items->nextPageUrl(), 'prev_page_url' => $items->previousPageUrl()],
            'message' => __('soil_assessment.messages.history_retrieved')]);
    }

    public function showAssessment(Request $request): JsonResponse
    {
        $context = $this->contexts->resolve($this->userId($request), $this->target($request));
        $assessment = $this->assessments->find($context, (string) $request->route('assessment'));

        return $this->respond(new SoilAssessmentResource($assessment, $context), 'assessment_retrieved');
    }

    public function assessmentPhoto(Request $request): StreamedResponse
    {
        $context = $this->contexts->resolve($this->userId($request), $this->target($request));
        $assessment = $this->assessments->find($context, (string) $request->route('assessment'));

        return $this->stream($assessment->photoRefs(), (string) $request->route('photo'));
    }

    /** The activity of a Crop Timeline route, or the farm of a Farm Manager route. */
    private function target(Request $request): SoilAssessmentTarget
    {
        $farm = $request->route('farm');

        return $farm !== null ? SoilAssessmentTarget::farm((string) $farm) : SoilAssessmentTarget::activity((string) $request->route('activity'));
    }

    private function draftId(Request $request): string
    {
        return (string) $request->route('draft');
    }

    /** @param  list<array<string, mixed>>  $refs */
    private function stream(array $refs, string $photoId): StreamedResponse
    {
        $ref = collect($refs)->firstWhere('id', $photoId);
        $disk = Storage::disk(config('soil_assessment.photos.disk'));
        abort_if($ref === null || ! $disk->exists($ref['storage_key']), 404);

        return $disk->response($ref['storage_key'], null, ['Content-Type' => $ref['mime_type'], 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store']);
    }

    private function respond(JsonResource $resource, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $resource->resolve(request()), 'pagination' => null,
            'message' => __("soil_assessment.messages.$message")], $status);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user('user')->id;
    }
}
