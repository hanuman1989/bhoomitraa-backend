# Smart Actions — Backend Guideline

Smart actions are the tools on a Farmer Crop Timeline activity, such as Crop Details, Soil Test and Harvest Record. An admin selects them per crop activity template (stored in `crop_activity_templates.smart_actions`, a JSON list of keys). The farmer timeline shows them on every activity generated from that template.

There are 39 keys. Each action is built one at a time, backend first, on the structure below.

Read this together with [AGENTS.md](AGENTS.md) and [AI_GUIDELINES.md](AI_GUIDELINES.md). The frontend side (folders, dialogs and the admin pickers) is described in `bhoomitraa-frontend/SMART_ACTIONS.md`.

## Configuration and translations

| File | Holds |
| --- | --- |
| `config/crop_activity_templates.php` → `smart_actions` | The 39 allowed keys. Validated by `StoreCropActivityTemplateRequest`, `BulkCropActivityTemplateRequest` and `CropActivityTemplate::validationErrors()`. |
| `config/crop_timeline.php` → `smart_actions.<key>` | `icon`, `tone`, `required` and `sort_order` (see below). Keys must match the list above. |
| `lang/{en,hi}/crop_timeline.php` → `smart_actions.<key>` | `label` and `description` shown on the farmer's card. |
| `lang/{en,hi}/crop_timeline.php` → `<action>`, `cycle_statuses`, `crop` | Labels used inside an action's payload, for example `crop_details.progress` and `crop_details.phases.*`. |

Settings in `config/crop_timeline.php`:

- `icon`: an icon key the frontend can render. It must exist in the frontend's `src/icons/activityCategoryIcons.ts` (the same list as `ActivityCategory::SUPPORTED_ICONS`).
- `tone`: one of `green`, `amber`, `blue`, `red` or `violet`.
- `required`: `true` for actions that save a record. These count toward the activity's `tools_remaining`. `false` for information-only actions, which are never counted.
- `sort_order`: a unique integer, and the only display order for smart actions everywhere.

## Rules

- **Order.** Every list the API returns passes through `CropActivityTemplate::sortSmartActions()`: the farmer timeline (`FarmCropTimelinePresenter`), admin template responses (`Admin\CropActivityTemplateResource`) and the timeline builder metadata. Stored arrays keep the order they were saved in; never rely on it. Keys without a `sort_order` are listed last.
- **Remaining tools.** `FarmCropTimelinePresenter::activity()` counts required actions whose `used_at_label` is `null` as `tools_remaining`.
- **Usage.** Stored in `farm_crop_activity_smart_actions` (one row per activity and action, `used_at` = last use).
  - Call `$activity->recordSmartActionUse('<key>')` inside the transaction that saves the action's record. It records only actions with `required => true`.
  - Also call `$activity->markRecordAdded()` there, so a pending activity starts. Never complete the activity.
  - Opening a dialog, reading, history and drafts never record usage, and there is no client-called "use" endpoint.
  - The timeline shows `used_at_label` as the last-use date (e.g. "24 Nov"). Reopening a completed activity returns it to `in_progress` when it has notes or recorded usage.
- **One read endpoint per action.**
  - Path: `GET /api/account/crop-activities/{activity}/smart-actions/<kebab-key>`
  - Route name: `account.crop-activities.smart-actions.<kebab-key>`
  - Place it inside the account `auth:user` group, with `whereNumber('activity')`. A read-only action is a method on `Account\FarmCropSmartActionController`.
  - An action with several endpoints (drafts, history, photos) gets its own controller, `Account\<Action>SmartActionController`, and a route group under the same path, named `account.crop-activities.smart-actions.<kebab-key>.*`. Soil Assessment is the reference.
- **Ownership and availability.** Look the activity up with `FarmCropActivity::offering($userId, $id, '<key>', lock: …)`:
  - another farmer's activity → 404 (owner scope, `findOrFail`)
  - a template that does not offer the key → 422 on `action` (`crop_timeline.errors.smart_action_unavailable`)
  - reads → allowed for any crop status, so historical timelines stay viewable
- **Writes (required actions).**
  - Use a Form Request and `DB::transaction()` with an owner-scoped `lockForUpdate()` lookup.
  - Allow writes only while the crop is active; otherwise return 409.
  - Throw `App\Exceptions\SmartActionConflictException($reason, $message)` for a 409. The error body keeps the four-key envelope with a localized message and adds `errors.reload` with the reason (`read_only`, `stale_revision`, `context_changed`, `draft_closed`), so the client knows to reload.
  - Multi-step actions save server-side drafts with a `revision` the client sends back; a mismatch is a 409 `stale_revision`.
  - When the record is saved, return `FarmCropActivityResource` (the changed activity, totals and section progress) so the timeline updates without a reload. Add the action's own saved record beside it, as Soil Assessment's `soil_assessment` key does.
- **Payloads.**
  - Return a Resource wrapping a presenter method. Resolve every label in the request locale (the `SetLocale` middleware: `X-Locale`, then `Accept-Language`).
  - Return `null` when master data is missing. Never estimate or use crop-level averages.
  - Prefer values stored on the crop cycle, such as `expected_harvest_date_min` / `_max` and `planning_snapshot.maturity`, over recalculating them.
  - Use the standard four-key envelope, with the message from `crop_timeline.messages.<action>_retrieved`.
- **Where payload code lives.**
  - A payload built from crop and timeline data becomes a method on `FarmCropTimelinePresenter`, like `cropDetails()`. It calls `timeline()` so the current stage and counts follow exactly the timeline's rules, and it reuses the private `date()`, `dateRange()` and `days()` helpers.
  - An action with its own domain data gets its own folder, `app/Services/<Action>/`, with small focused classes (context resolver, service, draft service, presenter), so the timeline presenter stays small.

## File structure

```text
app/
├── Exceptions/SmartActionConflictException.php     # 409 with errors.reload (rendered in bootstrap/app.php)
├── Http/
│   ├── Controllers/Account/
│   │   ├── FarmCropSmartActionController.php       # read-only actions, one method each (Crop Details)
│   │   ├── SoilAssessmentSmartActionController.php # an action with several endpoints
│   │   ├── SowingMethodSmartActionController.php   # a read and one write, no service class
│   │   ├── FieldLayoutSmartActionController.php    # read, preview, save (FieldLayoutService)
│   │   ├── SoilTestSmartActionController.php       # reports, results, files, history (SoilTestService)
│   │   └── FarmCropActivityController.php          # status, schedule, notes (pattern for writes)
│   ├── Requests/Account/                           # one FormRequest per write, e.g. SaveSoilAssessmentStepRequest
│   └── Resources/Account/
│       ├── CropDetailsSmartActionResource.php      # one Resource per action payload
│       ├── SoilAssessment*Resource.php             # dialog payload, draft, one assessment
│       ├── SowingMethodOptionResource.php          # one method in the Sowing / Planting Method picker
│       ├── FieldLayoutOptionResource.php           # one layout card with its registry fields
│       ├── FarmCropLayoutResource.php              # the saved layout plan and its review state
│       ├── SoilTestSmartActionResource.php         # Soil Test dialog payload
│       ├── SoilTestResource.php, SoilTestDetailResource.php # one report: summary, full
│       └── FarmCropActivityResource.php            # response for activity changes
├── Models/
│   ├── CropActivityTemplate.php                    # sortSmartActions(), smart_actions validation
│   ├── FarmCropActivity.php                        # offering(), recordSmartActionUse(), markRecordAdded()
│   ├── FarmCropActivitySmartAction.php             # usage rows
│   ├── FarmCropLayout.php                          # one saved Field Layout & Spacing plan per crop cycle
│   ├── FarmSoil{Profile,Assessment,AssessmentDraft}.php
│   └── SoilTest.php, SoilTestResult.php            # one lab report (sample) and its measured parameters
└── Services/
    ├── CropTimeline/
    │   ├── FarmCropTimelinePresenter.php           # card data, used_at_label, tools_remaining, cropDetails()
    │   └── FarmCropTimelineGenerator.php           # creates the farmer activities from templates
    ├── FieldLayout/                                # FieldLayoutService (layouts, preview, save, review),
    │                                               # FieldLayoutCalculator (estimates), FieldLayoutLabels (text)
    ├── SoilAssessment/                             # options registry, context resolver, services, presenter
    └── SoilTest/                                   # SoilTestService (reports, writes), SoilTestParameters (registry)
        └── Extraction/                             # report reading: providers, schema, files, normalizer, lifecycle
app/Jobs/SoilTest/ExtractSoilTestReportJob.php      # reads one attempt on the `soil-extraction` queue
config/
├── crop_activity_templates.php                     # allowed keys
├── crop_timeline.php                               # icon, tone, required, sort_order
├── soil_assessment.php                             # Soil Assessment questions, options, photo limits
├── soil_test.php                                   # Soil Test parameters, units, bases, file limits
└── soil_test_extraction.php                        # report reading: on/off, provider, limits, provider registry
lang/{en,hi}/crop_timeline.php                      # card labels and payload labels
lang/{en,hi}/soil_assessment.php                    # an action with many labels gets its own file
lang/{en,hi}/field_layout.php                       # layout field labels, units, estimates, review reasons
lang/{en,hi}/soil_test.php                          # parameter, unit, source, area and banner labels
lang/{en,hi}/soil_test_extraction.php               # reading statuses, reasons, warnings, issues, conflicts
routes/api.php                                      # account group: crop-activities/{activity}/smart-actions/...
tests/Feature/
├── FarmCropTimelineTest.php                        # timeline cards and Crop Details
├── SoilAssessmentSmartActionTest.php               # Soil Assessment endpoints, usage, soil context
├── SoilTestSmartActionTest.php                     # Soil Test reports, results, files, history, legacy rows
├── SoilTest/Extraction/                            # report reading: API flow, provider contract, normalizer
├── SowingMethodSmartActionTest.php                 # Sowing / Planting Method read, save, conflicts
├── FieldLayoutSmartActionTest.php                  # Field Layout & Spacing eligibility, estimates, save, review
└── CropActivityTemplateTimelineBuilderTest.php     # key list, unique sort_order, admin order
```

## Endpoints

| Method | Path (prefix `/api/account`) | Action | Returns |
| --- | --- | --- | --- |
| GET | `/crop-activities/{activity}/smart-actions/crop-details` | `crop_details` | `CropDetailsSmartActionResource` |
| GET | `/crop-activities/{activity}/smart-actions/soil-assessment` | `soil_assessment` | `SoilAssessmentSmartActionResource` |
| GET | `/crop-activities/{activity}/smart-actions/soil-test` | `soil_test` | `SoilTestSmartActionResource` (more routes below) |
| GET | `/crop-activities/{activity}/smart-actions/sowing-planting-method` | `sowing_planting_method` | Dialog payload (below) |
| PUT | `/crop-activities/{activity}/smart-actions/sowing-planting-method` | `sowing_planting_method` | Activity mutation plus `sowing_method` (the refreshed payload) and `removed_plans` |
| GET | `/crop-activities/{activity}/smart-actions/field-layout-spacing` | `field_layout_spacing` | Dialog payload (below) |
| POST | `/crop-activities/{activity}/smart-actions/field-layout-spacing/preview` | `field_layout_spacing` | Estimate for unsaved values; writes nothing; `throttle:120,1` |
| PUT | `/crop-activities/{activity}/smart-actions/field-layout-spacing` | `field_layout_spacing` | Activity mutation plus `field_layout` (the refreshed payload) |

Soil Assessment routes (prefix `/crop-activities/{activity}/smart-actions/soil-assessment`; route names start with `account.crop-activities.smart-actions.soil-assessment`):

| Method | Path | Name suffix | Purpose |
| --- | --- | --- | --- |
| GET | `/` | (none) | Dialog payload: the open draft, else this crop's saved assessment, else a new one |
| POST | `/drafts` | `.drafts.store` | Start (201) or return (200) the open draft |
| PUT | `/drafts/{draft}/steps/{step}` | `.drafts.steps.update` | Save question 1–6 |
| PATCH | `/drafts/{draft}/progress` | `.drafts.progress.update` | Checkpoint: step, unsaved choice, notes |
| POST | `/drafts/{draft}/photos` | `.drafts.photos.store` | Stage a photo (multipart) |
| GET | `/drafts/{draft}/photos/{photo}` | `.drafts.photos.show` | Stream a staged photo |
| DELETE | `/drafts/{draft}/photos/{photo}` | `.drafts.photos.destroy` | Remove a staged photo |
| POST | `/drafts/{draft}/finalize` | `.drafts.finalize` | Save; returns the activity mutation plus `soil_assessment` |
| DELETE | `/drafts/{draft}` | `.drafts.destroy` | Discard |
| GET | `/history?question=&page=` | `.history.index` | Paginated history |
| GET | `/history/{assessment}` | `.history.show` | One assessment |
| GET | `/history/{assessment}/photos/{photo}` | `.history.photos.show` | Stream a saved photo |

The Farm Manager opens the same Soil Assessment for a whole farm, without a crop: the same paths under `/farms/{farm}/soil-assessment`, named `account.farms.soil-assessment.*`. One controller serves both groups through a `SoilAssessmentTarget` (activity or farm).

Soil Assessment rules:

- **Drafts** are never assessments; they never appear in history or soil context.
- **Records** (`farm_soil_profiles`, `farm_soil_assessments`) are written only by Finalize, in one transaction that also records usage.
- **Area** is resolved server-side. It is `farm` only when the crop uses the farm's own boundary, otherwise `crop_area`.
  - Records match by boundary hash, never by size or by farm alone.
  - Without a boundary, only the same crop's unchanged area matches.
  - `area_snapshot` copies the historical boundary and crop (`source_crop_cycle_id`, `crop_id`), so history survives a boundary change or a deleted crop.
- **Photos** are stored as `{id, storage_key, mime_type, size}` refs; the API returns only `id`, `mime_type` and `size`.
- **Closed drafts** (finalized or discarded) keep only their context, never answers or reuse flags. The SRS (`bhoomitraa-frontend/docs/…SRS_v2.0.docx`) is the functional baseline; the prompt's decisions on drafts and usage supersede it.
- **Both languages:** cards, banners and history show English and Hindi together, so options and answers carry `other_label`, and questions carry `other_title`, `other_question` and `other_confirmation` (the timeline's `other_*` pattern).
- **Changing options:** codes are stored, so never rename one. An option whose meaning stays keeps its code and only its labels change (`very_good` is shown as "Excellent"). To stop offering an option, remove it from `config/soil_assessment.php` but keep its labels in both lang files, so saved answers still read; the API then rejects it for new answers and the frontend offers no reuse of it. New codes need no migration (`string(30)`, Soil Problems is JSON). The frontend maps each `<field>_<code>` image key to a picture.
- **Read-only crops** return only the saved summary and history; an unfinished draft is not shown.
- **Farm Manager (whole farm):** the area is the farm; drafts belong to the farm (`farm_soil_assessment_drafts.farm_id`, one open draft per farm); Finalize returns only `soil_assessment` and records no smart action usage; an inactive farm is read-only (409).
  - A whole-farm assessment applies to every crop area of the farm while the farm boundary is unchanged, or while the farm is still unmapped. A crop-area assessment is never reused for the whole farm.
- **`SoilContextService::forCycle()`** is the read-only soil context for other actions.

Crop Details sources:

- **Expected harvest:** the cycle's stored `expected_harvest_date_min` / `_max`.
- **Duration:** `planning_snapshot.maturity`.
- **Variety description:** `crop_variety_translations.description`, using the request language's row, or the default language's row when that row is missing.
- **Season months:** `seasons.start_month` / `end_month`.
- **`can_edit`:** the cycle status is `draft` or `active`.
- **Stage and progress:** the timeline's own `current_stage_id` and `stats`.

Sowing / Planting Method rules (`SowingMethodSmartActionController`):

- **Payload:** `revision`, `permissions` (`can_edit`, `read_only_message`), `selected`, `methods` and `dependent_plans`. `methods` lists every published method (`SowingMethod::published()`) in master order, `sort_order` then id. Each method has `code`, `title`, `other_title`, `short_description`, `image_url` (the cover), `available`, `unavailable_label` and `details` (the seven translated detail texts plus every image URL). Images are public URLs from `filesystems.sowing_method_images_disk`.
- **Available:** the method also passes `applicableToCrop($cycle->crop_id)`. Other published methods are listed with `available: false` and "Not for this crop".
- **Saved method:** the code in `farm_crop_cycles.sowing_method`, returned as `selected`. When it is no longer published or no longer applies, `selected` keeps its text with `available: false` and "No longer available". A code without a master row (old wizard data) returns `selected: null`.
- **Save:** `PUT` with `sowing_method` and `revision`. In one transaction it checks the crop is active (409 `read_only`), the revision (409 `stale_revision`) and the method (422 on `sowing_method`), then saves the code, records usage and starts a pending activity. The revision is a hash of the saved code, so it changes only when the method changes.
- **Crop edits:** the crop wizard never writes `sowing_method`. A pending crop edit keeps the method saved after the edit began (`FarmCropController::persistState()`).
- **Dependent plans:** a Field Layout & Spacing plan is made for one method. `dependent_plans` lists the saved plans (as action labels) that a different method would remove, so the dialog can confirm first. Saving a different method deletes them and their "used" mark in the same transaction (`FieldLayoutService::removeDependentPlans()`) and returns them as `removed_plans`; the farmer saves the layout again. Saving the same method keeps them.

Field Layout & Spacing rules (`FieldLayoutService`):

- **Method first:** without a saved sowing method that has a master row, the payload has `requires_sowing_method: true`, no layouts, and `sowing_method_activity_id` (this activity when it offers Sowing / Planting Method, else the earliest activity of the crop that does, else null). Preview and save return 422 on `sowing_method`. This action never writes the method.
- **Eligible layouts:** `crop_field_layouts.is_active` (only finalized masters can be active), a layout type in `CropFieldLayoutOptions::layouts()` (the 12 deferred types never appear), `crop_scope` `all` or a crop link, no variety or the crop's variety, no method or the saved method while it is active. A method with `supports_field_layout = false` gets none, with an `empty_reason`. Order: method-specific, variety-specific, then `sort_order`, id. Farming type and growing system never filter; other than open-field soil farming they show as `environment_label`.
- **Payload:** `permissions`, `requires_sowing_method`, `sowing_method` (`code`, `title`, `title_alt`, `is_available`), `sowing_method_activity_id`, `layouts[]`, `plan`, `empty_reason`, `notes_max_length`. Each layout has its titles, texts, `environment_label`, `is_method_specific`, `is_available`, the recommended `configuration` (metres and counts), `fields[]` from the registry (labels in both languages, `type` `number`/`integer`/`select`, units, `required`, `required_when`, `default`, canonical `min`/`max`, `choices`), `preview_group` (`rows`, `grid`, `beds`, `supports`, `units`, `random`) and `summary_label`. A saved plan's layout that no longer fits is added with `is_available: false`.
- **Values:** validated by `CropFieldLayoutOptions::configurationErrors()` (422 keyed `configuration.<key>`) and stored normalized. Recommended values come only from the master.
- **Estimates** (`FieldLayoutCalculator`): continuous rows give a row length; individual rows, rectangular and trellis give planting positions (A ÷ (row × plant spacing)); square gives A ÷ d²; multi-row raised beds give a row length and, with a plant spacing, positions; pole-based gives supports and plants; floor beds give a growing area. Random and the growing-unit types are `manual_required`; a crop without an area is `insufficient_data`. Counts round down. The area is `FarmCropCycle::squareMetres()`.
- **Save:** `PUT` with `crop_field_layout_id`, `configuration`, `notes` (≤ 1000) and `revision` (0 before the first save). One plan per crop cycle (`farm_crop_layouts`, unique cycle id); each save increments `revision`. It stores the values, the calculation and `context_snapshot` (method, variety, area, boundary hash, the master's title and values, `is_customized`), records usage and may start the activity.
- **Review:** derived on read. `is_stale` with `stale_reasons` when the variety, area or boundary differs from the snapshot; `template_changed` (information only) when the master was deactivated or its values changed. A plan is never changed automatically; only a sowing method change removes it (see above).

Soil Test routes (prefix `/crop-activities/{activity}/smart-actions/soil-test`; route names start with `account.crop-activities.smart-actions.soil-test`):

| Method | Path | Name suffix | Purpose |
| --- | --- | --- | --- |
| GET | `/` | (none) | Dialog payload: context, permissions, the report shown now, banner, parameters, upload limits |
| POST | `/reports` | `.reports.store` | New report (multipart): `files[]` and/or `results`, optional `test_date`, `sample_collected_at`, `laboratory_name`, `report_number`, `notes`; `Idempotency-Key` header; 201 |
| GET | `/history?filter=all\|farm\|crop&page=` | `.history.index` | Paginated farm reports |
| GET | `/reports/{soilTest}` | `.reports.show` | One report in full |
| PATCH | `/reports/{soilTest}/results` | `.reports.results.update` | Add, correct or remove results; `expected_updated_at`, `confirm_shared_correction` |
| POST | `/reports/{soilTest}/files` | `.reports.files.store` | Add pages (multipart `files[]`); `Idempotency-Key` header |
| GET | `/reports/{soilTest}/files/{file}` | `.reports.files.show` | Stream one file inline (owner only) |
| GET | `/reports/{soilTest}/extraction` | `.reports.extraction.show` | Reading state for polling; candidates only in `review_required` (`throttle:60,1`) |
| POST | `/reports/{soilTest}/extraction` | `.reports.extraction.start` | Read on request or try again; 202 (`throttle:10,1`) |
| POST | `/reports/{soilTest}/extraction/confirm` | `.reports.extraction.confirm` | Verify & Save; returns the activity mutation plus `soil_test` and `report` |

Soil Test rules (`SoilTestService`, `SoilTestParameters`):

- **Storage:** `soil_tests` (one report or sample, belongs to the farm) and `soil_test_results` (one row per measured parameter, unique per report). Migration `2026_11_29_160000` moved the legacy one-column-per-nutrient table in place: same ids and files; each stored nutrient became a result with its unit (unreadable units stay NULL); legacy rows have an `unknown` area.
- **No ratings:** the registry stores what the report says. `reported_value` keeps the text ("< 0.1", "Trace"); the backend derives `numeric_value` and `qualifier` (`eq`, `lt`, `lte`, `gt`, `gte`, `approx`; NULL for a qualitative word, never 0). No Low/Medium/High, no unit or basis conversion, no advice.
- **Registry:** `config/soil_test.php` lists the 12 parameters (6 `primary`, 6 `more`), each with its allowed units (default first), optional reporting bases (P/P₂O₅, K/K₂O), and an icon or letter symbol. pH is `unitless` with no choice. Results are keyed by parameter code, so 422 errors read `results.nitrogen.reported_value`.
- **Area:** a report saved from the Crop Timeline records the crop (`farm_crop_cycle_id`) and its area (`area_snapshot`), but its sample area is `unknown`: the upload does not show where the sample came from. Unknown areas are never applicable; `farm` and `crop_area` reports follow Soil Assessment's boundary rules.
- **Shown report:** this crop's newest report, else the newest applicable whole-farm report, else the newest applicable report of another crop with the same area, else none. Newest = known test date first (newest), then undated by saved time. Nothing is copied, and the upload date is never used as the test date.
- **Shared reports:** a farm report or another crop's report (`is_shared`) can be corrected or given more files only with `confirm_shared_correction: true` (422 otherwise). It keeps its original crop.
- **Writes:** need an active crop (409 `read_only`). Each records `soil_test` usage (it is required) and may start a pending activity, in the same transaction, and returns the activity mutation plus `soil_test` (the refreshed dialog payload) and `report` (the saved report in full). A report shown automatically records nothing, so the action stays "remaining" until the farmer saves something.
- **Conflicts and repeats:** results are saved with `expected_updated_at` (the report's `updated_at`); a newer change is 409 `stale_revision`. Creating a report and adding files need an `Idempotency-Key` (UUID), kept in the cache for 24 hours: a repeat returns the first result, a different request with the same key is 409 `idempotency`.
- **Files:** JPG, PNG, WebP or PDF (checked by content), at most 10 MB each and 10 per report, on the private disk under `soil-tests/{farm}/`. Refs are `{id, storage_key, mime_type, size, name}`; the API never returns the storage key. A failed save deletes the files it stored. There is no report or file deletion.
- **Soil context:** `SoilContextService::soilTestForCycle()` returns the shown report with its results as written, `applicability`, `date_known` and `completeness` (`file_only` or `has_results`). Consumers use values only when applicable and dated.

Soil Test report reading (`app/Services/SoilTest/Extraction/`, `config/soil_test_extraction.php`; providers and operations in [docs/soil-test-extraction-providers.md](docs/soil-test-extraction-providers.md)):

- **Trigger:** saving a report with files reads it automatically when `SOIL_TEST_OCR_ENABLED` is on and the files are eligible: one PDF of up to 2 pages, or up to 2 JPEG/PNG photos. There is no consent field. Otherwise the report is `not_requested` with a reason (`disabled`, `too_many_pages`, `too_many_images`, `file_too_large`, `unsupported_file`, `manual_entry`).
- **States:** `not_requested → pending → processing → review_required → completed`; `failed` can be retried by the farmer at most `OCR_MAX_MANUAL_RETRIES` times. Opening the dialog never starts a reading. `resumable_report_id` is the crop's newest report while its reading is open.
- **Only candidates:** the job (`ExtractSoilTestReportJob`) stores candidates in `soil_tests.extraction_result`, never results. Only Verify & Save writes `soil_test_results`, with `entry_source` (`manual`, `ai_extracted`, `ai_corrected`, `ocr_extracted`, `ocr_corrected`, `legacy_unknown`), `source_reference` and `confirmed_at`. `SoilContextService` never reads candidates.
- **Farmer-confirmed:** Verify & Save sets `extraction_result.confirmation` and the API's `confirmation_label` ("Checked by you"). `verification_status` is left for a future admin review.
- **Revision:** reading state never changes `soil_tests.updated_at`, the revision manual edits send back. Verify & Save sends `attempt_id` and `report_revision` (that same `updated_at`); stale ones are a 409 (`stale_attempt`, `stale_revision`, `wrong_state`).
- **Later changes:**
  - Typing results ends an open reading (`not_requested`, `manual_entry`), and on a confirmed report it removes the confirmation.
  - Pages added while a reading is open read the whole report again, because the frontend uploads one page per request.
- **Usage:** recorded by the upload and by Verify & Save only; never by reading, polling, starting or retrying.
- **Privacy:** the provider, model and keys never reach the API responses. Logs hold ids, provider, status, time, pages and the error code, never report text.

## Adding a smart action

1. Confirm the key in `config/crop_activity_templates.php` and its `icon`, `tone`, `required` and `sort_order` in `config/crop_timeline.php`.
2. Verify every table and column the payload needs. Do not invent fields; return `null` where master data is missing.
3. Add the presenter method (or a focused service), the Resource, the controller method and the route.
4. For a required action, add the write endpoint following the write rules above.
5. Add the payload labels and the `<action>_retrieved` message to `lang/en` and `lang/hi`.
6. Add Pest tests: a full payload, missing master data (`null` fields), the Hindi locale, a template that does not offer the key (422), another farmer (404), and a historical crop (readable; writes return 409).
7. Run `vendor/bin/pint --dirty --format agent`, the narrowest tests (`php artisan test --compact tests/Feature/FarmCropTimelineTest.php`), and `php artisan route:list --path=api/account/crop-activities`.

Then build the frontend side as described in `bhoomitraa-frontend/SMART_ACTIONS.md`.

## Changing the key list or the order

- **Adding or renaming a key:** update `config/crop_activity_templates.php`, `config/crop_timeline.php` (all four settings) and the labels in both languages. Then update the frontend key lists.
- **Removing a key:** existing templates lose it from the timeline, because the presenter skips unknown keys, and fail validation on their next save. Plan a data migration first.
- **Reordering:** change only `sort_order`, keeping the numbers unique. `CropActivityTemplateTimelineBuilderTest` checks that every key has exactly one sort order. Then reorder the frontend's `templateSmartActions` to match.
