# Farmer Soil Report — Backend Implementation

This is the contract for the frontend task. It covers what was built, the routes, every response shape with real examples, the labels, the tests and the deployment steps.

The report is built from a saved Soil Assessment. It uses the farmer's own answers, the verified Soil Problem Rules, and the verified problem–treatment links. Each saved assessment has one current report; a built version never changes.

> **v2 (7 Dec 2026)** adds information-only treatments with full content, report versions with **Update report**, and a rate limit. Sections 1–10 describe v1 as built on 5 Dec 2026; where v2 changed something, the section says so and [§11](#11-v2--information-only-treatments-and-update-report) has the details.

## 1. Decisions applied

| Decision (prompt §3 / §3a) | How it is built |
|---|---|
| Both languages, one style | Every farmer-visible text in the new payloads is `{ "en": …, "hi": … }`, in both the stored snapshot and the labels added when the report is read. Dates come as the raw ISO value plus a label, e.g. `assessed_at` and `assessed_at_label: {en, hi}`. The existing Soil Assessment payloads were not restyled. |
| Evidence unlocks by any match | A link is used when its `allowed_evidence` contains **any** value in the finding's `evidence_all`. A finding displayed as *Reported* still gets a link allowed only for `suspected` when one of its matched rules was suspected. |
| Read-only crops, inactive farms | Reading a report and creating a missing one are allowed. Neither writes farm data, records usage or changes an activity. Creating or saving an assessment there still returns 409. |
| Comparison = same area only | The report is compared with the most recent earlier report on the same farm, with the same `area_scope` and an area the existing history rules treat as the same: `SoilAssessmentContext::areaApplicability()` must return `applicable`. This means:<br>• whole farm only with whole farm;<br>• a mapped crop area by its boundary;<br>• an unmapped crop area only within the same, unchanged crop cycle.<br>Anything else gives `comparison: null`. |
| One summary shape | History rows, the dialog's `latest_report`, the timeline's `soil_report_summary` and finalize's `report.summary` all use `SoilReportSummaryResource`. `changes` appears only on the timeline. |
| Plan dates only with a real anchor | Sowing timings use the crop's `sowing_date`. If that date is still ahead, the label says "(planned sowing date)". Harvest timings use the expected harvest range (`expected_harvest_date_min`/`_max`) and are shown as a range. `now`, `during_crop`, `between_seasons` and `when_needed` never get a date, and a timing without an anchor gets only its relative label. |
| Generated after commit | `finalize()` commits first; the report is built afterwards. A failure is logged with ids only, no report row is written, and finalize still returns 200 with `report.status: "failed"`. |
| Older assessments | No backfill. Assessments without a report show `status: "missing"` and `can_create: true`. **Create report** calls the generate endpoint, which builds the report from that assessment's own answers with today's knowledge base; `generated_at` shows when. |

## 2. Files

**Created**

| File | Purpose |
|---|---|
| `database/migrations/2026_12_05_134907_create_farmer_soil_reports_table.php` | The `farmer_soil_reports` table |
| `app/Models/FarmerSoilReport.php` | Model: `assessment()`, `cycle()`; array casts for `problem_ids` and `snapshot` |
| `app/Services/SoilAssessment/SoilAssessmentAnswerAdapter.php` | Saved results → evaluator input `{category: {state, option_ids}}` |
| `app/Services/SoilReport/SoilReportService.php` | `generateForAssessment()`, `generateSafely()`, `previousComparableReport()`, `newerComparableAssessment()`, `sameArea()` |
| `app/Services/SoilReport/SoilTreatmentRecommender.php` | Eligible links per finding, group order, locking, owner and references |
| `app/Services/SoilReport/SoilReportBuilder.php` | Finding order and the stored snapshot (pure assembly, no writes) |
| `app/Services/SoilReport/SoilReportTiming.php` | Plan columns, timing labels, anchored dates |
| `app/Services/SoilReport/SoilReportPresenter.php` | Summary and full report payloads, plus the fields computed when read (image URLs, dates, comparison, latest) |
| `app/Services/SoilReport/SoilReportText.php` | `{en, hi}` helpers: lang keys, translation fields, dates, joins |
| `app/Http/Resources/Account/SoilReportResource.php` | Full report |
| `app/Http/Resources/Account/SoilReportSummaryResource.php` | Summary (optionally with `changes`) |
| `lang/en/soil_report.php`, `lang/hi/soil_report.php` | Labels, notices and messages |
| `tests/Feature/SoilReportTest.php` | 18 feature tests |
| `tests/Feature/SoilReportMariaDbTest.php` | Opt-in native MariaDB check |

**Changed**

| File | Change |
|---|---|
| `app/Http/Controllers/Account/SoilAssessmentSmartActionController.php` | `finalize` adds `report`. `history` rows add `report`, loaded in one query. New `report()` and `generateReport()`. |
| `routes/api.php` | Two routes in the shared Soil Assessment group, so they exist for both the crop and the farm prefix |
| `app/Models/FarmerSoilAssessment.php` | `report(): HasOne` |
| `app/Models/SoilTreatment.php` | `scopePublished()`: setup completed, step 5, verified, active |
| `app/Services/SoilAssessment/SoilAssessmentContext.php` | The applicability logic moved unchanged into the static `areaApplicability()`, so the report can reuse it; `applicability()` delegates to it |
| `app/Services/SoilAssessment/SoilAssessmentPresenter.php` | Dialog payload adds `latest_report` |
| `app/Services/CropTimeline/FarmCropTimelinePresenter.php` | The `soil_assessment` smart action adds `soil_report_summary`, worked out once per crop cycle |
| `app/Services/SoilProblemRules/SoilProblemRuleEvaluator.php` | Output is now `findings` (with `evidence`, `evidence_all`, `matched_rules`, `supporting_option_ids`) and `not_evaluated` (with `missing_categories`). `inconclusive` was removed. |
| `tests/Feature/SoilProblemRuleEvaluatorTest.php` | Updated to the new evaluator output |
| `tests/Feature/SoilAssessmentSmartActionTest.php` | The Farm Manager finalize test now expects `['soil_assessment', 'report']` |
| `SMART_ACTIONS.md`, `docs/soil-problems-and-treatments/SOIL_PROBLEM_RULES_IMPLEMENTATION.md` | Routes, files and the evaluator output |

No packages, repositories, events or base classes were added. `farm_soil_profiles` and `farm_soil_assessments` are not used.

## 3. Database

`farmer_soil_reports` (14 columns in v1; the prompt's 13 rows list `created_at`/`updated_at` together). v2 adds `revision`, `current_slot`, `superseded_at` and `content_hash` and replaces the UNIQUE key on `farmer_soil_assessment_id`; see §11.2.

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK | |
| `farmer_soil_assessment_id` | BIGINT UNSIGNED | UNIQUE (`farmer_soil_reports_farmer_soil_assessment_id_unique`), FK `fk_farmer_soil_report_assessment` → `farmer_soil_assessments.id`, RESTRICT |
| `farm_id` | BIGINT UNSIGNED | FK → `farms.id`, RESTRICT; copied from the assessment |
| `farm_crop_cycle_id` | BIGINT UNSIGNED NULL | FK → `farm_crop_cycles.id`, SET NULL; copied from the assessment |
| `basis` | VARCHAR(20) | `assessment` (future: `soil_test`, `combined`) |
| `engine_version` | VARCHAR(20) | `1` (`SoilReportService::ENGINE_VERSION`) |
| `findings_count`, `treatments_count`, `locked_count` | SMALLINT UNSIGNED | |
| `problem_ids` | JSON | sorted problem ids |
| `snapshot` | JSON | prompt §4.2, `version: 1` |
| `generated_at`, `created_at`, `updated_at` | DATETIME(6) | |

Indexes: `idx_farmer_soil_reports_farm (farm_id, generated_at)` and `idx_farmer_soil_reports_cycle (farm_crop_cycle_id)`. On MariaDB 10.4 the JSON columns are LONGTEXT with a JSON check, as in the existing migrations.

The snapshot follows prompt §4.2, with these additions:
- each answer also stores `option_ids` and `image` (path);
- each supporting option also stores `image`.

In v1 a locked treatment stored only `short_description` as content, and no images or products. From v2 (snapshot `version: 2`) every treatment stores its full content, images and products, plus `advisory` (§11.3). Images are stored as paths and turned into URLs when the report is read.

## 4. Flow

1. **Finalize** (unchanged transaction) → `SoilReportService::generateSafely($assessment)`.
   - The adapter reads the results.
   - The evaluator runs the eligible rules.
   - The problems are loaded with their translations.
   - `SoilReportBuilder::orderFindings()` sorts by priority (critical → low), then evidence (lab_supported, reported, suspected), then the English name, then id.
   - `SoilTreatmentRecommender::recommend()` picks the treatments, and the builder assembles the snapshot.
   - The row is inserted in one small transaction.
   - If another request inserted it first (UNIQUE violation), that row is read and returned.
2. Any exception in step 1 is logged as `Soil report generation failed.` with `farmer_soil_assessment_id` and `exception_type` only. It returns null, and the response says `failed`.
3. **Treatment eligibility:**
   - the link is verified and active;
   - the treatment is published;
   - `allowed_evidence` ∩ `evidence_all` is not empty.

   Groups appear in the order `confirmation, primary, supportive, alternative, preventive`. Inside a group, links are ordered by `sort_order`, then id. Fertilizer options are published fertilizers only, ordered by id, and never carry quantities.
4. **Locked** (v1) means `requires_soil_test` and no finding using the treatment has `lab_supported`. Locked treatments show the name, timing, flags and short description. They have no guidance, images or products, and they are left out of the plan. **v2:** the same condition now gives `advisory: "information_only"`, with full content, images, products and a warning; they are still left out of the plan (§11.3–11.4).
5. **Each treatment is described once**, under the first finding (in display order) that uses it, its *owner*. Other findings show a reference: `{reference: true, treatment_id, name, timing_label, owner_index, owner_name}`.
6. **When the report is read:**
   - Image URLs are resolved. A missing file gives `image_url: null` and `image_missing: true`; treatment images give `image_urls` plus `missing_images_count`.
   - Plan dates come from the crop's current cycle.
   - The comparison is worked out.
   - `is_latest`, `latest_report` and `older_notice` are filled.

## 5. Routes

All routes sit in the existing account group (`auth:user`, `abilities:frontend`, `user.active`) and under both Soil Assessment prefixes:

| Method | Path | Name |
|---|---|---|
| GET | `/api/account/crop-activities/{activity}/smart-actions/soil-assessment/history/{assessment}/report` | `account.crop-activities.smart-actions.soil-assessment.history.report.show` |
| POST | `/api/account/crop-activities/{activity}/smart-actions/soil-assessment/history/{assessment}/report` | `account.crop-activities.smart-actions.soil-assessment.history.report.store` |
| GET | `/api/account/farms/{farm}/soil-assessment/history/{assessment}/report` | `account.farms.soil-assessment.history.report.show` |
| POST | `/api/account/farms/{farm}/soil-assessment/history/{assessment}/report` | `account.farms.soil-assessment.history.report.store` |

The paths use the existing `history/{assessment}` segment (as `history.show` and `history.photos.show` do) instead of the prompt's illustrative `/assessments/{assessment}`. `{assessment}` must be a completed assessment of the farmer, found through the same lookup as `history/{assessment}`. Another farmer's id, a draft id or an unknown id gives the standard 404 (`Resource not found.`).

These existing endpoints gained a field:

| Endpoint | New field |
|---|---|
| `GET …/soil-assessment` (dialog) | `latest_report`: summary or null |
| `GET …/soil-assessment/history` | `report` on every row (summary, no `changes`) |
| `POST …/drafts/{draft}/finalize` | `report: {status, id, message, summary}` |
| `GET /api/account/farm-crops/{id}/timeline` | `soil_report_summary` on the `soil_assessment` smart action: summary with `changes`, or null |

## 6. JSON examples

These were captured from the test scenario in `SoilReportTest` (with factory data). The crop was sown on 1 Nov 2026, with expected harvest from 9 Feb to 1 Mar 2027. The scenario has:
- **problems:** Waterlogging (high), Soil Compaction (medium) and Salinity (critical);
- **treatments:** Gypsum test (needs a soil test), Field drainage (allowed for `suspected` only), Deep ploughing (for both problems) and Add organic matter (with a Compost product).

Ids are test database ids, and slugs are random factory words. Long parts are shortened with `// …` comments.

### 6.1 Finalize — ready

The existing fields (`activity`, `stats`, `current_stage_id`, `section`, `soil_assessment`) are unchanged; `report` comes last. The Farm Manager route has `soil_assessment` and `report` only.

```jsonc
{
  "status": true,
  "data": {
    "activity": { /* unchanged */ }, "stats": { /* unchanged */ }, "current_stage_id": 1, "section": { /* unchanged */ },
    "soil_assessment": { /* unchanged */ },
    "report": {
      "status": "ready",
      "id": 1,
      "message": null,
      "summary": {
        "assessment_id": 1, "report_id": 1, "status": "ready",
        "assessed_at": "2026-11-24T06:00:00+00:00", "assessed_at_label": { "en": "24 Nov 2026", "hi": "24 नव. 2026" },
        "area_scope": "crop_area", "area_label": { "en": "Crop area", "hi": "फसल क्षेत्र" },
        "generated_at": "2026-11-24T06:00:00+00:00", "generated_at_label": { "en": "24 Nov 2026", "hi": "24 नव. 2026" },
        "findings_count": 2, "treatments_count": 4, "locked_count": 1,
        "summary_label": { "en": "2 problems found", "hi": "2 समस्याएँ मिलीं" },
        "top_findings": [
          { "soil_problem_id": 1, "name": { "en": "Waterlogging", "hi": "जलभराव" }, "evidence": "reported",
            "evidence_label": { "en": "Reported by you", "hi": "आपके द्वारा बताया गया" }, "image_url": null, "image_missing": true },
          { "soil_problem_id": 2, "name": { "en": "Soil Compaction", "hi": "मिट्टी का संघनन" }, "evidence": "reported",
            "evidence_label": { "en": "Reported by you", "hi": "आपके द्वारा बताया गया" },
            "image_url": "/storage/soil-problems/compaction.jpg", "image_missing": false }
        ],
        "more_count": 0,
        "can_create": false
      }
    }
  },
  "pagination": null,
  "message": "Soil assessment saved."
}
```

### 6.2 Finalize — failed (the assessment is saved)

```json
"report": {
  "status": "failed",
  "id": null,
  "message": {
    "en": "We could not prepare the soil report. Your assessment is saved; please try again.",
    "hi": "हम मिट्टी की रिपोर्ट तैयार नहीं कर सके। आपका आकलन सहेजा गया है; कृपया फिर से कोशिश करें।"
  },
  "summary": {
    "assessment_id": 3, "report_id": null, "status": "missing",
    "assessed_at": "2026-11-26T06:00:00+00:00", "assessed_at_label": { "en": "26 Nov 2026", "hi": "26 नव. 2026" },
    "area_scope": "crop_area", "area_label": { "en": "Crop area", "hi": "फसल क्षेत्र" },
    "generated_at": null, "generated_at_label": null,
    "findings_count": null, "treatments_count": null, "locked_count": null,
    "summary_label": { "en": "No report yet", "hi": "अभी कोई रिपोर्ट नहीं" },
    "top_findings": [], "more_count": 0, "can_create": true
  }
}
```

The top-level `status` is still `true` and the HTTP status is 200. **Try again** calls `POST …/history/{assessment}/report`.

### 6.3 Summary fields (all places)

| Field | Notes |
|---|---|
| `assessment_id`, `report_id` | `report_id` is null when missing |
| `status` | `ready` or `missing` |
| `assessed_at`, `assessed_at_label` | ISO + `{en, hi}` (India time) |
| `area_scope`, `area_label` | `farm` or `crop_area` |
| `generated_at`, `generated_at_label` | null when missing |
| `findings_count`, `treatments_count`, `locked_count` | null when missing |
| `summary_label` | "2 problems found" / "1 problem found" / "No problems found" / "No report yet" |
| `top_findings` | first three in report order: `soil_problem_id`, `name`, `evidence`, `evidence_label`, `image_url`, `image_missing` |
| `more_count` | findings after the first three |
| `can_create` | true when the report is missing |
| `changes` | **timeline only**: `{since, since_label, added[], removed[]}` or null |

### 6.4 Timeline `soil_report_summary` — with changes

This is on the `soil_assessment` entry of the activity's `smart_actions`. It is null when the crop has no saved assessment.

```json
{
  "assessment_id": 2, "report_id": 2, "status": "ready",
  "assessed_at": "2026-11-25T06:00:00+00:00", "assessed_at_label": { "en": "25 Nov 2026", "hi": "25 नव. 2026" },
  "area_scope": "crop_area", "area_label": { "en": "Crop area", "hi": "फसल क्षेत्र" },
  "generated_at": "2026-11-25T06:00:00+00:00", "generated_at_label": { "en": "25 Nov 2026", "hi": "25 नव. 2026" },
  "findings_count": 3, "treatments_count": 4, "locked_count": 1,
  "summary_label": { "en": "3 problems found", "hi": "3 समस्याएँ मिलीं" },
  "top_findings": [
    { "soil_problem_id": 3, "name": { "en": "Salinity", "hi": "लवणता" }, "evidence": "suspected",
      "evidence_label": { "en": "Possible", "hi": "संभावित" }, "image_url": null, "image_missing": false },
    { "soil_problem_id": 1, "name": { "en": "Waterlogging", "hi": "जलभराव" }, "evidence": "reported",
      "evidence_label": { "en": "Reported by you", "hi": "आपके द्वारा बताया गया" }, "image_url": null, "image_missing": true },
    { "soil_problem_id": 2, "name": { "en": "Soil Compaction", "hi": "मिट्टी का संघनन" }, "evidence": "reported",
      "evidence_label": { "en": "Reported by you", "hi": "आपके द्वारा बताया गया" },
      "image_url": "/storage/soil-problems/compaction.jpg", "image_missing": false }
  ],
  "more_count": 0,
  "can_create": false,
  "changes": {
    "since": "2026-11-24T06:00:00+00:00",
    "since_label": { "en": "24 Nov 2026", "hi": "24 नव. 2026" },
    "added": [ { "soil_problem_id": 3, "name": { "en": "Salinity", "hi": "लवणता" } } ],
    "removed": []
  }
}
```

`changes` is null when there is no earlier comparable report. `image_missing: false` with `image_url: null` means the problem has no image; `image_missing: true` means its file is gone.

### 6.5 Timeline `soil_report_summary` — assessment without a report

```json
{
  "assessment_id": 2, "report_id": null, "status": "missing",
  "assessed_at": "2026-11-25T06:00:00+00:00", "assessed_at_label": { "en": "25 Nov 2026", "hi": "25 नव. 2026" },
  "area_scope": "crop_area", "area_label": { "en": "Crop area", "hi": "फसल क्षेत्र" },
  "generated_at": null, "generated_at_label": null,
  "findings_count": null, "treatments_count": null, "locked_count": null,
  "summary_label": { "en": "No report yet", "hi": "अभी कोई रिपोर्ट नहीं" },
  "top_findings": [], "more_count": 0, "can_create": true, "changes": null
}
```

### 6.6 Dialog `latest_report`

`GET …/soil-assessment` adds `latest_report` after `saved`. It holds the summary (without `changes`) of this crop's latest applicable saved assessment, also while a new draft is open, and is null before the first one.

```jsonc
{
  "status": true,
  "data": {
    "state": "saved", /* … existing fields … */ "saved": { /* … */ },
    "latest_report": { "assessment_id": 2, "report_id": 2, "status": "ready", /* … summary fields … */ "can_create": false },
    "previous": { /* … */ }, "history": { /* … */ } /* … */
  },
  "pagination": null,
  "message": "…"
}
```

### 6.7 History rows

Each row keeps its existing fields and adds `report`:

```jsonc
{
  "status": true,
  "data": [
    { "id": 2, /* … existing assessment fields … */
      "report": { "assessment_id": 2, "report_id": 2, "status": "ready", "findings_count": 3,
        "summary_label": { "en": "3 problems found", "hi": "3 समस्याएँ मिलीं" }, "can_create": false /* … summary fields … */ } },
    { "id": 1, /* … */
      "report": { "assessment_id": 1, "report_id": null, "status": "missing", "findings_count": null,
        "summary_label": { "en": "No report yet", "hi": "अभी कोई रिपोर्ट नहीं" }, "can_create": true /* … */ } }
  ],
  "pagination": { "current_page": 1, "last_page": 1, "per_page": 10, "total": 2, "from": 1, "to": 2, "next_page_url": null, "prev_page_url": null },
  "message": "Soil assessment history retrieved successfully."
}
```

### 6.8 Full report

`GET …/history/{assessment}/report` returns 200 with message `Soil report retrieved successfully.`. The example is the second assessment: Soil Colour was answered "Don't Know", and a white crust was added. It shows a comparison, the missing-answers notice, a locked treatment and a reference.

```jsonc
{
  "status": true,
  "data": {
    "id": 2, "assessment_id": 2, "basis": "assessment", "engine_version": "1",
    "title": { "en": "Your soil report", "hi": "आपकी मिट्टी की रिपोर्ट" },
    "generated_at": "2026-11-25T06:00:00+00:00", "generated_at_label": { "en": "25 Nov 2026", "hi": "25 नव. 2026" },
    "assessed_at": "2026-11-25T06:00:00+00:00", "assessed_at_label": { "en": "25 Nov 2026", "hi": "25 नव. 2026" },
    "assessed_at_time_label": { "en": "25 Nov 2026, 11:30 AM", "hi": "25 नव. 2026, 11:30 दोपहर" },
    "area_scope": "crop_area", "area_label": { "en": "Crop area", "hi": "फसल क्षेत्र" },
    "is_latest": true, "latest_report": null, "older_notice": null,
    "counts": { "findings": 3, "treatments": 4, "locked": 1 },
    "summary_label": { "en": "3 problems found", "hi": "3 समस्याएँ मिलीं" },
    "basis_note": { "en": "Based on your answers. No soil test was used, so problems are possible or reported by you, not measured.", "hi": "…" },
    "answers": [
      // six entries in question order; two shown
      { "category": "soil_color", "label": { "en": "Soil Colour", "hi": "मिट्टी का रंग" },
        "value": { "en": "Don't Know", "hi": "पता नहीं" }, "option_ids": [26],
        "image_key": "soil_color_unknown", "image_url": null, "image_missing": false },
      { "category": "soil_problems", "label": { "en": "Soil Problems", "hi": "मिट्टी की समस्याएँ" },
        "value": { "en": "Hard Soil, White Surface Deposits, Waterlogging", "hi": "कठोर मिट्टी, मिट्टी पर सफेद परत, जलभराव" },
        "option_ids": [49, 50, 51], "image_key": "soil_problems_soil_compaction",
        "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg", "image_missing": false }
    ],
    "comparison": {
      "report_id": 1, "assessment_id": 1,
      "since": "2026-11-24T06:00:00+00:00", "since_label": { "en": "24 Nov 2026", "hi": "24 नव. 2026" },
      "title": { "en": "Compared with your assessment on 24 Nov 2026", "hi": "24 नव. 2026 के आपके आकलन से तुलना" },
      "labels": { "added": { "en": "New", "hi": "नई" }, "removed": { "en": "No longer found", "hi": "अब नहीं मिली" },
        "still": { "en": "Still found", "hi": "अब भी मिली" } },
      "added": [ { "soil_problem_id": 3, "name": { "en": "Salinity", "hi": "लवणता" } } ],
      "removed": [],
      "still": [ { "soil_problem_id": 1, "name": { "en": "Waterlogging", "hi": "जलभराव" } },
                 { "soil_problem_id": 2, "name": { "en": "Soil Compaction", "hi": "मिट्टी का संघनन" } } ]
    },
    "missing_categories": ["soil_color"],
    "missing_notice": {
      "en": "Soil Colour: you answered “Don’t Know” or skipped. Answering in your next assessment may find more.",
      "hi": "मिट्टी का रंग: आपने “पता नहीं” चुना या प्रश्न छोड़ दिया। अगले आकलन में उत्तर देने से और जानकारी मिल सकती है।"
    },
    "no_findings": null,
    "findings": [
      {
        "index": 0, "soil_problem_id": 3, "slug": "nisi-eius",
        "name": { "en": "Salinity", "hi": "लवणता" },
        "type": "physical", "type_label": { "en": "Physical", "hi": "भौतिक" },
        "priority": "critical", "priority_label": { "en": "Critical priority", "hi": "अति आवश्यक" },
        "evidence": "suspected", "evidence_label": { "en": "Possible", "hi": "संभावित" }, "evidence_all": ["suspected"],
        "matched_rules": [ { "id": 4, "version": 1, "evidence": "suspected" } ],
        "supporting_options": [
          { "id": 50, "category": "soil_problems", "category_label": { "en": "Soil Problems", "hi": "मिट्टी की समस्याएँ" },
            "name": { "en": "White Surface Deposits", "hi": "मिट्टी पर सफेद परत" },
            "image_url": "/images/soil-assessment/soil-problems/white-surface-deposits.jpg", "image_missing": false }
        ],
        "content": { "short_description": { "en": null, "hi": null }, "possible_causes": { "en": null, "hi": null },
          "crop_impact": { "en": null, "hi": null }, "identification_signs": { "en": null, "hi": null },
          "confirmation_guidance": { "en": null, "hi": null } },
        "image_url": null, "image_missing": false,
        "treatments_count": 0, "treatment_groups": [],
        "no_treatments_notice": { "en": "No verified treatment is available for this problem yet. Ask your local agriculture expert.", "hi": "…" }
      },
      {
        "index": 1, "soil_problem_id": 1, "name": { "en": "Waterlogging", "hi": "जलभराव" },
        "priority": "high", "evidence": "reported", "evidence_label": { "en": "Reported by you", "hi": "आपके द्वारा बताया गया" },
        "evidence_all": ["reported", "suspected"],
        "matched_rules": [ { "id": 1, "version": 1, "evidence": "reported" }, { "id": 2, "version": 1, "evidence": "suspected" } ],
        "image_url": null, "image_missing": true, "treatments_count": 3, "no_treatments_notice": null,
        // … slug, type, labels, supporting_options, content as above …
        "treatment_groups": [
          { "recommendation_type": "confirmation",
            "label": { "en": "Confirm first", "hi": "पहले पुष्टि करें" }, "help": { "en": "Check before treating.", "hi": "उपचार से पहले जाँच करें।" },
            "items": [
              { "reference": false, "treatment_id": 1, "slug": "ut-dolores-nemo",
                "name": { "en": "Gypsum test", "hi": "जिप्सम जांच" }, "type": "organic", "type_label": { "en": "Organic", "hi": "जैविक पदार्थ" },
                "timing": { "application_timing": "immediate", "application_days": null }, "plan_key": "now",
                "timing_label": { "en": "Now", "hi": "अभी" }, "timing_date_label": null,
                "requires_soil_test": true, "requires_expert_review": false, "expert_review_label": null,
                "locked": true,
                "locked_notice": { "en": "How to apply is shown after a soil test confirms this problem.", "hi": "मिट्टी जांच से इस समस्या की पुष्टि होने के बाद उपयोग का तरीका दिखाया जाएगा।" },
                "content": { "short_description": { "en": "Gypsum test summary", "hi": "जिप्सम जांच summary" } },
                "image_urls": [], "missing_images_count": 0, "fertilizer_options": [], "products_note": null,
                "owner_finding_index": 1, "helps_problem_ids": [1],
                "for_problems_label": { "en": "For: Waterlogging", "hi": "इनके लिए: जलभराव" } }
            ] },
          { "recommendation_type": "primary",
            "label": { "en": "Main treatment", "hi": "मुख्य उपचार" }, "help": { "en": "Start here.", "hi": "यहाँ से शुरू करें।" },
            "items": [
              { "reference": false, "treatment_id": 2, "name": { "en": "Field drainage", "hi": "खेत से पानी की निकासी" },
                "timing": { "application_timing": "before_sowing", "application_days": 10 }, "plan_key": "before_sowing",
                "timing_label": { "en": "10 days before sowing", "hi": "बुवाई से 10 दिन पहले" },
                "timing_date_label": { "en": "Around 22 Oct 2026", "hi": "लगभग 22 अक्टू. 2026" },
                "locked": false, "locked_notice": null,
                "content": { "short_description": { "en": "Field drainage summary", "hi": "…" },
                  "description": { "en": "Example treatment description", "hi": "…" }, "benefits": { "en": null, "hi": null },
                  "application_guidance": { "en": "Field drainage guidance", "hi": "…" },
                  "precautions": { "en": null, "hi": null }, "expected_improvement": { "en": null, "hi": null } },
                "image_urls": ["/storage/soil-treatments/drainage.jpg"], "missing_images_count": 1
                // … other card fields as in the locked example …
              }
            ] },
          { "recommendation_type": "supportive",
            "label": { "en": "Also helps", "hi": "यह भी मदद करता है" }, "help": { "en": "Use together with the main treatment.", "hi": "मुख्य उपचार के साथ उपयोग करें।" },
            "items": [
              { "reference": false, "treatment_id": 3, "name": { "en": "Deep ploughing", "hi": "गहरी जुताई" },
                "timing_label": { "en": "Between seasons", "hi": "दो मौसमों के बीच" }, "timing_date_label": null,
                "requires_expert_review": true, "expert_review_label": { "en": "Ask an expert first", "hi": "पहले विशेषज्ञ से सलाह लें" },
                "helps_problem_ids": [1, 2], "for_problems_label": { "en": "For: Waterlogging, Soil Compaction", "hi": "इनके लिए: जलभराव, मिट्टी का संघनन" }
                // … other card fields …
              }
            ] }
        ]
      },
      {
        "index": 2, "soil_problem_id": 2, "name": { "en": "Soil Compaction", "hi": "मिट्टी का संघनन" }, "treatments_count": 2,
        // … other finding fields …
        "treatment_groups": [
          { "recommendation_type": "primary", "label": { "en": "Main treatment", "hi": "मुख्य उपचार" }, "help": { /* … */ },
            "items": [
              { "reference": true, "treatment_id": 3, "name": { "en": "Deep ploughing", "hi": "गहरी जुताई" },
                "timing_label": { "en": "Between seasons", "hi": "दो मौसमों के बीच" },
                "owner_index": 1, "owner_name": { "en": "Waterlogging", "hi": "जलभराव" } }
            ] },
          { "recommendation_type": "preventive", "label": { "en": "To prevent it again", "hi": "दोबारा होने से रोकने के लिए" }, "help": { /* … */ },
            "items": [ { "reference": false, "treatment_id": 4 /* … full card … */ } ] }
        ]
      }
    ],
    "treatments": {
      // keyed by treatment id, in order of first use; the same cards as the owner items above
      "1": { /* Gypsum test */ }, "2": { /* Field drainage */ }, "3": { /* Deep ploughing */ },
      "4": { "treatment_id": 4, "name": { "en": "Add organic matter", "hi": "जैविक पदार्थ डालें" },
        "timing": { "application_timing": "at_harvest", "application_days": null }, "plan_key": "at_harvest",
        "timing_label": { "en": "At harvest", "hi": "कटाई के समय" },
        "timing_date_label": { "en": "Between 9 Feb and 1 Mar 2027", "hi": "9 फ़र. से 1 मार्च 2027 के बीच" },
        "locked": false, "image_urls": [], "missing_images_count": 0,
        "fertilizer_options": [ { "id": 1, "name": { "en": "Compost", "hi": "कम्पोस्ट" }, "image_url": "/storage/fertilizers/compost.jpg", "image_missing": false } ],
        "products_note": { "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.", "hi": "…" },
        "owner_finding_index": 2, "helps_problem_ids": [2], "for_problems_label": { "en": "For: Soil Compaction", "hi": "इनके लिए: मिट्टी का संघनन" }
        // … other card fields …
      }
    },
    "plan": [
      { "key": "before_sowing", "label": { "en": "Before sowing", "hi": "बुवाई से पहले" },
        "items": [ { "treatment_id": 2, "name": { "en": "Field drainage", "hi": "खेत से पानी की निकासी" },
          "timing_label": { "en": "10 days before sowing", "hi": "बुवाई से 10 दिन पहले" },
          "timing_date_label": { "en": "Around 22 Oct 2026", "hi": "लगभग 22 अक्टू. 2026" },
          "for_problems_label": { "en": "For: Waterlogging", "hi": "इनके लिए: जलभराव" } } ] },
      { "key": "at_harvest", "label": { "en": "At harvest", "hi": "कटाई के समय" },
        "items": [ { "treatment_id": 4, "name": { "en": "Add organic matter", "hi": "जैविक पदार्थ डालें" },
          "timing_label": { "en": "At harvest", "hi": "कटाई के समय" },
          "timing_date_label": { "en": "Between 9 Feb and 1 Mar 2027", "hi": "9 फ़र. से 1 मार्च 2027 के बीच" },
          "for_problems_label": { "en": "For: Soil Compaction", "hi": "इनके लिए: मिट्टी का संघनन" } } ] },
      { "key": "between_seasons", "label": { "en": "Between seasons", "hi": "दो मौसमों के बीच" },
        "items": [ { "treatment_id": 3, "name": { "en": "Deep ploughing", "hi": "गहरी जुताई" },
          "timing_label": { "en": "Between seasons", "hi": "दो मौसमों के बीच" }, "timing_date_label": null,
          "for_problems_label": { "en": "For: Waterlogging, Soil Compaction", "hi": "इनके लिए: जलभराव, मिट्टी का संघनन" } } ] }
    ],
    "plan_note": { "en": "Each treatment appears once, even if it helps more than one problem. Nothing is added to your timeline unless you choose to.", "hi": "…" },
    "treatments_available": true,
    "not_checked": { "title": { "en": "Not checked in this report", "hi": "इस रिपोर्ट में जाँच नहीं हुई" },
      "text": { "en": "Nitrogen, phosphorus, potassium, pH and organic carbon cannot be judged from what you see. A soil test measures them and unlocks treatments that need it.", "hi": "…" } },
    "disclaimer": { "en": "A guide based on your observations and verified farming rules, not a laboratory result. This report is saved with your assessment of 25 Nov 2026 and does not change later.", "hi": "…" }
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

The planned sowing date variant gives `"timing_date_label": { "en": "Around 30 Nov 2026 (planned sowing date)", … }` when the sowing date is still ahead.

The older report (the first assessment) of the same area shows:

```json
"is_latest": false,
"latest_report": { "assessment_id": 2, "report_id": 2 },
"older_notice": {
  "en": "Older report from your assessment on 24 Nov 2026. Your field may have changed since then.",
  "hi": "24 नव. 2026 के आकलन की पुरानी रिपोर्ट। तब से आपका खेत बदल सकता है।"
},
"comparison": null
```

`latest_report.report_id` is null when the newer assessment has no report yet.

### 6.9 Full report — no findings

```jsonc
{
  "status": true,
  "data": {
    // … header fields as above …
    "counts": { "findings": 0, "treatments": 0, "locked": 0 },
    "summary_label": { "en": "No problems found", "hi": "कोई समस्या नहीं मिली" },
    "comparison": null, "missing_categories": [], "missing_notice": null,
    "no_findings": {
      "title": { "en": "No problems found from your answers", "hi": "आपके उत्तरों से कोई समस्या नहीं मिली" },
      "text": { "en": "This does not mean your soil is fully healthy. It means nothing you saw points to a known problem.",
                "hi": "इसका मतलब यह नहीं कि आपकी मिट्टी पूरी तरह स्वस्थ है। इसका मतलब है कि आपने जो देखा, वह किसी ज्ञात समस्या की ओर इशारा नहीं करता।" }
    },
    "findings": [], "treatments": {}, "plan": [], "treatments_available": true
    // … plan_note, not_checked, disclaimer …
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

When the treatment tables are missing, `treatments_available` is `false` and each finding has `treatment_groups: []`. Its `no_treatments_notice` is then `{ "en": "Treatments are not available yet.", … }`.

### 6.10 Generate — 201 and 200

`POST …/history/{assessment}/report` returns the same full report as 6.8:

```jsonc
// HTTP 201: created now
{ "status": true, "data": { "id": 3, "assessment_id": 1, "is_latest": false, "latest_report": { "assessment_id": 2, "report_id": 2 } /* … full report … */ },
  "pagination": null, "message": "Soil report created successfully." }

// HTTP 200: it already existed (no new row)
{ "status": true, "data": { "id": 3, "assessment_id": 1 /* … the same report … */ },
  "pagination": null, "message": "This assessment already has a soil report." }
```

### 6.11 404 — no report yet

`GET …/history/{assessment}/report` for a saved assessment without a report:

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "No soil report has been created for this assessment yet."
}
```

The Hindi message is "इस आकलन के लिए अभी तक मिट्टी की रिपोर्ट नहीं बनी है।". The language follows the request locale (`X-Locale`); every `{en, hi}` field is always in both. An unknown, draft or other farmer's assessment gets the standard `"Resource not found."` 404.

## 7. Localization keys

The keys live in `lang/en/soil_report.php` and `lang/hi/soil_report.php`:

| Key | Purpose |
|---|---|
| `messages.retrieved`, `messages.generated`, `messages.existing`, `messages.not_found`, `messages.failed` | Envelope messages and the finalize failure |
| `title` | "Your soil report" |
| `evidence.reported`, `evidence.suspected`, `evidence.lab_supported` | Reported by you / Possible / Confirmed by soil test |
| `priorities.low`, `.medium`, `.high`, `.critical` | Priority labels |
| `groups.{confirmation,primary,supportive,alternative,preventive}.label` / `.help` | Group headings and help lines |
| `plan.{now,before_sowing,at_sowing,after_sowing,during_crop,before_harvest,at_harvest,after_harvest,between_seasons,when_needed}` | Plan columns and broad timing labels |
| `plan_note` | Under the plan |
| `relative.{before_sowing,after_sowing,before_harvest,after_harvest}` | "10 days before sowing" (plural forms) |
| `dates.around`, `dates.around_planned`, `dates.between` | Anchored date labels |
| `summary.found` (`{0}`/`{1}`/`[2,*]`), `summary.missing` | Count labels |
| `comparison.title`, `.added`, `.removed`, `.still` | Comparison |
| `missing_notice`, `and` | Missing-answers sentence |
| `basis_note` | "Based on your answers…" |
| `no_findings.title`, `no_findings.text` | No-findings card |
| `locked` (removed in v2, see §11.7), `expert_review`, `products_note`, `for_problems` | Treatment card |
| `no_treatments`, `treatments_unavailable` | Finding without treatments |
| `not_checked.title`, `not_checked.text`, `disclaimer`, `older_report` | Footer and older-report notice |

The report also reuses existing labels: `soil_assessment.areas.*`, `soil_assessment.steps.*`, `soil_assessment.not_answered`, `soil_problems.problem_types.*` and `soil_treatments.types.*`.

## 8. Tests and results

`tests/Feature/SoilReportTest.php` has 18 tests covering prompt §9:

| §9 | Tests |
|---|---|
| 1 Generation | Finalize creates the report (finalize keys pinned). A forced failure gives `failed` while the assessment stays saved, logged with ids only; then 404, 201, 200 and one row. A concurrent insert (UNIQUE violation) returns the other request's report. |
| 2 Evaluation | Only verified, active rules (inactive and pending ignored). One finding per problem with all matched rules. Don't Know, skipped, No Problem and Other. `missing_categories` in question order. |
| 3 Treatments | Group order. A link allowed for `suspected` only is used on a Reported finding. Inactive, pending, lab-only and unpublished links are excluded. Locked hides guidance, images and products. Expert flag. Owner and reference. Only published fertilizers. Missing tables give `treatments_available: false`. |
| 4 Immutability | Renaming problems and treatments and disabling links, rules and timings leaves the report output identical |
| 5 Comparison | added / removed / still. None for the first report. Another unmapped crop and whole-farm vs crop-area are not compared. The same crop is compared again later. Older report → `latest_report` + `older_notice`. |
| 6 Summaries | Timeline summary with changes, then missing with `can_create`. Same query count with one or two Soil Assessment activities. History rows with and without a report in **one** report query. Dialog `latest_report` also while a draft is open. |
| 7 Ownership | Another farmer gets 404 on both prefixes. Draft ids get 404. Read-only crops and inactive farms can read and create, with the activity, assessment and usage unchanged, while new drafts still get 409. |
| 8 Resource | `{en, hi}` labels and the Hindi envelope message. Plan column order and anchored, range and planned dates. Missing image flags. |
| 9 Regressions | Below |

Results (run on 5 Dec 2026, SQLite in memory unless noted):

- `tests/Feature/SoilReportTest.php`: **18 passed (673 assertions)**.
- `tests/Feature/SoilReportMariaDbTest.php` with `SOIL_REPORT_MARIADB=1`: **1 passed (183 assertions)** on native MariaDB 10.4.
  - It copies the local schema (no data) into a randomly named database and runs the migration's `up()`.
  - It checks report generation, the comparison queries, microsecond `generated_at`, the UNIQUE assessment id, JSON validation, RESTRICT on the assessment, SET NULL on the crop cycle, and `down()`.
  - It then drops the database; a check afterwards showed none left behind.
  - Without the variable, the test is skipped.
- Regression (Soil Assessment smart action, timeline, Crop Details/Farm Crop, farmer Soil Assessment, cleanup/refactor/legacy migrations, Soil Assessment Types, Soil Problems, Soil Treatments, Soil Problem Rules and evaluator, Soil Test and extraction, Field Layout, Sowing Method, template timeline builder, smart timeline preview, Soil Management seeder, rule logic unit tests, plus the two new files): **763 passed, 5 skipped (the opt-in MariaDB tests), 1 failed (7335 assertions)**.
  - The one failure is `FarmerSmartTimelinePreviewTest` › "missing source relationships are diagnosed without creating estimates or activities".
  - It is not caused by this work. Commit `101260e` (25 Nov, "crop timeline") changed `FarmerSmartTimelineGenerator` so that a stage timeline without a source is eligible. The test, last changed on 21 Nov, still expects it to be dropped.
  - Neither file is changed in the working tree, and the generator uses no Soil Assessment or Soil Report code.
- `vendor/bin/pint --dirty --format agent`: passed. No static analysis tool is installed (no PHPStan, Larastan or Psalm).
- `php artisan route:list --path=soil-assessment/history`: the four report routes above.
- The full application suite was not run here; run `php artisan test --compact`.

Commands:

```powershell
php artisan test --compact tests/Feature/SoilReportTest.php
$env:SOIL_REPORT_MARIADB = '1'; php artisan test --compact tests/Feature/SoilReportMariaDbTest.php; Remove-Item Env:SOIL_REPORT_MARIADB
```

## 9. Deployment notes

1. Run `php artisan migrate`. It creates only `farmer_soil_reports`; the migration was checked on native MariaDB 10.4 in an isolated database, but **has not been applied to the local `bhoomitraa` database**.
2. **No backfill job.** Existing saved assessments have no report. The timeline, history and dialog show `status: "missing"` and `can_create: true`, and **Create report** (`POST …/report`) builds one on demand.
3. **Reports reflect the knowledge base on the day they are created.** In the local database there are no Soil Problem Rules yet, and all 159 problem–treatment links are pending and inactive. Until admins add and verify rules and links, reports will show "No problems found" and no treatments. A report created before that does not update later; the farmer saves a new assessment to get a new report.
4. Images: report problem, treatment and fertilizer images are read from their existing disks (`public` by default). A removed file shows `image_missing: true` instead of a broken link.
5. Nothing else changes for existing clients. The new fields are additive, and the Farm Manager finalize response now has `report` after `soil_assessment`.

## 10. Open questions

1. **Generate route throttling.** Resolved in v2: `throttle:soil-report` (§11.5).
2. **Recreating a report.** Resolved in v2: **Update report** adds a new version and keeps the old one (§11).
3. **Lab evidence.** `lab_supported` and the `soil_test`/`combined` bases stay closed until the Soil Test interpretation registry is approved; locking already reacts to `lab_supported` when it appears.
4. **Route path.** The prompt's illustrative `/assessments/{assessment}/report` became `/history/{assessment}/report`, to match the existing `history/{assessment}` routes. The frontend should use the paths in §5.
5. **Missing Hindi text.** A text field with no Hindi translation shows the English text in `hi` (`SoilReportText::field`). Locally, all 51 problems and 61 treatments have English and Hindi short descriptions, so this matters only for content added later.

## 11. v2 — information-only treatments and Update report

Built on 7 Dec 2026 from [change-request/claude-code-prompt-soil-report-v2-backend.md](change-request/claude-code-prompt-soil-report-v2-backend.md), with the eight decisions approved the same day. The existing services were changed in place (no parallel services), the new fields are additive, and no packages were added.

### 11.1 What changed

| Area | v1 | v2 |
|---|---|---|
| Treatment that needs a soil test, without lab evidence | `locked`: name, timing, flags and short description only | `advisory: "information_only"`: full content, images and products, plus a warning. Still left out of the plan. |
| Other treatments | — | `advisory: "recommended"` |
| Report per assessment | One, never changed | Versions. **Update report** rebuilds from the same answers with today's verified knowledge; a different result becomes revision `n + 1` and the previous one is kept, superseded. Only the current version is shown, summarised and compared. |
| Snapshot / engine | `version: 1` / `engine_version: "1"` | `version: 2` / `engine_version: "2"` |
| Rate limit on report writes | None | Named limiter `soil-report`: 6 a minute per farmer, shared by create and update on both prefixes |
| Texts | `locked`, old `not_checked.text` and `disclaimer` | New keys and wording, §11.7 |

### 11.2 Migration

`database/migrations/2026_12_07_043613_add_versions_to_farmer_soil_reports_table.php` adds four columns (18 in total):

| Column | Type | Notes |
|---|---|---|
| `revision` | SMALLINT UNSIGNED, default 1 | After `farm_crop_cycle_id`. 1, 2, 3… per assessment |
| `current_slot` | TINYINT UNSIGNED NULL | `1` (`FarmerSoilReport::CURRENT`) on the current version, NULL on superseded ones |
| `superseded_at` | DATETIME(6) NULL | When a newer version replaced this one |
| `content_hash` | CHAR(64) NOT NULL | After `snapshot`. SHA-256 of the canonical snapshot (§11.3) |

Keys:

- **Added** UNIQUE `uq_farmer_soil_report_current (farmer_soil_assessment_id, current_slot)`: one current version per assessment. NULL may repeat, so any number of superseded versions is allowed.
- **Added** UNIQUE `uq_farmer_soil_report_revision (farmer_soil_assessment_id, revision)`. The change request asked for a plain INDEX; it was made UNIQUE as approved.
- **Dropped** `farmer_soil_reports_farmer_soil_assessment_id_unique`. The new keys are added first: both start with the assessment id, so they keep backing the foreign key `fk_farmer_soil_report_assessment`, which MariaDB requires an index for.

Backfill: every existing row gets `revision = 1`, `current_slot = 1`, `superseded_at = NULL` and `content_hash` computed from its stored snapshot (in chunks of 100); then `content_hash` becomes NOT NULL. The hash function is copied into the migration, so the migration never changes with application code.

Rollback: `down()` throws `RuntimeException` ("Cannot roll back farmer_soil_reports versions: some assessments have more than one report version. Delete the superseded versions (current_slot IS NULL) first.") while any assessment has more than one version. Otherwise it restores the old UNIQUE key, drops the two new keys, then the four columns.

Applied to the local `bhoomitraa` database on 7 Dec 2026: the 7 existing (v1) reports are now revision 1, current, each with its hash.

Models:

- `FarmerSoilReport`: `CURRENT = 1`, `scopeCurrent()`, `isCurrent()`; `revision`, `current_slot` and `content_hash` are fillable, `superseded_at` is set with `forceFill`.
- `FarmerSoilAssessment::report()` is now the **current** version (`HasOne` with `current()`), and `reportVersions()` lists every version, oldest first. History rows, the dialog's `latest_report`, the timeline summary and finalize all read through `report()`, so they show the current version without further changes.

### 11.3 Services

**`SoilTreatmentRecommender`** gives each treatment `advisory`: `information_only` when `requires_soil_test` is true and **no** finding that uses the treatment has `lab_supported` evidence, otherwise `recommended` (`INFORMATION_ONLY` and `RECOMMENDED` constants). It replaces `locked`.

**`SoilReportBuilder`**:

- `SNAPSHOT_VERSION = 2`. Every treatment stores `advisory` (no `locked`), its six content fields, all images and its published fertilizer options, whatever the advisory. Findings are unchanged.
- `canonicalHash(array $snapshot)`: associative keys sorted at every level (`SORT_STRING`), list order kept, JSON with unescaped Unicode and slashes, SHA-256. The snapshot holds no build time, so the same answers and knowledge give the same hash.

**`SoilReportService`** (`ENGINE_VERSION = '2'`):

- `generateForAssessment()`: behaviour unchanged. Returns the current version, or creates revision 1 when there is none. When a parallel request saved it first (UNIQUE violation), that row is returned.
- `regenerate()` returns `{report, changed}`:
  1. Builds the new snapshot and its hash from the assessment's saved answers.
  2. In one transaction, locks the current version `FOR UPDATE`.
  3. Same hash: returns it with `changed: false` and writes nothing.
  4. Otherwise sets the current version's `current_slot = NULL` and `superseded_at = now`, and inserts `revision + 1` as current with new counts, `problem_ids`, hash and `generated_at`. Without a current version it inserts revision 1.
  5. If the insert hits a UNIQUE key (a parallel update saved first), the whole transaction rolls back, so the superseding is undone too; the current version is read again and returned with `changed: false`.
- **Deviation from the change request:** it orders "lock, then build". Here the build runs **before** the lock, because it reads many tables; the lock covers only the comparison and the two writes. It stays safe because the hash is compared under the lock with whatever is current at that moment: if a parallel update finished in between, an identical result returns `changed: false` and a different one becomes the next revision after it.
- `previousComparableReport()` and the `latest_report` lookup use current versions only.
- `locked_count` keeps its name and counts the information-only treatments.

**`SoilReportPresenter`**: the fields in §11.4. A version 1 snapshot is read as before; a treatment's advisory comes from `locked` when `advisory` is absent.

### 11.4 Changed response fields

All new fields are additive; nothing was removed or renamed.

Treatment card (`treatments.{id}` and non-reference group items):

| Field | Value |
|---|---|
| `advisory` | `"information_only"` or `"recommended"` |
| `advisory_label` | `{en, hi}`: "Information only" / "Recommended" |
| `warning` | `{en, hi}` for information-only, else `null` |
| `details_title` | `{en, hi}` "For information — after a soil test" for information-only with full content, else `null` |
| `details_unavailable` | `true` only for an information-only treatment from a version 1 snapshot: its `content` has only `short_description`, with no images or products. The frontend can offer **Update report**. |
| `fertilizer_title` | `{en, hi}` "Possible products after a soil test" for information-only with products, else `null` |
| `locked` | **Deprecated**, kept for one release: `advisory === "information_only"` |
| `locked_notice` | **Deprecated**, kept for one release: the `warning` text for information-only, else `null` (it used to say "How to apply is shown after a soil test…") |

`content`, `image_urls`, `missing_images_count`, `fertilizer_options` and `products_note` are unchanged; information-only cards now fill them too. No treatment, product or snapshot field carries a quantity. `plan` lists `recommended` treatments only.

Report header:

| Field | Value |
|---|---|
| `revision` | Integer, after `generated_at_label` |
| `updated_label` | `{en, hi}` "Updated on 26 Nov 2026 · version 2" when `revision > 1`, else `null`. The date is this version's `generated_at`. |
| `can_regenerate` | `true` for the current version. The farmer routes serve only current versions, so it is always `true` there for now. |
| `regenerate_texts` | `{button, confirm_title, confirm_text, hint}`, each `{en, hi}`. The change request's `regenerate_hint` is `regenerate_texts.hint`, as approved. |
| `locked_label` | `{en, hi}` "Need a soil test first": the label for `counts.locked` |
| `soil_test_cta` | `{text: {en, hi}}`, after `not_checked` |

`not_checked.text` and `disclaimer` have new wording (§11.7).

Summary (history rows, dialog `latest_report`, timeline `soil_report_summary`, finalize `report.summary`): `revision` after `report_id` (`null` when missing) and `locked_label` after `locked_count`.

### 11.5 Routes

| Method | Path | Name |
|---|---|---|
| POST | `/api/account/crop-activities/{activity}/smart-actions/soil-assessment/history/{assessment}/report/regenerate` | `account.crop-activities.smart-actions.soil-assessment.history.report.regenerate` |
| POST | `/api/account/farms/{farm}/soil-assessment/history/{assessment}/report/regenerate` | `account.farms.soil-assessment.history.report.regenerate` |

Controller `SoilAssessmentSmartActionController::regenerateReport()` with `RegenerateSoilReportRequest`, which takes no input. The lookup is the same as for `GET …/report`.

| Case | HTTP | `message` |
|---|---|---|
| A new version was saved | 201 | `soil_report.regenerate.updated`: "Your report has been updated." |
| The assessment had no report: revision 1 was created | 201 | `soil_report.messages.generated`: "Soil report created successfully." |
| Nothing changed | 200 | `soil_report.regenerate.unchanged`: "Your report is already up to date." |
| Draft, another farmer's or unknown assessment | 404 | `Resource not found.` |
| Over the limit | 429 | `Too many requests. Please try again later.` |

Every success returns the full current report in `data`. Like creating, updating writes no farm data, usage or activity changes, so it is allowed on read-only crops and inactive farms.

**Throttle.** `POST …/report` and `POST …/report/regenerate`, on both prefixes, use `throttle:soil-report`. The limiter is defined in `AppServiceProvider`: 6 a minute, keyed by the farmer's id, so the four routes share one budget per farmer. A 429 keeps the standard envelope `{status: false, data: null, pagination: null, message}` and sends `Retry-After`. Reading is not limited. A named limiter is used because a plain `throttle:6,1` counts in the same per-user bucket as the other plain throttles on the account routes (`throttle:120,1`, `throttle:60,1`, `throttle:10,1`).

### 11.6 JSON examples

Captured on 7 Dec 2026 from the `SoilReportTest` scenario (§6). Ids are test ids.

**Information-only treatment card** (version 2):

```json
{
  "treatment_id": 1, "slug": "ullam-eaque-sapiente",
  "name": { "en": "Gypsum test", "hi": "जिप्सम जांच" },
  "type": "organic", "type_label": { "en": "Organic", "hi": "जैविक पदार्थ" },
  "timing": { "application_timing": "immediate", "application_days": null },
  "plan_key": "now", "timing_label": { "en": "Now", "hi": "अभी" }, "timing_date_label": null,
  "requires_soil_test": true, "requires_expert_review": false, "expert_review_label": null,
  "advisory": "information_only",
  "advisory_label": { "en": "Information only", "hi": "केवल जानकारी के लिए" },
  "warning": {
    "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
    "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
  },
  "details_title": { "en": "For information — after a soil test", "hi": "जानकारी के लिए — मिट्टी जांच के बाद" },
  "details_unavailable": false,
  "locked": true,
  "locked_notice": { "en": "Do not use this without a soil test. …", "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। …" },
  "content": {
    "short_description": { "en": "Gypsum test summary", "hi": "जिप्सम जांच summary" },
    "description": { "en": "Example treatment description", "hi": "उदाहरण उपचार description" },
    "benefits": { "en": null, "hi": null },
    "application_guidance": { "en": "Gypsum test guidance", "hi": "जिप्सम जांच guidance" },
    "precautions": { "en": null, "hi": null },
    "expected_improvement": { "en": null, "hi": null }
  },
  "image_urls": ["/storage/soil-treatments/drainage.jpg"], "missing_images_count": 0,
  "fertilizer_title": { "en": "Possible products after a soil test", "hi": "मिट्टी जांच के बाद संभावित उत्पाद" },
  "fertilizer_options": [
    { "id": 1, "name": { "en": "Compost", "hi": "कम्पोस्ट" }, "image_url": "/storage/fertilizers/compost.jpg", "image_missing": false }
  ],
  "products_note": {
    "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
    "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
  },
  "owner_finding_index": 0, "helps_problem_ids": [1],
  "for_problems_label": { "en": "For: Waterlogging", "hi": "इनके लिए: जलभराव" }
}
```

A recommended card has `"advisory": "recommended"`, `"advisory_label": {"en": "Recommended", "hi": "सुझाया गया"}`, and `warning`, `details_title`, `fertilizer_title` and `locked_notice` all `null`, with `"details_unavailable": false` and `"locked": false`.

**Version 1 fallback card** (the same treatment in a report built before v2):

```json
{
  "treatment_id": 1, "slug": "ullam-eaque-sapiente",
  "name": { "en": "Gypsum test", "hi": "जिप्सम जांच" },
  "type": "organic", "type_label": { "en": "Organic", "hi": "जैविक पदार्थ" },
  "timing": { "application_timing": "immediate", "application_days": null },
  "plan_key": "now", "timing_label": { "en": "Now", "hi": "अभी" }, "timing_date_label": null,
  "requires_soil_test": true, "requires_expert_review": false, "expert_review_label": null,
  "advisory": "information_only",
  "advisory_label": { "en": "Information only", "hi": "केवल जानकारी के लिए" },
  "warning": { "en": "Do not use this without a soil test. …", "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। …" },
  "details_title": null,
  "details_unavailable": true,
  "locked": true,
  "locked_notice": { "en": "Do not use this without a soil test. …", "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। …" },
  "content": { "short_description": { "en": "Gypsum test summary", "hi": "जिप्सम जांच summary" } },
  "image_urls": [], "missing_images_count": 0,
  "fertilizer_title": null, "fertilizer_options": [], "products_note": null,
  "owner_finding_index": 0, "helps_problem_ids": [1],
  "for_problems_label": { "en": "For: Waterlogging", "hi": "इनके लिए: जलभराव" }
}
```

**Update report — 201** (a new version; `data` is the full report, shown here without `answers`, `findings`, `treatments`, `plan` and the other unchanged parts):

```json
{
  "status": true,
  "data": {
    "id": 2, "assessment_id": 1, "basis": "assessment", "engine_version": "2",
    "title": { "en": "Your soil report", "hi": "आपकी मिट्टी की रिपोर्ट" },
    "generated_at": "2026-11-26T06:00:00+00:00",
    "generated_at_label": { "en": "26 Nov 2026", "hi": "26 नव. 2026" },
    "revision": 2,
    "updated_label": { "en": "Updated on 26 Nov 2026 · version 2", "hi": "26 नव. 2026 को अपडेट की गई · संस्करण 2" },
    "assessed_at": "2026-11-24T06:00:00+00:00",
    "assessed_at_label": { "en": "24 Nov 2026", "hi": "24 नव. 2026" },
    "assessed_at_time_label": { "en": "24 Nov 2026, 11:30 AM", "hi": "24 नव. 2026, 11:30 दोपहर" },
    "area_scope": "crop_area", "area_label": { "en": "Crop area", "hi": "फसल क्षेत्र" },
    "is_latest": true, "latest_report": null, "older_notice": null,
    "can_regenerate": true,
    "regenerate_texts": {
      "button": { "en": "Update report", "hi": "रिपोर्ट अपडेट करें" },
      "confirm_title": { "en": "Update this report?", "hi": "यह रिपोर्ट अपडेट करें?" },
      "confirm_text": {
        "en": "Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records.",
        "hi": "आपके उत्तर वही रहेंगे। रिपोर्ट नवीनतम सत्यापित मार्गदर्शन के साथ फिर से बनाई जाएगी। मौजूदा संस्करण हमारे रिकॉर्ड में सुरक्षित रहेगा।"
      },
      "hint": {
        "en": "Uses your same answers with the latest verified guidance.",
        "hi": "आपके उन्हीं उत्तरों और नवीनतम सत्यापित मार्गदर्शन का उपयोग करता है।"
      }
    },
    "counts": { "findings": 2, "treatments": 4, "locked": 1 },
    "locked_label": { "en": "Need a soil test first", "hi": "पहले मिट्टी जांच ज़रूरी" },
    "summary_label": { "en": "2 problems found", "hi": "2 समस्याएँ मिलीं" },
    "missing_categories": [], "treatments_available": true,
    "not_checked": {
      "title": { "en": "Not checked in this report", "hi": "इस रिपोर्ट में जाँच नहीं हुई" },
      "text": {
        "en": "Nitrogen, phosphorus, potassium, pH and organic carbon cannot be judged from what you see. A soil test measures them.",
        "hi": "नाइट्रोजन, फॉस्फोरस, पोटाश, pH और जैविक कार्बन को देखकर नहीं आँका जा सकता। मिट्टी जांच इन्हें मापती है।"
      }
    },
    "soil_test_cta": {
      "text": {
        "en": "Get your soil tested and upload the report. Reports based on lab results are coming soon; your report will then be checked against them.",
        "hi": "अपनी मिट्टी की जांच कराएँ और रिपोर्ट अपलोड करें। प्रयोगशाला परिणामों पर आधारित रिपोर्ट जल्द आ रही हैं; तब आपकी रिपोर्ट को उनसे मिलाकर जाँचा जाएगा।"
      }
    },
    "disclaimer": {
      "en": "A guide based on your observations and verified farming rules, not a laboratory result. This report is based on your assessment of 24 Nov 2026. It changes only when you choose Update report.",
      "hi": "यह आपके अवलोकनों और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है, प्रयोगशाला का परिणाम नहीं। यह रिपोर्ट 24 नव. 2026 के आपके आकलन पर आधारित है। यह तभी बदलती है जब आप “रिपोर्ट अपडेट करें” चुनते हैं।"
    }
  },
  "pagination": null,
  "message": "Your report has been updated."
}
```

A first report has `"revision": 1`, `"updated_label": null` and the message "Soil report created successfully." (HTTP 201).

**Update report — 200** (nothing changed; `data` is the current report, unchanged):

```json
{
  "status": true,
  "data": { "id": 1, "revision": 1, "updated_label": null, "can_regenerate": true },
  "pagination": null,
  "message": "Your report is already up to date."
}
```

**Summary** (history row `report`, after the update above; `top_findings` shortened):

```json
{
  "assessment_id": 1, "report_id": 2, "revision": 2, "status": "ready",
  "assessed_at": "2026-11-24T06:00:00+00:00", "assessed_at_label": { "en": "24 Nov 2026", "hi": "24 नव. 2026" },
  "area_scope": "crop_area", "area_label": { "en": "Crop area", "hi": "फसल क्षेत्र" },
  "generated_at": "2026-11-26T06:00:00+00:00", "generated_at_label": { "en": "26 Nov 2026", "hi": "26 नव. 2026" },
  "findings_count": 2, "treatments_count": 4, "locked_count": 1,
  "locked_label": { "en": "Need a soil test first", "hi": "पहले मिट्टी जांच ज़रूरी" },
  "summary_label": { "en": "2 problems found", "hi": "2 समस्याएँ मिलीं" },
  "top_findings": [ { "soil_problem_id": 1, "name": { "en": "Waterlogging", "hi": "जलभराव" }, "evidence": "reported", "…": "…" } ],
  "more_count": 0, "can_create": false
}
```

### 11.7 Localization keys

In `lang/en/soil_report.php` and `lang/hi/soil_report.php`. The "Hindi source" column says where each Hindi text came from; **the ones marked "for review" were written for this change and need a native-speaker check.**

| Key | English | Hindi | Hindi source |
|---|---|---|---|
| `advisory.information_only` | Information only | केवल जानकारी के लिए | Change request |
| `advisory.recommended` | Recommended | सुझाया गया | For review |
| `warning.information_only` | Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first. | मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें। | For review |
| `details_title` | For information — after a soil test | जानकारी के लिए — मिट्टी जांच के बाद | Change request |
| `fertilizer_title` | Possible products after a soil test | मिट्टी जांच के बाद संभावित उत्पाद | Change request |
| `locked_label` | Need a soil test first | पहले मिट्टी जांच ज़रूरी | For review |
| `soil_test_cta.text` | Get your soil tested and upload the report. Reports based on lab results are coming soon; your report will then be checked against them. | अपनी मिट्टी की जांच कराएँ और रिपोर्ट अपलोड करें। प्रयोगशाला परिणामों पर आधारित रिपोर्ट जल्द आ रही हैं; तब आपकी रिपोर्ट को उनसे मिलाकर जाँचा जाएगा। | For review |
| `regenerate.button` | Update report | रिपोर्ट अपडेट करें | For review |
| `regenerate.confirm_title` | Update this report? | यह रिपोर्ट अपडेट करें? | For review |
| `regenerate.confirm_text` | Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records. | आपके उत्तर वही रहेंगे। रिपोर्ट नवीनतम सत्यापित मार्गदर्शन के साथ फिर से बनाई जाएगी। मौजूदा संस्करण हमारे रिकॉर्ड में सुरक्षित रहेगा। | For review |
| `regenerate.hint` | Uses your same answers with the latest verified guidance. | आपके उन्हीं उत्तरों और नवीनतम सत्यापित मार्गदर्शन का उपयोग करता है। | For review |
| `regenerate.updated` | Your report has been updated. | आपकी रिपोर्ट अपडेट हो गई है। | For review |
| `regenerate.unchanged` | Your report is already up to date. | आपकी रिपोर्ट पहले से नवीनतम है। | For review |
| `regenerate.updated_label` | Updated on :date · version :revision | :date को अपडेट की गई · संस्करण :revision | For review |
| `not_checked.text` (changed) | Nitrogen, phosphorus, potassium, pH and organic carbon cannot be judged from what you see. A soil test measures them. | नाइट्रोजन, फॉस्फोरस, पोटाश, pH और जैविक कार्बन को देखकर नहीं आँका जा सकता। मिट्टी जांच इन्हें मापती है। | Existing text, shortened like the English |
| `disclaimer` (changed) | A guide based on your observations and verified farming rules, not a laboratory result. This report is based on your assessment of :date. It changes only when you choose Update report. | यह आपके अवलोकनों और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है, प्रयोगशाला का परिणाम नहीं। यह रिपोर्ट :date के आपके आकलन पर आधारित है। यह तभी बदलती है जब आप “रिपोर्ट अपडेट करें” चुनते हैं। | First sentence existing; the rest for review |
| `locked` (removed) | — | — | `locked_notice` now uses `warning.information_only` |

### 11.8 Tests and results

`tests/Feature/SoilReportTest.php` now has 27 tests. Mapped to the change request's §8:

| CR §8 | Tests |
|---|---|
| 1 Information-only | The gypsum treatment (needs a soil test, Reported finding) returns full content, images, the Compost product, `advisory`, `advisory_label`, `warning`, `details_title`, `fertilizer_title`, `locked: true` and `locked_notice` = warning; it is left out of `plan`; `locked_count` is 1. A recommended card has none of them. A recommender test: the same treatment is `recommended` once any finding using it has `lab_supported`, and information-only only when none has. |
| 2 No quantities | Exact key lists for every treatment card, fertilizer option and stored snapshot treatment, plus a check that no key names a quantity, dose, kg or per-area amount. |
| 3 Version 1 snapshot | A report rewritten as version 1 renders the information-only card with `details_unavailable: true`, only a short description, no images or products, and the same plan; **Update report** then returns 201, revision 2 and full content. |
| 4 Regenerate after an admin change | Renaming a treatment and activating an inactive link: 201, revision 2, `updated_label`, 5 treatments; revision 1 is kept unchanged with `current_slot` NULL and `superseded_at`; `reportVersions()` lists both. GET, POST `…/report`, the timeline, history and dialog summaries show revision 2; a later assessment is compared with the revision 2 row. |
| 5 Without changes | 200 `unchanged`, the row is byte-for-byte unchanged, no new row. |
| 6 Parallel | Another `regenerate()` runs while this one is building: one new version; the slower call returns it with `changed: false`. A real UNIQUE violation during the insert rolls the whole transaction back (revision 1 stays current, no extra row) and returns the current version. |
| 7 Ownership and read-only | Draft ids get 404; another farmer's assessment gets 404 on both prefixes. Read-only crops and inactive farms can update: 200 unchanged, 201 creating the missing farm report as revision 1 (`messages.generated`), and 201 revision 2 after a rename, with the activity, assessment and usage unchanged. |
| 8 Throttle | The four POST routes carry `throttle:soil-report`. Six mixed calls across create/update and both prefixes pass; the seventh returns 429 with the envelope and `Retry-After`; GET still works; another farmer has their own budget. |
| 9 Migration and regressions | SQLite: `down()` and `up()` keep the report as revision 1, current, with the same hash (an unchanged update then returns 200); with two versions `down()` refuses and the columns stay. The existing tests were updated for the new keys. |

`tests/Feature/SoilReportMariaDbTest.php` (native MariaDB, opt-in) now runs the create migration, inserts a raw version 1 report, runs the versions migration and checks the backfill and hash, 18 columns, both new UNIQUE keys, the dropped old key, the intact foreign key and NOT NULL `content_hash`. It then checks: create returns the current version; update makes revision 2 and supersedes revision 1; a second update is unchanged; the comparison uses the current version; a second current row or a duplicate revision is refused while several superseded rows are allowed; JSON validation, RESTRICT and SET NULL still hold; `down()` refuses with versions, works after the superseded rows are deleted (14 columns, old key and foreign key back), and the table is dropped.

Results (7 Dec 2026, SQLite in memory unless noted):

- `tests/Feature/SoilReportTest.php`: **27 passed (1027 assertions)**.
- `tests/Feature/SoilReportMariaDbTest.php` with `SOIL_REPORT_MARIADB=1`: **1 passed (205 assertions)** on native MariaDB 10.4. No `bhoomitraa_soil_report_test_*` database was left behind.
- Regression (every Soil Assessment, Soil Problem, Soil Problem Rule, Soil Treatment, Soil Report and Soil Test file, Farm Crop and timeline, farmer Soil Assessment, Field Layout, Sowing Method, template timeline builder, smart timeline preview, Soil Management seeder and the rule logic unit test): **965 passed, 14 skipped (opt-in native-database tests), 1 failed (8975 assertions)**. The failure is the same pre-existing `FarmerSmartTimelinePreviewTest` › "missing source relationships are diagnosed without creating estimates or activities" described in §8; it uses no Soil Report code.
- `SoilTreatmentControllerTest` and the other files changed on this branch are in the regression set above.
- `vendor/bin/pint --dirty --format agent`: passed.
- `php artisan route:list --path=report`: the two new `…/report/regenerate` routes on both prefixes.
- `php artisan migrate` on the local `bhoomitraa` database: done; 7 reports backfilled.
- The full application suite was not run here; run `php artisan test --compact`.

### 11.9 Deployment notes

1. Run `php artisan migrate`. Existing reports become revision 1, current. Rolling back is refused once any report has a second version.
2. Existing (version 1) reports keep working. Their information-only cards show `details_unavailable: true`; **Update report** rebuilds them as version 2 with full content.
3. Frontend: use `advisory`, `warning`, `details_title`, `fertilizer_title` and `details_unavailable` instead of `locked` / `locked_notice`, which will be removed in the next release. Show `regenerate_texts` and `updated_label`; handle 429.
4. Updating reads today's verified rules and links. Admin notes from the change request (§10, no code): every chemical problem should have a **Confirm first** testing treatment that does not need a soil test and allows `suspected` evidence, and rules for chemical problems should be soil-test based or very narrow.
