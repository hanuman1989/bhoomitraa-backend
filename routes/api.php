<?php

use App\Http\Controllers\Account\AuthController as AccountAuthController;
use App\Http\Controllers\Account\FarmController as AccountFarmController;
use App\Http\Controllers\Account\FarmCropActivityController;
use App\Http\Controllers\Account\FarmCropController;
use App\Http\Controllers\Account\FarmCropExpenseController;
use App\Http\Controllers\Account\FarmCropLabourController;
use App\Http\Controllers\Account\FarmCropPhotoController;
use App\Http\Controllers\Account\FarmCropSmartActionController;
use App\Http\Controllers\Account\FarmCropTimelineController;
use App\Http\Controllers\Account\FertilizerPriceController;
use App\Http\Controllers\Account\FieldLayoutSmartActionController;
use App\Http\Controllers\Account\IrrigationAssetController;
use App\Http\Controllers\Account\LabourContactController;
use App\Http\Controllers\Account\SoilAssessmentSmartActionController;
use App\Http\Controllers\Account\SoilHealthReportController;
use App\Http\Controllers\Account\SoilTestSmartActionController;
use App\Http\Controllers\Account\SowingMethodSmartActionController;
use App\Http\Controllers\Account\UserController as AccountUserController;
use App\Http\Controllers\Admin\ActivityCategoryController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\CropActivityTemplateController;
use App\Http\Controllers\Admin\CropActivityTemplateTimelineBuilderController;
use App\Http\Controllers\Admin\CropCategoryController;
use App\Http\Controllers\Admin\CropController;
use App\Http\Controllers\Admin\CropFieldLayoutController;
use App\Http\Controllers\Admin\CropStageController;
use App\Http\Controllers\Admin\CropStageTimelineBuilderController;
use App\Http\Controllers\Admin\CropStageTimelineController;
use App\Http\Controllers\Admin\CropVarietyController;
use App\Http\Controllers\Admin\CropYieldBenchmarkController;
use App\Http\Controllers\Admin\FarmerSmartTimelinePreviewController;
use App\Http\Controllers\Admin\FertilizerController;
use App\Http\Controllers\Admin\FertilizerRecommendationController;
use App\Http\Controllers\Admin\KnowledgeSourceAttachmentController;
use App\Http\Controllers\Admin\KnowledgeSourceController;
use App\Http\Controllers\Admin\KnowledgeSourceReviewController;
use App\Http\Controllers\Admin\NutrientController;
use App\Http\Controllers\Admin\RegionController;
use App\Http\Controllers\Admin\SeasonController;
use App\Http\Controllers\Admin\SeedController;
use App\Http\Controllers\Admin\SoilAssessmentTypeController;
use App\Http\Controllers\Admin\SoilProblemController;
use App\Http\Controllers\Admin\SoilProblemRuleController;
use App\Http\Controllers\Admin\SoilProblemRulePublicationController;
use App\Http\Controllers\Admin\SoilTestStandardController;
use App\Http\Controllers\Admin\SoilTreatmentController;
use App\Http\Controllers\Admin\SowingMethodController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->group(function (): void {
    Route::post('login', [AdminAuthController::class, 'login'])->middleware('throttle:login')->name('login');

    Route::middleware(['auth:admin', 'abilities:admin', 'admin.active'])->group(function (): void {
        Route::get('me', [AdminAuthController::class, 'me'])->name('me');
        Route::post('logout', [AdminAuthController::class, 'logout'])->name('logout');
        Route::get('nutrients/options', [NutrientController::class, 'options'])->name('nutrients.options');
        Route::patch('admin-users/{admin_user}/password', [AdminUserController::class, 'updatePassword'])
            ->middleware('can:manage-admin-users')->name('admin-users.update-password');
        Route::apiResource('admin-users', AdminUserController::class)->parameters(['admin-users' => 'admin_user'])->middleware('can:manage-admin-users');
        Route::apiResource('categories', CategoryController::class)->middleware('can:manage-categories');
        Route::middleware('can:manage-soil-assessment-types')->group(function (): void {
            Route::apiResource('soil-assessment-types', SoilAssessmentTypeController::class)
                ->parameters(['soil-assessment-types' => 'soilAssessmentType']);
            Route::post('soil-assessment-types/{soilAssessmentType}/image', [SoilAssessmentTypeController::class, 'saveImage'])
                ->name('soil-assessment-types.image');
        });
        Route::apiResource('regions', RegionController::class)->middleware('can:manage-regions');

        Route::middleware('can:manage-soil-problems')->group(function (): void {
            Route::get('soil-problems/options', [SoilProblemController::class, 'options'])->name('soil-problems.options');
            Route::apiResource('soil-problems', SoilProblemController::class)->parameters(['soil-problems' => 'soilProblem']);
            Route::patch('soil-problems/{soilProblem}/status', [SoilProblemController::class, 'updateStatus'])->name('soil-problems.status');
            Route::patch('soil-problems/{soilProblem}/verification-status', [SoilProblemController::class, 'updateVerification'])
                ->middleware('can:verify-soil-problems')->name('soil-problems.verification-status');
            Route::post('soil-problems/{soilProblem}/image', [SoilProblemController::class, 'saveImage'])->name('soil-problems.image.store');
            Route::delete('soil-problems/{soilProblem}/image', [SoilProblemController::class, 'removeImage'])->name('soil-problems.image.destroy');
        });

        Route::middleware('can:manage-soil-problem-rules')->group(function (): void {
            Route::get('soil-problem-rules/builder-options', [SoilProblemRuleController::class, 'builderOptions'])->name('soil-problem-rules.builder-options');
            Route::get('soil-problem-rules/coverage', [SoilProblemRuleController::class, 'coverage'])->name('soil-problem-rules.coverage');
            Route::post('soil-problem-rules/bulk', [SoilProblemRulePublicationController::class, 'bulk'])
                ->middleware('can:verify-soil-problem-rules')->name('soil-problem-rules.bulk');
            Route::apiResource('soil-problem-rules', SoilProblemRuleController::class)->parameters(['soil-problem-rules' => 'soilProblemRule']);
            Route::post('soil-problem-rules/{soilProblemRule}/verification', [SoilProblemRulePublicationController::class, 'verification'])
                ->middleware('can:verify-soil-problem-rules')->name('soil-problem-rules.verification');
            Route::post('soil-problem-rules/{soilProblemRule}/activation', [SoilProblemRulePublicationController::class, 'activation'])
                ->middleware('can:verify-soil-problem-rules')->name('soil-problem-rules.activation');
        });

        Route::middleware('can:manage-soil-treatments')->group(function (): void {
            Route::get('soil-treatments/statistics', [SoilTreatmentController::class, 'statistics'])->name('soil-treatments.statistics');
            Route::get('soil-treatments/configuration', [SoilTreatmentController::class, 'configuration'])->name('soil-treatments.configuration');
            Route::get('soil-treatments/fertilizer-options', [SoilTreatmentController::class, 'fertilizerOptions'])->name('soil-treatments.fertilizer-options');
            Route::post('soil-treatments/step-1', [SoilTreatmentController::class, 'storeBasicDetails'])->name('soil-treatments.step-one.store');
            Route::apiResource('soil-treatments', SoilTreatmentController::class)->only(['index', 'show', 'destroy'])->parameters(['soil-treatments' => 'soilTreatment']);
            Route::match(['PUT', 'PATCH'], 'soil-treatments/{soilTreatment}/step-1', [SoilTreatmentController::class, 'updateBasicDetails'])->name('soil-treatments.step-one.update');
            Route::match(['PUT', 'PATCH'], 'soil-treatments/{soilTreatment}/step-2', [SoilTreatmentController::class, 'updateImages'])->name('soil-treatments.step-two');
            Route::match(['PUT', 'PATCH'], 'soil-treatments/{soilTreatment}/step-3', [SoilTreatmentController::class, 'updateTranslations'])->name('soil-treatments.step-three');
            Route::match(['PUT', 'PATCH'], 'soil-treatments/{soilTreatment}/step-4', [SoilTreatmentController::class, 'updateRelations'])->name('soil-treatments.step-four');
            Route::get('soil-treatments/{soilTreatment}/review', [SoilTreatmentController::class, 'show'])->name('soil-treatments.review');
            Route::post('soil-treatments/{soilTreatment}/finalize', [SoilTreatmentController::class, 'complete'])->name('soil-treatments.finalize');
            Route::patch('soil-treatments/{soilTreatment}/status', [SoilTreatmentController::class, 'updateStatus'])->name('soil-treatments.status');
            Route::patch('soil-treatments/{soilTreatment}/verification-status', [SoilTreatmentController::class, 'updateVerificationStatus'])
                ->middleware('can:verify-soil-treatments')->name('soil-treatments.verification-status');
        });

        Route::middleware('can:manage-crop-field-layouts')->group(function (): void {
            Route::get('crop-field-layouts/options', [CropFieldLayoutController::class, 'options'])->name('crop-field-layouts.options');
            Route::post('crop-field-layouts/preview', [CropFieldLayoutController::class, 'preview'])->middleware('throttle:120,1')->name('crop-field-layouts.preview');
            Route::post('crop-field-layouts/step-1', [CropFieldLayoutController::class, 'storeBasicDetails'])->name('crop-field-layouts.step-one.store');
            Route::apiResource('crop-field-layouts', CropFieldLayoutController::class)->only(['index', 'show', 'destroy'])->parameters(['crop-field-layouts' => 'cropFieldLayout']);
            Route::match(['PUT', 'PATCH'], 'crop-field-layouts/{cropFieldLayout}/step-1', [CropFieldLayoutController::class, 'updateBasicDetails'])->name('crop-field-layouts.step-one.update');
            Route::match(['PUT', 'PATCH'], 'crop-field-layouts/{cropFieldLayout}/step-2', [CropFieldLayoutController::class, 'updateLayoutConfiguration'])->name('crop-field-layouts.step-two');
            Route::match(['PUT', 'PATCH'], 'crop-field-layouts/{cropFieldLayout}/step-3', [CropFieldLayoutController::class, 'updateTranslations'])->name('crop-field-layouts.step-three');
            Route::get('crop-field-layouts/{cropFieldLayout}/review', [CropFieldLayoutController::class, 'review'])->name('crop-field-layouts.review');
            Route::post('crop-field-layouts/{cropFieldLayout}/finalize', [CropFieldLayoutController::class, 'finalize'])->name('crop-field-layouts.finalize');
        });

        Route::middleware('can:manage-sowing-methods')->group(function (): void {
            Route::get('sowing-methods/options', [SowingMethodController::class, 'options'])->name('sowing-methods.options');
            Route::apiResource('sowing-methods', SowingMethodController::class)->parameters(['sowing-methods' => 'sowingMethod']);
            Route::match(['PUT', 'PATCH'], 'sowing-methods/{sowingMethod}/step-2', [SowingMethodController::class, 'saveStepTwo'])->name('sowing-methods.step-two');
            Route::match(['POST', 'PUT', 'PATCH'], 'sowing-methods/{sowingMethod}/step-3', [SowingMethodController::class, 'saveStepThree'])->name('sowing-methods.step-three');
            Route::post('sowing-methods/{sowingMethod}/finalize', [SowingMethodController::class, 'finalize'])->name('sowing-methods.finalize');
            Route::patch('sowing-methods/{sowingMethod}/status', [SowingMethodController::class, 'updateStatus'])->name('sowing-methods.status');
        });

        Route::middleware('can:manage-fertilizers')->name('fertilizers.')->prefix('fertilizers')->group(function (): void {
            Route::get('/', [FertilizerController::class, 'index'])->name('index');
            Route::post('step-1', [FertilizerController::class, 'storeStepOne'])->name('step-one.store');
            Route::get('{fertilizer}', [FertilizerController::class, 'show'])->name('show');
            Route::match(['PUT', 'PATCH'], '{fertilizer}/step-1', [FertilizerController::class, 'updateStepOne'])->name('step-one.update');
            Route::match(['PUT', 'PATCH'], '{fertilizer}/step-2', [FertilizerController::class, 'saveStepTwo'])->name('step-two');
            Route::match(['PUT', 'PATCH'], '{fertilizer}/step-3', [FertilizerController::class, 'saveStepThree'])->name('step-three');
            Route::match(['POST', 'PUT', 'PATCH'], '{fertilizer}/step-4', [FertilizerController::class, 'saveStepFour'])->name('step-four');
            Route::get('{fertilizer}/review', [FertilizerController::class, 'review'])->name('review');
            Route::post('{fertilizer}/finalize', [FertilizerController::class, 'finalize'])->name('finalize');
            Route::patch('{fertilizer}/status', [FertilizerController::class, 'updateStatus'])->name('status');
            Route::delete('{fertilizer}', [FertilizerController::class, 'destroy'])->name('destroy');
        });

        Route::middleware('can:manage-seeds')->group(function (): void {
            Route::get('seeds/options', [SeedController::class, 'options'])->name('seeds.options');
            Route::apiResource('seeds', SeedController::class);
            Route::match(['POST', 'PUT', 'PATCH'], 'seeds/{seed}/images', [SeedController::class, 'saveImages'])->name('seeds.images.update');
            Route::patch('seeds/{seed}/status', [SeedController::class, 'updateStatus'])->name('seeds.status');
        });

        Route::middleware('can:manage-activity-categories')->group(function (): void {
            Route::apiResource('activity-categories', ActivityCategoryController::class)
                ->parameters(['activity-categories' => 'activityCategory']);
            Route::patch('activity-categories/{activityCategory}/status', [ActivityCategoryController::class, 'updateStatus'])
                ->name('activity-categories.status');
        });

        Route::middleware('can:manage-seasons')->group(function (): void {
            Route::apiResource('seasons', SeasonController::class);
            Route::patch('seasons/{season}/status', [SeasonController::class, 'updateStatus'])->name('seasons.status');
        });

        Route::middleware('can:manage-crops')->group(function (): void {
            Route::get('fertilizer-recommendations/statistics', [FertilizerRecommendationController::class, 'statistics'])->name('fertilizer-recommendations.statistics');
            Route::get('fertilizer-recommendations/configuration', [FertilizerRecommendationController::class, 'configuration'])->name('fertilizer-recommendations.configuration');
            Route::get('fertilizer-recommendations/options', [FertilizerRecommendationController::class, 'options'])->name('fertilizer-recommendations.options');
            Route::patch('fertilizer-recommendations/{fertilizerRecommendation}/verification-status', [FertilizerRecommendationController::class, 'updateVerificationStatus'])->name('fertilizer-recommendations.verification-status');
            Route::post('fertilizer-recommendations/{fertilizerRecommendation}/duplicate', [FertilizerRecommendationController::class, 'duplicate'])->name('fertilizer-recommendations.duplicate');
            Route::apiResource('fertilizer-recommendations', FertilizerRecommendationController::class)->parameters(['fertilizer-recommendations' => 'fertilizerRecommendation']);
            Route::patch('fertilizer-recommendations/{fertilizerRecommendation}/status', [FertilizerRecommendationController::class, 'updateStatus'])->name('fertilizer-recommendations.status');
            Route::get('soil-test-standards/options', [SoilTestStandardController::class, 'options'])->name('soil-test-standards.options');
            Route::apiResource('soil-test-standards', SoilTestStandardController::class)->parameters(['soil-test-standards' => 'soilTestStandard']);
            Route::post('soil-test-standards/{soilTestStandard}/verify', [SoilTestStandardController::class, 'verify'])->name('soil-test-standards.verify');
            Route::post('soil-test-standards/{soilTestStandard}/unverify', [SoilTestStandardController::class, 'unverify'])->name('soil-test-standards.unverify');
            Route::post('soil-test-standards/{soilTestStandard}/activate', [SoilTestStandardController::class, 'activate'])->name('soil-test-standards.activate');
            Route::post('soil-test-standards/{soilTestStandard}/deactivate', [SoilTestStandardController::class, 'deactivate'])->name('soil-test-standards.deactivate');
            Route::get('soil-test-standards/{soilTestStandard}/impact', [SoilTestStandardController::class, 'impact'])->name('soil-test-standards.impact');
            Route::apiResource('crop-yield-benchmarks', CropYieldBenchmarkController::class)->parameters(['crop-yield-benchmarks' => 'cropYieldBenchmark']);
            Route::patch('crop-yield-benchmarks/{cropYieldBenchmark}/status', [CropYieldBenchmarkController::class, 'updateStatus'])->name('crop-yield-benchmarks.status');
            Route::post('farmer-smart-timeline/preview', FarmerSmartTimelinePreviewController::class)
                ->name('farmer-smart-timeline.preview');
            Route::prefix('crop-activity-templates')->name('crop-activity-templates.')->group(function (): void {
                Route::get('timeline-builder/metadata', [CropActivityTemplateTimelineBuilderController::class, 'metadata'])
                    ->name('timeline-builder.metadata');
                Route::post('timeline-builder/resolve', [CropActivityTemplateTimelineBuilderController::class, 'resolve'])
                    ->name('timeline-builder.resolve');
                Route::post('bulk', [CropActivityTemplateTimelineBuilderController::class, 'bulk'])->name('bulk');
                Route::post('import', [CropActivityTemplateTimelineBuilderController::class, 'import'])->name('import');
            });
            Route::apiResource('crop-activity-templates', CropActivityTemplateController::class)
                ->parameters(['crop-activity-templates' => 'cropActivityTemplate']);
            Route::patch('crop-activity-templates/{cropActivityTemplate}/status', [CropActivityTemplateController::class, 'updateStatus'])
                ->name('crop-activity-templates.status');
            Route::apiResource('crops', CropController::class);
            Route::patch('crops/{crop}/status', [CropController::class, 'updateStatus'])->name('crops.status');
            Route::apiResource('crop-varieties', CropVarietyController::class)
                ->parameters(['crop-varieties' => 'cropVariety']);
            Route::patch('crop-varieties/{cropVariety}/status', [CropVarietyController::class, 'updateStatus'])
                ->name('crop-varieties.status');
            Route::apiResource('crop-stages', CropStageController::class)->parameters(['crop-stages' => 'cropStage']);
            Route::patch('crop-stages/{cropStage}/status', [CropStageController::class, 'updateStatus'])
                ->name('crop-stages.status');
            Route::get('crop-stage-timeline-builders/{crop}', [CropStageTimelineBuilderController::class, 'show'])
                ->name('crop-stage-timeline-builders.show');
            Route::apiResource('crop-stage-timelines', CropStageTimelineController::class)
                ->parameters(['crop-stage-timelines' => 'cropStageTimeline']);
            Route::patch('crop-stage-timelines/{cropStageTimeline}/status', [CropStageTimelineController::class, 'updateStatus'])
                ->name('crop-stage-timelines.status');
        });

        Route::middleware('can:manage-crop-categories')->group(function (): void {
            Route::apiResource('crop-categories', CropCategoryController::class)
                ->parameters(['crop-categories' => 'cropCategory']);
            Route::patch('crop-categories/{cropCategory}/status', [CropCategoryController::class, 'updateStatus'])
                ->name('crop-categories.status');
        });

        Route::middleware('can:manage-knowledge-sources')->group(function (): void {
            Route::apiResource('knowledge-sources', KnowledgeSourceController::class)
                ->parameters(['knowledge-sources' => 'knowledgeSource']);
            Route::patch('knowledge-sources/{knowledgeSource}/status', [KnowledgeSourceController::class, 'updateStatus'])
                ->name('knowledge-sources.status');
            Route::post('knowledge-sources/{knowledgeSource}/review', [KnowledgeSourceReviewController::class, 'store'])
                ->middleware('can:review-knowledge-sources')->name('knowledge-sources.review');
            Route::post('knowledge-sources/{knowledgeSource}/attachments', [KnowledgeSourceAttachmentController::class, 'store'])
                ->name('knowledge-sources.attachments.store');
            Route::get('knowledge-sources/{knowledgeSource}/attachments/{attachment}', [KnowledgeSourceAttachmentController::class, 'download'])
                ->scopeBindings()->name('knowledge-sources.attachments.download');
            Route::delete('knowledge-sources/{knowledgeSource}/attachments/{attachment}', [KnowledgeSourceAttachmentController::class, 'destroy'])
                ->scopeBindings()->name('knowledge-sources.attachments.destroy');
        });
    });
});

Route::apiResource('regions', RegionController::class)->only(['index', 'show']);

Route::prefix('account')->name('account.')->group(function (): void {
    Route::post('register', [AccountUserController::class, 'register'])->middleware('throttle:account-register')->name('register');
    Route::post('forgot-password', [AccountUserController::class, 'forgotPassword'])->middleware('throttle:account-password')->name('forgot-password');
    Route::post('reset-password', [AccountUserController::class, 'resetPassword'])->middleware('throttle:account-password')->name('reset-password');
    Route::post('login', [AccountAuthController::class, 'login'])->middleware('throttle:login')->name('login');

    Route::middleware(['auth:user', 'abilities:frontend', 'user.active'])->group(function (): void {
        Route::get('regions', [App\Http\Controllers\Account\RegionController::class, 'getList'])->name('regions.list');
        Route::get('seasons', [App\Http\Controllers\Account\SeasonController::class, 'getList'])->name('seasons.list');
        Route::get('crop-categories', [App\Http\Controllers\Account\CropCategoryController::class, 'getList'])->name('crop-categories.list');
        Route::get('crops/list', [App\Http\Controllers\Account\CropController::class, 'getList'])->name('crops.list');
        Route::get('crop-varieties', [App\Http\Controllers\Account\CropVarietyController::class, 'getList'])->name('crop-varieties.list');
        Route::get('seeds/options', [App\Http\Controllers\Account\SeedController::class, 'options'])->name('seeds.options');
        Route::get('seeds', [App\Http\Controllers\Account\SeedController::class, 'getList'])->name('seeds.list');
        Route::get('fertilizers', [App\Http\Controllers\Account\FertilizerController::class, 'getList'])->name('fertilizers.list');
        Route::get('fertilizer-recommendations', [App\Http\Controllers\Account\FertilizerRecommendationController::class, 'getList'])->name('fertilizer-recommendations.list');
        Route::get('fertilizer-prices', [FertilizerPriceController::class, 'getList'])->name('fertilizer-prices.list');
        Route::get('crop-yield-benchmarks', [App\Http\Controllers\Account\CropYieldBenchmarkController::class, 'getList'])->name('crop-yield-benchmarks.list');

        Route::get('farms/{farmId}/crop-boundaries', [FarmCropController::class, 'getFarmCropBoundaries'])->whereNumber('farmId')->name('farms.crop-boundaries');
        Route::prefix('farm-crops')->name('farm-crops.')->controller(FarmCropController::class)->group(function (): void {
            Route::get('/', 'getList')->name('list');
            Route::get('summary', 'summary')->name('summary');
            Route::get('map', 'getMapList')->name('map');
            Route::post('/', 'saveStepOne')->name('store');
            Route::get('{id}', 'show')->whereNumber('id')->name('show');
            Route::put('{id}/step-1', 'updateStepOne')->whereNumber('id')->name('step-1');
            Route::put('{id}/step-2', 'saveStepTwo')->whereNumber('id')->name('step-2');
            Route::get('{id}/review', 'review')->whereNumber('id')->name('review');
            Route::post('{id}/finalize', 'finalize')->whereNumber('id')->name('finalize');
            Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
            Route::delete('{id}/edit-draft', 'discardEdit')->whereNumber('id')->name('discard-edit');
            Route::get('{id}/soil-report', 'currentSoilReport')->whereNumber('id')->name('current-soil-report');
        });
        Route::prefix('farm-crops/{id}/timeline')->name('farm-crops.timeline.')->controller(FarmCropTimelineController::class)->group(function (): void {
            Route::get('/', 'show')->whereNumber('id')->name('show');
            Route::post('generate', 'generate')->whereNumber('id')->name('generate');
            Route::post('alert-seen', 'alertSeen')->whereNumber('id')->name('alert-seen');
        });
        Route::controller(FarmCropActivityController::class)->group(function (): void {
            Route::patch('crop-activities/{activity}/status', 'updateStatus')->whereNumber('activity')->name('crop-activities.status');
            Route::patch('crop-activities/{activity}/schedule', 'reschedule')->whereNumber('activity')->name('crop-activities.schedule');
            Route::post('crop-activities/{activity}/notes', 'storeNote')->whereNumber('activity')->name('crop-activities.notes.store');
            Route::delete('crop-activity-notes/{note}', 'destroyNote')->whereNumber('note')->name('crop-activity-notes.destroy');
        });
        Route::get('crop-activities/{activity}/smart-actions/crop-details', [FarmCropSmartActionController::class, 'cropDetails'])
            ->whereNumber('activity')->name('crop-activities.smart-actions.crop-details');
        Route::get('crop-activities/{activity}/smart-actions/sowing-planting-method', [SowingMethodSmartActionController::class, 'show'])
            ->whereNumber('activity')->name('crop-activities.smart-actions.sowing-planting-method');
        Route::put('crop-activities/{activity}/smart-actions/sowing-planting-method', [SowingMethodSmartActionController::class, 'update'])
            ->whereNumber('activity')->name('crop-activities.smart-actions.sowing-planting-method.update');
        Route::get('crop-activities/{activity}/smart-actions/field-layout-spacing', [FieldLayoutSmartActionController::class, 'show'])
            ->whereNumber('activity')->name('crop-activities.smart-actions.field-layout-spacing');
        // The dialog previews while the farmer types (debounced); 120 a minute is plenty for one person.
        Route::post('crop-activities/{activity}/smart-actions/field-layout-spacing/preview', [FieldLayoutSmartActionController::class, 'preview'])
            ->whereNumber('activity')->middleware('throttle:120,1')->name('crop-activities.smart-actions.field-layout-spacing.preview');
        Route::put('crop-activities/{activity}/smart-actions/field-layout-spacing', [FieldLayoutSmartActionController::class, 'update'])
            ->whereNumber('activity')->name('crop-activities.smart-actions.field-layout-spacing.update');
        // Soil Assessment: the same endpoints for a Crop Timeline activity and, in the Farm Manager, a whole farm.
        Route::get('soil-assessment-types', [SoilAssessmentSmartActionController::class, 'masterData'])
            ->name('soil-assessment-types.index');
        $soilAssessment = function (): void {
            Route::post('drafts', 'startDraft')->name('drafts.store');
            Route::put('drafts/{draft}/steps/{step}', 'saveStep')->whereNumber('draft')->where('step', '[1-6]')->name('drafts.steps.update');
            Route::patch('drafts/{draft}/progress', 'saveProgress')->whereNumber('draft')->name('drafts.progress.update');
            Route::post('drafts/{draft}/photos', 'storePhoto')->whereNumber('draft')->name('drafts.photos.store');
            Route::get('drafts/{draft}/photos/{photo}', 'draftPhoto')->whereNumber('draft')->whereUuid('photo')->name('drafts.photos.show');
            Route::delete('drafts/{draft}/photos/{photo}', 'destroyPhoto')->whereNumber('draft')->whereUuid('photo')->name('drafts.photos.destroy');
            Route::post('drafts/{draft}/finalize', 'finalize')->whereNumber('draft')->name('drafts.finalize');
            Route::delete('drafts/{draft}', 'discard')->whereNumber('draft')->name('drafts.destroy');
            Route::get('history', 'history')->name('history.index');
            Route::get('history/{assessment}', 'showAssessment')->whereNumber('assessment')->name('history.show');
            Route::get('history/{assessment}/photos/{photo}', 'assessmentPhoto')->whereNumber('assessment')->whereUuid('photo')->name('history.photos.show');
            // The Soil Report of one saved assessment: read it, create it when it is missing (idempotent), or
            // update it from the same answers. Building a report is heavy: both writes share the soil-report limiter.
            Route::get('history/{assessment}/report', 'report')->whereNumber('assessment')->name('history.report.show');
            Route::post('history/{assessment}/report', 'generateReport')->whereNumber('assessment')
                ->middleware('throttle:soil-report')->name('history.report.store');
            Route::post('history/{assessment}/report/regenerate', 'regenerateReport')->whereNumber('assessment')
                ->middleware('throttle:soil-report')->name('history.report.regenerate');
        };
        Route::get('crop-activities/{activity}/smart-actions/soil-assessment', [SoilAssessmentSmartActionController::class, 'show'])
            ->whereNumber('activity')->name('crop-activities.smart-actions.soil-assessment');
        Route::prefix('crop-activities/{activity}/smart-actions/soil-assessment')->name('crop-activities.smart-actions.soil-assessment.')
            ->controller(SoilAssessmentSmartActionController::class)->whereNumber('activity')->group($soilAssessment);
        // The Soil Health Report of a crop or a farm, with or without a soil test. Reading never writes;
        // "Update report" shares the soil-report limiter.
        Route::controller(SoilHealthReportController::class)->group(function (): void {
            Route::get('farm-crops/{id}/soil-health-report', 'showForCrop')->whereNumber('id')->name('farm-crops.soil-health-report.show');
            Route::post('farm-crops/{id}/soil-health-report', 'updateForCrop')->whereNumber('id')
                ->middleware('throttle:soil-report')->name('farm-crops.soil-health-report.update');
            Route::get('farms/{farm}/soil-health-report', 'showForFarm')->whereNumber('farm')->name('farms.soil-health-report.show');
            Route::post('farms/{farm}/soil-health-report', 'updateForFarm')->whereNumber('farm')
                ->middleware('throttle:soil-report')->name('farms.soil-health-report.update');
        });
        Route::get('farms/{farm}/soil-assessment', [SoilAssessmentSmartActionController::class, 'show'])
            ->whereNumber('farm')->name('farms.soil-assessment');
        Route::prefix('farms/{farm}/soil-assessment')->name('farms.soil-assessment.')
            ->controller(SoilAssessmentSmartActionController::class)->whereNumber('farm')->group($soilAssessment);
        Route::get('crop-activities/{activity}/smart-actions/soil-test', [SoilTestSmartActionController::class, 'show'])
            ->whereNumber('activity')->name('crop-activities.smart-actions.soil-test');
        Route::prefix('crop-activities/{activity}/smart-actions/soil-test')->name('crop-activities.smart-actions.soil-test.')
            ->controller(SoilTestSmartActionController::class)->whereNumber('activity')->group(function (): void {
                Route::post('reports', 'store')->name('reports.store');
                Route::get('history', 'history')->name('history.index');
                Route::get('reports/{soilTest}', 'showReport')->whereNumber('soilTest')->name('reports.show');
                Route::patch('reports/{soilTest}/results', 'updateResults')->whereNumber('soilTest')->name('reports.results.update');
                Route::post('reports/{soilTest}/files', 'storeFiles')->whereNumber('soilTest')->name('reports.files.store');
                Route::get('reports/{soilTest}/files/{file}', 'showFile')->whereNumber('soilTest')->whereUuid('file')->name('reports.files.show');
                Route::get('reports/{soilTest}/extraction', 'extractionStatus')->whereNumber('soilTest')
                    ->middleware('throttle:60,1')->name('reports.extraction.show');
                Route::post('reports/{soilTest}/extraction', 'requestExtraction')->whereNumber('soilTest')
                    ->middleware('throttle:10,1')->name('reports.extraction.store');
                Route::post('reports/{soilTest}/extraction/confirm', 'confirmExtraction')->whereNumber('soilTest')
                    ->middleware('throttle:10,1')->name('reports.extraction.confirm');
            });
        Route::get('area-units', [AccountUserController::class, 'areaUnits'])->name('area-units');
        Route::get('farms/summary', [AccountFarmController::class, 'summary'])->name('farms.summary');
        Route::get('farms', [AccountFarmController::class, 'index'])->name('farms.index');
        Route::post('farms', [AccountFarmController::class, 'store'])->name('farms.store');
        Route::get('farms/{farm}', [AccountFarmController::class, 'show'])->whereNumber('farm')->name('farms.show');
        Route::patch('farms/{farm}', [AccountFarmController::class, 'update'])->whereNumber('farm')->name('farms.update');
        Route::patch('farms/{farm}/details', [AccountFarmController::class, 'updateAdditionalDetails'])->whereNumber('farm')->name('farms.details');
        Route::patch('farms/{farm}/boundary', [AccountFarmController::class, 'updateBoundary'])->whereNumber('farm')->name('farms.boundary');
        Route::patch('farms/{farm}/status', [AccountFarmController::class, 'updateStatus'])->whereNumber('farm')->name('farms.status');
        Route::apiResource('farm-crop-photos', FarmCropPhotoController::class)->parameters(['farm-crop-photos' => 'photo'])->whereNumber('photo');
        Route::get('farm-crop-photos/{photo}/image', [FarmCropPhotoController::class, 'image'])->whereNumber('photo')->name('farm-crop-photos.image');
        Route::apiResource('labour-contacts', LabourContactController::class)->parameters(['labour-contacts' => 'contact'])->whereNumber('contact');
        Route::apiResource('farm-crop-labours', FarmCropLabourController::class)->parameters(['farm-crop-labours' => 'labour'])->whereNumber('labour');
        Route::get('expense-categories', [FarmCropExpenseController::class, 'expenseCategories'])->name('expense-categories.index');
        Route::apiResource('farm-crop-expenses', FarmCropExpenseController::class)
            ->parameters(['farm-crop-expenses' => 'expense'])
            ->whereNumber('expense');
        Route::get('farm-crop-expenses/{expense}/attachments/{attachment}', [FarmCropExpenseController::class, 'attachment'])
            ->whereNumber('expense')->whereNumber('attachment')->name('farm-crop-expenses.attachments.show');
        // Static paths are registered before {id}.
        Route::prefix('irrigation-assets')->name('irrigation-assets.')->controller(IrrigationAssetController::class)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('summary', 'summary')->name('summary');
            Route::get('map', 'map')->name('map');
            Route::get('options', 'options')->name('options');
            Route::post('/', 'store')->name('store');
            Route::get('{id}', 'show')->whereNumber('id')->name('show');
            Route::patch('{id}', 'update')->whereNumber('id')->name('update');
            Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
        });
        Route::patch('profile/personal', [AccountUserController::class, 'updatePersonalDetails'])->name('profile.personal');
        Route::patch('profile/location', [AccountUserController::class, 'updateLocationDetails'])->name('profile.location');
        Route::get('me', [AccountAuthController::class, 'me'])->name('me');
        Route::post('logout', [AccountAuthController::class, 'logout'])->name('logout');
    });
});
