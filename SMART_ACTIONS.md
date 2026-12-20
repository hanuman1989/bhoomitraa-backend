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
- `required`: `true` for actions that save a record. These can be used and count toward the activity's `tools_remaining`. `false` for information-only actions, which are never used and never counted.
- `sort_order`: a unique integer, and the only display order for smart actions everywhere.

## Rules

- **Order.** Every list the API returns passes through `CropActivityTemplate::sortSmartActions()`: the farmer timeline (`FarmCropTimelinePresenter`), admin template responses (`Admin\CropActivityTemplateResource`) and the timeline builder metadata. Stored arrays keep the order they were saved in; never rely on it. Keys without a `sort_order` are listed last.
- **Used.** Derived from the action's own data for the crop cycle by `App\Services\CropTimeline\SmartActionUsage`; nothing is stored. Each smart action in the payload has `used` (bool) and `used_at_label` (the data's date, e.g. "24 Nov", or `null` when none is known).
  - `sowing_planting_method`: a saved method with a master row (`farm_crop_cycles.sowing_method`). No date is stored, so `used_at_label` is `null`.
  - `field_layout_spacing`: the crop's plan (`farm_crop_layouts`), dated by its last save.
  - `soil_assessment`: a completed applicable assessment (`SoilAssessmentService::latestApplicable()`), dated by `assessed_at`. A draft is not used.
  - `soil_test`: the report the dialog shows (`SoilTestService::displayed()`), also a farm report saved on an earlier crop; dated by its test date, else the day it was saved.
  - A required action without a resolver (not built yet) is never used. Information-only actions are always `used: false`.
  - Deleting the data makes the action unused again. `SmartActionUsage::forCycle()` runs once per crop cycle per timeline, only for the actions the activities offer.
  - `farm_crop_activity_smart_actions` (the former `used_at` rows) is kept with its rows, but nothing reads or writes it any more.
- **Remaining tools.** `FarmCropTimelinePresenter::activity()` counts, per activity, the required actions of its template that are not `used`, including those not built yet, as `tools_remaining`.
- **Starting an activity.** Call `$activity->markRecordAdded()` inside the transaction that saves the action's record, so a pending activity starts. Never complete the activity, and deleting the data never moves it back. Opening a dialog, reading, history and drafts never start it. Reopening a completed activity returns it to `in_progress` when it has notes or one of its actions is used, else to `pending`. One exception: a Soil Test upload deleted after its first reading (below) undoes the start its own save made.
- **Template timing changes.** When an admin saves a template with changed timing (`CropActivityTemplateWriter::SCHEDULE_FIELDS`), `FarmCropTimelineGenerator::followTemplateSchedule()` moves its activities in the same transaction, with the generator's own `FarmerSmartTimelineGenerator::dates()` (sowing date, offsets, the crop's saved stage windows, expected harvest date). Planned and current dates both move, only for an activity on an active crop that is pending and never started, not rescheduled (current dates equal planned dates; one moved back to exactly its planned dates counts as untouched), with no notes, expenses, labour or photos and none of its smart actions `used`. So a used action keeps its activity's dates. The timeline section follows the template's stage. Before-sowing activities share one `before_sowing` section and after-harvest ones one `after_harvest` section, ordered by start date, end date, then id.
- **New record-saving action.** Add its "has data" lookup and date to `SmartActionUsage` (and its key to `SmartActionUsage::RESOLVED`).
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
  - Throw `App\Exceptions\SmartActionConflictException($reason, $message)` for a 409. Soil Assessment keeps the four-key envelope with its reload reason under `data.reload`. Other existing smart actions retain the legacy `errors.reload` hint; see each action's contract before changing a client.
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

Soil Report and extraction files in this tree (`SoilReport*`, `FarmerSoilReport`, `ExtractionService`, `ExtractSoilTestReportJob`, `lang/…/soil_report.php`, `lang/…/soil_test_extraction.php`, `SoilReportTest`, `SoilTestExtractionTest`): Removed on 15 Dec 2026; kept as reference for the rebuild. `config/soil_test_extraction.php` and `app/Services/SoilReport/SoilReportText.php` still exist.

```text
app/
├── Exceptions/SmartActionConflictException.php     # 409 with errors.reload (rendered in bootstrap/app.php)
├── Http/
│   ├── Controllers/Account/
│   │   ├── FarmCropSmartActionController.php       # read-only actions, one method each (Crop Details)
│   │   ├── SoilAssessmentSmartActionController.php # an action with several endpoints
│   │   ├── SowingMethodSmartActionController.php   # a read and one write, no service class
│   │   ├── FieldLayoutSmartActionController.php    # read, preview, save (FieldLayoutService)
│   │   ├── SoilTestSmartActionController.php       # reports, results, files, history, extraction
│   │   └── FarmCropActivityController.php          # status, schedule, notes (pattern for writes)
│   ├── Requests/Account/                           # one FormRequest per write, e.g. SaveSoilAssessmentStepRequest
│   └── Resources/Account/
│       ├── CropDetailsSmartActionResource.php      # one Resource per action payload
│       ├── SoilAssessment*Resource.php             # dialog payload, draft, one assessment
│       ├── SoilReportResource.php, SoilReportSummaryResource.php # one Soil Report: full, summary
│       ├── SowingMethodOptionResource.php          # one method in the Sowing / Planting Method picker
│       ├── FieldLayoutOptionResource.php           # one layout card with its registry fields
│       ├── FarmCropLayoutResource.php              # the saved layout plan and its review state
│       ├── SoilTestSmartActionResource.php         # Soil Test dialog payload
│       ├── SoilTestResource.php, SoilTestDetailResource.php # one report: summary, full
│       └── FarmCropActivityResource.php            # response for activity changes
├── Models/
│   ├── CropActivityTemplate.php                    # sortSmartActions(), smart_actions validation
│   ├── FarmCropActivity.php                        # offering(), markRecordAdded()
│   ├── FarmCropLayout.php                          # one saved Field Layout & Spacing plan per crop cycle
│   ├── FarmerSoil{Assessment,AssessmentResult,Report}.php
│   ├── SoilAssessment{Type,TypeTranslation}.php
│   └── SoilTest.php, SoilTestResult.php            # one lab report (sample) and its measured parameters
└── Services/
    ├── CropTimeline/
    │   ├── FarmCropTimelinePresenter.php           # card data, used, used_at_label, tools_remaining, cropDetails()
    │   ├── SmartActionUsage.php                    # "used" and its date, derived from each action's data
    │   └── FarmCropTimelineGenerator.php           # creates the farmer activities from templates
    ├── FieldLayout/                                # FieldLayoutService (layouts, preview, save, review),
    │                                               # FieldLayoutCalculator (estimates), FieldLayoutLabels (text)
    ├── SoilAssessment/                             # options registry, context resolver, services, presenter
    ├── SoilReport/                                 # Soil Report: service, recommender, builder, timing, presenter
    └── SoilTest/                                   # SoilTestService, parameters, ExtractionService and local OCR reader
app/Jobs/ExtractSoilTestReportJob.php               # queued local OCR after an eligible upload
config/
├── crop_activity_templates.php                     # allowed keys
├── crop_timeline.php                               # icon, tone, required, sort_order
├── soil_assessment.php                             # Soil Assessment questions, options, photo limits
├── soil_test.php                                   # Soil Test parameters, units, bases, file limits
├── soil_test_extraction.php                        # local extraction limits and queue-timeout boundary
lang/{en,hi}/crop_timeline.php                      # card labels and payload labels
lang/{en,hi}/soil_assessment.php                    # an action with many labels gets its own file
lang/{en,hi}/soil_report.php                        # Soil Report labels, notices and messages
lang/{en,hi}/field_layout.php                       # layout field labels, units, estimates, review reasons
lang/{en,hi}/soil_test.php                          # parameter, unit, source, area and banner labels
lang/{en,hi}/soil_test_extraction.php               # extraction status, validation, error and candidate issue labels
routes/api.php                                      # account group: crop-activities/{activity}/smart-actions/...
tests/Feature/
├── FarmCropTimelineTest.php                        # timeline cards and Crop Details
├── SmartActionUsageTest.php                        # derived "used" state, dates, tools remaining, reopen
├── SoilAssessmentSmartActionTest.php               # Soil Assessment endpoints, soil context
├── SoilReportTest.php                              # Soil Report generation, content, comparison, summaries
├── SoilTestSmartActionTest.php                     # Soil Test reports, results, files, history, legacy rows
├── SoilTestExtractionTest.php                       # Explicit local OCR, review, confirmation, stale report protection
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

Report routes (`/history/{assessment}/report…`), `latest_report` and the `report` fields and summaries in the table below: Removed on 15 Dec 2026; kept as reference for the rebuild.

Soil Assessment routes (prefix `/crop-activities/{activity}/smart-actions/soil-assessment`; route names start with `account.crop-activities.smart-actions.soil-assessment`):

| Method | Path | Name suffix | Purpose |
| --- | --- | --- | --- |
| GET | `/` | (none) | Dialog payload: the open draft, else this crop's saved assessment, else a new one; `latest_report` summary |
| POST | `/drafts` | `.drafts.store` | Start (201) or return (200) the open draft |
| PUT | `/drafts/{draft}/steps/{step}` | `.drafts.steps.update` | Save question 1–6 |
| PATCH | `/drafts/{draft}/progress` | `.drafts.progress.update` | Persist notes; echo client-local step/unsaved choice |
| POST | `/drafts/{draft}/photos` | `.drafts.photos.store` | Stage a photo (multipart) |
| GET | `/drafts/{draft}/photos/{photo}` | `.drafts.photos.show` | Stream a staged photo |
| DELETE | `/drafts/{draft}/photos/{photo}` | `.drafts.photos.destroy` | Remove a staged photo |
| POST | `/drafts/{draft}/finalize` | `.drafts.finalize` | Save; returns the activity mutation plus `soil_assessment` and `report` (`status`, `id`, `message`, `summary`) |
| DELETE | `/drafts/{draft}` | `.drafts.destroy` | Discard |
| GET | `/history?question=&page=` | `.history.index` | Paginated history; each row has a `report` summary |
| GET | `/history/{assessment}` | `.history.show` | One assessment |
| GET | `/history/{assessment}/photos/{photo}` | `.history.photos.show` | Stream a saved photo |
| GET | `/history/{assessment}/report` | `.history.report.show` | The assessment's current Soil Report version; 404 while it has none |
| POST | `/history/{assessment}/report` | `.history.report.store` | Create the missing report (201) or return the current one (200); allowed on read-only crops and inactive farms; `throttle:soil-report` |
| POST | `/history/{assessment}/report/regenerate` | `.history.report.regenerate` | Update report: a new version (201), the first one when none exists (201), or unchanged (200); allowed on read-only crops and inactive farms; `throttle:soil-report` |

The Farm Manager opens the same Soil Assessment for a whole farm, without a crop: the same paths under `/farms/{farm}/soil-assessment`, named `account.farms.soil-assessment.*`. One controller serves both groups through a `SoilAssessmentTarget` (activity or farm).

Soil Assessment rules (the refactor and rollout contract are in [docs/soil-assessment-change-request/IMPLEMENTATION.md](docs/soil-assessment-change-request/IMPLEMENTATION.md)):

- Options are administered in `soil_assessment_types` and `soil_assessment_type_translations`, including `sort_order` and translated `short_description`. New selections require active options; inactive historical options remain readable. The idempotent seeder preserves the existing 64 options and verified image references.
- `farmer_soil_assessments` stores both drafts and completions. All six answers live only in `farmer_soil_assessment_results`; Other/Unknown keep their category and use `other_type`, while No Problem has its normal master ID.
- **Shared drafts:** one active draft per farm/crop cycle, shared by every launch activity; direct-farm drafts have both crop references null and remain separate. No activity foreign key is stored. Opening another activity never merges or resets answers.
- Each successful Next replaces that step's rows transactionally. `completed_step` is consecutive processed progress from 0 to 6, including explicit skips. Resume uses the next question, or Review at 6. Navigation and unsaved selections are client-local; notes/photos and successful Next answers persist.
- Finalize completes the same header; repeated finalization returns it unchanged. Only completed headers appear in history and soil context. Starting an activity remains limited to the authorized launch activity (Crop Timeline); Farm Manager saves have no activity side effect.
- All writes lock the farm first, then the crop/activity and header. `updated_at` at microsecond precision supplies `expected_updated_at` and the compatible numeric `revision`; no revision, payload or active_slot column is added.
- Areas use the existing boundary resolver and applicability rules. Draft snapshots are never silently refreshed; changed context returns a reload conflict until explicitly discarded. Whole-farm observations can apply to crop areas while the farm boundary is unchanged; crop-area observations never supply whole-farm evidence.
- Previous answers are completed, applicable known observations, bounded at draft creation, with per-category source metadata. Reusing Soil Moisture or Soil Problems requires confirmation of current conditions.
- Photos keep private `{id, storage_key, mime_type, size}` references; responses expose only id, mime_type and size. Authorized draft/history endpoints stream the files.
- `SoilContextService::forCycle()` reads completed normalized results only. The approved cleanup migration verifies and archives legacy storage before dropping it. The historical import command is retained for older installations; runtime code does not use legacy tables.
- Both languages remain available in question/answer metadata. Master data also returns IDs, descriptions, translations and image URLs. Existing route URLs are retained; see the implementation document for token, checkpoint and conflict-envelope compatibility details.
- **Soil Report:** Removed on 15 Dec 2026; kept as reference for the rebuild. (Contract in [docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md](docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md).) Versioned reports per saved assessment in `farmer_soil_reports`, the first created right after finalize commits. Each version is an unchangeable snapshot; **Update report** rebuilds it from the same answers with today's verified knowledge and keeps the previous version, superseded (`current_slot` NULL). UNIQUE (`farmer_soil_assessment_id`, `current_slot`) allows one current version, and only the current version is shown, summarised and compared. A report failure never affects the saved assessment. The timeline cards of the `soil_assessment` and `soil_test` actions both carry the same `soil_report_summary` (computed once per crop cycle, present also without any evidence). The report never writes activities, usage or farm data. Create and Update share the named `soil-report` limiter (6 a minute per farmer, both prefixes).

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
- **Save:** `PUT` with `sowing_method` and `revision`. In one transaction it checks the crop is active (409 `read_only`), the revision (409 `stale_revision`) and the method (422 on `sowing_method`), then saves the code and starts a pending activity. The revision is a hash of the saved code, so it changes only when the method changes.
- **Crop edits:** the crop wizard never writes `sowing_method`. A pending crop edit keeps the method saved after the edit began (`FarmCropController::persistState()`).
- **Dependent plans:** a Field Layout & Spacing plan is made for one method. `dependent_plans` lists the saved plans (as action labels) that a different method would remove, so the dialog can confirm first. Saving a different method deletes them in the same transaction, so Field Layout is no longer used (`FieldLayoutService::removeDependentPlans()`) and returns them as `removed_plans`; the farmer saves the layout again. Saving the same method keeps them.

Field Layout & Spacing rules (`FieldLayoutService`):

- **Method first:** without a saved sowing method that has a master row, the payload has `requires_sowing_method: true`, no layouts, and `sowing_method_activity_id` (this activity when it offers Sowing / Planting Method, else the earliest activity of the crop that does, else null). Preview and save return 422 on `sowing_method`. This action never writes the method.
- **Eligible layouts:** `crop_field_layouts.is_active` (only finalized masters can be active), a layout type in `CropFieldLayoutOptions::layouts()` (the 12 deferred types never appear), `crop_scope` `all` or a crop link, no variety or the crop's variety, no method or the saved method while it is active. A method with `supports_field_layout = false` gets none, with an `empty_reason`. Order: method-specific, variety-specific, then `sort_order`, id. Farming type and growing system never filter; other than open-field soil farming they show as `environment_label`.
- **Payload:** `permissions`, `requires_sowing_method`, `sowing_method` (`code`, `title`, `title_alt`, `is_available`), `sowing_method_activity_id`, `layouts[]`, `plan`, `empty_reason`, `notes_max_length`. Each layout has its titles, texts, `environment_label`, `is_method_specific`, `is_available`, the recommended `configuration` (metres and counts), `fields[]` from the registry (labels in both languages, `type` `number`/`integer`/`select`, units, `required`, `required_when`, `default`, canonical `min`/`max`, `choices`), `preview_group` (`rows`, `grid`, `beds`, `supports`, `units`, `random`) and `summary_label`. A saved plan's layout that no longer fits is added with `is_available: false`.
- **Values:** validated by `CropFieldLayoutOptions::configurationErrors()` (422 keyed `configuration.<key>`) and stored normalized. Recommended values come only from the master.
- **Estimates** (`FieldLayoutCalculator`): continuous rows give a row length; individual rows, rectangular and trellis give planting positions (A ÷ (row × plant spacing)); square gives A ÷ d²; multi-row raised beds give a row length and, with a plant spacing, positions; pole-based gives supports and plants; floor beds give a growing area. Random and the growing-unit types are `manual_required`; a crop without an area is `insufficient_data`. Counts round down. The area is `FarmCropCycle::squareMetres()`.
- **Save:** `PUT` with `crop_field_layout_id`, `configuration`, `notes` (≤ 1000) and `revision` (0 before the first save). One plan per crop cycle (`farm_crop_layouts`, unique cycle id); each save increments `revision`. It stores the values, the calculation and `context_snapshot` (method, variety, area, boundary hash, the master's title and values, `is_customized`) and may start the activity.
- **Review:** derived on read. `is_stale` with `stale_reasons` when the variety, area or boundary differs from the snapshot; `template_changed` (information only) when the master was deactivated or its values changed. A plan is never changed automatically; only a sowing method change removes it (see above).

Extraction routes (`/reports/{soilTest}/extraction…`) in the table below: Removed on 15 Dec 2026; kept as reference for the rebuild.

Soil Test routes (prefix `/crop-activities/{activity}/smart-actions/soil-test`; route names start with `account.crop-activities.smart-actions.soil-test`):

| Method | Path | Name suffix | Purpose |
| --- | --- | --- | --- |
| GET | `/` | (none) | Dialog payload: context, permissions, the report shown now, banner, upload limits |
| POST | `/reports` | `.reports.store` | New report (multipart): `files[]` and/or `results`, optional `test_date`, `sample_collected_at`, `laboratory_name`, `report_number`, `notes`; `Idempotency-Key` header; 201 |
| GET | `/history?filter=all\|farm\|crop&page=` | `.history.index` | Paginated farm reports |
| GET | `/reports/{soilTest}` | `.reports.show` | One report in full |
| PATCH | `/reports/{soilTest}/results` | `.reports.results.update` | Add, correct or remove results; `expected_updated_at`, `confirm_shared_correction` |
| POST | `/reports/{soilTest}/files` | `.reports.files.store` | Add pages (multipart `files[]`); `Idempotency-Key` header |
| GET | `/reports/{soilTest}/files/{file}` | `.reports.files.show` | Stream one file inline (owner only) |
| GET | `/reports/{soilTest}/extraction` | `.reports.extraction.show` | Read extraction status and farmer-review candidates |
| POST | `/reports/{soilTest}/extraction` | `.reports.extraction.store` | Retry a failed attempt (202); eligible report uploads start OCR automatically |
| POST | `/reports/{soilTest}/extraction/confirm` | `.reports.extraction.confirm` | Validate farmer-reviewed values and save them to the existing results table |

Soil Test rules (`SoilTestService`, `SoilTestParameters`):

- **Storage:** `soil_tests` (one report or sample, belongs to the farm) and `soil_test_results` (one row per measured parameter, unique per report). Migration `2026_11_29_160000` moved the legacy one-column-per-nutrient table in place: same ids and files; each stored nutrient became a result with its unit (unreadable units stay NULL); legacy rows have an `unknown` area.
- **No ratings:** the registry stores what the report says. `reported_value` keeps the text ("< 0.1", "Trace"); the backend derives `numeric_value` and `qualifier` (`eq`, `lt`, `lte`, `gt`, `gte`, `approx`; NULL for a qualitative word, never 0). No Low/Medium/High, no unit or basis conversion, no advice. Nothing rates values today. A parameter's basis options are its `lab_bases` list plus its `standard_bases`; `method_options` are the methods of all the parameter's standards, approved or not. Nothing is converted: P is not P₂O₅, K is not K₂O, total is not available.
- **Registry:** `config/soil_test.php` lists the 12 parameters (6 `primary`, 6 `more`), each with its allowed units (the first is the default when no standard sets one), optional reporting bases (P/P₂O₅, K/K₂O), and an icon or letter symbol. pH is `unitless` with no choice. Results are keyed by parameter code, so 422 errors read `results.nitrogen.reported_value`.
- **Options:** `GET /api/account/soil-test/options?state_id={id}` (`account.soil-test.options`) returns the parameters with their units, bases and methods. `state_id` is optional and must be a state. Standards never add or remove a unit or basis; they set the order, `has_standard` and `default_unit`. The reference standard is the state's approved one, else the approved All India one, else any All India one. Its values come first, then values any standard of the parameter uses, then the rest. No basis or method is preselected.
- **Area:** a report saved from the Crop Timeline records the crop (`farm_crop_cycle_id`) and its area (`area_snapshot`), but its sample area is `unknown`: the upload does not show where the sample came from. Unknown areas are never applicable; `farm` and `crop_area` reports follow Soil Assessment's boundary rules.
- **Shown report:** this crop's newest report, else the newest applicable whole-farm report, else the newest applicable report of another crop with the same area, else none. Newest = known test date first (newest), then undated by saved time. Nothing is copied, and the upload date is never used as the test date.
- **Shared reports:** a farm report or another crop's report (`is_shared`) can be corrected or given more files only with `confirm_shared_correction: true` (422 otherwise). It keeps its original crop.
- **Writes:** need an active crop (409 `read_only`). Each may start a pending activity in the same transaction, and returns the activity mutation plus `soil_test` (the refreshed dialog payload) and `report` (the saved report in full). The action is used while the crop has a report to show, also a farm report saved on an earlier crop; deleting the last one makes it remaining again.
- **Invalid uploads (reading on, `soil_test.extraction.enabled`):** the save refuses a single file-only upload that cannot be read (`file_too_large`, `too_many_pages`, `image_too_small`) with 422 on `files` and stores nothing; several files, or a file with results, save as before. When the first reading of a saved report fails as `unreadable`, `no_values_found` or `low_quality`, `read()` deletes the report like a delete (results, row, then unreferenced files after commit) if it has no results, was never read, is deletable from this crop and was saved within `discard_within_minutes` (30). The response is 422 with `errors.extraction: [code]`, `data.deleted: true` and the delete response's activity, `soil_test` and `history`. Technical failures (`ocr_unavailable`, `timeout`) keep the report. Status: when the save started a pending activity, the report stores `extraction_result.started_activity` (`id`, `started_at`); the delete sets the activity back to `pending` only if it is still `in_progress` from that same `started_at`, has no notes and none of its actions is used (the reopen rule). A status the farmer set any other way stays.
- **Confirmation:** creating a report or patching results confirms exactly the submitted values: they get `confirmed_at` in the same transaction. Values not in the request keep their state, a parameter left out stays not tested (never zero), and there is no per-parameter confirmation. Older manual values were not backfilled.
- **Conflicts and repeats:** results are saved with `expected_updated_at` (the report's `updated_at`); a newer change is 409 `stale_revision`. Creating a report and adding files need an `Idempotency-Key` (UUID), kept in the cache for 24 hours: a repeat returns the first result, a different request with the same key is 409 `idempotency`.
- **Files:** JPG, PNG, WebP or PDF (checked by content), at most 10 MB each and 10 per report, on the private disk under `soil-tests/{farm}/`. Refs are `{id, storage_key, mime_type, size, name}`; the API never returns the storage key. A failed save deletes the files it stored. There is no report or file deletion.
- **Local OCR:** Removed on 15 Dec 2026; kept as reference for the rebuild. Saving an eligible report with files initializes and queues an attempt after the report transaction commits. The ID-only job reads private files with local Tesseract through Symfony Process and argument arrays. Digital PDFs use the installed PDF text parser; scanned PDFs require Imagick/Ghostscript. OCR text and evidence-backed candidates are stored only as extraction metadata; no `soil_test_results` row is written until the farmer confirms validated values. The workflow never calls an AI or remote OCR provider. Configure `TESSERACT_BINARY`, `TESSERACT_LANGUAGE` and `TESSERACT_TIMEOUT` in `config/laravel-ocr.php` (an absolute binary path is recommended for Windows services), plus `SOIL_TEST_EXTRACTION_ENABLED` and `SOIL_TEST_OCR_TIMEOUT` for the extraction workflow. Each OCR process has an enforced timeout, capped by the extraction timeout; the queue job also has a timeout below the database queue's `retry_after`. If scanned-PDF conversion is unavailable, the attempt fails safely and manual entry remains available.
- **Extraction safety and recovery:** Removed on 15 Dec 2026; kept as reference for the rebuild. Upload starts are idempotent and only eligible `not_requested` reports are started automatically; adding files fences an older attempt and starts a fresh attempt without replacing saved results. Queue dispatch failures mark extraction failed but do not roll back a successful report upload. The scheduled `soil-test:recover-extractions` command re-dispatches a stale pending attempt once and marks expired processing attempts failed; production must run Laravel's scheduler every minute and a queue worker for the configured connection. Start, status and confirm remain inside the authenticated, owner-scoped Soil Test activity routes. Attempts pin the report files and current result revision; stale results are discarded. Confirmation uses the same parameter registry and result writer as manual entry, records `tesseract_extracted`, `tesseract_corrected` or `manual` provenance with the farmer's confirmation time, and marks the report `verification_status = verified`. Polling is read-only and never starts OCR.
- **Soil context:** `SoilContextService::soilTestForCycle()` returns the shown report with its results as written, `applicability`, `date_known` and `completeness` (`file_only` or `has_results`). Consumers use values only when applicable and dated.

## Adding a smart action

1. Confirm the key in `config/crop_activity_templates.php` and its `icon`, `tone`, `required` and `sort_order` in `config/crop_timeline.php`.
2. Verify every table and column the payload needs. Do not invent fields; return `null` where master data is missing.
3. Add the presenter method (or a focused service), the Resource, the controller method and the route.
4. For a required action, add the write endpoint following the write rules above, and its "has data" lookup to `SmartActionUsage`.
5. Add the payload labels and the `<action>_retrieved` message to `lang/en` and `lang/hi`.
6. Add Pest tests: a full payload, missing master data (`null` fields), the Hindi locale, a template that does not offer the key (422), another farmer (404), and a historical crop (readable; writes return 409).
7. Run `vendor/bin/pint --dirty --format agent`, the narrowest tests (`php artisan test --compact tests/Feature/FarmCropTimelineTest.php`), and `php artisan route:list --path=api/account/crop-activities`.

Then build the frontend side as described in `bhoomitraa-frontend/SMART_ACTIONS.md`.

## Changing the key list or the order

- **Adding or renaming a key:** update `config/crop_activity_templates.php`, `config/crop_timeline.php` (all four settings) and the labels in both languages. Then update the frontend key lists.
- **Removing a key:** existing templates lose it from the timeline, because the presenter skips unknown keys, and fail validation on their next save. Plan a data migration first.
- **Reordering:** change only `sort_order`, keeping the numbers unique. `CropActivityTemplateTimelineBuilderTest` checks that every key has exactly one sort order. Then reorder the frontend's `templateSmartActions` to match.
