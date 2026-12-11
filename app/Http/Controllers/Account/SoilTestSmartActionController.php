<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\ConfirmSoilTestExtractionRequest;
use App\Http\Requests\Account\SoilTestHistoryRequest;
use App\Http\Requests\Account\StoreSoilTestFilesRequest;
use App\Http\Requests\Account\StoreSoilTestRequest;
use App\Http\Requests\Account\UpdateSoilTestResultsRequest;
use App\Http\Resources\Account\FarmCropActivityResource;
use App\Http\Resources\Account\SoilTestDetailResource;
use App\Http\Resources\Account\SoilTestExtractionResource;
use App\Http\Resources\Account\SoilTestResource;
use App\Http\Resources\Account\SoilTestSmartActionResource;
use App\Models\FarmCropActivity;
use App\Models\SoilTest;
use App\Services\SoilAssessment\SoilAssessmentContext;
use App\Services\SoilTest\Extraction\SoilTestExtractionService;
use App\Services\SoilTest\SoilTestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Soil Test for a Crop Timeline activity: the farm's lab reports, shown and added from the crop.
 * Lookups are owner-scoped (404 for another farmer) and need the action on the activity's template
 * (422). Reads work for any crop status; writes need an active crop (409). See SoilTestService.
 */
class SoilTestSmartActionController extends Controller
{
    public function __construct(private SoilTestService $soilTests, private SoilTestExtractionService $extractions) {}

    public function show(Request $request, string $activity): JsonResponse
    {
        [$record, $context] = $this->soilTests->context($this->userId($request), $activity);

        return response()->json(['status' => true, 'data' => $this->payload($request, $record, $context), 'pagination' => null,
            'message' => __('soil_test.messages.retrieved')]);
    }

    public function store(StoreSoilTestRequest $request, string $activity): JsonResponse
    {
        [$record, $context, $test] = $this->soilTests->create($this->userId($request), $activity, $request->validated(),
            $request->file('files', []), $request->validated('idempotency_key'));
        $test = $this->extractions->startAfterUpload($this->userId($request), $activity, (string) $test->id);

        return $this->saved($request, $record, $context, $test, 'soil_test.messages.created', 201);
    }

    public function history(SoilTestHistoryRequest $request, string $activity): JsonResponse
    {
        [, $context] = $this->soilTests->context($this->userId($request), $activity);
        $displayedId = $this->soilTests->displayed($context)?->id;
        $page = $this->soilTests->history($context, $request->validated('filter', 'all'))->appends($request->only('filter'));

        return response()->json(['status' => true,
            'data' => $page->getCollection()->map(fn (SoilTest $test): array => (new SoilTestResource($test, $context, $displayedId))->resolve($request))->all(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
                'next_page_url' => $page->nextPageUrl(), 'prev_page_url' => $page->previousPageUrl()],
            'message' => __('soil_test.messages.history_retrieved')]);
    }

    public function showReport(Request $request, string $activity, string $soilTest): JsonResponse
    {
        [, $context] = $this->soilTests->context($this->userId($request), $activity);
        $test = $this->soilTests->find($context, $soilTest);
        $displayedId = $this->soilTests->displayed($context)?->id;

        return response()->json(['status' => true, 'data' => (new SoilTestDetailResource($test, $context, $displayedId))->resolve($request),
            'pagination' => null, 'message' => __('soil_test.messages.report_retrieved')]);
    }

    public function updateResults(UpdateSoilTestResultsRequest $request, string $activity, string $soilTest): JsonResponse
    {
        [$record, $context, $test] = $this->soilTests->updateResults($this->userId($request), $activity, $soilTest, $request->validated());

        return $this->saved($request, $record, $context, $test, 'soil_test.messages.results_saved');
    }

    public function storeFiles(StoreSoilTestFilesRequest $request, string $activity, string $soilTest): JsonResponse
    {
        [$record, $context, $test] = $this->soilTests->addFiles($this->userId($request), $activity, $soilTest, $request->validated(),
            $request->file('files', []), $request->validated('idempotency_key'));
        $test = $this->extractions->startAfterUpload($this->userId($request), $activity, (string) $test->id);

        return $this->saved($request, $record, $context, $test, 'soil_test.messages.files_added');
    }

    public function extractionStatus(Request $request, string $activity, string $soilTest): JsonResponse
    {
        [$record, $context] = $this->soilTests->context($this->userId($request), $activity);
        $test = $this->soilTests->find($context, $soilTest);

        return response()->json(['status' => true, 'data' => (new SoilTestExtractionResource($test, $context->canWrite()))->resolve($request),
            'pagination' => null, 'message' => __('soil_test_extraction.messages.status_retrieved')]);
    }

    public function requestExtraction(Request $request, string $activity, string $soilTest): JsonResponse
    {
        $test = $this->extractions->request($this->userId($request), $activity, $soilTest);

        return response()->json(['status' => true, 'data' => (new SoilTestExtractionResource($test, true))->resolve($request),
            'pagination' => null, 'message' => __('soil_test_extraction.messages.started')], 202);
    }

    public function confirmExtraction(ConfirmSoilTestExtractionRequest $request, string $activity, string $soilTest): JsonResponse
    {
        [$record, $context, $test] = $this->extractions->confirm(
            $this->userId($request),
            $activity,
            $soilTest,
            $request->validated(),
        );

        return response()->json(['status' => true, 'data' => [
            'extraction' => (new SoilTestExtractionResource($test, $context->canWrite()))->resolve($request),
            'report' => (new SoilTestDetailResource($test, $context, $this->soilTests->displayed($context)?->id))->resolve($request),
            'activity_id' => (string) $record->id,
        ], 'pagination' => null, 'message' => __('soil_test_extraction.messages.confirmed')]);
    }

    /** Streams one report file to its owner: inline, with its stored type, never cached or sniffed. */
    public function showFile(Request $request, string $activity, string $soilTest, string $file): StreamedResponse
    {
        [, $context] = $this->soilTests->context($this->userId($request), $activity);
        $ref = $this->soilTests->file($context, $soilTest, $file);
        $disk = Storage::disk(config('soil_test.files.disk'));
        abort_unless($disk->exists($ref['storage_key']), 404);

        return $disk->response($ref['storage_key'], $ref['name'], ['Content-Type' => $ref['mime_type'] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, FarmCropActivity $record, SoilAssessmentContext $context): array
    {
        $hasReports = $this->soilTests->reports($context)->exists();

        return (new SoilTestSmartActionResource($record, $context, $this->soilTests->displayed($context), $hasReports))->resolve($request);
    }

    /**
     * A successful write: the activity change for the timeline (status, usage, tools remaining), the
     * refreshed dialog payload as `soil_test`, and the saved report in full as `report`. `$message`
     * is the translation key of the message.
     */
    private function saved(Request $request, FarmCropActivity $record, SoilAssessmentContext $context, SoilTest $test, string $message, int $status = 200): JsonResponse
    {
        $payload = $this->payload($request, $record, $context);

        return response()->json(['status' => true, 'data' => [
            ...(new FarmCropActivityResource($record))->resolve($request),
            'soil_test' => $payload,
            'report' => (new SoilTestDetailResource($test, $context, $payload['displayed_report']['id'] ?? null))->resolve($request),
        ], 'pagination' => null, 'message' => __($message)], $status);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user('user')->id;
    }
}
