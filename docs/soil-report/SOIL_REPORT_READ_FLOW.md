# Soil Report read endpoint: request flow

How `GET …/soil-assessment/history/{assessment}/report` works, from route to JSON: the tables it reads, every condition it applies and why, and the payload the frontend receives.

- **Example used throughout:** `GET /api/account/crop-activities/58/smart-actions/soil-assessment/history/51/report`: activity `58`, assessment `51`.
- **Read-only.** This endpoint never creates or changes data. When no report exists it returns 404, and the frontend offers **Create report**, which is a `POST` to the same URL ([`generateReport`](../../app/Http/Controllers/Account/SoilAssessmentSmartActionController.php#L186-L195)).
- **Versions (v2).** A report can have several versions; this endpoint always returns the **current** one (`current_slot = 1`). **Update report** is `POST …/report/regenerate` ([`regenerateReport`](../../app/Http/Controllers/Account/SoilAssessmentSmartActionController.php#L196-L214)); it rebuilds the report from the same answers and keeps the previous version, marked superseded. See [SOIL_REPORT_IMPLEMENTATION.md §11](SOIL_REPORT_IMPLEMENTATION.md#11-v2--information-only-treatments-and-update-report).
- **Related:** [SOIL_REPORT_IMPLEMENTATION.md](SOIL_REPORT_IMPLEMENTATION.md) covers how reports are created and the frontend contract.
- **v3 (8 Dec 2026).** This endpoint still reads the assessment's current stored version and never writes. The payload now also carries `version_label`, `newer_evidence_available`, `newer_evidence_notice`, `summary` and the 8 `sections`, built at read time from the snapshot. Step D therefore also reads the area's latest applicable assessment and soil test (for `newer_evidence_available`) and the farm's district. The crop and farm **Soil Health Report** routes, which also cover reports without an assessment, are in [SOIL_REPORT_IMPLEMENTATION.md §12](SOIL_REPORT_IMPLEMENTATION.md#12-v3--soil-health-report-with-or-without-a-soil-test). The steps below describe v2 and were not re-traced for v3.
- Last checked against the code on 7 Dec 2026 (branch `backend/soil-problems-and-soil-treatments`). Line links can drift as the code changes.

```
Request
  → Route match (both ids numeric)
  → Middleware: Sanctum token → "frontend" ability → active user → locale
  → Controller report()
      A. Resolve context: activity → crop cycle → farm → must belong to this farmer
      B. Find the assessment: completed, same farmer, same farm
      C. Load its current report version → 404 if there is none
      D. Presenter: stored snapshot + parts computed at read time
           (crop dates, newer assessment, previous report, image URLs, en/hi labels)
  → JSON { status, data, pagination, message }
```

---

## Step 0: Route matching

[routes/api.php:291](../../routes/api.php#L291), registered inside the prefix group at [routes/api.php:296-297](../../routes/api.php#L296-L297):

```php
Route::get('history/{assessment}/report', 'report')->whereNumber('assessment')
```

- **Full path:** `api/account` + `crop-activities/{activity}/smart-actions/soil-assessment` + `history/{assessment}/report`
- **Route name:** `account.crop-activities.smart-actions.soil-assessment.history.report.show`
- **`whereNumber('activity')` and `whereNumber('assessment')`:** a non-numeric id does not match the route and gets a 404. Bad input never reaches the database.
- **Farm Manager variant:** the same route closure is also mounted under `farms/{farm}/soil-assessment` ([routes/api.php:300-301](../../routes/api.php#L300-L301)), giving `GET /api/account/farms/{farm}/soil-assessment/history/{assessment}/report`. One controller method serves both; only Step A differs (see [Farm Manager variant](#farm-manager-variant-of-step-a)).

## Step 1: Middleware

No business logic runs yet. The group at [routes/api.php:224](../../routes/api.php#L224) applies `['auth:user', 'abilities:frontend', 'user.active']`. `SetLocale` is appended to every API route in [bootstrap/app.php:34-36](../../bootstrap/app.php#L34-L36).

| Middleware | Tables | Condition | Why | On failure |
|---|---|---|---|---|
| `auth:user` (Sanctum guard) | `personal_access_tokens`, `users` | The bearer token is valid and belongs to a `users` row | Only a logged-in farmer can call it | 401 `Unauthenticated.` |
| `abilities:frontend` | token abilities | The token has the `frontend` ability | An admin token cannot call farmer APIs | 403 `Forbidden.` |
| `user.active` ([EnsureActiveUser](../../app/Http/Middleware/EnsureActiveUser.php#L21)) | `users.status` | `status` is true | A blocked farmer cannot read data | 403 `User account is inactive.` |
| `SetLocale` ([SetLocale](../../app/Http/Middleware/SetLocale.php)) | none | Uses `X-Locale`, then `Accept-Language`, then `en`; only `en` and `hi` are supported | Sets the app locale | n/a |

The locale changes only the top-level `message`. Every label inside `data` comes back in **both** `en` and `hi` (see Step D5).

## Step 2: Controller

[SoilAssessmentSmartActionController::report](../../app/Http/Controllers/Account/SoilAssessmentSmartActionController.php#L173-L183):

```php
$context    = $this->contexts->resolve($this->userId($request), $this->target($request));      // A
$assessment = $this->assessments->find($context, $request->route('assessment'))->load('report'); // B + C
if ($assessment->report === null) { return 404 'soil_report.messages.not_found'; }
return [... 'data' => (new SoilReportResource($assessment->report->setRelation('assessment', $assessment)))->resolve($request) ...]; // D
```

- `userId()` uses `$request->user('user')->id`, taken from the token. The client never sends its user id.
- `target()`: when the route has no `{farm}` parameter it builds `SoilAssessmentTarget::activity('58')`; with `{farm}` it builds `SoilAssessmentTarget::farm(...)`.

---

## Step A: Resolve the context (ownership chain: farmer → farm → crop → activity)

**File:** [SoilAssessmentContextResolver::forActivity](../../app/Services/SoilAssessment/SoilAssessmentContextResolver.php#L29-L41). Because `lock = false`, no `FOR UPDATE` locks are taken.

### A1. Find the activity and check it belongs to this farmer

[FarmCropActivity::offering](../../app/Models/FarmCropActivity.php#L65-L74) uses the `ownedBy` scope, which chains activity → cycle → farm → `user_id`:

```sql
SELECT * FROM farm_crop_activities
WHERE EXISTS (
    SELECT * FROM farm_crop_cycles
    WHERE farm_crop_activities.farm_crop_cycle_id = farm_crop_cycles.id
      AND EXISTS (SELECT * FROM farms
                  WHERE farm_crop_cycles.farm_id = farms.id AND user_id = :userId))
  AND farm_crop_activities.id = 58
LIMIT 1;

-- eager loads via ->with(['template', 'cycle'])
SELECT * FROM crop_activity_templates WHERE id IN (:template_id);
SELECT * FROM farm_crop_cycles       WHERE id IN (:cycle_id);
```

| Condition | Purpose | On failure |
|---|---|---|
| The activity exists **and** its cycle's farm has `user_id` equal to the logged-in farmer | Stops a farmer from reading another farmer's data by guessing ids. It returns 404, not 403, so it does not reveal that the id exists. | 404 `Resource not found.` |
| `'soil_assessment'` is in `crop_activity_templates.smart_actions` (a JSON array) | Only activities whose template offers Soil Assessment can show it | 422 `Validation failed.` + `errors.action` |

### A2. Reload the crop cycle with its boundary as GeoJSON

[build()](../../app/Services/SoilAssessment/SoilAssessmentContextResolver.php#L113-L135):

```sql
SELECT farm_crop_cycles.*, ST_AsGeoJSON(farm_crop_cycles.boundary) AS boundary_geojson
FROM farm_crop_cycles WHERE id = :cycle_id LIMIT 1;
-- + eager: crops, crop_translations, crop_varieties, crop_variety_translations
```

`boundary` is a spatial column. `ST_AsGeoJSON` converts the binary geometry into JSON that PHP can hash. SQLite, used in tests, reads the column directly.

### A3. Load the farm

[farmQuery()](../../app/Services/SoilAssessment/SoilAssessmentContextResolver.php#L137-L142):

```sql
SELECT farms.id, farms.user_id, farms.name, farms.area, farms.area_unit,
       farms.boundary_source, farms.is_active,
       ST_AsGeoJSON(farms.boundary) AS boundary_geojson
FROM farms WHERE id = :farm_id LIMIT 1;
```

### A4. Computed in PHP (no database)

- **Area scope:** `'farm'` if the crop was drawn from the farm's own boundary (`boundary_source = 'farm_boundary'`) and the farm has a boundary; otherwise `'crop_area'`.
- **Area snapshot:** cycle id, crop id, cultivated area, unit, a SHA-256 hash of the boundary coordinates, and the boundary itself.
- **Fingerprint:** a hash of farm + scope + snapshot.
- These are returned as a [SoilAssessmentContext](../../app/Services/SoilAssessment/SoilAssessmentContext.php).

On this endpoint, only `farm->id` and `farm->user_id` from the context are used later. The area scope, fingerprint and `canWrite()` matter for the draft and finalize endpoints, not for this read.

**No status check runs on reads.** A completed or cancelled crop, or an inactive farm, can still open old reports. Writes on those return 409.

### Farm Manager variant of Step A

For `farms/{farm}/…` routes, [forFarm()](../../app/Services/SoilAssessment/SoilAssessmentContextResolver.php#L50-L66) replaces A1–A3 with a single owner-scoped query:

```sql
SELECT farms.id, farms.user_id, farms.name, farms.area, farms.area_unit,
       farms.boundary_source, farms.is_active,
       ST_AsGeoJSON(farms.boundary) AS boundary_geojson
FROM farms WHERE farms.user_id = :userId AND farms.id = :farmId LIMIT 1;
```

- A farm that is not this farmer's returns 404.
- There is no activity or template, so there is no 422 `smart_actions` check.
- The context has `activity = null`, `cycle = null` and area scope `'farm'`.
- Steps B–D are identical.

---

## Step B: Find the assessment

[SoilAssessmentService::find](../../app/Services/SoilAssessment/SoilAssessmentService.php#L45-L48) reuses [newestFirst()](../../app/Services/SoilAssessment/SoilAssessmentService.php#L87-L91):

```sql
SELECT * FROM farmer_soil_assessments
WHERE setup_status = 'completed'
  AND user_id = :userId          -- from context->farm->user_id
  AND farm_id = :farmId          -- from context->farm->id
  AND id = 51
ORDER BY assessed_at DESC, id DESC
LIMIT 1;

-- eager loads from newestFirst()->with([...])
SELECT * FROM farmer_soil_assessment_results WHERE farmer_soil_assessment_id IN (51) ORDER BY id;
SELECT * FROM soil_assessment_types             WHERE id IN (...);
SELECT * FROM soil_assessment_type_translations WHERE soil_assessment_type_id IN (...);
SELECT * FROM crops             WHERE id IN (:historical_crop_id);
SELECT * FROM crop_translations WHERE crop_id IN (...);
```

| Condition | Purpose |
|---|---|
| `setup_status = 'completed'` | Drafts never have a report. Requesting a draft's id returns 404. |
| `user_id` + `farm_id` | Ownership again, and the assessment must be on the **same farm** as the activity |
| `id = 51` | The record that was asked for |
| `ORDER BY …` | Has no effect for a single-id lookup. It is there only because `newestFirst()` is shared with the history list. |
| Not found | 404 `Resource not found.` |

**There is no `farm_crop_cycle_id` filter.** The assessment can come from an earlier crop on this farm, or from a whole-farm assessment made in the Farm Manager. This is deliberate: the history list ([`history()`](../../app/Services/SoilAssessment/SoilAssessmentService.php#L50-L53)) uses the same query and shows the farm's full history, so every row in that list has to be openable.

## Step C: Load the report

`->load('report')` uses the `HasOne` relation in [FarmerSoilAssessment](../../app/Models/FarmerSoilAssessment.php#L66-L69), which is limited to the current version by `FarmerSoilReport::scopeCurrent()`:

```sql
SELECT * FROM farmer_soil_reports
WHERE farmer_soil_reports.farmer_soil_assessment_id IN (51)
  AND farmer_soil_reports.current_slot = 1;
```

- **UNIQUE (`farmer_soil_assessment_id`, `current_slot`)** (`uq_farmer_soil_report_current`, [versions migration](../../database/migrations/2026_12_07_043613_add_versions_to_farmer_soil_reports_table.php#L34)) allows only one current version per assessment. Superseded versions have `current_slot = NULL`, which the key allows any number of times, so they are never returned here.
- Until v2 the key was UNIQUE (`farmer_soil_assessment_id`) alone; the versions migration replaced it.
- **If there is no report**, the controller returns this directly, without going through the exception handler:

  ```json
  { "status": false, "data": null, "pagination": null,
    "message": "No soil report has been created for this assessment yet." }
  ```

  with HTTP 404. The message is specific so the frontend can tell "report not generated yet" (show **Create report**) apart from "assessment not found".
- **Why a report can be missing:**
  - Generation failed during finalize. [`generateSafely`](../../app/Services/SoilReport/SoilReportService.php#L89-L99) logs the error and keeps the saved assessment.
  - The assessment was saved before reports existed.
- `setRelation('assessment', $assessment)` hands the already-loaded assessment to the report, which saves one query.

---

## Step D: Build the response

[SoilReportResource](../../app/Http/Resources/Account/SoilReportResource.php) passes everything to [SoilReportPresenter::report()](../../app/Services/SoilReport/SoilReportPresenter.php#L75-L131).

### Background: what the `snapshot` column contains

When the report was **created**, [SoilReportService::attributes](../../app/Services/SoilReport/SoilReportService.php#L154-L183) ran three steps:

1. The **rule evaluator** turned the farmer's answers into soil problems.
2. The **treatment recommender** picked treatments for those problems.
3. [SoilReportBuilder](../../app/Services/SoilReport/SoilReportBuilder.php#L62-L83) copied **all texts in en and hi** into the JSON snapshot.

The snapshot has this shape:

```
snapshot = { version, assessment{id, assessed_at, area_scope, area_label, answers[6]},
             findings[], treatments[], missing_categories[], treatments_available }
```

Each version's snapshot is **frozen**. If an admin later edits a soil problem, treatment or fertilizer, the shown report does not change until the farmer chooses **Update report**, which stores a new version and keeps this one. The read path only adds the parts that depend on the day the report is read (D1–D5). Its `version` is `2` for reports built from 7 Dec 2026, `1` for older ones (see D5).

### D1. Load the report's crop cycle (for treatment dates)

```sql
SELECT * FROM farm_crop_cycles WHERE id IN (:report.farm_crop_cycle_id);  -- skipped if NULL (whole-farm report)
```

This is the cycle **the assessment was made in**, which may differ from the activity's current cycle. [SoilReportTiming::dateLabel](../../app/Services/SoilReport/SoilReportTiming.php#L64-L80) uses its `sowing_date` and `expected_harvest_date_min/max` to turn "5 days after sowing" into "around 12 Dec 2026". When there is no anchor date, the label is `null`; dates are never invented.

### D2. Is there a newer assessment of the same area?

[newerComparableAssessment](../../app/Services/SoilReport/SoilReportService.php#L116-L122):

```sql
SELECT * FROM farmer_soil_assessments
WHERE setup_status = 'completed'
  AND user_id = :userId AND farm_id = :farmId
  AND area_scope = :scope
  AND NOT (assessed_at < :at OR (assessed_at = :at AND id < 51))   -- i.e. saved AFTER #51
  AND id <> 51
ORDER BY assessed_at DESC, id DESC;
SELECT id, farmer_soil_assessment_id FROM farmer_soil_reports
WHERE farmer_soil_assessment_id IN (...) AND farmer_soil_reports.current_slot = 1;
```

PHP then keeps the first row that passes `sameArea()` (D4).

**Purpose:** it fills these fields:

- `is_latest`
- `latest_report`
- `older_notice`: "Older report from your assessment on … Your field may have changed since then."

### D3. Previous report of the same area (for the comparison)

[previousComparableReport](../../app/Services/SoilReport/SoilReportService.php#L102-L113):

```sql
SELECT farmer_soil_reports.* FROM farmer_soil_reports
INNER JOIN farmer_soil_assessments
        ON farmer_soil_assessments.id = farmer_soil_reports.farmer_soil_assessment_id
WHERE farmer_soil_reports.current_slot = 1                       -- current versions only
  AND farmer_soil_reports.farm_id = :farmId
  AND farmer_soil_assessments.area_scope = :scope
  AND (farmer_soil_assessments.assessed_at < :at
       OR (farmer_soil_assessments.assessed_at = :at AND farmer_soil_assessments.id < 51))  -- saved BEFORE #51
ORDER BY farmer_soil_assessments.assessed_at DESC, farmer_soil_assessments.id DESC;
SELECT * FROM farmer_soil_assessments WHERE id IN (...);
```

PHP again keeps the first row that passes `sameArea()`.

**Purpose:** it fills `comparison`, which lists the problems that are **added**, **removed** and **still** present since that earlier report. Only the earlier assessment's **current** version is compared, so a superseded version never appears in `comparison.report_id`.

**Why `id` is the tie-breaker:** two assessments can share the same microsecond `assessed_at`. Comparing `id` keeps "before" and "after" well defined.

### D4. The `sameArea()` rules

The boundary hash is stored inside the `area_snapshot` JSON and the rules are conditional, so they run in PHP in [SoilReportService::sameArea](../../app/Services/SoilReport/SoilReportService.php#L129-L139), which calls [SoilAssessmentContext::areaApplicability](../../app/Services/SoilAssessment/SoilAssessmentContext.php#L65-L93):

| Earlier assessment | Counts as the same area when… |
|---|---|
| Whole farm, with a boundary hash | The hash equals the later one's hash, meaning the farm boundary has not changed |
| Whole farm, no boundary | The later one also has no boundary (an unmapped farm is still the same farm) |
| Crop area, with a boundary hash | The hashes are equal |
| Crop area, no boundary | Same crop cycle **and** same `cultivated_area` **and** same `area_unit` |
| Different `area_scope` or `farm_id` | Never |

**Purpose:** never compare a report for one piece of land with a report for a different piece of land. A crop-area result is never reused for the whole farm.

### D5. Turning the snapshot into the payload (PHP, no database)

- **Images.** Stored paths become URLs through `Storage::disk(...)->url()`.
  - An `exists()` check runs once per file per request.
  - A deleted file gives `image_url: null, image_missing: true`.
  - Problem and treatment images live on the `public` disk.
  - Option images are either bundled frontend paths (`/images/soil-assessment/...`) or uploaded files.
- **Treatments** ([treatments()](../../app/Services/SoilReport/SoilReportPresenter.php#L191-L241)): keyed by treatment id.
  - A treatment is fully described **once**, under the first problem that needs it (`owner_finding_index`).
  - Other problems that need it get a `reference: true` stub that points back.
- **Information-only treatments** (`advisory: "information_only"`: `requires_soil_test` and no finding that uses the treatment has `lab_supported` evidence).
  - Version 2 snapshots store their full content, images and fertilizer products, like any treatment.
  - The presenter adds `advisory_label`, `warning`, `details_title` and `fertilizer_title`, and leaves them out of the plan.
  - Version 1 snapshots stored `locked` and only a short description. The presenter reads them as information only and sets `details_unavailable: true`, so the frontend can offer **Update report**.
  - `locked` and `locked_notice` are kept for one release as deprecated aliases (`locked_notice` now carries the `warning` text).
- **Plan** ([plan()](../../app/Services/SoilReport/SoilReportPresenter.php#L249-L264)): `recommended` treatments grouped into columns in this order:
  `now → before_sowing → at_sowing → after_sowing → during_crop → before_harvest → at_harvest → after_harvest → between_seasons → when_needed`.
  Empty columns are dropped.
- **Labels.** [SoilReportText::lang()](../../app/Services/SoilReport/SoilReportText.php#L27-L34) reads `lang/{en,hi}/soil_report.php` and returns `{"en": "...", "hi": "..."}` for **every** label. The farmer screen shows both languages together.
- **Fertilizer options:** product names and images only, never quantities.

---

## Tables used

| Table | Used for |
|---|---|
| `personal_access_tokens`, `users` | Authentication, ability and active-user checks |
| `farm_crop_activities` | The activity |
| `crop_activity_templates` | Whether `smart_actions` includes `soil_assessment` |
| `farm_crop_cycles` | Ownership chain; boundary; sowing and harvest dates for treatment dates |
| `farms` | Owner (`user_id`), boundary, area |
| `crops`, `crop_translations`, `crop_varieties`, `crop_variety_translations` | Eager-loaded with the context and the assessment; not used in this endpoint's output |
| `farmer_soil_assessments` | The assessment; the newer and previous comparable assessments |
| `farmer_soil_assessment_results`, `soil_assessment_types`, `soil_assessment_type_translations` | Eager-loaded by `newestFirst()`; not used in this endpoint's output |
| `farmer_soil_reports` | The report and its frozen `snapshot`; the previous report for the comparison |

A request runs about 15–18 queries, all of them reads.

---

## Success response (HTTP 200)

Hindi values are shown as `"…"`:

```jsonc
{
  "status": true,
  "data": {
    "id": 12, "assessment_id": 51, "basis": "assessment", "engine_version": "2",
    "title": { "en": "Your soil report", "hi": "…" },
    "generated_at": "2026-12-05T10:20:30+00:00", "generated_at_label": { "en": "5 Dec 2026", "hi": "…" },
    "revision": 1, "updated_label": null,      // { "en": "Updated on 7 Dec 2026 · version 2", … } from version 2
    "assessed_at": "…", "assessed_at_label": {…}, "assessed_at_time_label": {…},
    "area_scope": "crop_area", "area_label": {…},

    "is_latest": true, "latest_report": null, "older_notice": null,
    "can_regenerate": true,
    "regenerate_texts": { "button": {…}, "confirm_title": {…}, "confirm_text": {…}, "hint": {…} },

    "counts": { "findings": 2, "treatments": 3, "locked": 1 },
    "locked_label": { "en": "Need a soil test first", "hi": "…" },
    "summary_label": { "en": "2 problems found", "hi": "…" },
    "basis_note": {…},

    "answers": [
      { "category": "soil_texture", "label": {…}, "value": {…}, "option_ids": [4],
        "image_key": "soil_texture_clay", "image_url": "…", "image_missing": false }
      // 6 categories
    ],

    "comparison": null,          // or { report_id, assessment_id, since, since_label, title, labels, added[], removed[], still[] }
    "missing_categories": [], "missing_notice": null,
    "no_findings": null,         // or { title, text } when no problems were found

    "findings": [{
      "index": 0, "soil_problem_id": 3, "slug": "…", "name": {…},
      "type": "…", "type_label": {…}, "priority": "high", "priority_label": {…},
      "evidence": "reported", "evidence_label": {…}, "evidence_all": [...], "matched_rules": [...],
      "supporting_options": [{ "id", "category", "category_label", "name", "image_url", "image_missing" }],
      "content": { "short_description", "possible_causes", "crop_impact", "identification_signs", "confirmation_guidance" },
      "image_url": "…", "image_missing": false,
      "treatments_count": 2,
      "treatment_groups": [{ "recommendation_type", "label", "help",
        "items": [ { "reference": false, …full treatment card… } | { "reference": true, "treatment_id", "name", "owner_index", "owner_name", … } ] }],
      "no_treatments_notice": null
    }],

    "treatments": { "7": {
      "treatment_id": 7, "slug", "name", "type", "type_label",
      "timing": { "application_timing": "after_sowing", "application_days": 5 },
      "plan_key": "after_sowing", "timing_label": {…}, "timing_date_label": {…} | null,
      "requires_soil_test", "requires_expert_review", "expert_review_label",
      "advisory": "recommended", "advisory_label": {…}, "warning": null, "details_title": null, "details_unavailable": false,
      "locked": false, "locked_notice": null,   // deprecated aliases, kept for one release
      "content": {…},
      "image_urls": [...], "missing_images_count": 0,
      "fertilizer_title": null, "fertilizer_options": [{ "id", "name", "image_url", "image_missing" }], "products_note",
      "owner_finding_index": 0, "helps_problem_ids": [3], "for_problems_label": {…}
    }},

    "plan": [{ "key": "after_sowing", "label": {…},
               "items": [{ "treatment_id", "name", "timing_label", "timing_date_label", "for_problems_label" }] }],
    "plan_note": {…}, "treatments_available": true,
    "not_checked": { "title": {…}, "text": {…} },
    "soil_test_cta": { "text": {…} },
    "disclaimer": {…}
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

`treatments` is cast to `(object)`, so it is always a JSON **object** keyed by treatment id, even when empty (`{}`).

## Error responses

Every error goes through [bootstrap/app.php:41-99](../../bootstrap/app.php#L41-L99) and keeps the `status / data / pagination / message` envelope.

| Case | HTTP | `message` |
|---|---|---|
| Missing or invalid token | 401 | `Unauthenticated.` |
| Token without the `frontend` ability | 403 | `Forbidden.` |
| Inactive farmer | 403 | `User account is inactive.` |
| Non-numeric id, activity or farm of another farmer, or assessment that is a draft, on another farm, or does not exist | 404 | `Resource not found.` |
| Template does not offer Soil Assessment (activity route only) | 422 | `Validation failed.` + `errors.action` |
| Assessment found but no report yet | 404 | `No soil report has been created for this assessment yet.` |
| Database or server error | 500 | `An unexpected error occurred.` |

## Notes

1. **The assessment can come from any crop on the same farm.** Only farmer and farm must match, not the activity's crop. This is by design (see Step B).
2. **Some queries do unused work.** Building the full context (crop and variety translations) and the `newestFirst()` eager loads (results, options, historical crop) add about 6–8 queries that this endpoint never uses. It is not a bug, but it could be trimmed if this endpoint becomes hot.
3. **"Newer" and "previous" load every matching row and filter in PHP.** That is fine at normal farm-history sizes, but the cost grows with the number of assessments per farm and area scope.
4. **Only the top-level `message` follows the locale.** Everything in `data` always contains both `en` and `hi`.
