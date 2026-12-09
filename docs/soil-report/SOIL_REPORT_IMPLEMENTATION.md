# Farmer Soil Report — Backend Implementation

This is the contract for the frontend task. It covers what was built, the routes, every response shape with real examples, the labels, the tests and the deployment steps.

The report is built from a saved Soil Assessment. It uses the farmer's own answers, the verified Soil Problem Rules, and the verified problem–treatment links. Each saved assessment has one current report; a built version never changes.

> **v2 (7 Dec 2026)** adds information-only treatments with full content, report versions with **Update report**, and a rate limit. Sections 1–10 describe v1 as built on 5 Dec 2026; where v2 changed something, the section says so and [§11](#11-v2--information-only-treatments-and-update-report) has the details.

> **v3 (8 Dec 2026)** adds the **Soil Health Report** for a crop or a farm, with or without a soil test: soil test ratings, soil-test rule conditions, fertilizer guidance, the "What to do?" summary and 8 sections. Reports without an assessment are built when read and never stored. See [§12](#12-v3--soil-health-report-with-or-without-a-soil-test).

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

## 12. v3 — Soil Health Report with or without a soil test

Built on 8 Dec 2026 from [v3/claude-code-prompt-soil-report-v3-simple-backend.md](v3/claude-code-prompt-soil-report-v3-simple-backend.md), with decisions R1–R10 approved the same day. There is no migration, no new table, column, package or translation field. Existing services were changed in place; four new classes each do one job that no existing class did (§12.2).

### 12.1 Step 0 findings

| Area | What existed before v3 | Gap |
|---|---|---|
| Reports | Stored, versioned report per saved assessment (v2). Built from the answers only. | No report without an assessment; no soil test in the report. |
| Soil tests | `soil_tests` / `soil_test_results` store values as written ("No ratings"). Typed values were saved with `confirmed_at` NULL. A test's sample area from the Crop Timeline is `unknown`, and unknown areas were never applicable. | Nothing rated a value; typed values never counted as confirmed; a test saved on a crop never applied to that crop. |
| Standards | `config/soil_test_standards.php`: 24 standards; locally only `n_v1` and `k_v1` are verified and active. Approval rules lived in `FertilizerRecommendationNutrient`. | No classifier for the report. |
| Rules | Rule conditions could only test assessment options. | No soil-test conditions. |
| Fertilizer | Recommendations with a `general` row and status rows tied to a standard code per nutrient. The applicability query lived in the Account controller. | Nothing picked one recommendation and one row per nutrient for a report. |
| Area | `AreaHelper` converts between the units in `config/area_units.php`. | — |
| Freshness | No approved validity period for a soil test. | Open question (§12.11). |

Decisions applied:

| # | Decision | How it is built |
|---|---|---|
| R1 | Lab-only and no-evidence reports are built when read, never stored | `SoilReportService::forContext()` returns an unsaved `FarmerSoilReport` (`exists` false) with `version_label: "live"`, `id`, `revision`, `assessment_id` null. Reports with an assessment stay stored and versioned. |
| R2 | New crop and farm routes; old routes unchanged | §12.4. The history report routes are unchanged; their payload gains the v3 fields. This backend has no PDF route, so there was none to change. |
| R3 | Which soil test counts | `SoilTestService::isApplicable()`: a test saved on this crop with an `unknown` sample area counts while the crop's recorded area still matches; farm-wide and crop-area tests use the existing `areaMatch()`; an unknown-area test of another crop never counts. The header shows the test's area. |
| R4 | Saving typed values confirms them | `SoilTestService::saveResults()` sets `confirmed_at` on every saved value and on the report's older values still waiting. No backfill: an older unconfirmed value shows "Waiting for your confirmation" and the **Review soil test** action counts it. |
| R5 | Strict exact match, no invented mappings | `SoilTestClassifier` compares unit, reporting basis and test method exactly; a missing one is unknown. The reason is shown, e.g. "Could not compare: test method not known". Pairs that did not match: §12.10. |
| R6 | Soil-test rule conditions | `{source: "soil_test", parameter_code, operator: "equals", value: status}`, only for parameters with an approved standard with ranges; validator, evaluator, reference checker and rule builder options updated. The admin rule-builder screen is a later frontend task. |
| R7 | Four classes, one new job each | §12.2. Overlapping logic was moved into existing classes. |
| R8 | v1/v2 reports | The fertilizer section says "Update the report to see fertilizer guidance" with `update_report: true`; the lab part says not tested; the summary's Q4 has the same line; **Update report** is highlighted. |
| R9 | Crop-area total | Quantity × `AreaHelper::convert(cultivated_area, area_unit, row area unit)`; only the crop's own area. Exact value plus a 2-decimal label ("For your 1.36 Acre crop: about 44.03 kg"). No conversion → no total, with the reason. |
| R10 | Old test warning | `config/soil_report.php`: `old_test_warning_months` (env `SOIL_REPORT_OLD_TEST_WARNING_MONTHS`, default 24). A warning line only; the test is still used. |

### 12.2 Classes

**New, one job each:**

| Class | Its single job |
|---|---|
| `App\Services\SoilTest\SoilTestClassifier` | **Classification**: approves standards from config and rates one result against them (exact unit/basis/method, qualifiers, boundaries, ambiguity). |
| `App\Services\SoilReport\SoilFertilizerGuidance` | **Fertilizer matching**: picks the one most specific recommendation and, per nutrient, the one row to show (soil test, General or unavailable) with the crop-area total. |
| `App\Services\SoilReport\SoilReportSummary` | **Summary building**: the "क्या करना है?" block (4 questions + `listen_text`) from the report's own sections. |
| `App\Services\SoilReport\SoilReportSections` | **Report assembly on read**: the 8 sections from the snapshot and the presented findings and treatments. |

Plus `App\Http\Controllers\Account\SoilHealthReportController` (thin: context, service, resource) and `config/soil_report.php`.

**Moved instead of duplicated (R7):**

- Standard approval: from `FertilizerRecommendationNutrient` into `SoilTestClassifier`; `FertilizerRecommendationNutrient::availableStandards()` now filters the classifier's approved standards.
- Recommendation applicability: from `Account\FertilizerRecommendationController` into `FertilizerRecommendation::scopeApplicableTo()` and `FertilizerRecommendation::mostSpecific()`, used by both the controller and `SoilFertilizerGuidance`.
- Evidence selection: `SoilAssessmentService::latestApplicable()` (now also used by `SoilContextService::forCycle()`) and `SoilTestService::latestApplicable()`.

**Changed in place:** `SoilReportService` (ENGINE_VERSION `3`, `forContext`, `updateForContext`, `newerEvidenceAvailable`, `contextFor`), `SoilReportBuilder` (SNAPSHOT_VERSION `3`), `SoilReportPresenter`, `SoilReportResource` (optional context), `SoilProblemRuleEvaluator`, `RuleConditionValidator`, `RuleExpressionFormatter`, `RuleReferenceChecker`, `SoilProblemRule`, `Admin\SoilProblemRuleController` and `SoilProblemRuleResource` (soil-test conditions).

### 12.3 Migration and storage

No migration. Stored reports reuse the existing columns:

- `basis`: `assessment` or `combined`. Live reports would be `soil_test` or `none`; they are never stored.
- `engine_version`: `"3"`. `snapshot.version`: `3`.

Snapshot v3 adds:

```
context        {farm_id, farm_crop_cycle_id, area_scope, cultivated_area, area_unit}
assessment     null for a report without an assessment
lab            null, or {soil_test_id, test_date, area_scope, results[]}:
               each result as written (parameter_code, reported_value, numeric_value, qualifier,
               unit_code, reporting_basis, test_method) + confirmed + state/status/standard_code/reason
findings[]     + sources (assessment | soil_test) and supporting_lab
not_confirmed  findings from the answers that every soil-test rule of the problem rules out
fertilizer     SoilFertilizerGuidance: {state, recommendation_id, nutrients[], warning, crop_area}
```

Report basis (`SoilReportBuilder::basis()`): `combined`, `assessment_only`, `lab_only` or `limited`. A soil test counts only when at least one confirmed value could be rated.

**Newer evidence.** `newer_evidence_available` is true for a stored report when the area's latest applicable assessment is another one, or the latest applicable soil test differs in `soil_test_id` or in any confirmed value's `parameter_code`, `reported_value`, `unit_code`, `reporting_basis` or `test_method`. Always false for a live report. Reading never writes.

### 12.4 Routes

| Method | Path | Name |
|---|---|---|
| GET | `/api/account/farm-crops/{id}/soil-health-report` | `account.farm-crops.soil-health-report.show` |
| POST | `/api/account/farm-crops/{id}/soil-health-report` | `account.farm-crops.soil-health-report.update` |
| GET | `/api/account/farms/{farm}/soil-health-report` | `account.farms.soil-health-report.show` |
| POST | `/api/account/farms/{farm}/soil-health-report` | `account.farms.soil-health-report.update` |

Controller `SoilHealthReportController`; POST uses `RegenerateSoilReportRequest` (no input) and the shared `throttle:soil-report` limiter.

Which report is returned:

- The crop's (or farm's) latest applicable assessment was saved **for this crop** (or for the farm itself): its current stored report, `version_label: "saved"`.
- Otherwise a live report built now from the latest evidence: a soil test only, no evidence, an assessment of the farm or another crop, or an own assessment whose report is missing.

| Case | HTTP | `message` |
|---|---|---|
| GET, any of the above | 200 | `soil_report.messages.retrieved` |
| POST, a new version was stored | 201 | `soil_report.regenerate.updated` |
| POST, the own assessment had no report: revision 1 created | 201 | `soil_report.messages.generated` |
| POST, nothing changed, or the report is live | 200 | `soil_report.regenerate.unchanged` |
| Another farmer's crop or farm, a draft crop, unknown id | 404 | `Resource not found.` |
| Over the limit | 429 | `Too many requests. Please try again later.` |

GET never returns 404 for "no report": an owned crop or farm always gets a complete report.

### 12.5 Response

All v2 fields stay. New or changed fields:

| Field | Value |
|---|---|
| `id`, `assessment_id`, `revision` | `null` for a live report |
| `basis` | `assessment` \| `combined` (stored); `soil_test` \| `none` (live) |
| `version_label` | `"saved"` or `"live"` (no version history for live) |
| `newer_evidence_available`, `newer_evidence_notice` | §12.3; the notice is `{en, hi}` or `null` |
| `can_regenerate` | `false` for a live report |
| `summary_label` | For a `limited` report: "We cannot tell yet. Do the soil assessment." |
| `no_findings` | `null` for a `limited` report |
| `not_checked`, `soil_test_cta` | `null` when the report has a soil test |
| `basis_note` | The basis sentence (`sections.basis.sentence`) |
| `disclaimer` | Per basis, plus "It changes only when you choose Update report" (saved) or "It is made from your latest information each time you open it" (live) |
| finding | + `light` (`red` for high/critical priority, else `yellow`), `sources`, `supporting_lab[]` with `label` and `status_label` |
| treatment card | + `conditional` (needs a soil test first and no lab evidence) and `conditional_label` |
| `summary` | §12.7 |
| `sections` | The 8 sections below, in order, each `{number, key, title, empty_state, …}` |

The sections:

| # | Key | Content |
|---|---|---|
| 1 | `header` | `farm`, `crop`, `variety`, `season`, `district`, `area {scope, label, cultivated_area, area_unit, text}`, generated and assessed dates, `soil_test {soil_test_id, date, date_label, age_label, is_old, area_scope, area_label}`, `soil_test_date_label` |
| 2 | `basis` | `basis`, `label`, `sentence`, `soil_test_note` (the "soil test is optional" line, when there is no test) |
| 3 | `soil_condition` | `answers` (six categories) + `answers_empty_state`; `lab[]` cards `{parameter_code, label, state, value_label, status, status_label, light, reason, reason_label, standard_code}` with `state` `classified` \| `pending` \| `unclassified` \| `not_tested` + `lab_empty_state` |
| 4 | `problems` | `findings[]` (as the top-level findings, without `treatment_groups`), `not_confirmed[]`, `not_confirmed_text` |
| 5 | `treatments` | `by_problem[] {soil_problem_id, name, groups[] {recommendation_type, label, items[] {treatment_id, reference}}}`. Each `treatment_id` points at its card in the top-level `treatments`. |
| 6 | `fertilizer` | `state` (`available` \| `no_crop` \| `no_recommendation` \| `conflicting` \| `update_needed`), `recommendation_id`, `warning`, `soil_test_rows[]`, `general_rows[]`, `unavailable[]`, `crop_total_note`, `products[]`, `product_amount_note`, `update_report` |
| 7 | `next_actions` | `actions[] {key, available, label, …}`: `add_soil_test` (+`optional`), `review_soil_test` (+`pending_count`), `new_assessment` (label "Do soil assessment" without one), `update_report` (+`highlight`), `ask_expert` |
| 8 | `technical` | `collapsed: true`, `measurements`, `matched_rules`, `not_confirmed_rules`, `standards[] {code, source, source_reference}`, `recommendation {id, rows_used[]}`, `engine_version`, `snapshot_version`, `generated_at` |

Nutrient row (`soil_test_rows`, `general_rows`, `unavailable`): `nutrient_code`, `label`, `basis`, `basis_label`, `row_id`, `soil_status`, `status_label`, `standard_code`, `recommended_quantity` (exact, padding zeros removed), `unit_code`, `area_unit_code`, `quantity_label`, `none_needed` (explicit zero), `none_needed_label`, `crop_total` (exact), `crop_total_label`, `reason`, `reason_label`. A nutrient appears once; a General amount is never added to a soil-test amount. A missing row is never zero.

Fertilizer matching rules (`SoilFertilizerGuidance`):

1. Candidates: active, verified recommendations with rows that apply to the crop, variety, season, irrigation and region. Keep those that no other candidate is more specific than; exactly one must remain. Two or more → `conflicting`, no rows; none → `no_recommendation`.
2. Per nutrient, among its soil-test rows grouped by `soil_test_standard_code`: the confirmed lab value of that standard's parameter, rated by **that** standard, must have a row for its status. Exactly one match → soil-test row. Two standards that both match → `ambiguous`.
3. Otherwise the nutrient's General row, shown in `general_rows` with the reason (`no_soil_test`, `no_soil_test_rows`, `not_tested`, `pending`, `unclassified` + detail, `no_status_row`, `ambiguous`). No General row → `unavailable` (`no_rows`).
4. Warning: `full` when there is no soil test and a General row is shown; `partial` (names the nutrients) when there is a test and some nutrient uses General; none otherwise.
5. Products: the published fertilizers linked to the report's treatments, once each; `conditional: true` only when **every** linking treatment is conditional. No amounts or costs.

### 12.6 JSON examples

Captured on 8 Dec 2026 from real responses built by `tests/Feature/SoilHealthReportTest.php` fixtures (24 Nov 2026, a 1 ha wheat crop). Ids, slugs and farm names are test data. The standards are synthetic test fixtures (`fixture_nitrogen_v1`, `fixture_phosphorus_v1`, `fixture_potassium_v1`: low < 10 ≤ medium < 20 ≤ high, kg/ha, `fixture_method`), not agricultural standards. The recommendation has N rows `general 80`, `low 100`, `medium 80`, `high 60` and K2O rows `general 40`, `low 60`, `medium 40`, `high 20` (kg/ha). Knowledge: Soil Compaction (medium, reported), Nitrogen deficiency (high, needs `nitrogen=low`), Waterlogging (high, reported, with a rule that needs `nitrogen=high`); treatments Deep ploughing (ask an expert), Gypsum check (needs a soil test) and Nitrogen top-up, with Compost linked to the last two.

Each example is the complete response; the blocks are collapsed. The prototype v5 cases map to them as follows:

| Prototype case | Example | What it shows |
|---|---|---|
| Assessment only | A | Yellow status; answers + lab "not tested"; reported findings; the conditional Gypsum check in treatments and Q4, not Q3; General rows + full warning; Compost "only after a soil test" |
| Soil test only | B | Red status; assessment "not done"; lab cards incl. phosphorus "cannot be compared" (unit `ppm`); a `lab_supported` finding; soil-test rows for N and K2O, no warning; P2O5 "not available" (no rows) |
| Both | C | Combined findings; Waterlogging "not confirmed by your soil test" |
| Both — test partly usable | D | N unconfirmed and K with unknown method → both General with reasons + the partial warning; P2O5 stays soil-test based |
| Neither | E (crop), F (farm) | Grey status; the report shell; General rows + full warning and the invites (crop); `no_crop` fertilizer state (farm) |

<details>
<summary><b>A. Assessment only — GET /api/account/farm-crops/1/soil-health-report (stored, 200)</b></summary>

```json
{
  "status": true,
  "data": {
    "id": 1,
    "assessment_id": 1,
    "basis": "assessment",
    "engine_version": "3",
    "version_label": "saved",
    "title": {"en":"Your soil report","hi":"आपकी मिट्टी की रिपोर्ट"},
    "generated_at": "2026-11-24T06:00:00+00:00",
    "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "revision": 1,
    "updated_label": null,
    "assessed_at": "2026-11-24T06:00:00+00:00",
    "assessed_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "assessed_at_time_label": {"en":"24 Nov 2026, 11:30 AM","hi":"24 नव. 2026, 11:30 दोपहर"},
    "area_scope": "crop_area",
    "area_label": {"en":"Crop area","hi":"फसल क्षेत्र"},
    "is_latest": true,
    "latest_report": null,
    "older_notice": null,
    "newer_evidence_available": false,
    "newer_evidence_notice": null,
    "can_regenerate": true,
    "regenerate_texts": {
      "button": {"en":"Update report","hi":"रिपोर्ट अपडेट करें"},
      "confirm_title": {"en":"Update this report?","hi":"यह रिपोर्ट अपडेट करें?"},
      "confirm_text": {
        "en": "Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records.",
        "hi": "आपके उत्तर वही रहेंगे। रिपोर्ट नवीनतम सत्यापित मार्गदर्शन के साथ फिर से बनाई जाएगी। मौजूदा संस्करण हमारे रिकॉर्ड में सुरक्षित रहेगा।"
      },
      "hint": {"en":"Uses your same answers with the latest verified guidance.","hi":"आपके उन्हीं उत्तरों और नवीनतम सत्यापित मार्गदर्शन का उपयोग करता है।"}
    },
    "counts": {"findings":2,"treatments":2,"locked":1},
    "locked_label": {"en":"Need a soil test first","hi":"पहले मिट्टी जांच ज़रूरी"},
    "summary_label": {"en":"2 problems found","hi":"2 समस्याएँ मिलीं"},
    "answers": [
      {
        "category": "soil_texture",
        "label": {"en":"Soil Type","hi":"मिट्टी का प्रकार"},
        "value": {"en":"Loam","hi":"दोमट मिट्टी"},
        "option_ids": [1],
        "image_key": "soil_texture_loamy",
        "image_url": "/images/soil-assessment/soil-types/loamy-soil-field.png",
        "image_missing": false
      },
      {
        "category": "soil_color",
        "label": {"en":"Soil Colour","hi":"मिट्टी का रंग"},
        "value": {"en":"Black","hi":"काली मिट्टी"},
        "option_ids": [15],
        "image_key": "soil_color_black",
        "image_url": "/images/soil-assessment/soil-colors/black-soil.png",
        "image_missing": false
      },
      {
        "category": "water_behavior",
        "label": {"en":"Water Behaviour","hi":"मिट्टी में पानी का व्यवहार"},
        "value": {"en":"Retains Moisture Longer","hi":"मिट्टी लंबे समय तक नमी रखती है"},
        "option_ids": [30],
        "image_key": "water_behavior_retains_moisture",
        "image_url": "/images/soil-assessment/water-behaviour/long_retention.png",
        "image_missing": false
      },
      {
        "category": "crop_performance",
        "label": {"en":"Crop Performance","hi":"फसल की बढ़वार"},
        "value": {"en":"Good","hi":"अच्छी"},
        "option_ids": [35],
        "image_key": "crop_performance_good",
        "image_url": "/images/soil-assessment/crop-performance/good.png",
        "image_missing": false
      },
      {
        "category": "soil_moisture",
        "label": {"en":"Soil Moisture","hi":"मिट्टी की नमी"},
        "value": {"en":"Moderately Moist","hi":"सामान्य नम मिट्टी"},
        "option_ids": [44],
        "image_key": "soil_moisture_moist",
        "image_url": "/images/soil-assessment/soil-moisture/moderately_moist.png",
        "image_missing": false
      },
      {
        "category": "soil_problems",
        "label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
        "value": {"en":"Hard Soil, Waterlogging","hi":"कठोर मिट्टी, जलभराव"},
        "option_ids": [49,51],
        "image_key": "soil_problems_soil_compaction",
        "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
        "image_missing": false
      }
    ],
    "comparison": null,
    "missing_categories": [],
    "missing_notice": null,
    "no_findings": null,
    "findings": [
      {
        "index": 0,
        "soil_problem_id": 3,
        "slug": "rerum-sequi-fugiat",
        "name": {"en":"Waterlogging","hi":"जलभराव"},
        "type": "physical",
        "type_label": {"en":"Physical","hi":"भौतिक"},
        "priority": "high",
        "priority_label": {"en":"High priority","hi":"उच्च प्राथमिकता"},
        "evidence": "reported",
        "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
        "evidence_all": ["reported"],
        "light": "red",
        "matched_rules": [{"id":3,"version":1,"evidence":"reported"}],
        "sources": ["assessment"],
        "supporting_options": [
          {
            "id": 51,
            "category": "soil_problems",
            "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
            "name": {"en":"Waterlogging","hi":"जलभराव"},
            "image_url": "/images/soil-assessment/soil-problems/waterlogging.webp",
            "image_missing": false
          }
        ],
        "supporting_lab": [],
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Waterlogging description","hi":"जलभराव description"},
          "possible_causes": {"en":null,"hi":null},
          "crop_impact": {"en":null,"hi":null},
          "identification_signs": {"en":null,"hi":null},
          "confirmation_guidance": {"en":null,"hi":null}
        },
        "image_url": null,
        "image_missing": false,
        "treatments_count": 0,
        "treatment_groups": [],
        "no_treatments_notice": {
          "en": "No verified treatment is available for this problem yet. Ask your local agriculture expert.",
          "hi": "इस समस्या के लिए अभी कोई सत्यापित उपचार उपलब्ध नहीं है। अपने स्थानीय कृषि विशेषज्ञ से पूछें।"
        }
      },
      {
        "index": 1,
        "soil_problem_id": 1,
        "slug": "dolore-vitae-illum",
        "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
        "type": "physical",
        "type_label": {"en":"Physical","hi":"भौतिक"},
        "priority": "medium",
        "priority_label": {"en":"Medium priority","hi":"मध्यम प्राथमिकता"},
        "evidence": "reported",
        "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
        "evidence_all": ["reported"],
        "light": "yellow",
        "matched_rules": [{"id":1,"version":1,"evidence":"reported"}],
        "sources": ["assessment"],
        "supporting_options": [
          {
            "id": 49,
            "category": "soil_problems",
            "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
            "name": {"en":"Hard Soil","hi":"कठोर मिट्टी"},
            "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
            "image_missing": false
          }
        ],
        "supporting_lab": [],
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Soil Compaction description","hi":"मिट्टी का संघनन description"},
          "possible_causes": {"en":null,"hi":null},
          "crop_impact": {"en":null,"hi":null},
          "identification_signs": {"en":null,"hi":null},
          "confirmation_guidance": {"en":null,"hi":null}
        },
        "image_url": null,
        "image_missing": false,
        "treatments_count": 2,
        "treatment_groups": [
          {
            "recommendation_type": "confirmation",
            "label": {"en":"Confirm first","hi":"पहले पुष्टि करें"},
            "help": {"en":"Check before treating.","hi":"उपचार से पहले जाँच करें।"},
            "items": [
              {
                "reference": false,
                "treatment_id": 2,
                "slug": "dolorem-voluptates-aperiam",
                "name": {"en":"Gypsum check","hi":"जिप्सम जांच"},
                "type": "organic",
                "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
                "timing": {"application_timing":"immediate","application_days":null},
                "plan_key": "now",
                "timing_label": {"en":"Now","hi":"अभी"},
                "timing_date_label": null,
                "requires_soil_test": true,
                "requires_expert_review": false,
                "expert_review_label": null,
                "advisory": "information_only",
                "advisory_label": {"en":"Information only","hi":"केवल जानकारी के लिए"},
                "conditional": true,
                "conditional_label": {"en":"Do this only after a soil test confirms it.","hi":"यह काम सिर्फ़ मिट्टी जांच से पुष्टि होने के बाद करें।"},
                "warning": {
                  "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
                  "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
                },
                "details_title": {"en":"For information — after a soil test","hi":"जानकारी के लिए — मिट्टी जांच के बाद"},
                "details_unavailable": false,
                "locked": true,
                "locked_notice": {
                  "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
                  "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
                },
                "content": {
                  "short_description": {"en":null,"hi":null},
                  "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
                  "benefits": {"en":null,"hi":null},
                  "application_guidance": {"en":null,"hi":null},
                  "precautions": {"en":null,"hi":null},
                  "expected_improvement": {"en":null,"hi":null}
                },
                "image_urls": [],
                "missing_images_count": 0,
                "fertilizer_title": {"en":"Possible products after a soil test","hi":"मिट्टी जांच के बाद संभावित उत्पाद"},
                "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
                "products_note": {
                  "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
                  "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
                },
                "owner_finding_index": 1,
                "helps_problem_ids": [1],
                "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ]
          },
          {
            "recommendation_type": "primary",
            "label": {"en":"Main treatment","hi":"मुख्य उपचार"},
            "help": {"en":"Start here.","hi":"यहाँ से शुरू करें।"},
            "items": [
              {
                "reference": false,
                "treatment_id": 1,
                "slug": "fugit-animi-vel",
                "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
                "type": "organic",
                "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
                "timing": {"application_timing":"before_sowing","application_days":5},
                "plan_key": "before_sowing",
                "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
                "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
                "requires_soil_test": false,
                "requires_expert_review": true,
                "expert_review_label": {"en":"Ask an expert first","hi":"पहले विशेषज्ञ से सलाह लें"},
                "advisory": "recommended",
                "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
                "conditional": false,
                "conditional_label": null,
                "warning": null,
                "details_title": null,
                "details_unavailable": false,
                "locked": false,
                "locked_notice": null,
                "content": {
                  "short_description": {"en":null,"hi":null},
                  "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
                  "benefits": {"en":null,"hi":null},
                  "application_guidance": {"en":null,"hi":null},
                  "precautions": {"en":null,"hi":null},
                  "expected_improvement": {"en":null,"hi":null}
                },
                "image_urls": [],
                "missing_images_count": 0,
                "fertilizer_title": null,
                "fertilizer_options": [],
                "products_note": null,
                "owner_finding_index": 1,
                "helps_problem_ids": [1],
                "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ]
          }
        ],
        "no_treatments_notice": null
      }
    ],
    "treatments": {
      "2": {
        "treatment_id": 2,
        "slug": "dolorem-voluptates-aperiam",
        "name": {"en":"Gypsum check","hi":"जिप्सम जांच"},
        "type": "organic",
        "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
        "timing": {"application_timing":"immediate","application_days":null},
        "plan_key": "now",
        "timing_label": {"en":"Now","hi":"अभी"},
        "timing_date_label": null,
        "requires_soil_test": true,
        "requires_expert_review": false,
        "expert_review_label": null,
        "advisory": "information_only",
        "advisory_label": {"en":"Information only","hi":"केवल जानकारी के लिए"},
        "conditional": true,
        "conditional_label": {"en":"Do this only after a soil test confirms it.","hi":"यह काम सिर्फ़ मिट्टी जांच से पुष्टि होने के बाद करें।"},
        "warning": {
          "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
          "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
        },
        "details_title": {"en":"For information — after a soil test","hi":"जानकारी के लिए — मिट्टी जांच के बाद"},
        "details_unavailable": false,
        "locked": true,
        "locked_notice": {
          "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
          "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
        },
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
          "benefits": {"en":null,"hi":null},
          "application_guidance": {"en":null,"hi":null},
          "precautions": {"en":null,"hi":null},
          "expected_improvement": {"en":null,"hi":null}
        },
        "image_urls": [],
        "missing_images_count": 0,
        "fertilizer_title": {"en":"Possible products after a soil test","hi":"मिट्टी जांच के बाद संभावित उत्पाद"},
        "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
        "products_note": {
          "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
          "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
        },
        "owner_finding_index": 1,
        "helps_problem_ids": [1],
        "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
      },
      "1": {
        "treatment_id": 1,
        "slug": "fugit-animi-vel",
        "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
        "type": "organic",
        "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
        "timing": {"application_timing":"before_sowing","application_days":5},
        "plan_key": "before_sowing",
        "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
        "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
        "requires_soil_test": false,
        "requires_expert_review": true,
        "expert_review_label": {"en":"Ask an expert first","hi":"पहले विशेषज्ञ से सलाह लें"},
        "advisory": "recommended",
        "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
        "conditional": false,
        "conditional_label": null,
        "warning": null,
        "details_title": null,
        "details_unavailable": false,
        "locked": false,
        "locked_notice": null,
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
          "benefits": {"en":null,"hi":null},
          "application_guidance": {"en":null,"hi":null},
          "precautions": {"en":null,"hi":null},
          "expected_improvement": {"en":null,"hi":null}
        },
        "image_urls": [],
        "missing_images_count": 0,
        "fertilizer_title": null,
        "fertilizer_options": [],
        "products_note": null,
        "owner_finding_index": 1,
        "helps_problem_ids": [1],
        "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
      }
    },
    "plan": [
      {
        "key": "before_sowing",
        "label": {"en":"Before sowing","hi":"बुवाई से पहले"},
        "items": [
          {
            "treatment_id": 1,
            "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
            "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
            "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
            "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
          }
        ]
      }
    ],
    "plan_note": {
      "en": "Each treatment appears once, even if it helps more than one problem. Nothing is added to your timeline unless you choose to.",
      "hi": "हर उपचार एक ही बार दिखाया गया है, भले ही वह एक से अधिक समस्या में मदद करे। आपकी समय-सारिणी में अपने आप कुछ नहीं जोड़ा जाता।"
    },
    "treatments_available": true,
    "not_checked": {
      "title": {"en":"Not checked in this report","hi":"इस रिपोर्ट में जाँच नहीं हुई"},
      "text": {
        "en": "Nitrogen, phosphorus, potassium, pH and organic carbon cannot be judged from what you see. A soil test measures them.",
        "hi": "नाइट्रोजन, फॉस्फोरस, पोटाश, pH और जैविक कार्बन को देखकर नहीं आँका जा सकता। मिट्टी जांच इन्हें मापती है।"
      }
    },
    "soil_test_cta": {
      "text": {
        "en": "A soil test is optional. Upload your soil test report and confirm its values; your report will then use them.",
        "hi": "मिट्टी जांच वैकल्पिक है। अपनी मिट्टी जांच रिपोर्ट अपलोड करें और उसके मान पक्के करें; तब आपकी रिपोर्ट उनका उपयोग करेगी।"
      }
    },
    "basis_note": {
      "en": "Based on your assessment of 24 Nov 2026. No soil test values were used — that is okay, the report is complete.",
      "hi": "आपके 24 नव. 2026 के आकलन के अनुसार। मिट्टी जांच के किसी मान का उपयोग नहीं हुआ — कोई बात नहीं, रिपोर्ट पूरी है।"
    },
    "disclaimer": {
      "en": "A guide based on your observations and verified farming rules, not a laboratory result. This report is based on your assessment of 24 Nov 2026. It changes only when you choose Update report.",
      "hi": "यह आपके अवलोकनों और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है, प्रयोगशाला का परिणाम नहीं। यह रिपोर्ट 24 नव. 2026 के आपके आकलन पर आधारित है। यह तभी बदलती है जब आप “रिपोर्ट अपडेट करें” चुनते हैं।"
    },
    "summary": {
      "title": {"en":"What to do?","hi":"क्या करना है?"},
      "questions": [
        {
          "key": "soil_status",
          "question": {"en":"How is my soil?","hi":"मेरी मिट्टी कैसी है?"},
          "answer": {
            "light": "yellow",
            "status_label": {"en":"Needs some care","hi":"थोड़ी देखभाल चाहिए"},
            "basis_sentence": {
              "en": "Based on your assessment of 24 Nov 2026. No soil test values were used — that is okay, the report is complete.",
              "hi": "आपके 24 नव. 2026 के आकलन के अनुसार। मिट्टी जांच के किसी मान का उपयोग नहीं हुआ — कोई बात नहीं, रिपोर्ट पूरी है।"
            },
            "note": null
          }
        },
        {
          "key": "problems",
          "question": {"en":"What problems were found?","hi":"मिट्टी में क्या समस्या मिली?"},
          "answer": {
            "items": [
              {
                "soil_problem_id": 3,
                "name": {"en":"Waterlogging","hi":"जलभराव"},
                "evidence": "reported",
                "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
                "light": "red"
              },
              {
                "soil_problem_id": 1,
                "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
                "evidence": "reported",
                "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
                "light": "yellow"
              }
            ],
            "more_count": 0,
            "empty_text": null
          }
        },
        {
          "key": "what_when",
          "question": {"en":"What should I do, and when?","hi":"मुझे क्या करना है और कब?"},
          "answer": {
            "tasks": [
              {
                "treatment_id": 1,
                "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
                "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
                "for_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ],
            "more_count": 0,
            "empty_text": null
          }
        },
        {
          "key": "take_care",
          "question": {"en":"What should I be careful about?","hi":"किस बात का ध्यान रखें?"},
          "answer": {
            "lines": [
              {
                "en": "No soil laboratory test is available. Fertilizer advice is a general crop recommendation, not based on your own soil. Confirm with a soil test or an agriculture expert before use.",
                "hi": "मिट्टी की लैब जांच उपलब्ध नहीं है। खाद की सलाह सामान्य फसल अनुशंसा पर आधारित है, आपकी मिट्टी की जांच पर नहीं। उपयोग से पहले मिट्टी जांच या कृषि विशेषज्ञ से पुष्टि करें।"
              },
              {"en":"Do these only after a soil test: Gypsum check.","hi":"ये काम सिर्फ़ मिट्टी जांच के बाद करें: जिप्सम जांच।"},
              {"en":"Ask an expert first: Deep ploughing.","hi":"पहले विशेषज्ञ से पूछें: गहरी जुताई।"}
            ]
          }
        }
      ],
      "listen_text": {
        "en": "Needs some care. Waterlogging, Soil Compaction. 1. 5 days before sowing: Deep ploughing. No soil laboratory test is available. Fertilizer advice is a general crop recommendation, not based on your own soil. Confirm with a soil test or an agriculture expert before use. Do these only after a soil test: Gypsum check. Ask an expert first: Deep ploughing.",
        "hi": "थोड़ी देखभाल चाहिए। जलभराव, मिट्टी का संघनन। 1. बुवाई से 5 दिन पहले: गहरी जुताई। मिट्टी की लैब जांच उपलब्ध नहीं है। खाद की सलाह सामान्य फसल अनुशंसा पर आधारित है, आपकी मिट्टी की जांच पर नहीं। उपयोग से पहले मिट्टी जांच या कृषि विशेषज्ञ से पुष्टि करें। ये काम सिर्फ़ मिट्टी जांच के बाद करें: जिप्सम जांच। पहले विशेषज्ञ से पूछें: गहरी जुताई।"
      }
    },
    "sections": {
      "header": {
        "number": 1,
        "key": "header",
        "title": {"en":"Report header","hi":"रिपोर्ट की जानकारी"},
        "empty_state": null,
        "farm": {"id":1,"name":"quia voluptatem"},
        "crop": {"id":1,"name":{"en":"Wheat","hi":"गेहूं"}},
        "variety": {"en":"HD 2967","hi":"एचडी 2967"},
        "season": {"en":"Rabi","hi":"रबी"},
        "district": {"en":"Jaipur","hi":"Jaipur"},
        "area": {
          "scope": "crop_area",
          "label": {"en":"Crop area","hi":"फसल क्षेत्र"},
          "cultivated_area": "1",
          "area_unit": "hectare",
          "text": {"en":"1 Hectare","hi":"1 हेक्टेयर"}
        },
        "generated_at": "2026-11-24T06:00:00+00:00",
        "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "assessed_at": "2026-11-24T06:00:00+00:00",
        "assessed_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "soil_test": null,
        "soil_test_date_label": {"en":"Not available","hi":"उपलब्ध नहीं"}
      },
      "basis": {
        "number": 2,
        "key": "basis",
        "title": {"en":"Report basis","hi":"रिपोर्ट का आधार"},
        "empty_state": null,
        "basis": "assessment_only",
        "label": {"en":"Assessment only","hi":"सिर्फ़ आकलन"},
        "sentence": {
          "en": "Based on your assessment of 24 Nov 2026. No soil test values were used — that is okay, the report is complete.",
          "hi": "आपके 24 नव. 2026 के आकलन के अनुसार। मिट्टी जांच के किसी मान का उपयोग नहीं हुआ — कोई बात नहीं, रिपोर्ट पूरी है।"
        },
        "soil_test_note": {
          "en": "A soil test is optional. It can make the fertilizer advice match your own soil.",
          "hi": "मिट्टी जांच वैकल्पिक है। इससे खाद की सलाह आपकी अपनी मिट्टी के हिसाब से हो सकती है।"
        }
      },
      "soil_condition": {
        "number": 3,
        "key": "soil_condition",
        "title": {"en":"Soil condition","hi":"मिट्टी की स्थिति"},
        "empty_state": null,
        "answers": [
          {
            "category": "soil_texture",
            "label": {"en":"Soil Type","hi":"मिट्टी का प्रकार"},
            "value": {"en":"Loam","hi":"दोमट मिट्टी"},
            "option_ids": [1],
            "image_key": "soil_texture_loamy",
            "image_url": "/images/soil-assessment/soil-types/loamy-soil-field.png",
            "image_missing": false
          },
          {
            "category": "soil_color",
            "label": {"en":"Soil Colour","hi":"मिट्टी का रंग"},
            "value": {"en":"Black","hi":"काली मिट्टी"},
            "option_ids": [15],
            "image_key": "soil_color_black",
            "image_url": "/images/soil-assessment/soil-colors/black-soil.png",
            "image_missing": false
          },
          {
            "category": "water_behavior",
            "label": {"en":"Water Behaviour","hi":"मिट्टी में पानी का व्यवहार"},
            "value": {"en":"Retains Moisture Longer","hi":"मिट्टी लंबे समय तक नमी रखती है"},
            "option_ids": [30],
            "image_key": "water_behavior_retains_moisture",
            "image_url": "/images/soil-assessment/water-behaviour/long_retention.png",
            "image_missing": false
          },
          {
            "category": "crop_performance",
            "label": {"en":"Crop Performance","hi":"फसल की बढ़वार"},
            "value": {"en":"Good","hi":"अच्छी"},
            "option_ids": [35],
            "image_key": "crop_performance_good",
            "image_url": "/images/soil-assessment/crop-performance/good.png",
            "image_missing": false
          },
          {
            "category": "soil_moisture",
            "label": {"en":"Soil Moisture","hi":"मिट्टी की नमी"},
            "value": {"en":"Moderately Moist","hi":"सामान्य नम मिट्टी"},
            "option_ids": [44],
            "image_key": "soil_moisture_moist",
            "image_url": "/images/soil-assessment/soil-moisture/moderately_moist.png",
            "image_missing": false
          },
          {
            "category": "soil_problems",
            "label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
            "value": {"en":"Hard Soil, Waterlogging","hi":"कठोर मिट्टी, जलभराव"},
            "option_ids": [49,51],
            "image_key": "soil_problems_soil_compaction",
            "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
            "image_missing": false
          }
        ],
        "answers_empty_state": null,
        "lab": [],
        "lab_empty_state": {
          "en": "Lab nutrients (N, P, K, pH…) not tested. They cannot be seen by eye.",
          "hi": "लैब पोषक तत्व (N, P, K, pH…) की जांच नहीं हुई। ये आँख से नहीं दिखते।"
        }
      },
      "problems": {
        "number": 4,
        "key": "problems",
        "title": {"en":"Soil problems","hi":"मिट्टी की समस्याएँ"},
        "empty_state": null,
        "findings": [
          {
            "index": 0,
            "soil_problem_id": 3,
            "slug": "rerum-sequi-fugiat",
            "name": {"en":"Waterlogging","hi":"जलभराव"},
            "type": "physical",
            "type_label": {"en":"Physical","hi":"भौतिक"},
            "priority": "high",
            "priority_label": {"en":"High priority","hi":"उच्च प्राथमिकता"},
            "evidence": "reported",
            "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
            "evidence_all": ["reported"],
            "light": "red",
            "matched_rules": [{"id":3,"version":1,"evidence":"reported"}],
            "sources": ["assessment"],
            "supporting_options": [
              {
                "id": 51,
                "category": "soil_problems",
                "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
                "name": {"en":"Waterlogging","hi":"जलभराव"},
                "image_url": "/images/soil-assessment/soil-problems/waterlogging.webp",
                "image_missing": false
              }
            ],
            "supporting_lab": [],
            "content": {
              "short_description": {"en":null,"hi":null},
              "description": {"en":"Waterlogging description","hi":"जलभराव description"},
              "possible_causes": {"en":null,"hi":null},
              "crop_impact": {"en":null,"hi":null},
              "identification_signs": {"en":null,"hi":null},
              "confirmation_guidance": {"en":null,"hi":null}
            },
            "image_url": null,
            "image_missing": false,
            "treatments_count": 0,
            "no_treatments_notice": {
              "en": "No verified treatment is available for this problem yet. Ask your local agriculture expert.",
              "hi": "इस समस्या के लिए अभी कोई सत्यापित उपचार उपलब्ध नहीं है। अपने स्थानीय कृषि विशेषज्ञ से पूछें।"
            }
          },
          {
            "index": 1,
            "soil_problem_id": 1,
            "slug": "dolore-vitae-illum",
            "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
            "type": "physical",
            "type_label": {"en":"Physical","hi":"भौतिक"},
            "priority": "medium",
            "priority_label": {"en":"Medium priority","hi":"मध्यम प्राथमिकता"},
            "evidence": "reported",
            "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
            "evidence_all": ["reported"],
            "light": "yellow",
            "matched_rules": [{"id":1,"version":1,"evidence":"reported"}],
            "sources": ["assessment"],
            "supporting_options": [
              {
                "id": 49,
                "category": "soil_problems",
                "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
                "name": {"en":"Hard Soil","hi":"कठोर मिट्टी"},
                "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
                "image_missing": false
              }
            ],
            "supporting_lab": [],
            "content": {
              "short_description": {"en":null,"hi":null},
              "description": {"en":"Soil Compaction description","hi":"मिट्टी का संघनन description"},
              "possible_causes": {"en":null,"hi":null},
              "crop_impact": {"en":null,"hi":null},
              "identification_signs": {"en":null,"hi":null},
              "confirmation_guidance": {"en":null,"hi":null}
            },
            "image_url": null,
            "image_missing": false,
            "treatments_count": 2,
            "no_treatments_notice": null
          }
        ],
        "not_confirmed": [],
        "not_confirmed_text": null
      },
      "treatments": {
        "number": 5,
        "key": "treatments",
        "title": {"en":"Soil treatments","hi":"मिट्टी के उपचार"},
        "empty_state": null,
        "by_problem": [
          {
            "soil_problem_id": 1,
            "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
            "groups": [
              {
                "recommendation_type": "confirmation",
                "label": {"en":"Confirm first","hi":"पहले पुष्टि करें"},
                "items": [{"treatment_id":2,"reference":false}]
              },
              {"recommendation_type":"primary","label":{"en":"Main treatment","hi":"मुख्य उपचार"},"items":[{"treatment_id":1,"reference":false}]}
            ]
          }
        ]
      },
      "fertilizer": {
        "number": 6,
        "key": "fertilizer",
        "title": {"en":"Fertilizer guidance","hi":"खाद की सलाह"},
        "empty_state": null,
        "state": "available",
        "recommendation_id": 1,
        "warning": {
          "title": {"en":"General advice — use with caution","hi":"सामान्य सलाह — सावधानी से उपयोग करें"},
          "text": {
            "en": "No soil laboratory test is available. Fertilizer advice is a general crop recommendation, not based on your own soil. Confirm with a soil test or an agriculture expert before use.",
            "hi": "मिट्टी की लैब जांच उपलब्ध नहीं है। खाद की सलाह सामान्य फसल अनुशंसा पर आधारित है, आपकी मिट्टी की जांच पर नहीं। उपयोग से पहले मिट्टी जांच या कृषि विशेषज्ञ से पुष्टि करें।"
          }
        },
        "soil_test_rows": [],
        "general_rows": [
          {
            "nutrient_code": "N",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन (N)"},
            "basis": "general",
            "basis_label": {"en":"General","hi":"सामान्य"},
            "row_id": 1,
            "soil_status": "general",
            "status_label": null,
            "standard_code": null,
            "recommended_quantity": "80",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"80 kg per hectare","hi":"80 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "80",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 80 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 80 किलो"},
            "reason": "no_soil_test",
            "reason_label": {"en":"No soil test","hi":"मिट्टी जांच नहीं"}
          },
          {
            "nutrient_code": "K2O",
            "label": {"en":"Potash (K2O)","hi":"पोटाश (K2O)"},
            "basis": "general",
            "basis_label": {"en":"General","hi":"सामान्य"},
            "row_id": 5,
            "soil_status": "general",
            "status_label": null,
            "standard_code": null,
            "recommended_quantity": "40",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"40 kg per hectare","hi":"40 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "40",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 40 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 40 किलो"},
            "reason": "no_soil_test",
            "reason_label": {"en":"No soil test","hi":"मिट्टी जांच नहीं"}
          }
        ],
        "unavailable": [],
        "crop_total_note": null,
        "products": [
          {
            "id": 1,
            "name": {"en":"Compost","hi":"कम्पोस्ट"},
            "image_url": null,
            "image_missing": false,
            "treatment_ids": [2],
            "conditional": true,
            "for_label": {"en":"For: Gypsum check","hi":"इनके लिए: जिप्सम जांच"},
            "conditional_label": {"en":"Only after a soil test","hi":"सिर्फ़ जांच के बाद"}
          }
        ],
        "product_amount_note": {
          "en": "Product amount and cost: not available yet. Never add general and soil-test amounts together.",
          "hi": "खाद (product) की मात्रा और खर्च: अभी उपलब्ध नहीं। सामान्य और जांच आधारित मात्रा कभी न जोड़ें।"
        },
        "update_report": false
      },
      "next_actions": {
        "number": 7,
        "key": "next_actions",
        "title": {"en":"Next actions","hi":"आगे क्या करें"},
        "empty_state": null,
        "actions": [
          {"key":"add_soil_test","available":true,"label":{"en":"Add soil test (optional)","hi":"मिट्टी जांच जोड़ें (वैकल्पिक)"},"optional":true},
          {"key":"review_soil_test","available":false,"label":{"en":"Review soil test","hi":"मिट्टी जांच देखें"},"pending_count":0},
          {"key":"new_assessment","available":true,"label":{"en":"New assessment","hi":"नया आकलन"}},
          {"key":"update_report","available":true,"label":{"en":"Update report","hi":"रिपोर्ट अपडेट करें"},"highlight":false},
          {
            "key": "ask_expert",
            "available": true,
            "label": {"en":"Not sure? Ask your agriculture expert or KVK.","hi":"शंका हो तो कृषि सलाहकार या KVK से पूछें।"}
          }
        ]
      },
      "technical": {
        "number": 8,
        "key": "technical",
        "title": {"en":"Technical details","hi":"तकनीकी जानकारी"},
        "empty_state": null,
        "collapsed": true,
        "measurements": [],
        "matched_rules": [
          {"soil_problem_id":3,"evidence_all":["reported"],"sources":["assessment"],"rules":[{"id":3,"version":1,"evidence":"reported"}]},
          {"soil_problem_id":1,"evidence_all":["reported"],"sources":["assessment"],"rules":[{"id":1,"version":1,"evidence":"reported"}]}
        ],
        "not_confirmed_rules": [],
        "standards": [],
        "recommendation": {
          "id": 1,
          "rows_used": [
            {"nutrient_code":"N","row_id":1,"soil_status":"general","standard_code":null},
            {"nutrient_code":"K2O","row_id":5,"soil_status":"general","standard_code":null}
          ]
        },
        "engine_version": "3",
        "snapshot_version": 3,
        "generated_at": "2026-11-24T06:00:00+00:00"
      }
    }
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

</details>

<details>
<summary><b>B. Soil test only — GET /api/account/farm-crops/1/soil-health-report (live, 200)</b></summary>

```json
{
  "status": true,
  "data": {
    "id": null,
    "assessment_id": null,
    "basis": "soil_test",
    "engine_version": "3",
    "version_label": "live",
    "title": {"en":"Your soil report","hi":"आपकी मिट्टी की रिपोर्ट"},
    "generated_at": "2026-11-24T06:00:00+00:00",
    "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "revision": null,
    "updated_label": null,
    "assessed_at": null,
    "assessed_at_label": null,
    "assessed_at_time_label": null,
    "area_scope": "crop_area",
    "area_label": {"en":"Crop area","hi":"फसल क्षेत्र"},
    "is_latest": true,
    "latest_report": null,
    "older_notice": null,
    "newer_evidence_available": false,
    "newer_evidence_notice": null,
    "can_regenerate": false,
    "regenerate_texts": {
      "button": {"en":"Update report","hi":"रिपोर्ट अपडेट करें"},
      "confirm_title": {"en":"Update this report?","hi":"यह रिपोर्ट अपडेट करें?"},
      "confirm_text": {
        "en": "Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records.",
        "hi": "आपके उत्तर वही रहेंगे। रिपोर्ट नवीनतम सत्यापित मार्गदर्शन के साथ फिर से बनाई जाएगी। मौजूदा संस्करण हमारे रिकॉर्ड में सुरक्षित रहेगा।"
      },
      "hint": {"en":"Uses your same answers with the latest verified guidance.","hi":"आपके उन्हीं उत्तरों और नवीनतम सत्यापित मार्गदर्शन का उपयोग करता है।"}
    },
    "counts": {"findings":1,"treatments":1,"locked":0},
    "locked_label": {"en":"Need a soil test first","hi":"पहले मिट्टी जांच ज़रूरी"},
    "summary_label": {"en":"1 problem found","hi":"1 समस्या मिली"},
    "answers": [],
    "comparison": null,
    "missing_categories": [],
    "missing_notice": null,
    "no_findings": null,
    "findings": [
      {
        "index": 0,
        "soil_problem_id": 2,
        "slug": "quo-est",
        "name": {"en":"Nitrogen deficiency","hi":"नाइट्रोजन की कमी"},
        "type": "physical",
        "type_label": {"en":"Physical","hi":"भौतिक"},
        "priority": "high",
        "priority_label": {"en":"High priority","hi":"उच्च प्राथमिकता"},
        "evidence": "lab_supported",
        "evidence_label": {"en":"Confirmed by soil test","hi":"मिट्टी जांच से पुष्टि"},
        "evidence_all": ["lab_supported"],
        "light": "red",
        "matched_rules": [{"id":2,"version":1,"evidence":"lab_supported"}],
        "sources": ["soil_test"],
        "supporting_options": [],
        "supporting_lab": [
          {
            "parameter_code": "nitrogen",
            "status": "low",
            "standard_code": "fixture_nitrogen_v1",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन"},
            "status_label": {"en":"Low","hi":"कम"}
          }
        ],
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Nitrogen deficiency description","hi":"नाइट्रोजन की कमी description"},
          "possible_causes": {"en":null,"hi":null},
          "crop_impact": {"en":null,"hi":null},
          "identification_signs": {"en":null,"hi":null},
          "confirmation_guidance": {"en":null,"hi":null}
        },
        "image_url": null,
        "image_missing": false,
        "treatments_count": 1,
        "treatment_groups": [
          {
            "recommendation_type": "primary",
            "label": {"en":"Main treatment","hi":"मुख्य उपचार"},
            "help": {"en":"Start here.","hi":"यहाँ से शुरू करें।"},
            "items": [
              {
                "reference": false,
                "treatment_id": 3,
                "slug": "quis-tenetur-autem",
                "name": {"en":"Nitrogen top-up","hi":"नाइट्रोजन पूर्ति"},
                "type": "organic",
                "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
                "timing": {"application_timing":"before_sowing","application_days":2},
                "plan_key": "before_sowing",
                "timing_label": {"en":"2 days before sowing","hi":"बुवाई से 2 दिन पहले"},
                "timing_date_label": {"en":"Around 30 Oct 2026","hi":"लगभग 30 अक्टू. 2026"},
                "requires_soil_test": false,
                "requires_expert_review": false,
                "expert_review_label": null,
                "advisory": "recommended",
                "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
                "conditional": false,
                "conditional_label": null,
                "warning": null,
                "details_title": null,
                "details_unavailable": false,
                "locked": false,
                "locked_notice": null,
                "content": {
                  "short_description": {"en":null,"hi":null},
                  "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
                  "benefits": {"en":null,"hi":null},
                  "application_guidance": {"en":null,"hi":null},
                  "precautions": {"en":null,"hi":null},
                  "expected_improvement": {"en":null,"hi":null}
                },
                "image_urls": [],
                "missing_images_count": 0,
                "fertilizer_title": null,
                "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
                "products_note": {
                  "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
                  "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
                },
                "owner_finding_index": 0,
                "helps_problem_ids": [2],
                "for_problems_label": {"en":"For: Nitrogen deficiency","hi":"इनके लिए: नाइट्रोजन की कमी"}
              }
            ]
          }
        ],
        "no_treatments_notice": null
      }
    ],
    "treatments": {
      "3": {
        "treatment_id": 3,
        "slug": "quis-tenetur-autem",
        "name": {"en":"Nitrogen top-up","hi":"नाइट्रोजन पूर्ति"},
        "type": "organic",
        "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
        "timing": {"application_timing":"before_sowing","application_days":2},
        "plan_key": "before_sowing",
        "timing_label": {"en":"2 days before sowing","hi":"बुवाई से 2 दिन पहले"},
        "timing_date_label": {"en":"Around 30 Oct 2026","hi":"लगभग 30 अक्टू. 2026"},
        "requires_soil_test": false,
        "requires_expert_review": false,
        "expert_review_label": null,
        "advisory": "recommended",
        "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
        "conditional": false,
        "conditional_label": null,
        "warning": null,
        "details_title": null,
        "details_unavailable": false,
        "locked": false,
        "locked_notice": null,
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
          "benefits": {"en":null,"hi":null},
          "application_guidance": {"en":null,"hi":null},
          "precautions": {"en":null,"hi":null},
          "expected_improvement": {"en":null,"hi":null}
        },
        "image_urls": [],
        "missing_images_count": 0,
        "fertilizer_title": null,
        "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
        "products_note": {
          "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
          "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
        },
        "owner_finding_index": 0,
        "helps_problem_ids": [2],
        "for_problems_label": {"en":"For: Nitrogen deficiency","hi":"इनके लिए: नाइट्रोजन की कमी"}
      }
    },
    "plan": [
      {
        "key": "before_sowing",
        "label": {"en":"Before sowing","hi":"बुवाई से पहले"},
        "items": [
          {
            "treatment_id": 3,
            "name": {"en":"Nitrogen top-up","hi":"नाइट्रोजन पूर्ति"},
            "timing_label": {"en":"2 days before sowing","hi":"बुवाई से 2 दिन पहले"},
            "timing_date_label": {"en":"Around 30 Oct 2026","hi":"लगभग 30 अक्टू. 2026"},
            "for_problems_label": {"en":"For: Nitrogen deficiency","hi":"इनके लिए: नाइट्रोजन की कमी"}
          }
        ]
      }
    ],
    "plan_note": {
      "en": "Each treatment appears once, even if it helps more than one problem. Nothing is added to your timeline unless you choose to.",
      "hi": "हर उपचार एक ही बार दिखाया गया है, भले ही वह एक से अधिक समस्या में मदद करे। आपकी समय-सारिणी में अपने आप कुछ नहीं जोड़ा जाता।"
    },
    "treatments_available": true,
    "not_checked": null,
    "soil_test_cta": null,
    "basis_note": {"en":"Based on your soil test of 20 Nov 2026. Assessment not done.","hi":"20 नव. 2026 की मिट्टी जांच के अनुसार। आकलन नहीं हुआ।"},
    "disclaimer": {
      "en": "A guide based on your soil test of 20 Nov 2026 and verified farming rules. It is made from your latest information each time you open it.",
      "hi": "यह 20 नव. 2026 की आपकी मिट्टी जांच और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है। यह हर बार खोलने पर आपकी नई जानकारी से बनती है।"
    },
    "summary": {
      "title": {"en":"What to do?","hi":"क्या करना है?"},
      "questions": [
        {
          "key": "soil_status",
          "question": {"en":"How is my soil?","hi":"मेरी मिट्टी कैसी है?"},
          "answer": {
            "light": "red",
            "status_label": {"en":"Needs attention soon","hi":"जल्दी ध्यान दें"},
            "basis_sentence": {"en":"Based on your soil test of 20 Nov 2026. Assessment not done.","hi":"20 नव. 2026 की मिट्टी जांच के अनुसार। आकलन नहीं हुआ।"},
            "note": null
          }
        },
        {
          "key": "problems",
          "question": {"en":"What problems were found?","hi":"मिट्टी में क्या समस्या मिली?"},
          "answer": {
            "items": [
              {
                "soil_problem_id": 2,
                "name": {"en":"Nitrogen deficiency","hi":"नाइट्रोजन की कमी"},
                "evidence": "lab_supported",
                "evidence_label": {"en":"Confirmed by soil test","hi":"मिट्टी जांच से पुष्टि"},
                "light": "red"
              }
            ],
            "more_count": 0,
            "empty_text": null
          }
        },
        {
          "key": "what_when",
          "question": {"en":"What should I do, and when?","hi":"मुझे क्या करना है और कब?"},
          "answer": {
            "tasks": [
              {
                "treatment_id": 3,
                "name": {"en":"Nitrogen top-up","hi":"नाइट्रोजन पूर्ति"},
                "timing_label": {"en":"2 days before sowing","hi":"बुवाई से 2 दिन पहले"},
                "for_label": {"en":"For: Nitrogen deficiency","hi":"इनके लिए: नाइट्रोजन की कमी"}
              }
            ],
            "more_count": 0,
            "empty_text": null
          }
        },
        {
          "key": "take_care",
          "question": {"en":"What should I be careful about?","hi":"किस बात का ध्यान रखें?"},
          "answer": {"lines":[{"en":"Keep testing your soil from time to time.","hi":"समय-समय पर मिट्टी जांच कराते रहें।"}]}
        }
      ],
      "listen_text": {
        "en": "Needs attention soon. Nitrogen deficiency. 1. 2 days before sowing: Nitrogen top-up. Keep testing your soil from time to time.",
        "hi": "जल्दी ध्यान दें। नाइट्रोजन की कमी। 1. बुवाई से 2 दिन पहले: नाइट्रोजन पूर्ति। समय-समय पर मिट्टी जांच कराते रहें।"
      }
    },
    "sections": {
      "header": {
        "number": 1,
        "key": "header",
        "title": {"en":"Report header","hi":"रिपोर्ट की जानकारी"},
        "empty_state": null,
        "farm": {"id":1,"name":"laboriosam provident"},
        "crop": {"id":1,"name":{"en":"Wheat","hi":"गेहूं"}},
        "variety": {"en":"HD 2967","hi":"एचडी 2967"},
        "season": {"en":"Rabi","hi":"रबी"},
        "district": {"en":"Jaipur","hi":"Jaipur"},
        "area": {
          "scope": "crop_area",
          "label": {"en":"Crop area","hi":"फसल क्षेत्र"},
          "cultivated_area": "1",
          "area_unit": "hectare",
          "text": {"en":"1 Hectare","hi":"1 हेक्टेयर"}
        },
        "generated_at": "2026-11-24T06:00:00+00:00",
        "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "assessed_at": null,
        "assessed_at_label": {"en":"Not done","hi":"नहीं हुआ"},
        "soil_test": {
          "soil_test_id": 1,
          "date": "2026-11-20",
          "date_label": {"en":"20 Nov 2026","hi":"20 नव. 2026"},
          "age_label": {"en":"less than a month","hi":"एक महीने से कम"},
          "is_old": false,
          "area_scope": "crop_area",
          "area_label": {"en":"Crop area","hi":"फसल क्षेत्र"}
        },
        "soil_test_date_label": {"en":"20 Nov 2026","hi":"20 नव. 2026"}
      },
      "basis": {
        "number": 2,
        "key": "basis",
        "title": {"en":"Report basis","hi":"रिपोर्ट का आधार"},
        "empty_state": null,
        "basis": "lab_only",
        "label": {"en":"Soil test only","hi":"सिर्फ़ मिट्टी जांच"},
        "sentence": {"en":"Based on your soil test of 20 Nov 2026. Assessment not done.","hi":"20 नव. 2026 की मिट्टी जांच के अनुसार। आकलन नहीं हुआ।"},
        "soil_test_note": null
      },
      "soil_condition": {
        "number": 3,
        "key": "soil_condition",
        "title": {"en":"Soil condition","hi":"मिट्टी की स्थिति"},
        "empty_state": null,
        "answers": [],
        "answers_empty_state": {"en":"Soil assessment not completed. You can do it any time.","hi":"मिट्टी का आकलन नहीं हुआ। आप कभी भी कर सकते हैं।"},
        "lab": [
          {
            "parameter_code": "nitrogen",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन"},
            "state": "classified",
            "value_label": {"en":"8 kg/ha","hi":"8 kg/ha"},
            "status": "low",
            "status_label": {"en":"Low","hi":"कम"},
            "light": "red",
            "reason": null,
            "reason_label": null,
            "standard_code": "fixture_nitrogen_v1"
          },
          {
            "parameter_code": "phosphorus",
            "label": {"en":"Phosphorus (P)","hi":"फास्फोरस"},
            "state": "unclassified",
            "value_label": {"en":"12 ppm","hi":"12 ppm"},
            "status": null,
            "status_label": {"en":"Cannot be compared","hi":"तुलना नहीं हो सकी"},
            "light": "grey",
            "reason": "unit_mismatch",
            "reason_label": {"en":"Could not compare: unit does not match the standard","hi":"तुलना नहीं हो सकी: इकाई मानक से मेल नहीं खाती"},
            "standard_code": null
          },
          {
            "parameter_code": "potassium",
            "label": {"en":"Potassium (K)","hi":"पोटैशियम"},
            "state": "classified",
            "value_label": {"en":"15 kg/ha","hi":"15 kg/ha"},
            "status": "medium",
            "status_label": {"en":"Okay","hi":"ठीक-ठाक"},
            "light": "yellow",
            "reason": null,
            "reason_label": null,
            "standard_code": "fixture_potassium_v1"
          }
        ],
        "lab_empty_state": null
      },
      "problems": {
        "number": 4,
        "key": "problems",
        "title": {"en":"Soil problems","hi":"मिट्टी की समस्याएँ"},
        "empty_state": null,
        "findings": [
          {
            "index": 0,
            "soil_problem_id": 2,
            "slug": "quo-est",
            "name": {"en":"Nitrogen deficiency","hi":"नाइट्रोजन की कमी"},
            "type": "physical",
            "type_label": {"en":"Physical","hi":"भौतिक"},
            "priority": "high",
            "priority_label": {"en":"High priority","hi":"उच्च प्राथमिकता"},
            "evidence": "lab_supported",
            "evidence_label": {"en":"Confirmed by soil test","hi":"मिट्टी जांच से पुष्टि"},
            "evidence_all": ["lab_supported"],
            "light": "red",
            "matched_rules": [{"id":2,"version":1,"evidence":"lab_supported"}],
            "sources": ["soil_test"],
            "supporting_options": [],
            "supporting_lab": [
              {
                "parameter_code": "nitrogen",
                "status": "low",
                "standard_code": "fixture_nitrogen_v1",
                "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन"},
                "status_label": {"en":"Low","hi":"कम"}
              }
            ],
            "content": {
              "short_description": {"en":null,"hi":null},
              "description": {"en":"Nitrogen deficiency description","hi":"नाइट्रोजन की कमी description"},
              "possible_causes": {"en":null,"hi":null},
              "crop_impact": {"en":null,"hi":null},
              "identification_signs": {"en":null,"hi":null},
              "confirmation_guidance": {"en":null,"hi":null}
            },
            "image_url": null,
            "image_missing": false,
            "treatments_count": 1,
            "no_treatments_notice": null
          }
        ],
        "not_confirmed": [],
        "not_confirmed_text": null
      },
      "treatments": {
        "number": 5,
        "key": "treatments",
        "title": {"en":"Soil treatments","hi":"मिट्टी के उपचार"},
        "empty_state": null,
        "by_problem": [
          {
            "soil_problem_id": 2,
            "name": {"en":"Nitrogen deficiency","hi":"नाइट्रोजन की कमी"},
            "groups": [{"recommendation_type":"primary","label":{"en":"Main treatment","hi":"मुख्य उपचार"},"items":[{"treatment_id":3,"reference":false}]}]
          }
        ]
      },
      "fertilizer": {
        "number": 6,
        "key": "fertilizer",
        "title": {"en":"Fertilizer guidance","hi":"खाद की सलाह"},
        "empty_state": null,
        "state": "available",
        "recommendation_id": 1,
        "warning": null,
        "soil_test_rows": [
          {
            "nutrient_code": "N",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन (N)"},
            "basis": "soil_test",
            "basis_label": {"en":"Soil test","hi":"जांच आधारित"},
            "row_id": 2,
            "soil_status": "low",
            "status_label": {"en":"Low","hi":"कम"},
            "standard_code": "fixture_nitrogen_v1",
            "recommended_quantity": "100",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"100 kg per hectare","hi":"100 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "100",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 100 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 100 किलो"},
            "reason": null,
            "reason_label": null
          },
          {
            "nutrient_code": "K2O",
            "label": {"en":"Potash (K2O)","hi":"पोटाश (K2O)"},
            "basis": "soil_test",
            "basis_label": {"en":"Soil test","hi":"जांच आधारित"},
            "row_id": 7,
            "soil_status": "medium",
            "status_label": {"en":"Okay","hi":"ठीक-ठाक"},
            "standard_code": "fixture_potassium_v1",
            "recommended_quantity": "40",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"40 kg per hectare","hi":"40 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "40",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 40 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 40 किलो"},
            "reason": null,
            "reason_label": null
          }
        ],
        "general_rows": [],
        "unavailable": [
          {
            "nutrient_code": "P2O5",
            "label": {"en":"Phosphate (P2O5)","hi":"फॉस्फेट (P2O5)"},
            "basis": "unavailable",
            "basis_label": {"en":"Not available","hi":"उपलब्ध नहीं"},
            "row_id": null,
            "soil_status": null,
            "status_label": null,
            "standard_code": null,
            "recommended_quantity": null,
            "unit_code": null,
            "area_unit_code": null,
            "quantity_label": null,
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": null,
            "crop_total_label": null,
            "reason": "no_rows",
            "reason_label": {"en":"No approved advice for this nutrient","hi":"इस पोषक तत्व की स्वीकृत सलाह उपलब्ध नहीं"}
          }
        ],
        "crop_total_note": null,
        "products": [
          {
            "id": 1,
            "name": {"en":"Compost","hi":"कम्पोस्ट"},
            "image_url": null,
            "image_missing": false,
            "treatment_ids": [3],
            "conditional": false,
            "for_label": {"en":"For: Nitrogen top-up","hi":"इनके लिए: नाइट्रोजन पूर्ति"},
            "conditional_label": {"en":"Can be used","hi":"उपयोग कर सकते हैं"}
          }
        ],
        "product_amount_note": {
          "en": "Product amount and cost: not available yet. Never add general and soil-test amounts together.",
          "hi": "खाद (product) की मात्रा और खर्च: अभी उपलब्ध नहीं। सामान्य और जांच आधारित मात्रा कभी न जोड़ें।"
        },
        "update_report": false
      },
      "next_actions": {
        "number": 7,
        "key": "next_actions",
        "title": {"en":"Next actions","hi":"आगे क्या करें"},
        "empty_state": null,
        "actions": [
          {"key":"add_soil_test","available":false,"label":{"en":"Add soil test (optional)","hi":"मिट्टी जांच जोड़ें (वैकल्पिक)"},"optional":true},
          {"key":"review_soil_test","available":true,"label":{"en":"Review soil test","hi":"मिट्टी जांच देखें"},"pending_count":0},
          {"key":"new_assessment","available":true,"label":{"en":"Do soil assessment","hi":"मिट्टी का आकलन करें"}},
          {"key":"update_report","available":false,"label":{"en":"Update report","hi":"रिपोर्ट अपडेट करें"},"highlight":false},
          {
            "key": "ask_expert",
            "available": true,
            "label": {"en":"Not sure? Ask your agriculture expert or KVK.","hi":"शंका हो तो कृषि सलाहकार या KVK से पूछें।"}
          }
        ]
      },
      "technical": {
        "number": 8,
        "key": "technical",
        "title": {"en":"Technical details","hi":"तकनीकी जानकारी"},
        "empty_state": null,
        "collapsed": true,
        "measurements": [
          {
            "parameter_code": "nitrogen",
            "reported_value": "8",
            "numeric_value": "8",
            "qualifier": "eq",
            "unit_code": "kg_ha",
            "reporting_basis": "available_n",
            "test_method": "fixture_method",
            "confirmed": true,
            "state": "classified",
            "status": "low",
            "standard_code": "fixture_nitrogen_v1",
            "reason": null
          },
          {
            "parameter_code": "phosphorus",
            "reported_value": "12",
            "numeric_value": "12",
            "qualifier": "eq",
            "unit_code": "ppm",
            "reporting_basis": "available_p",
            "test_method": "fixture_method",
            "confirmed": true,
            "state": "unclassified",
            "status": null,
            "standard_code": null,
            "reason": "unit_mismatch"
          },
          {
            "parameter_code": "potassium",
            "reported_value": "15",
            "numeric_value": "15",
            "qualifier": "eq",
            "unit_code": "kg_ha",
            "reporting_basis": "available_k",
            "test_method": "fixture_method",
            "confirmed": true,
            "state": "classified",
            "status": "medium",
            "standard_code": "fixture_potassium_v1",
            "reason": null
          }
        ],
        "matched_rules": [{"soil_problem_id":2,"evidence_all":["lab_supported"],"sources":["soil_test"],"rules":[{"id":2,"version":1,"evidence":"lab_supported"}]}],
        "not_confirmed_rules": [],
        "standards": [
          {
            "code": "fixture_nitrogen_v1",
            "source": "Synthetic test fixture",
            "source_reference": "Synthetic test fixture only; not an agricultural standard."
          },
          {
            "code": "fixture_potassium_v1",
            "source": "Synthetic test fixture",
            "source_reference": "Synthetic test fixture only; not an agricultural standard."
          }
        ],
        "recommendation": {
          "id": 1,
          "rows_used": [
            {"nutrient_code":"N","row_id":2,"soil_status":"low","standard_code":"fixture_nitrogen_v1"},
            {"nutrient_code":"K2O","row_id":7,"soil_status":"medium","standard_code":"fixture_potassium_v1"}
          ]
        },
        "engine_version": "3",
        "snapshot_version": 3,
        "generated_at": "2026-11-24T06:00:00+00:00"
      }
    }
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

</details>

<details>
<summary><b>C. Assessment + soil test — GET /api/account/farm-crops/1/soil-health-report (stored, 200)</b></summary>

```json
{
  "status": true,
  "data": {
    "id": 1,
    "assessment_id": 1,
    "basis": "combined",
    "engine_version": "3",
    "version_label": "saved",
    "title": {"en":"Your soil report","hi":"आपकी मिट्टी की रिपोर्ट"},
    "generated_at": "2026-11-24T06:00:00+00:00",
    "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "revision": 1,
    "updated_label": null,
    "assessed_at": "2026-11-24T06:00:00+00:00",
    "assessed_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "assessed_at_time_label": {"en":"24 Nov 2026, 11:30 AM","hi":"24 नव. 2026, 11:30 दोपहर"},
    "area_scope": "crop_area",
    "area_label": {"en":"Crop area","hi":"फसल क्षेत्र"},
    "is_latest": true,
    "latest_report": null,
    "older_notice": null,
    "newer_evidence_available": false,
    "newer_evidence_notice": null,
    "can_regenerate": true,
    "regenerate_texts": {
      "button": {"en":"Update report","hi":"रिपोर्ट अपडेट करें"},
      "confirm_title": {"en":"Update this report?","hi":"यह रिपोर्ट अपडेट करें?"},
      "confirm_text": {
        "en": "Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records.",
        "hi": "आपके उत्तर वही रहेंगे। रिपोर्ट नवीनतम सत्यापित मार्गदर्शन के साथ फिर से बनाई जाएगी। मौजूदा संस्करण हमारे रिकॉर्ड में सुरक्षित रहेगा।"
      },
      "hint": {"en":"Uses your same answers with the latest verified guidance.","hi":"आपके उन्हीं उत्तरों और नवीनतम सत्यापित मार्गदर्शन का उपयोग करता है।"}
    },
    "counts": {"findings":2,"treatments":3,"locked":1},
    "locked_label": {"en":"Need a soil test first","hi":"पहले मिट्टी जांच ज़रूरी"},
    "summary_label": {"en":"2 problems found","hi":"2 समस्याएँ मिलीं"},
    "answers": [
      {
        "category": "soil_texture",
        "label": {"en":"Soil Type","hi":"मिट्टी का प्रकार"},
        "value": {"en":"Loam","hi":"दोमट मिट्टी"},
        "option_ids": [1],
        "image_key": "soil_texture_loamy",
        "image_url": "/images/soil-assessment/soil-types/loamy-soil-field.png",
        "image_missing": false
      },
      {
        "category": "soil_color",
        "label": {"en":"Soil Colour","hi":"मिट्टी का रंग"},
        "value": {"en":"Black","hi":"काली मिट्टी"},
        "option_ids": [15],
        "image_key": "soil_color_black",
        "image_url": "/images/soil-assessment/soil-colors/black-soil.png",
        "image_missing": false
      },
      {
        "category": "water_behavior",
        "label": {"en":"Water Behaviour","hi":"मिट्टी में पानी का व्यवहार"},
        "value": {"en":"Retains Moisture Longer","hi":"मिट्टी लंबे समय तक नमी रखती है"},
        "option_ids": [30],
        "image_key": "water_behavior_retains_moisture",
        "image_url": "/images/soil-assessment/water-behaviour/long_retention.png",
        "image_missing": false
      },
      {
        "category": "crop_performance",
        "label": {"en":"Crop Performance","hi":"फसल की बढ़वार"},
        "value": {"en":"Good","hi":"अच्छी"},
        "option_ids": [35],
        "image_key": "crop_performance_good",
        "image_url": "/images/soil-assessment/crop-performance/good.png",
        "image_missing": false
      },
      {
        "category": "soil_moisture",
        "label": {"en":"Soil Moisture","hi":"मिट्टी की नमी"},
        "value": {"en":"Moderately Moist","hi":"सामान्य नम मिट्टी"},
        "option_ids": [44],
        "image_key": "soil_moisture_moist",
        "image_url": "/images/soil-assessment/soil-moisture/moderately_moist.png",
        "image_missing": false
      },
      {
        "category": "soil_problems",
        "label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
        "value": {"en":"Hard Soil, Waterlogging","hi":"कठोर मिट्टी, जलभराव"},
        "option_ids": [49,51],
        "image_key": "soil_problems_soil_compaction",
        "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
        "image_missing": false
      }
    ],
    "comparison": null,
    "missing_categories": [],
    "missing_notice": null,
    "no_findings": null,
    "findings": [
      {
        "index": 0,
        "soil_problem_id": 2,
        "slug": "consequatur-sunt",
        "name": {"en":"Nitrogen deficiency","hi":"नाइट्रोजन की कमी"},
        "type": "physical",
        "type_label": {"en":"Physical","hi":"भौतिक"},
        "priority": "high",
        "priority_label": {"en":"High priority","hi":"उच्च प्राथमिकता"},
        "evidence": "lab_supported",
        "evidence_label": {"en":"Confirmed by soil test","hi":"मिट्टी जांच से पुष्टि"},
        "evidence_all": ["lab_supported"],
        "light": "red",
        "matched_rules": [{"id":2,"version":1,"evidence":"lab_supported"}],
        "sources": ["soil_test"],
        "supporting_options": [],
        "supporting_lab": [
          {
            "parameter_code": "nitrogen",
            "status": "low",
            "standard_code": "fixture_nitrogen_v1",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन"},
            "status_label": {"en":"Low","hi":"कम"}
          }
        ],
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Nitrogen deficiency description","hi":"नाइट्रोजन की कमी description"},
          "possible_causes": {"en":null,"hi":null},
          "crop_impact": {"en":null,"hi":null},
          "identification_signs": {"en":null,"hi":null},
          "confirmation_guidance": {"en":null,"hi":null}
        },
        "image_url": null,
        "image_missing": false,
        "treatments_count": 1,
        "treatment_groups": [
          {
            "recommendation_type": "primary",
            "label": {"en":"Main treatment","hi":"मुख्य उपचार"},
            "help": {"en":"Start here.","hi":"यहाँ से शुरू करें।"},
            "items": [
              {
                "reference": false,
                "treatment_id": 3,
                "slug": "repudiandae-aut",
                "name": {"en":"Nitrogen top-up","hi":"नाइट्रोजन पूर्ति"},
                "type": "organic",
                "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
                "timing": {"application_timing":"before_sowing","application_days":2},
                "plan_key": "before_sowing",
                "timing_label": {"en":"2 days before sowing","hi":"बुवाई से 2 दिन पहले"},
                "timing_date_label": {"en":"Around 30 Oct 2026","hi":"लगभग 30 अक्टू. 2026"},
                "requires_soil_test": false,
                "requires_expert_review": false,
                "expert_review_label": null,
                "advisory": "recommended",
                "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
                "conditional": false,
                "conditional_label": null,
                "warning": null,
                "details_title": null,
                "details_unavailable": false,
                "locked": false,
                "locked_notice": null,
                "content": {
                  "short_description": {"en":null,"hi":null},
                  "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
                  "benefits": {"en":null,"hi":null},
                  "application_guidance": {"en":null,"hi":null},
                  "precautions": {"en":null,"hi":null},
                  "expected_improvement": {"en":null,"hi":null}
                },
                "image_urls": [],
                "missing_images_count": 0,
                "fertilizer_title": null,
                "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
                "products_note": {
                  "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
                  "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
                },
                "owner_finding_index": 0,
                "helps_problem_ids": [2],
                "for_problems_label": {"en":"For: Nitrogen deficiency","hi":"इनके लिए: नाइट्रोजन की कमी"}
              }
            ]
          }
        ],
        "no_treatments_notice": null
      },
      {
        "index": 1,
        "soil_problem_id": 1,
        "slug": "eveniet-porro",
        "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
        "type": "physical",
        "type_label": {"en":"Physical","hi":"भौतिक"},
        "priority": "medium",
        "priority_label": {"en":"Medium priority","hi":"मध्यम प्राथमिकता"},
        "evidence": "reported",
        "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
        "evidence_all": ["reported"],
        "light": "yellow",
        "matched_rules": [{"id":1,"version":1,"evidence":"reported"}],
        "sources": ["assessment"],
        "supporting_options": [
          {
            "id": 49,
            "category": "soil_problems",
            "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
            "name": {"en":"Hard Soil","hi":"कठोर मिट्टी"},
            "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
            "image_missing": false
          }
        ],
        "supporting_lab": [],
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Soil Compaction description","hi":"मिट्टी का संघनन description"},
          "possible_causes": {"en":null,"hi":null},
          "crop_impact": {"en":null,"hi":null},
          "identification_signs": {"en":null,"hi":null},
          "confirmation_guidance": {"en":null,"hi":null}
        },
        "image_url": null,
        "image_missing": false,
        "treatments_count": 2,
        "treatment_groups": [
          {
            "recommendation_type": "confirmation",
            "label": {"en":"Confirm first","hi":"पहले पुष्टि करें"},
            "help": {"en":"Check before treating.","hi":"उपचार से पहले जाँच करें।"},
            "items": [
              {
                "reference": false,
                "treatment_id": 2,
                "slug": "in-animi",
                "name": {"en":"Gypsum check","hi":"जिप्सम जांच"},
                "type": "organic",
                "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
                "timing": {"application_timing":"immediate","application_days":null},
                "plan_key": "now",
                "timing_label": {"en":"Now","hi":"अभी"},
                "timing_date_label": null,
                "requires_soil_test": true,
                "requires_expert_review": false,
                "expert_review_label": null,
                "advisory": "information_only",
                "advisory_label": {"en":"Information only","hi":"केवल जानकारी के लिए"},
                "conditional": true,
                "conditional_label": {"en":"Do this only after a soil test confirms it.","hi":"यह काम सिर्फ़ मिट्टी जांच से पुष्टि होने के बाद करें।"},
                "warning": {
                  "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
                  "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
                },
                "details_title": {"en":"For information — after a soil test","hi":"जानकारी के लिए — मिट्टी जांच के बाद"},
                "details_unavailable": false,
                "locked": true,
                "locked_notice": {
                  "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
                  "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
                },
                "content": {
                  "short_description": {"en":null,"hi":null},
                  "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
                  "benefits": {"en":null,"hi":null},
                  "application_guidance": {"en":null,"hi":null},
                  "precautions": {"en":null,"hi":null},
                  "expected_improvement": {"en":null,"hi":null}
                },
                "image_urls": [],
                "missing_images_count": 0,
                "fertilizer_title": {"en":"Possible products after a soil test","hi":"मिट्टी जांच के बाद संभावित उत्पाद"},
                "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
                "products_note": {
                  "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
                  "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
                },
                "owner_finding_index": 1,
                "helps_problem_ids": [1],
                "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ]
          },
          {
            "recommendation_type": "primary",
            "label": {"en":"Main treatment","hi":"मुख्य उपचार"},
            "help": {"en":"Start here.","hi":"यहाँ से शुरू करें।"},
            "items": [
              {
                "reference": false,
                "treatment_id": 1,
                "slug": "dolore-possimus-quia",
                "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
                "type": "organic",
                "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
                "timing": {"application_timing":"before_sowing","application_days":5},
                "plan_key": "before_sowing",
                "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
                "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
                "requires_soil_test": false,
                "requires_expert_review": true,
                "expert_review_label": {"en":"Ask an expert first","hi":"पहले विशेषज्ञ से सलाह लें"},
                "advisory": "recommended",
                "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
                "conditional": false,
                "conditional_label": null,
                "warning": null,
                "details_title": null,
                "details_unavailable": false,
                "locked": false,
                "locked_notice": null,
                "content": {
                  "short_description": {"en":null,"hi":null},
                  "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
                  "benefits": {"en":null,"hi":null},
                  "application_guidance": {"en":null,"hi":null},
                  "precautions": {"en":null,"hi":null},
                  "expected_improvement": {"en":null,"hi":null}
                },
                "image_urls": [],
                "missing_images_count": 0,
                "fertilizer_title": null,
                "fertilizer_options": [],
                "products_note": null,
                "owner_finding_index": 1,
                "helps_problem_ids": [1],
                "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ]
          }
        ],
        "no_treatments_notice": null
      }
    ],
    "treatments": {
      "3": {
        "treatment_id": 3,
        "slug": "repudiandae-aut",
        "name": {"en":"Nitrogen top-up","hi":"नाइट्रोजन पूर्ति"},
        "type": "organic",
        "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
        "timing": {"application_timing":"before_sowing","application_days":2},
        "plan_key": "before_sowing",
        "timing_label": {"en":"2 days before sowing","hi":"बुवाई से 2 दिन पहले"},
        "timing_date_label": {"en":"Around 30 Oct 2026","hi":"लगभग 30 अक्टू. 2026"},
        "requires_soil_test": false,
        "requires_expert_review": false,
        "expert_review_label": null,
        "advisory": "recommended",
        "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
        "conditional": false,
        "conditional_label": null,
        "warning": null,
        "details_title": null,
        "details_unavailable": false,
        "locked": false,
        "locked_notice": null,
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
          "benefits": {"en":null,"hi":null},
          "application_guidance": {"en":null,"hi":null},
          "precautions": {"en":null,"hi":null},
          "expected_improvement": {"en":null,"hi":null}
        },
        "image_urls": [],
        "missing_images_count": 0,
        "fertilizer_title": null,
        "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
        "products_note": {
          "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
          "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
        },
        "owner_finding_index": 0,
        "helps_problem_ids": [2],
        "for_problems_label": {"en":"For: Nitrogen deficiency","hi":"इनके लिए: नाइट्रोजन की कमी"}
      },
      "2": {
        "treatment_id": 2,
        "slug": "in-animi",
        "name": {"en":"Gypsum check","hi":"जिप्सम जांच"},
        "type": "organic",
        "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
        "timing": {"application_timing":"immediate","application_days":null},
        "plan_key": "now",
        "timing_label": {"en":"Now","hi":"अभी"},
        "timing_date_label": null,
        "requires_soil_test": true,
        "requires_expert_review": false,
        "expert_review_label": null,
        "advisory": "information_only",
        "advisory_label": {"en":"Information only","hi":"केवल जानकारी के लिए"},
        "conditional": true,
        "conditional_label": {"en":"Do this only after a soil test confirms it.","hi":"यह काम सिर्फ़ मिट्टी जांच से पुष्टि होने के बाद करें।"},
        "warning": {
          "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
          "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
        },
        "details_title": {"en":"For information — after a soil test","hi":"जानकारी के लिए — मिट्टी जांच के बाद"},
        "details_unavailable": false,
        "locked": true,
        "locked_notice": {
          "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
          "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
        },
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
          "benefits": {"en":null,"hi":null},
          "application_guidance": {"en":null,"hi":null},
          "precautions": {"en":null,"hi":null},
          "expected_improvement": {"en":null,"hi":null}
        },
        "image_urls": [],
        "missing_images_count": 0,
        "fertilizer_title": {"en":"Possible products after a soil test","hi":"मिट्टी जांच के बाद संभावित उत्पाद"},
        "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
        "products_note": {
          "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
          "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
        },
        "owner_finding_index": 1,
        "helps_problem_ids": [1],
        "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
      },
      "1": {
        "treatment_id": 1,
        "slug": "dolore-possimus-quia",
        "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
        "type": "organic",
        "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
        "timing": {"application_timing":"before_sowing","application_days":5},
        "plan_key": "before_sowing",
        "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
        "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
        "requires_soil_test": false,
        "requires_expert_review": true,
        "expert_review_label": {"en":"Ask an expert first","hi":"पहले विशेषज्ञ से सलाह लें"},
        "advisory": "recommended",
        "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
        "conditional": false,
        "conditional_label": null,
        "warning": null,
        "details_title": null,
        "details_unavailable": false,
        "locked": false,
        "locked_notice": null,
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
          "benefits": {"en":null,"hi":null},
          "application_guidance": {"en":null,"hi":null},
          "precautions": {"en":null,"hi":null},
          "expected_improvement": {"en":null,"hi":null}
        },
        "image_urls": [],
        "missing_images_count": 0,
        "fertilizer_title": null,
        "fertilizer_options": [],
        "products_note": null,
        "owner_finding_index": 1,
        "helps_problem_ids": [1],
        "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
      }
    },
    "plan": [
      {
        "key": "before_sowing",
        "label": {"en":"Before sowing","hi":"बुवाई से पहले"},
        "items": [
          {
            "treatment_id": 3,
            "name": {"en":"Nitrogen top-up","hi":"नाइट्रोजन पूर्ति"},
            "timing_label": {"en":"2 days before sowing","hi":"बुवाई से 2 दिन पहले"},
            "timing_date_label": {"en":"Around 30 Oct 2026","hi":"लगभग 30 अक्टू. 2026"},
            "for_problems_label": {"en":"For: Nitrogen deficiency","hi":"इनके लिए: नाइट्रोजन की कमी"}
          },
          {
            "treatment_id": 1,
            "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
            "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
            "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
            "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
          }
        ]
      }
    ],
    "plan_note": {
      "en": "Each treatment appears once, even if it helps more than one problem. Nothing is added to your timeline unless you choose to.",
      "hi": "हर उपचार एक ही बार दिखाया गया है, भले ही वह एक से अधिक समस्या में मदद करे। आपकी समय-सारिणी में अपने आप कुछ नहीं जोड़ा जाता।"
    },
    "treatments_available": true,
    "not_checked": null,
    "soil_test_cta": null,
    "basis_note": {
      "en": "Based on your assessment of 24 Nov 2026 and your soil test of 20 Nov 2026.",
      "hi": "आपके 24 नव. 2026 के आकलन और 20 नव. 2026 की मिट्टी जांच के अनुसार।"
    },
    "disclaimer": {
      "en": "A guide based on your observations, your soil test and verified farming rules. This report is based on your assessment of 24 Nov 2026 and your soil test of 20 Nov 2026. It changes only when you choose Update report.",
      "hi": "यह आपके अवलोकनों, आपकी मिट्टी जांच और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है। यह रिपोर्ट 24 नव. 2026 के आपके आकलन और 20 नव. 2026 की मिट्टी जांच पर आधारित है। यह तभी बदलती है जब आप “रिपोर्ट अपडेट करें” चुनते हैं।"
    },
    "summary": {
      "title": {"en":"What to do?","hi":"क्या करना है?"},
      "questions": [
        {
          "key": "soil_status",
          "question": {"en":"How is my soil?","hi":"मेरी मिट्टी कैसी है?"},
          "answer": {
            "light": "red",
            "status_label": {"en":"Needs attention soon","hi":"जल्दी ध्यान दें"},
            "basis_sentence": {
              "en": "Based on your assessment of 24 Nov 2026 and your soil test of 20 Nov 2026.",
              "hi": "आपके 24 नव. 2026 के आकलन और 20 नव. 2026 की मिट्टी जांच के अनुसार।"
            },
            "note": null
          }
        },
        {
          "key": "problems",
          "question": {"en":"What problems were found?","hi":"मिट्टी में क्या समस्या मिली?"},
          "answer": {
            "items": [
              {
                "soil_problem_id": 2,
                "name": {"en":"Nitrogen deficiency","hi":"नाइट्रोजन की कमी"},
                "evidence": "lab_supported",
                "evidence_label": {"en":"Confirmed by soil test","hi":"मिट्टी जांच से पुष्टि"},
                "light": "red"
              },
              {
                "soil_problem_id": 1,
                "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
                "evidence": "reported",
                "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
                "light": "yellow"
              }
            ],
            "more_count": 0,
            "empty_text": null
          }
        },
        {
          "key": "what_when",
          "question": {"en":"What should I do, and when?","hi":"मुझे क्या करना है और कब?"},
          "answer": {
            "tasks": [
              {
                "treatment_id": 3,
                "name": {"en":"Nitrogen top-up","hi":"नाइट्रोजन पूर्ति"},
                "timing_label": {"en":"2 days before sowing","hi":"बुवाई से 2 दिन पहले"},
                "for_label": {"en":"For: Nitrogen deficiency","hi":"इनके लिए: नाइट्रोजन की कमी"}
              },
              {
                "treatment_id": 1,
                "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
                "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
                "for_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ],
            "more_count": 0,
            "empty_text": null
          }
        },
        {
          "key": "take_care",
          "question": {"en":"What should I be careful about?","hi":"किस बात का ध्यान रखें?"},
          "answer": {
            "lines": [
              {"en":"Do these only after a soil test: Gypsum check.","hi":"ये काम सिर्फ़ मिट्टी जांच के बाद करें: जिप्सम जांच।"},
              {"en":"Ask an expert first: Deep ploughing.","hi":"पहले विशेषज्ञ से पूछें: गहरी जुताई।"}
            ]
          }
        }
      ],
      "listen_text": {
        "en": "Needs attention soon. Nitrogen deficiency, Soil Compaction. 1. 2 days before sowing: Nitrogen top-up. 2. 5 days before sowing: Deep ploughing. Do these only after a soil test: Gypsum check. Ask an expert first: Deep ploughing.",
        "hi": "जल्दी ध्यान दें। नाइट्रोजन की कमी, मिट्टी का संघनन। 1. बुवाई से 2 दिन पहले: नाइट्रोजन पूर्ति। 2. बुवाई से 5 दिन पहले: गहरी जुताई। ये काम सिर्फ़ मिट्टी जांच के बाद करें: जिप्सम जांच। पहले विशेषज्ञ से पूछें: गहरी जुताई।"
      }
    },
    "sections": {
      "header": {
        "number": 1,
        "key": "header",
        "title": {"en":"Report header","hi":"रिपोर्ट की जानकारी"},
        "empty_state": null,
        "farm": {"id":1,"name":"autem rem"},
        "crop": {"id":1,"name":{"en":"Wheat","hi":"गेहूं"}},
        "variety": {"en":"HD 2967","hi":"एचडी 2967"},
        "season": {"en":"Rabi","hi":"रबी"},
        "district": {"en":"Jaipur","hi":"Jaipur"},
        "area": {
          "scope": "crop_area",
          "label": {"en":"Crop area","hi":"फसल क्षेत्र"},
          "cultivated_area": "1",
          "area_unit": "hectare",
          "text": {"en":"1 Hectare","hi":"1 हेक्टेयर"}
        },
        "generated_at": "2026-11-24T06:00:00+00:00",
        "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "assessed_at": "2026-11-24T06:00:00+00:00",
        "assessed_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "soil_test": {
          "soil_test_id": 1,
          "date": "2026-11-20",
          "date_label": {"en":"20 Nov 2026","hi":"20 नव. 2026"},
          "age_label": {"en":"less than a month","hi":"एक महीने से कम"},
          "is_old": false,
          "area_scope": "crop_area",
          "area_label": {"en":"Crop area","hi":"फसल क्षेत्र"}
        },
        "soil_test_date_label": {"en":"20 Nov 2026","hi":"20 नव. 2026"}
      },
      "basis": {
        "number": 2,
        "key": "basis",
        "title": {"en":"Report basis","hi":"रिपोर्ट का आधार"},
        "empty_state": null,
        "basis": "combined",
        "label": {"en":"Assessment + soil test","hi":"आकलन + मिट्टी जांच"},
        "sentence": {
          "en": "Based on your assessment of 24 Nov 2026 and your soil test of 20 Nov 2026.",
          "hi": "आपके 24 नव. 2026 के आकलन और 20 नव. 2026 की मिट्टी जांच के अनुसार।"
        },
        "soil_test_note": null
      },
      "soil_condition": {
        "number": 3,
        "key": "soil_condition",
        "title": {"en":"Soil condition","hi":"मिट्टी की स्थिति"},
        "empty_state": null,
        "answers": [
          {
            "category": "soil_texture",
            "label": {"en":"Soil Type","hi":"मिट्टी का प्रकार"},
            "value": {"en":"Loam","hi":"दोमट मिट्टी"},
            "option_ids": [1],
            "image_key": "soil_texture_loamy",
            "image_url": "/images/soil-assessment/soil-types/loamy-soil-field.png",
            "image_missing": false
          },
          {
            "category": "soil_color",
            "label": {"en":"Soil Colour","hi":"मिट्टी का रंग"},
            "value": {"en":"Black","hi":"काली मिट्टी"},
            "option_ids": [15],
            "image_key": "soil_color_black",
            "image_url": "/images/soil-assessment/soil-colors/black-soil.png",
            "image_missing": false
          },
          {
            "category": "water_behavior",
            "label": {"en":"Water Behaviour","hi":"मिट्टी में पानी का व्यवहार"},
            "value": {"en":"Retains Moisture Longer","hi":"मिट्टी लंबे समय तक नमी रखती है"},
            "option_ids": [30],
            "image_key": "water_behavior_retains_moisture",
            "image_url": "/images/soil-assessment/water-behaviour/long_retention.png",
            "image_missing": false
          },
          {
            "category": "crop_performance",
            "label": {"en":"Crop Performance","hi":"फसल की बढ़वार"},
            "value": {"en":"Good","hi":"अच्छी"},
            "option_ids": [35],
            "image_key": "crop_performance_good",
            "image_url": "/images/soil-assessment/crop-performance/good.png",
            "image_missing": false
          },
          {
            "category": "soil_moisture",
            "label": {"en":"Soil Moisture","hi":"मिट्टी की नमी"},
            "value": {"en":"Moderately Moist","hi":"सामान्य नम मिट्टी"},
            "option_ids": [44],
            "image_key": "soil_moisture_moist",
            "image_url": "/images/soil-assessment/soil-moisture/moderately_moist.png",
            "image_missing": false
          },
          {
            "category": "soil_problems",
            "label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
            "value": {"en":"Hard Soil, Waterlogging","hi":"कठोर मिट्टी, जलभराव"},
            "option_ids": [49,51],
            "image_key": "soil_problems_soil_compaction",
            "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
            "image_missing": false
          }
        ],
        "answers_empty_state": null,
        "lab": [
          {
            "parameter_code": "nitrogen",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन"},
            "state": "classified",
            "value_label": {"en":"8 kg/ha","hi":"8 kg/ha"},
            "status": "low",
            "status_label": {"en":"Low","hi":"कम"},
            "light": "red",
            "reason": null,
            "reason_label": null,
            "standard_code": "fixture_nitrogen_v1"
          },
          {
            "parameter_code": "potassium",
            "label": {"en":"Potassium (K)","hi":"पोटैशियम"},
            "state": "classified",
            "value_label": {"en":"15 kg/ha","hi":"15 kg/ha"},
            "status": "medium",
            "status_label": {"en":"Okay","hi":"ठीक-ठाक"},
            "light": "yellow",
            "reason": null,
            "reason_label": null,
            "standard_code": "fixture_potassium_v1"
          },
          {
            "parameter_code": "phosphorus",
            "label": {"en":"Phosphorus (P)","hi":"फास्फोरस"},
            "state": "not_tested",
            "value_label": null,
            "status": null,
            "status_label": {"en":"Not tested","hi":"जांच नहीं हुई"},
            "light": "grey",
            "reason": null,
            "reason_label": null,
            "standard_code": null
          }
        ],
        "lab_empty_state": null
      },
      "problems": {
        "number": 4,
        "key": "problems",
        "title": {"en":"Soil problems","hi":"मिट्टी की समस्याएँ"},
        "empty_state": null,
        "findings": [
          {
            "index": 0,
            "soil_problem_id": 2,
            "slug": "consequatur-sunt",
            "name": {"en":"Nitrogen deficiency","hi":"नाइट्रोजन की कमी"},
            "type": "physical",
            "type_label": {"en":"Physical","hi":"भौतिक"},
            "priority": "high",
            "priority_label": {"en":"High priority","hi":"उच्च प्राथमिकता"},
            "evidence": "lab_supported",
            "evidence_label": {"en":"Confirmed by soil test","hi":"मिट्टी जांच से पुष्टि"},
            "evidence_all": ["lab_supported"],
            "light": "red",
            "matched_rules": [{"id":2,"version":1,"evidence":"lab_supported"}],
            "sources": ["soil_test"],
            "supporting_options": [],
            "supporting_lab": [
              {
                "parameter_code": "nitrogen",
                "status": "low",
                "standard_code": "fixture_nitrogen_v1",
                "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन"},
                "status_label": {"en":"Low","hi":"कम"}
              }
            ],
            "content": {
              "short_description": {"en":null,"hi":null},
              "description": {"en":"Nitrogen deficiency description","hi":"नाइट्रोजन की कमी description"},
              "possible_causes": {"en":null,"hi":null},
              "crop_impact": {"en":null,"hi":null},
              "identification_signs": {"en":null,"hi":null},
              "confirmation_guidance": {"en":null,"hi":null}
            },
            "image_url": null,
            "image_missing": false,
            "treatments_count": 1,
            "no_treatments_notice": null
          },
          {
            "index": 1,
            "soil_problem_id": 1,
            "slug": "eveniet-porro",
            "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
            "type": "physical",
            "type_label": {"en":"Physical","hi":"भौतिक"},
            "priority": "medium",
            "priority_label": {"en":"Medium priority","hi":"मध्यम प्राथमिकता"},
            "evidence": "reported",
            "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
            "evidence_all": ["reported"],
            "light": "yellow",
            "matched_rules": [{"id":1,"version":1,"evidence":"reported"}],
            "sources": ["assessment"],
            "supporting_options": [
              {
                "id": 49,
                "category": "soil_problems",
                "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
                "name": {"en":"Hard Soil","hi":"कठोर मिट्टी"},
                "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
                "image_missing": false
              }
            ],
            "supporting_lab": [],
            "content": {
              "short_description": {"en":null,"hi":null},
              "description": {"en":"Soil Compaction description","hi":"मिट्टी का संघनन description"},
              "possible_causes": {"en":null,"hi":null},
              "crop_impact": {"en":null,"hi":null},
              "identification_signs": {"en":null,"hi":null},
              "confirmation_guidance": {"en":null,"hi":null}
            },
            "image_url": null,
            "image_missing": false,
            "treatments_count": 2,
            "no_treatments_notice": null
          }
        ],
        "not_confirmed": [{"soil_problem_id":3,"name":{"en":"Waterlogging","hi":"जलभराव"}}],
        "not_confirmed_text": {
          "en": "Your answers pointed to Waterlogging, but your soil test does not confirm it. No action needed for now.",
          "hi": "आपके उत्तरों से जलभराव का अंदेशा था, पर मिट्टी जांच से इसकी पुष्टि नहीं हुई। अभी कुछ करने की ज़रूरत नहीं।"
        }
      },
      "treatments": {
        "number": 5,
        "key": "treatments",
        "title": {"en":"Soil treatments","hi":"मिट्टी के उपचार"},
        "empty_state": null,
        "by_problem": [
          {
            "soil_problem_id": 2,
            "name": {"en":"Nitrogen deficiency","hi":"नाइट्रोजन की कमी"},
            "groups": [{"recommendation_type":"primary","label":{"en":"Main treatment","hi":"मुख्य उपचार"},"items":[{"treatment_id":3,"reference":false}]}]
          },
          {
            "soil_problem_id": 1,
            "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
            "groups": [
              {
                "recommendation_type": "confirmation",
                "label": {"en":"Confirm first","hi":"पहले पुष्टि करें"},
                "items": [{"treatment_id":2,"reference":false}]
              },
              {"recommendation_type":"primary","label":{"en":"Main treatment","hi":"मुख्य उपचार"},"items":[{"treatment_id":1,"reference":false}]}
            ]
          }
        ]
      },
      "fertilizer": {
        "number": 6,
        "key": "fertilizer",
        "title": {"en":"Fertilizer guidance","hi":"खाद की सलाह"},
        "empty_state": null,
        "state": "available",
        "recommendation_id": 1,
        "warning": null,
        "soil_test_rows": [
          {
            "nutrient_code": "N",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन (N)"},
            "basis": "soil_test",
            "basis_label": {"en":"Soil test","hi":"जांच आधारित"},
            "row_id": 2,
            "soil_status": "low",
            "status_label": {"en":"Low","hi":"कम"},
            "standard_code": "fixture_nitrogen_v1",
            "recommended_quantity": "100",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"100 kg per hectare","hi":"100 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "100",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 100 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 100 किलो"},
            "reason": null,
            "reason_label": null
          },
          {
            "nutrient_code": "K2O",
            "label": {"en":"Potash (K2O)","hi":"पोटाश (K2O)"},
            "basis": "soil_test",
            "basis_label": {"en":"Soil test","hi":"जांच आधारित"},
            "row_id": 7,
            "soil_status": "medium",
            "status_label": {"en":"Okay","hi":"ठीक-ठाक"},
            "standard_code": "fixture_potassium_v1",
            "recommended_quantity": "40",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"40 kg per hectare","hi":"40 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "40",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 40 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 40 किलो"},
            "reason": null,
            "reason_label": null
          }
        ],
        "general_rows": [],
        "unavailable": [],
        "crop_total_note": null,
        "products": [
          {
            "id": 1,
            "name": {"en":"Compost","hi":"कम्पोस्ट"},
            "image_url": null,
            "image_missing": false,
            "treatment_ids": [3,2],
            "conditional": false,
            "for_label": {"en":"For: Nitrogen top-up, Gypsum check","hi":"इनके लिए: नाइट्रोजन पूर्ति, जिप्सम जांच"},
            "conditional_label": {"en":"Can be used","hi":"उपयोग कर सकते हैं"}
          }
        ],
        "product_amount_note": {
          "en": "Product amount and cost: not available yet. Never add general and soil-test amounts together.",
          "hi": "खाद (product) की मात्रा और खर्च: अभी उपलब्ध नहीं। सामान्य और जांच आधारित मात्रा कभी न जोड़ें।"
        },
        "update_report": false
      },
      "next_actions": {
        "number": 7,
        "key": "next_actions",
        "title": {"en":"Next actions","hi":"आगे क्या करें"},
        "empty_state": null,
        "actions": [
          {"key":"add_soil_test","available":false,"label":{"en":"Add soil test (optional)","hi":"मिट्टी जांच जोड़ें (वैकल्पिक)"},"optional":true},
          {"key":"review_soil_test","available":true,"label":{"en":"Review soil test","hi":"मिट्टी जांच देखें"},"pending_count":0},
          {"key":"new_assessment","available":true,"label":{"en":"New assessment","hi":"नया आकलन"}},
          {"key":"update_report","available":true,"label":{"en":"Update report","hi":"रिपोर्ट अपडेट करें"},"highlight":false},
          {
            "key": "ask_expert",
            "available": true,
            "label": {"en":"Not sure? Ask your agriculture expert or KVK.","hi":"शंका हो तो कृषि सलाहकार या KVK से पूछें।"}
          }
        ]
      },
      "technical": {
        "number": 8,
        "key": "technical",
        "title": {"en":"Technical details","hi":"तकनीकी जानकारी"},
        "empty_state": null,
        "collapsed": true,
        "measurements": [
          {
            "parameter_code": "nitrogen",
            "reported_value": "8",
            "numeric_value": "8",
            "qualifier": "eq",
            "unit_code": "kg_ha",
            "reporting_basis": "available_n",
            "test_method": "fixture_method",
            "confirmed": true,
            "state": "classified",
            "status": "low",
            "standard_code": "fixture_nitrogen_v1",
            "reason": null
          },
          {
            "parameter_code": "potassium",
            "reported_value": "15",
            "numeric_value": "15",
            "qualifier": "eq",
            "unit_code": "kg_ha",
            "reporting_basis": "available_k",
            "test_method": "fixture_method",
            "confirmed": true,
            "state": "classified",
            "status": "medium",
            "standard_code": "fixture_potassium_v1",
            "reason": null
          }
        ],
        "matched_rules": [
          {"soil_problem_id":2,"evidence_all":["lab_supported"],"sources":["soil_test"],"rules":[{"id":2,"version":1,"evidence":"lab_supported"}]},
          {"soil_problem_id":1,"evidence_all":["reported"],"sources":["assessment"],"rules":[{"id":1,"version":1,"evidence":"reported"}]}
        ],
        "not_confirmed_rules": [{"soil_problem_id":3,"rules":[{"id":3,"version":1,"evidence":"reported"}]}],
        "standards": [
          {
            "code": "fixture_nitrogen_v1",
            "source": "Synthetic test fixture",
            "source_reference": "Synthetic test fixture only; not an agricultural standard."
          },
          {
            "code": "fixture_potassium_v1",
            "source": "Synthetic test fixture",
            "source_reference": "Synthetic test fixture only; not an agricultural standard."
          }
        ],
        "recommendation": {
          "id": 1,
          "rows_used": [
            {"nutrient_code":"N","row_id":2,"soil_status":"low","standard_code":"fixture_nitrogen_v1"},
            {"nutrient_code":"K2O","row_id":7,"soil_status":"medium","standard_code":"fixture_potassium_v1"}
          ]
        },
        "engine_version": "3",
        "snapshot_version": 3,
        "generated_at": "2026-11-24T06:00:00+00:00"
      }
    }
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

</details>

<details>
<summary><b>D. Assessment + soil test, partly usable — GET /api/account/farm-crops/1/soil-health-report (stored, 200)</b></summary>

```json
{
  "status": true,
  "data": {
    "id": 1,
    "assessment_id": 1,
    "basis": "combined",
    "engine_version": "3",
    "version_label": "saved",
    "title": {"en":"Your soil report","hi":"आपकी मिट्टी की रिपोर्ट"},
    "generated_at": "2026-11-24T06:00:00+00:00",
    "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "revision": 1,
    "updated_label": null,
    "assessed_at": "2026-11-24T06:00:00+00:00",
    "assessed_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "assessed_at_time_label": {"en":"24 Nov 2026, 11:30 AM","hi":"24 नव. 2026, 11:30 दोपहर"},
    "area_scope": "crop_area",
    "area_label": {"en":"Crop area","hi":"फसल क्षेत्र"},
    "is_latest": true,
    "latest_report": null,
    "older_notice": null,
    "newer_evidence_available": false,
    "newer_evidence_notice": null,
    "can_regenerate": true,
    "regenerate_texts": {
      "button": {"en":"Update report","hi":"रिपोर्ट अपडेट करें"},
      "confirm_title": {"en":"Update this report?","hi":"यह रिपोर्ट अपडेट करें?"},
      "confirm_text": {
        "en": "Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records.",
        "hi": "आपके उत्तर वही रहेंगे। रिपोर्ट नवीनतम सत्यापित मार्गदर्शन के साथ फिर से बनाई जाएगी। मौजूदा संस्करण हमारे रिकॉर्ड में सुरक्षित रहेगा।"
      },
      "hint": {"en":"Uses your same answers with the latest verified guidance.","hi":"आपके उन्हीं उत्तरों और नवीनतम सत्यापित मार्गदर्शन का उपयोग करता है।"}
    },
    "counts": {"findings":2,"treatments":2,"locked":1},
    "locked_label": {"en":"Need a soil test first","hi":"पहले मिट्टी जांच ज़रूरी"},
    "summary_label": {"en":"2 problems found","hi":"2 समस्याएँ मिलीं"},
    "answers": [
      {
        "category": "soil_texture",
        "label": {"en":"Soil Type","hi":"मिट्टी का प्रकार"},
        "value": {"en":"Loam","hi":"दोमट मिट्टी"},
        "option_ids": [1],
        "image_key": "soil_texture_loamy",
        "image_url": "/images/soil-assessment/soil-types/loamy-soil-field.png",
        "image_missing": false
      },
      {
        "category": "soil_color",
        "label": {"en":"Soil Colour","hi":"मिट्टी का रंग"},
        "value": {"en":"Black","hi":"काली मिट्टी"},
        "option_ids": [15],
        "image_key": "soil_color_black",
        "image_url": "/images/soil-assessment/soil-colors/black-soil.png",
        "image_missing": false
      },
      {
        "category": "water_behavior",
        "label": {"en":"Water Behaviour","hi":"मिट्टी में पानी का व्यवहार"},
        "value": {"en":"Retains Moisture Longer","hi":"मिट्टी लंबे समय तक नमी रखती है"},
        "option_ids": [30],
        "image_key": "water_behavior_retains_moisture",
        "image_url": "/images/soil-assessment/water-behaviour/long_retention.png",
        "image_missing": false
      },
      {
        "category": "crop_performance",
        "label": {"en":"Crop Performance","hi":"फसल की बढ़वार"},
        "value": {"en":"Good","hi":"अच्छी"},
        "option_ids": [35],
        "image_key": "crop_performance_good",
        "image_url": "/images/soil-assessment/crop-performance/good.png",
        "image_missing": false
      },
      {
        "category": "soil_moisture",
        "label": {"en":"Soil Moisture","hi":"मिट्टी की नमी"},
        "value": {"en":"Moderately Moist","hi":"सामान्य नम मिट्टी"},
        "option_ids": [44],
        "image_key": "soil_moisture_moist",
        "image_url": "/images/soil-assessment/soil-moisture/moderately_moist.png",
        "image_missing": false
      },
      {
        "category": "soil_problems",
        "label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
        "value": {"en":"Hard Soil, Waterlogging","hi":"कठोर मिट्टी, जलभराव"},
        "option_ids": [49,51],
        "image_key": "soil_problems_soil_compaction",
        "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
        "image_missing": false
      }
    ],
    "comparison": null,
    "missing_categories": [],
    "missing_notice": null,
    "no_findings": null,
    "findings": [
      {
        "index": 0,
        "soil_problem_id": 3,
        "slug": "qui-eius",
        "name": {"en":"Waterlogging","hi":"जलभराव"},
        "type": "physical",
        "type_label": {"en":"Physical","hi":"भौतिक"},
        "priority": "high",
        "priority_label": {"en":"High priority","hi":"उच्च प्राथमिकता"},
        "evidence": "reported",
        "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
        "evidence_all": ["reported"],
        "light": "red",
        "matched_rules": [{"id":3,"version":1,"evidence":"reported"}],
        "sources": ["assessment"],
        "supporting_options": [
          {
            "id": 51,
            "category": "soil_problems",
            "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
            "name": {"en":"Waterlogging","hi":"जलभराव"},
            "image_url": "/images/soil-assessment/soil-problems/waterlogging.webp",
            "image_missing": false
          }
        ],
        "supporting_lab": [],
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Waterlogging description","hi":"जलभराव description"},
          "possible_causes": {"en":null,"hi":null},
          "crop_impact": {"en":null,"hi":null},
          "identification_signs": {"en":null,"hi":null},
          "confirmation_guidance": {"en":null,"hi":null}
        },
        "image_url": null,
        "image_missing": false,
        "treatments_count": 0,
        "treatment_groups": [],
        "no_treatments_notice": {
          "en": "No verified treatment is available for this problem yet. Ask your local agriculture expert.",
          "hi": "इस समस्या के लिए अभी कोई सत्यापित उपचार उपलब्ध नहीं है। अपने स्थानीय कृषि विशेषज्ञ से पूछें।"
        }
      },
      {
        "index": 1,
        "soil_problem_id": 1,
        "slug": "labore-ratione-non",
        "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
        "type": "physical",
        "type_label": {"en":"Physical","hi":"भौतिक"},
        "priority": "medium",
        "priority_label": {"en":"Medium priority","hi":"मध्यम प्राथमिकता"},
        "evidence": "reported",
        "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
        "evidence_all": ["reported"],
        "light": "yellow",
        "matched_rules": [{"id":1,"version":1,"evidence":"reported"}],
        "sources": ["assessment"],
        "supporting_options": [
          {
            "id": 49,
            "category": "soil_problems",
            "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
            "name": {"en":"Hard Soil","hi":"कठोर मिट्टी"},
            "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
            "image_missing": false
          }
        ],
        "supporting_lab": [],
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Soil Compaction description","hi":"मिट्टी का संघनन description"},
          "possible_causes": {"en":null,"hi":null},
          "crop_impact": {"en":null,"hi":null},
          "identification_signs": {"en":null,"hi":null},
          "confirmation_guidance": {"en":null,"hi":null}
        },
        "image_url": null,
        "image_missing": false,
        "treatments_count": 2,
        "treatment_groups": [
          {
            "recommendation_type": "confirmation",
            "label": {"en":"Confirm first","hi":"पहले पुष्टि करें"},
            "help": {"en":"Check before treating.","hi":"उपचार से पहले जाँच करें।"},
            "items": [
              {
                "reference": false,
                "treatment_id": 2,
                "slug": "aut-aut-minima",
                "name": {"en":"Gypsum check","hi":"जिप्सम जांच"},
                "type": "organic",
                "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
                "timing": {"application_timing":"immediate","application_days":null},
                "plan_key": "now",
                "timing_label": {"en":"Now","hi":"अभी"},
                "timing_date_label": null,
                "requires_soil_test": true,
                "requires_expert_review": false,
                "expert_review_label": null,
                "advisory": "information_only",
                "advisory_label": {"en":"Information only","hi":"केवल जानकारी के लिए"},
                "conditional": true,
                "conditional_label": {"en":"Do this only after a soil test confirms it.","hi":"यह काम सिर्फ़ मिट्टी जांच से पुष्टि होने के बाद करें।"},
                "warning": {
                  "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
                  "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
                },
                "details_title": {"en":"For information — after a soil test","hi":"जानकारी के लिए — मिट्टी जांच के बाद"},
                "details_unavailable": false,
                "locked": true,
                "locked_notice": {
                  "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
                  "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
                },
                "content": {
                  "short_description": {"en":null,"hi":null},
                  "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
                  "benefits": {"en":null,"hi":null},
                  "application_guidance": {"en":null,"hi":null},
                  "precautions": {"en":null,"hi":null},
                  "expected_improvement": {"en":null,"hi":null}
                },
                "image_urls": [],
                "missing_images_count": 0,
                "fertilizer_title": {"en":"Possible products after a soil test","hi":"मिट्टी जांच के बाद संभावित उत्पाद"},
                "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
                "products_note": {
                  "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
                  "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
                },
                "owner_finding_index": 1,
                "helps_problem_ids": [1],
                "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ]
          },
          {
            "recommendation_type": "primary",
            "label": {"en":"Main treatment","hi":"मुख्य उपचार"},
            "help": {"en":"Start here.","hi":"यहाँ से शुरू करें।"},
            "items": [
              {
                "reference": false,
                "treatment_id": 1,
                "slug": "nostrum-quia-dolore",
                "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
                "type": "organic",
                "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
                "timing": {"application_timing":"before_sowing","application_days":5},
                "plan_key": "before_sowing",
                "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
                "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
                "requires_soil_test": false,
                "requires_expert_review": true,
                "expert_review_label": {"en":"Ask an expert first","hi":"पहले विशेषज्ञ से सलाह लें"},
                "advisory": "recommended",
                "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
                "conditional": false,
                "conditional_label": null,
                "warning": null,
                "details_title": null,
                "details_unavailable": false,
                "locked": false,
                "locked_notice": null,
                "content": {
                  "short_description": {"en":null,"hi":null},
                  "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
                  "benefits": {"en":null,"hi":null},
                  "application_guidance": {"en":null,"hi":null},
                  "precautions": {"en":null,"hi":null},
                  "expected_improvement": {"en":null,"hi":null}
                },
                "image_urls": [],
                "missing_images_count": 0,
                "fertilizer_title": null,
                "fertilizer_options": [],
                "products_note": null,
                "owner_finding_index": 1,
                "helps_problem_ids": [1],
                "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ]
          }
        ],
        "no_treatments_notice": null
      }
    ],
    "treatments": {
      "2": {
        "treatment_id": 2,
        "slug": "aut-aut-minima",
        "name": {"en":"Gypsum check","hi":"जिप्सम जांच"},
        "type": "organic",
        "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
        "timing": {"application_timing":"immediate","application_days":null},
        "plan_key": "now",
        "timing_label": {"en":"Now","hi":"अभी"},
        "timing_date_label": null,
        "requires_soil_test": true,
        "requires_expert_review": false,
        "expert_review_label": null,
        "advisory": "information_only",
        "advisory_label": {"en":"Information only","hi":"केवल जानकारी के लिए"},
        "conditional": true,
        "conditional_label": {"en":"Do this only after a soil test confirms it.","hi":"यह काम सिर्फ़ मिट्टी जांच से पुष्टि होने के बाद करें।"},
        "warning": {
          "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
          "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
        },
        "details_title": {"en":"For information — after a soil test","hi":"जानकारी के लिए — मिट्टी जांच के बाद"},
        "details_unavailable": false,
        "locked": true,
        "locked_notice": {
          "en": "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first.",
          "hi": "मिट्टी जांच के बिना इसका उपयोग न करें। यह आपके अपने अवलोकनों पर आधारित है। गलत उत्पाद या गलत मात्रा से आपकी मिट्टी और फसल को नुकसान हो सकता है। पहले अपनी मिट्टी की जांच कराएँ या किसी कृषि विशेषज्ञ से पूछें।"
        },
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
          "benefits": {"en":null,"hi":null},
          "application_guidance": {"en":null,"hi":null},
          "precautions": {"en":null,"hi":null},
          "expected_improvement": {"en":null,"hi":null}
        },
        "image_urls": [],
        "missing_images_count": 0,
        "fertilizer_title": {"en":"Possible products after a soil test","hi":"मिट्टी जांच के बाद संभावित उत्पाद"},
        "fertilizer_options": [{"id":1,"name":{"en":"Compost","hi":"कम्पोस्ट"},"image_url":null,"image_missing":false}],
        "products_note": {
          "en": "Quantity depends on your crop, area and product. Follow the product label or your local expert.",
          "hi": "मात्रा आपकी फसल, क्षेत्र और उत्पाद पर निर्भर करती है। उत्पाद के लेबल या अपने स्थानीय विशेषज्ञ की सलाह मानें।"
        },
        "owner_finding_index": 1,
        "helps_problem_ids": [1],
        "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
      },
      "1": {
        "treatment_id": 1,
        "slug": "nostrum-quia-dolore",
        "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
        "type": "organic",
        "type_label": {"en":"Organic","hi":"जैविक पदार्थ"},
        "timing": {"application_timing":"before_sowing","application_days":5},
        "plan_key": "before_sowing",
        "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
        "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
        "requires_soil_test": false,
        "requires_expert_review": true,
        "expert_review_label": {"en":"Ask an expert first","hi":"पहले विशेषज्ञ से सलाह लें"},
        "advisory": "recommended",
        "advisory_label": {"en":"Recommended","hi":"सुझाया गया"},
        "conditional": false,
        "conditional_label": null,
        "warning": null,
        "details_title": null,
        "details_unavailable": false,
        "locked": false,
        "locked_notice": null,
        "content": {
          "short_description": {"en":null,"hi":null},
          "description": {"en":"Example treatment description","hi":"उदाहरण उपचार description"},
          "benefits": {"en":null,"hi":null},
          "application_guidance": {"en":null,"hi":null},
          "precautions": {"en":null,"hi":null},
          "expected_improvement": {"en":null,"hi":null}
        },
        "image_urls": [],
        "missing_images_count": 0,
        "fertilizer_title": null,
        "fertilizer_options": [],
        "products_note": null,
        "owner_finding_index": 1,
        "helps_problem_ids": [1],
        "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
      }
    },
    "plan": [
      {
        "key": "before_sowing",
        "label": {"en":"Before sowing","hi":"बुवाई से पहले"},
        "items": [
          {
            "treatment_id": 1,
            "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
            "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
            "timing_date_label": {"en":"Around 27 Oct 2026","hi":"लगभग 27 अक्टू. 2026"},
            "for_problems_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
          }
        ]
      }
    ],
    "plan_note": {
      "en": "Each treatment appears once, even if it helps more than one problem. Nothing is added to your timeline unless you choose to.",
      "hi": "हर उपचार एक ही बार दिखाया गया है, भले ही वह एक से अधिक समस्या में मदद करे। आपकी समय-सारिणी में अपने आप कुछ नहीं जोड़ा जाता।"
    },
    "treatments_available": true,
    "not_checked": null,
    "soil_test_cta": null,
    "basis_note": {
      "en": "Based on your assessment of 24 Nov 2026 and your soil test of 20 Nov 2026.",
      "hi": "आपके 24 नव. 2026 के आकलन और 20 नव. 2026 की मिट्टी जांच के अनुसार।"
    },
    "disclaimer": {
      "en": "A guide based on your observations, your soil test and verified farming rules. This report is based on your assessment of 24 Nov 2026 and your soil test of 20 Nov 2026. It changes only when you choose Update report.",
      "hi": "यह आपके अवलोकनों, आपकी मिट्टी जांच और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है। यह रिपोर्ट 24 नव. 2026 के आपके आकलन और 20 नव. 2026 की मिट्टी जांच पर आधारित है। यह तभी बदलती है जब आप “रिपोर्ट अपडेट करें” चुनते हैं।"
    },
    "summary": {
      "title": {"en":"What to do?","hi":"क्या करना है?"},
      "questions": [
        {
          "key": "soil_status",
          "question": {"en":"How is my soil?","hi":"मेरी मिट्टी कैसी है?"},
          "answer": {
            "light": "yellow",
            "status_label": {"en":"Needs some care","hi":"थोड़ी देखभाल चाहिए"},
            "basis_sentence": {
              "en": "Based on your assessment of 24 Nov 2026 and your soil test of 20 Nov 2026.",
              "hi": "आपके 24 नव. 2026 के आकलन और 20 नव. 2026 की मिट्टी जांच के अनुसार।"
            },
            "note": null
          }
        },
        {
          "key": "problems",
          "question": {"en":"What problems were found?","hi":"मिट्टी में क्या समस्या मिली?"},
          "answer": {
            "items": [
              {
                "soil_problem_id": 3,
                "name": {"en":"Waterlogging","hi":"जलभराव"},
                "evidence": "reported",
                "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
                "light": "red"
              },
              {
                "soil_problem_id": 1,
                "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
                "evidence": "reported",
                "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
                "light": "yellow"
              }
            ],
            "more_count": 0,
            "empty_text": null
          }
        },
        {
          "key": "what_when",
          "question": {"en":"What should I do, and when?","hi":"मुझे क्या करना है और कब?"},
          "answer": {
            "tasks": [
              {
                "treatment_id": 1,
                "name": {"en":"Deep ploughing","hi":"गहरी जुताई"},
                "timing_label": {"en":"5 days before sowing","hi":"बुवाई से 5 दिन पहले"},
                "for_label": {"en":"For: Soil Compaction","hi":"इनके लिए: मिट्टी का संघनन"}
              }
            ],
            "more_count": 0,
            "empty_text": null
          }
        },
        {
          "key": "take_care",
          "question": {"en":"What should I be careful about?","hi":"किस बात का ध्यान रखें?"},
          "answer": {
            "lines": [
              {
                "en": "These nutrients use general advice because the soil test could not be used for them: Nitrogen (N), Potash (K2O). Confirm with an expert before use.",
                "hi": "इन पोषक तत्वों के लिए जांच का उपयोग नहीं हो सका, इसलिए सामान्य सलाह है: नाइट्रोजन (N), पोटाश (K2O)। उपयोग से पहले विशेषज्ञ से पुष्टि करें।"
              },
              {"en":"Do these only after a soil test: Gypsum check.","hi":"ये काम सिर्फ़ मिट्टी जांच के बाद करें: जिप्सम जांच।"},
              {"en":"Ask an expert first: Deep ploughing.","hi":"पहले विशेषज्ञ से पूछें: गहरी जुताई।"}
            ]
          }
        }
      ],
      "listen_text": {
        "en": "Needs some care. Waterlogging, Soil Compaction. 1. 5 days before sowing: Deep ploughing. These nutrients use general advice because the soil test could not be used for them: Nitrogen (N), Potash (K2O). Confirm with an expert before use. Do these only after a soil test: Gypsum check. Ask an expert first: Deep ploughing.",
        "hi": "थोड़ी देखभाल चाहिए। जलभराव, मिट्टी का संघनन। 1. बुवाई से 5 दिन पहले: गहरी जुताई। इन पोषक तत्वों के लिए जांच का उपयोग नहीं हो सका, इसलिए सामान्य सलाह है: नाइट्रोजन (N), पोटाश (K2O)। उपयोग से पहले विशेषज्ञ से पुष्टि करें। ये काम सिर्फ़ मिट्टी जांच के बाद करें: जिप्सम जांच। पहले विशेषज्ञ से पूछें: गहरी जुताई।"
      }
    },
    "sections": {
      "header": {
        "number": 1,
        "key": "header",
        "title": {"en":"Report header","hi":"रिपोर्ट की जानकारी"},
        "empty_state": null,
        "farm": {"id":1,"name":"assumenda ab"},
        "crop": {"id":1,"name":{"en":"Wheat","hi":"गेहूं"}},
        "variety": {"en":"HD 2967","hi":"एचडी 2967"},
        "season": {"en":"Rabi","hi":"रबी"},
        "district": {"en":"Jaipur","hi":"Jaipur"},
        "area": {
          "scope": "crop_area",
          "label": {"en":"Crop area","hi":"फसल क्षेत्र"},
          "cultivated_area": "1",
          "area_unit": "hectare",
          "text": {"en":"1 Hectare","hi":"1 हेक्टेयर"}
        },
        "generated_at": "2026-11-24T06:00:00+00:00",
        "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "assessed_at": "2026-11-24T06:00:00+00:00",
        "assessed_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "soil_test": {
          "soil_test_id": 1,
          "date": "2026-11-20",
          "date_label": {"en":"20 Nov 2026","hi":"20 नव. 2026"},
          "age_label": {"en":"less than a month","hi":"एक महीने से कम"},
          "is_old": false,
          "area_scope": "crop_area",
          "area_label": {"en":"Crop area","hi":"फसल क्षेत्र"}
        },
        "soil_test_date_label": {"en":"20 Nov 2026","hi":"20 नव. 2026"}
      },
      "basis": {
        "number": 2,
        "key": "basis",
        "title": {"en":"Report basis","hi":"रिपोर्ट का आधार"},
        "empty_state": null,
        "basis": "combined",
        "label": {"en":"Assessment + soil test","hi":"आकलन + मिट्टी जांच"},
        "sentence": {
          "en": "Based on your assessment of 24 Nov 2026 and your soil test of 20 Nov 2026.",
          "hi": "आपके 24 नव. 2026 के आकलन और 20 नव. 2026 की मिट्टी जांच के अनुसार।"
        },
        "soil_test_note": null
      },
      "soil_condition": {
        "number": 3,
        "key": "soil_condition",
        "title": {"en":"Soil condition","hi":"मिट्टी की स्थिति"},
        "empty_state": null,
        "answers": [
          {
            "category": "soil_texture",
            "label": {"en":"Soil Type","hi":"मिट्टी का प्रकार"},
            "value": {"en":"Loam","hi":"दोमट मिट्टी"},
            "option_ids": [1],
            "image_key": "soil_texture_loamy",
            "image_url": "/images/soil-assessment/soil-types/loamy-soil-field.png",
            "image_missing": false
          },
          {
            "category": "soil_color",
            "label": {"en":"Soil Colour","hi":"मिट्टी का रंग"},
            "value": {"en":"Black","hi":"काली मिट्टी"},
            "option_ids": [15],
            "image_key": "soil_color_black",
            "image_url": "/images/soil-assessment/soil-colors/black-soil.png",
            "image_missing": false
          },
          {
            "category": "water_behavior",
            "label": {"en":"Water Behaviour","hi":"मिट्टी में पानी का व्यवहार"},
            "value": {"en":"Retains Moisture Longer","hi":"मिट्टी लंबे समय तक नमी रखती है"},
            "option_ids": [30],
            "image_key": "water_behavior_retains_moisture",
            "image_url": "/images/soil-assessment/water-behaviour/long_retention.png",
            "image_missing": false
          },
          {
            "category": "crop_performance",
            "label": {"en":"Crop Performance","hi":"फसल की बढ़वार"},
            "value": {"en":"Good","hi":"अच्छी"},
            "option_ids": [35],
            "image_key": "crop_performance_good",
            "image_url": "/images/soil-assessment/crop-performance/good.png",
            "image_missing": false
          },
          {
            "category": "soil_moisture",
            "label": {"en":"Soil Moisture","hi":"मिट्टी की नमी"},
            "value": {"en":"Moderately Moist","hi":"सामान्य नम मिट्टी"},
            "option_ids": [44],
            "image_key": "soil_moisture_moist",
            "image_url": "/images/soil-assessment/soil-moisture/moderately_moist.png",
            "image_missing": false
          },
          {
            "category": "soil_problems",
            "label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
            "value": {"en":"Hard Soil, Waterlogging","hi":"कठोर मिट्टी, जलभराव"},
            "option_ids": [49,51],
            "image_key": "soil_problems_soil_compaction",
            "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
            "image_missing": false
          }
        ],
        "answers_empty_state": null,
        "lab": [
          {
            "parameter_code": "nitrogen",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन"},
            "state": "pending",
            "value_label": {"en":"8 kg/ha","hi":"8 kg/ha"},
            "status": null,
            "status_label": {"en":"Waiting for your confirmation","hi":"आपकी पुष्टि बाकी"},
            "light": "grey",
            "reason": null,
            "reason_label": null,
            "standard_code": null
          },
          {
            "parameter_code": "phosphorus",
            "label": {"en":"Phosphorus (P)","hi":"फास्फोरस"},
            "state": "classified",
            "value_label": {"en":"12 kg/ha","hi":"12 kg/ha"},
            "status": "medium",
            "status_label": {"en":"Okay","hi":"ठीक-ठाक"},
            "light": "yellow",
            "reason": null,
            "reason_label": null,
            "standard_code": "fixture_phosphorus_v1"
          },
          {
            "parameter_code": "potassium",
            "label": {"en":"Potassium (K)","hi":"पोटैशियम"},
            "state": "unclassified",
            "value_label": {"en":"15 kg/ha","hi":"15 kg/ha"},
            "status": null,
            "status_label": {"en":"Cannot be compared","hi":"तुलना नहीं हो सकी"},
            "light": "grey",
            "reason": "method_unknown",
            "reason_label": {"en":"Could not compare: test method not known","hi":"तुलना नहीं हो सकी: जांच का तरीका पता नहीं"},
            "standard_code": null
          }
        ],
        "lab_empty_state": null
      },
      "problems": {
        "number": 4,
        "key": "problems",
        "title": {"en":"Soil problems","hi":"मिट्टी की समस्याएँ"},
        "empty_state": null,
        "findings": [
          {
            "index": 0,
            "soil_problem_id": 3,
            "slug": "qui-eius",
            "name": {"en":"Waterlogging","hi":"जलभराव"},
            "type": "physical",
            "type_label": {"en":"Physical","hi":"भौतिक"},
            "priority": "high",
            "priority_label": {"en":"High priority","hi":"उच्च प्राथमिकता"},
            "evidence": "reported",
            "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
            "evidence_all": ["reported"],
            "light": "red",
            "matched_rules": [{"id":3,"version":1,"evidence":"reported"}],
            "sources": ["assessment"],
            "supporting_options": [
              {
                "id": 51,
                "category": "soil_problems",
                "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
                "name": {"en":"Waterlogging","hi":"जलभराव"},
                "image_url": "/images/soil-assessment/soil-problems/waterlogging.webp",
                "image_missing": false
              }
            ],
            "supporting_lab": [],
            "content": {
              "short_description": {"en":null,"hi":null},
              "description": {"en":"Waterlogging description","hi":"जलभराव description"},
              "possible_causes": {"en":null,"hi":null},
              "crop_impact": {"en":null,"hi":null},
              "identification_signs": {"en":null,"hi":null},
              "confirmation_guidance": {"en":null,"hi":null}
            },
            "image_url": null,
            "image_missing": false,
            "treatments_count": 0,
            "no_treatments_notice": {
              "en": "No verified treatment is available for this problem yet. Ask your local agriculture expert.",
              "hi": "इस समस्या के लिए अभी कोई सत्यापित उपचार उपलब्ध नहीं है। अपने स्थानीय कृषि विशेषज्ञ से पूछें।"
            }
          },
          {
            "index": 1,
            "soil_problem_id": 1,
            "slug": "labore-ratione-non",
            "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
            "type": "physical",
            "type_label": {"en":"Physical","hi":"भौतिक"},
            "priority": "medium",
            "priority_label": {"en":"Medium priority","hi":"मध्यम प्राथमिकता"},
            "evidence": "reported",
            "evidence_label": {"en":"Reported by you","hi":"आपके द्वारा बताया गया"},
            "evidence_all": ["reported"],
            "light": "yellow",
            "matched_rules": [{"id":1,"version":1,"evidence":"reported"}],
            "sources": ["assessment"],
            "supporting_options": [
              {
                "id": 49,
                "category": "soil_problems",
                "category_label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"},
                "name": {"en":"Hard Soil","hi":"कठोर मिट्टी"},
                "image_url": "/images/soil-assessment/soil-problems/hard-soil.jpg",
                "image_missing": false
              }
            ],
            "supporting_lab": [],
            "content": {
              "short_description": {"en":null,"hi":null},
              "description": {"en":"Soil Compaction description","hi":"मिट्टी का संघनन description"},
              "possible_causes": {"en":null,"hi":null},
              "crop_impact": {"en":null,"hi":null},
              "identification_signs": {"en":null,"hi":null},
              "confirmation_guidance": {"en":null,"hi":null}
            },
            "image_url": null,
            "image_missing": false,
            "treatments_count": 2,
            "no_treatments_notice": null
          }
        ],
        "not_confirmed": [],
        "not_confirmed_text": null
      },
      "treatments": {
        "number": 5,
        "key": "treatments",
        "title": {"en":"Soil treatments","hi":"मिट्टी के उपचार"},
        "empty_state": null,
        "by_problem": [
          {
            "soil_problem_id": 1,
            "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"},
            "groups": [
              {
                "recommendation_type": "confirmation",
                "label": {"en":"Confirm first","hi":"पहले पुष्टि करें"},
                "items": [{"treatment_id":2,"reference":false}]
              },
              {"recommendation_type":"primary","label":{"en":"Main treatment","hi":"मुख्य उपचार"},"items":[{"treatment_id":1,"reference":false}]}
            ]
          }
        ]
      },
      "fertilizer": {
        "number": 6,
        "key": "fertilizer",
        "title": {"en":"Fertilizer guidance","hi":"खाद की सलाह"},
        "empty_state": null,
        "state": "available",
        "recommendation_id": 1,
        "warning": {
          "title": {"en":"General advice — use with caution","hi":"सामान्य सलाह — सावधानी से उपयोग करें"},
          "text": {
            "en": "These nutrients use general advice because the soil test could not be used for them: Nitrogen (N), Potash (K2O). Confirm with an expert before use.",
            "hi": "इन पोषक तत्वों के लिए जांच का उपयोग नहीं हो सका, इसलिए सामान्य सलाह है: नाइट्रोजन (N), पोटाश (K2O)। उपयोग से पहले विशेषज्ञ से पुष्टि करें।"
          }
        },
        "soil_test_rows": [
          {
            "nutrient_code": "P2O5",
            "label": {"en":"Phosphate (P2O5)","hi":"फॉस्फेट (P2O5)"},
            "basis": "soil_test",
            "basis_label": {"en":"Soil test","hi":"जांच आधारित"},
            "row_id": 11,
            "soil_status": "medium",
            "status_label": {"en":"Okay","hi":"ठीक-ठाक"},
            "standard_code": "fixture_phosphorus_v1",
            "recommended_quantity": "50",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"50 kg per hectare","hi":"50 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "50",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 50 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 50 किलो"},
            "reason": null,
            "reason_label": null
          }
        ],
        "general_rows": [
          {
            "nutrient_code": "N",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन (N)"},
            "basis": "general",
            "basis_label": {"en":"General","hi":"सामान्य"},
            "row_id": 1,
            "soil_status": "general",
            "status_label": null,
            "standard_code": null,
            "recommended_quantity": "80",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"80 kg per hectare","hi":"80 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "80",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 80 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 80 किलो"},
            "reason": "pending",
            "reason_label": {"en":"Value not confirmed yet","hi":"मान अभी पक्का नहीं किया"}
          },
          {
            "nutrient_code": "K2O",
            "label": {"en":"Potash (K2O)","hi":"पोटाश (K2O)"},
            "basis": "general",
            "basis_label": {"en":"General","hi":"सामान्य"},
            "row_id": 5,
            "soil_status": "general",
            "status_label": null,
            "standard_code": null,
            "recommended_quantity": "40",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"40 kg per hectare","hi":"40 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "40",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 40 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 40 किलो"},
            "reason": "unclassified",
            "reason_label": {"en":"Could not compare: test method not known","hi":"तुलना नहीं हो सकी: जांच का तरीका पता नहीं"}
          }
        ],
        "unavailable": [],
        "crop_total_note": null,
        "products": [
          {
            "id": 1,
            "name": {"en":"Compost","hi":"कम्पोस्ट"},
            "image_url": null,
            "image_missing": false,
            "treatment_ids": [2],
            "conditional": true,
            "for_label": {"en":"For: Gypsum check","hi":"इनके लिए: जिप्सम जांच"},
            "conditional_label": {"en":"Only after a soil test","hi":"सिर्फ़ जांच के बाद"}
          }
        ],
        "product_amount_note": {
          "en": "Product amount and cost: not available yet. Never add general and soil-test amounts together.",
          "hi": "खाद (product) की मात्रा और खर्च: अभी उपलब्ध नहीं। सामान्य और जांच आधारित मात्रा कभी न जोड़ें।"
        },
        "update_report": false
      },
      "next_actions": {
        "number": 7,
        "key": "next_actions",
        "title": {"en":"Next actions","hi":"आगे क्या करें"},
        "empty_state": null,
        "actions": [
          {"key":"add_soil_test","available":false,"label":{"en":"Add soil test (optional)","hi":"मिट्टी जांच जोड़ें (वैकल्पिक)"},"optional":true},
          {"key":"review_soil_test","available":true,"label":{"en":"Review soil test","hi":"मिट्टी जांच देखें"},"pending_count":1},
          {"key":"new_assessment","available":true,"label":{"en":"New assessment","hi":"नया आकलन"}},
          {"key":"update_report","available":true,"label":{"en":"Update report","hi":"रिपोर्ट अपडेट करें"},"highlight":false},
          {
            "key": "ask_expert",
            "available": true,
            "label": {"en":"Not sure? Ask your agriculture expert or KVK.","hi":"शंका हो तो कृषि सलाहकार या KVK से पूछें।"}
          }
        ]
      },
      "technical": {
        "number": 8,
        "key": "technical",
        "title": {"en":"Technical details","hi":"तकनीकी जानकारी"},
        "empty_state": null,
        "collapsed": true,
        "measurements": [
          {
            "parameter_code": "nitrogen",
            "reported_value": "8",
            "numeric_value": "8",
            "qualifier": "eq",
            "unit_code": "kg_ha",
            "reporting_basis": "available_n",
            "test_method": "fixture_method",
            "confirmed": false,
            "state": "pending",
            "status": null,
            "standard_code": null,
            "reason": null
          },
          {
            "parameter_code": "phosphorus",
            "reported_value": "12",
            "numeric_value": "12",
            "qualifier": "eq",
            "unit_code": "kg_ha",
            "reporting_basis": "available_p",
            "test_method": "fixture_method",
            "confirmed": true,
            "state": "classified",
            "status": "medium",
            "standard_code": "fixture_phosphorus_v1",
            "reason": null
          },
          {
            "parameter_code": "potassium",
            "reported_value": "15",
            "numeric_value": "15",
            "qualifier": "eq",
            "unit_code": "kg_ha",
            "reporting_basis": "available_k",
            "test_method": null,
            "confirmed": true,
            "state": "unclassified",
            "status": null,
            "standard_code": null,
            "reason": "method_unknown"
          }
        ],
        "matched_rules": [
          {"soil_problem_id":3,"evidence_all":["reported"],"sources":["assessment"],"rules":[{"id":3,"version":1,"evidence":"reported"}]},
          {"soil_problem_id":1,"evidence_all":["reported"],"sources":["assessment"],"rules":[{"id":1,"version":1,"evidence":"reported"}]}
        ],
        "not_confirmed_rules": [],
        "standards": [
          {
            "code": "fixture_phosphorus_v1",
            "source": "Synthetic test fixture",
            "source_reference": "Synthetic test fixture only; not an agricultural standard."
          }
        ],
        "recommendation": {
          "id": 1,
          "rows_used": [
            {"nutrient_code":"N","row_id":1,"soil_status":"general","standard_code":null},
            {"nutrient_code":"P2O5","row_id":11,"soil_status":"medium","standard_code":"fixture_phosphorus_v1"},
            {"nutrient_code":"K2O","row_id":5,"soil_status":"general","standard_code":null}
          ]
        },
        "engine_version": "3",
        "snapshot_version": 3,
        "generated_at": "2026-11-24T06:00:00+00:00"
      }
    }
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

</details>

<details>
<summary><b>E. Neither, crop — GET /api/account/farm-crops/1/soil-health-report (live, 200)</b></summary>

```json
{
  "status": true,
  "data": {
    "id": null,
    "assessment_id": null,
    "basis": "none",
    "engine_version": "3",
    "version_label": "live",
    "title": {"en":"Your soil report","hi":"आपकी मिट्टी की रिपोर्ट"},
    "generated_at": "2026-11-24T06:00:00+00:00",
    "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "revision": null,
    "updated_label": null,
    "assessed_at": null,
    "assessed_at_label": null,
    "assessed_at_time_label": null,
    "area_scope": "crop_area",
    "area_label": {"en":"Crop area","hi":"फसल क्षेत्र"},
    "is_latest": true,
    "latest_report": null,
    "older_notice": null,
    "newer_evidence_available": false,
    "newer_evidence_notice": null,
    "can_regenerate": false,
    "regenerate_texts": {
      "button": {"en":"Update report","hi":"रिपोर्ट अपडेट करें"},
      "confirm_title": {"en":"Update this report?","hi":"यह रिपोर्ट अपडेट करें?"},
      "confirm_text": {
        "en": "Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records.",
        "hi": "आपके उत्तर वही रहेंगे। रिपोर्ट नवीनतम सत्यापित मार्गदर्शन के साथ फिर से बनाई जाएगी। मौजूदा संस्करण हमारे रिकॉर्ड में सुरक्षित रहेगा।"
      },
      "hint": {"en":"Uses your same answers with the latest verified guidance.","hi":"आपके उन्हीं उत्तरों और नवीनतम सत्यापित मार्गदर्शन का उपयोग करता है।"}
    },
    "counts": {"findings":0,"treatments":0,"locked":0},
    "locked_label": {"en":"Need a soil test first","hi":"पहले मिट्टी जांच ज़रूरी"},
    "summary_label": {"en":"We cannot tell yet. Do the soil assessment.","hi":"अभी पता नहीं चल सकता। मिट्टी का आकलन करें।"},
    "answers": [],
    "comparison": null,
    "missing_categories": [],
    "missing_notice": null,
    "no_findings": null,
    "findings": [],
    "treatments": [],
    "plan": [],
    "plan_note": {
      "en": "Each treatment appears once, even if it helps more than one problem. Nothing is added to your timeline unless you choose to.",
      "hi": "हर उपचार एक ही बार दिखाया गया है, भले ही वह एक से अधिक समस्या में मदद करे। आपकी समय-सारिणी में अपने आप कुछ नहीं जोड़ा जाता।"
    },
    "treatments_available": true,
    "not_checked": {
      "title": {"en":"Not checked in this report","hi":"इस रिपोर्ट में जाँच नहीं हुई"},
      "text": {
        "en": "Nitrogen, phosphorus, potassium, pH and organic carbon cannot be judged from what you see. A soil test measures them.",
        "hi": "नाइट्रोजन, फॉस्फोरस, पोटाश, pH और जैविक कार्बन को देखकर नहीं आँका जा सकता। मिट्टी जांच इन्हें मापती है।"
      }
    },
    "soil_test_cta": {
      "text": {
        "en": "A soil test is optional. Upload your soil test report and confirm its values; your report will then use them.",
        "hi": "मिट्टी जांच वैकल्पिक है। अपनी मिट्टी जांच रिपोर्ट अपलोड करें और उसके मान पक्के करें; तब आपकी रिपोर्ट उनका उपयोग करेगी।"
      }
    },
    "basis_note": {
      "en": "No assessment and no usable soil test yet. General crop guidance only.",
      "hi": "अभी न आकलन हुआ, न उपयोग लायक मिट्टी जांच है। सिर्फ़ सामान्य फसल सलाह।"
    },
    "disclaimer": {
      "en": "General crop guidance only: there is no assessment or usable soil test yet. It is made from your latest information each time you open it.",
      "hi": "सिर्फ़ सामान्य फसल सलाह: अभी न आकलन हुआ है, न उपयोग लायक मिट्टी जांच है। यह हर बार खोलने पर आपकी नई जानकारी से बनती है।"
    },
    "summary": {
      "title": {"en":"What to do?","hi":"क्या करना है?"},
      "questions": [
        {
          "key": "soil_status",
          "question": {"en":"How is my soil?","hi":"मेरी मिट्टी कैसी है?"},
          "answer": {
            "light": "grey",
            "status_label": {"en":"Not known yet","hi":"अभी पता नहीं"},
            "basis_sentence": {
              "en": "No assessment and no usable soil test yet. General crop guidance only.",
              "hi": "अभी न आकलन हुआ, न उपयोग लायक मिट्टी जांच है। सिर्फ़ सामान्य फसल सलाह।"
            },
            "note": null
          }
        },
        {
          "key": "problems",
          "question": {"en":"What problems were found?","hi":"मिट्टी में क्या समस्या मिली?"},
          "answer": {
            "items": [],
            "more_count": 0,
            "empty_text": {"en":"We cannot tell yet. Do the soil assessment.","hi":"अभी पता नहीं चल सकता। मिट्टी का आकलन करें।"}
          }
        },
        {
          "key": "what_when",
          "question": {"en":"What should I do, and when?","hi":"मुझे क्या करना है और कब?"},
          "answer": {"tasks":[],"more_count":0,"empty_text":{"en":"First do the soil assessment.","hi":"पहले मिट्टी का आकलन करें।"}}
        },
        {
          "key": "take_care",
          "question": {"en":"What should I be careful about?","hi":"किस बात का ध्यान रखें?"},
          "answer": {
            "lines": [
              {
                "en": "No soil laboratory test is available. Fertilizer advice is a general crop recommendation, not based on your own soil. Confirm with a soil test or an agriculture expert before use.",
                "hi": "मिट्टी की लैब जांच उपलब्ध नहीं है। खाद की सलाह सामान्य फसल अनुशंसा पर आधारित है, आपकी मिट्टी की जांच पर नहीं। उपयोग से पहले मिट्टी जांच या कृषि विशेषज्ञ से पुष्टि करें।"
              }
            ]
          }
        }
      ],
      "listen_text": {
        "en": "Not known yet. No soil laboratory test is available. Fertilizer advice is a general crop recommendation, not based on your own soil. Confirm with a soil test or an agriculture expert before use.",
        "hi": "अभी पता नहीं। मिट्टी की लैब जांच उपलब्ध नहीं है। खाद की सलाह सामान्य फसल अनुशंसा पर आधारित है, आपकी मिट्टी की जांच पर नहीं। उपयोग से पहले मिट्टी जांच या कृषि विशेषज्ञ से पुष्टि करें।"
      }
    },
    "sections": {
      "header": {
        "number": 1,
        "key": "header",
        "title": {"en":"Report header","hi":"रिपोर्ट की जानकारी"},
        "empty_state": null,
        "farm": {"id":1,"name":"non error"},
        "crop": {"id":1,"name":{"en":"Wheat","hi":"गेहूं"}},
        "variety": {"en":"HD 2967","hi":"एचडी 2967"},
        "season": {"en":"Rabi","hi":"रबी"},
        "district": {"en":"Jaipur","hi":"Jaipur"},
        "area": {
          "scope": "crop_area",
          "label": {"en":"Crop area","hi":"फसल क्षेत्र"},
          "cultivated_area": "1",
          "area_unit": "hectare",
          "text": {"en":"1 Hectare","hi":"1 हेक्टेयर"}
        },
        "generated_at": "2026-11-24T06:00:00+00:00",
        "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "assessed_at": null,
        "assessed_at_label": {"en":"Not done","hi":"नहीं हुआ"},
        "soil_test": null,
        "soil_test_date_label": {"en":"Not available","hi":"उपलब्ध नहीं"}
      },
      "basis": {
        "number": 2,
        "key": "basis",
        "title": {"en":"Report basis","hi":"रिपोर्ट का आधार"},
        "empty_state": null,
        "basis": "limited",
        "label": {"en":"Limited information","hi":"सीमित जानकारी"},
        "sentence": {
          "en": "No assessment and no usable soil test yet. General crop guidance only.",
          "hi": "अभी न आकलन हुआ, न उपयोग लायक मिट्टी जांच है। सिर्फ़ सामान्य फसल सलाह।"
        },
        "soil_test_note": {
          "en": "A soil test is optional. It can make the fertilizer advice match your own soil.",
          "hi": "मिट्टी जांच वैकल्पिक है। इससे खाद की सलाह आपकी अपनी मिट्टी के हिसाब से हो सकती है।"
        }
      },
      "soil_condition": {
        "number": 3,
        "key": "soil_condition",
        "title": {"en":"Soil condition","hi":"मिट्टी की स्थिति"},
        "empty_state": null,
        "answers": [],
        "answers_empty_state": {"en":"Soil assessment not completed. You can do it any time.","hi":"मिट्टी का आकलन नहीं हुआ। आप कभी भी कर सकते हैं।"},
        "lab": [],
        "lab_empty_state": {
          "en": "Lab nutrients (N, P, K, pH…) not tested. They cannot be seen by eye.",
          "hi": "लैब पोषक तत्व (N, P, K, pH…) की जांच नहीं हुई। ये आँख से नहीं दिखते।"
        }
      },
      "problems": {
        "number": 4,
        "key": "problems",
        "title": {"en":"Soil problems","hi":"मिट्टी की समस्याएँ"},
        "empty_state": {
          "en": "Do the soil assessment or add a soil test to check for problems.",
          "hi": "समस्या जानने के लिए मिट्टी का आकलन करें या मिट्टी जांच जोड़ें।"
        },
        "findings": [],
        "not_confirmed": [],
        "not_confirmed_text": null
      },
      "treatments": {
        "number": 5,
        "key": "treatments",
        "title": {"en":"Soil treatments","hi":"मिट्टी के उपचार"},
        "empty_state": {"en":"Do the soil assessment first to see treatments.","hi":"उपचार देखने के लिए पहले मिट्टी का आकलन करें।"},
        "by_problem": []
      },
      "fertilizer": {
        "number": 6,
        "key": "fertilizer",
        "title": {"en":"Fertilizer guidance","hi":"खाद की सलाह"},
        "empty_state": null,
        "state": "available",
        "recommendation_id": 1,
        "warning": {
          "title": {"en":"General advice — use with caution","hi":"सामान्य सलाह — सावधानी से उपयोग करें"},
          "text": {
            "en": "No soil laboratory test is available. Fertilizer advice is a general crop recommendation, not based on your own soil. Confirm with a soil test or an agriculture expert before use.",
            "hi": "मिट्टी की लैब जांच उपलब्ध नहीं है। खाद की सलाह सामान्य फसल अनुशंसा पर आधारित है, आपकी मिट्टी की जांच पर नहीं। उपयोग से पहले मिट्टी जांच या कृषि विशेषज्ञ से पुष्टि करें।"
          }
        },
        "soil_test_rows": [],
        "general_rows": [
          {
            "nutrient_code": "N",
            "label": {"en":"Nitrogen (N)","hi":"नाइट्रोजन (N)"},
            "basis": "general",
            "basis_label": {"en":"General","hi":"सामान्य"},
            "row_id": 1,
            "soil_status": "general",
            "status_label": null,
            "standard_code": null,
            "recommended_quantity": "80",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"80 kg per hectare","hi":"80 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "80",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 80 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 80 किलो"},
            "reason": "no_soil_test",
            "reason_label": {"en":"No soil test","hi":"मिट्टी जांच नहीं"}
          },
          {
            "nutrient_code": "K2O",
            "label": {"en":"Potash (K2O)","hi":"पोटाश (K2O)"},
            "basis": "general",
            "basis_label": {"en":"General","hi":"सामान्य"},
            "row_id": 5,
            "soil_status": "general",
            "status_label": null,
            "standard_code": null,
            "recommended_quantity": "40",
            "unit_code": "kg",
            "area_unit_code": "ha",
            "quantity_label": {"en":"40 kg per hectare","hi":"40 किलो प्रति हेक्टेयर"},
            "none_needed": false,
            "none_needed_label": null,
            "crop_total": "40",
            "crop_total_label": {"en":"For your 1 Hectare crop: about 40 kg","hi":"आपकी 1 हेक्टेयर फसल के लिए: लगभग 40 किलो"},
            "reason": "no_soil_test",
            "reason_label": {"en":"No soil test","hi":"मिट्टी जांच नहीं"}
          }
        ],
        "unavailable": [],
        "crop_total_note": null,
        "products": [],
        "product_amount_note": {
          "en": "Product amount and cost: not available yet. Never add general and soil-test amounts together.",
          "hi": "खाद (product) की मात्रा और खर्च: अभी उपलब्ध नहीं। सामान्य और जांच आधारित मात्रा कभी न जोड़ें।"
        },
        "update_report": false
      },
      "next_actions": {
        "number": 7,
        "key": "next_actions",
        "title": {"en":"Next actions","hi":"आगे क्या करें"},
        "empty_state": null,
        "actions": [
          {"key":"add_soil_test","available":true,"label":{"en":"Add soil test (optional)","hi":"मिट्टी जांच जोड़ें (वैकल्पिक)"},"optional":true},
          {"key":"review_soil_test","available":false,"label":{"en":"Review soil test","hi":"मिट्टी जांच देखें"},"pending_count":0},
          {"key":"new_assessment","available":true,"label":{"en":"Do soil assessment","hi":"मिट्टी का आकलन करें"}},
          {"key":"update_report","available":false,"label":{"en":"Update report","hi":"रिपोर्ट अपडेट करें"},"highlight":false},
          {
            "key": "ask_expert",
            "available": true,
            "label": {"en":"Not sure? Ask your agriculture expert or KVK.","hi":"शंका हो तो कृषि सलाहकार या KVK से पूछें।"}
          }
        ]
      },
      "technical": {
        "number": 8,
        "key": "technical",
        "title": {"en":"Technical details","hi":"तकनीकी जानकारी"},
        "empty_state": null,
        "collapsed": true,
        "measurements": [],
        "matched_rules": [],
        "not_confirmed_rules": [],
        "standards": [],
        "recommendation": {
          "id": 1,
          "rows_used": [
            {"nutrient_code":"N","row_id":1,"soil_status":"general","standard_code":null},
            {"nutrient_code":"K2O","row_id":5,"soil_status":"general","standard_code":null}
          ]
        },
        "engine_version": "3",
        "snapshot_version": 3,
        "generated_at": "2026-11-24T06:00:00+00:00"
      }
    }
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

</details>

<details>
<summary><b>F. Neither, farm — GET /api/account/farms/1/soil-health-report (live, 200)</b></summary>

```json
{
  "status": true,
  "data": {
    "id": null,
    "assessment_id": null,
    "basis": "none",
    "engine_version": "3",
    "version_label": "live",
    "title": {"en":"Your soil report","hi":"आपकी मिट्टी की रिपोर्ट"},
    "generated_at": "2026-11-24T06:00:00+00:00",
    "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
    "revision": null,
    "updated_label": null,
    "assessed_at": null,
    "assessed_at_label": null,
    "assessed_at_time_label": null,
    "area_scope": "farm",
    "area_label": {"en":"Entire farm","hi":"पूरा खेत"},
    "is_latest": true,
    "latest_report": null,
    "older_notice": null,
    "newer_evidence_available": false,
    "newer_evidence_notice": null,
    "can_regenerate": false,
    "regenerate_texts": {
      "button": {"en":"Update report","hi":"रिपोर्ट अपडेट करें"},
      "confirm_title": {"en":"Update this report?","hi":"यह रिपोर्ट अपडेट करें?"},
      "confirm_text": {
        "en": "Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records.",
        "hi": "आपके उत्तर वही रहेंगे। रिपोर्ट नवीनतम सत्यापित मार्गदर्शन के साथ फिर से बनाई जाएगी। मौजूदा संस्करण हमारे रिकॉर्ड में सुरक्षित रहेगा।"
      },
      "hint": {"en":"Uses your same answers with the latest verified guidance.","hi":"आपके उन्हीं उत्तरों और नवीनतम सत्यापित मार्गदर्शन का उपयोग करता है।"}
    },
    "counts": {"findings":0,"treatments":0,"locked":0},
    "locked_label": {"en":"Need a soil test first","hi":"पहले मिट्टी जांच ज़रूरी"},
    "summary_label": {"en":"We cannot tell yet. Do the soil assessment.","hi":"अभी पता नहीं चल सकता। मिट्टी का आकलन करें।"},
    "answers": [],
    "comparison": null,
    "missing_categories": [],
    "missing_notice": null,
    "no_findings": null,
    "findings": [],
    "treatments": [],
    "plan": [],
    "plan_note": {
      "en": "Each treatment appears once, even if it helps more than one problem. Nothing is added to your timeline unless you choose to.",
      "hi": "हर उपचार एक ही बार दिखाया गया है, भले ही वह एक से अधिक समस्या में मदद करे। आपकी समय-सारिणी में अपने आप कुछ नहीं जोड़ा जाता।"
    },
    "treatments_available": true,
    "not_checked": {
      "title": {"en":"Not checked in this report","hi":"इस रिपोर्ट में जाँच नहीं हुई"},
      "text": {
        "en": "Nitrogen, phosphorus, potassium, pH and organic carbon cannot be judged from what you see. A soil test measures them.",
        "hi": "नाइट्रोजन, फॉस्फोरस, पोटाश, pH और जैविक कार्बन को देखकर नहीं आँका जा सकता। मिट्टी जांच इन्हें मापती है।"
      }
    },
    "soil_test_cta": {
      "text": {
        "en": "A soil test is optional. Upload your soil test report and confirm its values; your report will then use them.",
        "hi": "मिट्टी जांच वैकल्पिक है। अपनी मिट्टी जांच रिपोर्ट अपलोड करें और उसके मान पक्के करें; तब आपकी रिपोर्ट उनका उपयोग करेगी।"
      }
    },
    "basis_note": {
      "en": "No assessment and no usable soil test yet. General crop guidance only.",
      "hi": "अभी न आकलन हुआ, न उपयोग लायक मिट्टी जांच है। सिर्फ़ सामान्य फसल सलाह।"
    },
    "disclaimer": {
      "en": "General crop guidance only: there is no assessment or usable soil test yet. It is made from your latest information each time you open it.",
      "hi": "सिर्फ़ सामान्य फसल सलाह: अभी न आकलन हुआ है, न उपयोग लायक मिट्टी जांच है। यह हर बार खोलने पर आपकी नई जानकारी से बनती है।"
    },
    "summary": {
      "title": {"en":"What to do?","hi":"क्या करना है?"},
      "questions": [
        {
          "key": "soil_status",
          "question": {"en":"How is my soil?","hi":"मेरी मिट्टी कैसी है?"},
          "answer": {
            "light": "grey",
            "status_label": {"en":"Not known yet","hi":"अभी पता नहीं"},
            "basis_sentence": {
              "en": "No assessment and no usable soil test yet. General crop guidance only.",
              "hi": "अभी न आकलन हुआ, न उपयोग लायक मिट्टी जांच है। सिर्फ़ सामान्य फसल सलाह।"
            },
            "note": null
          }
        },
        {
          "key": "problems",
          "question": {"en":"What problems were found?","hi":"मिट्टी में क्या समस्या मिली?"},
          "answer": {
            "items": [],
            "more_count": 0,
            "empty_text": {"en":"We cannot tell yet. Do the soil assessment.","hi":"अभी पता नहीं चल सकता। मिट्टी का आकलन करें।"}
          }
        },
        {
          "key": "what_when",
          "question": {"en":"What should I do, and when?","hi":"मुझे क्या करना है और कब?"},
          "answer": {"tasks":[],"more_count":0,"empty_text":{"en":"First do the soil assessment.","hi":"पहले मिट्टी का आकलन करें।"}}
        },
        {
          "key": "take_care",
          "question": {"en":"What should I be careful about?","hi":"किस बात का ध्यान रखें?"},
          "answer": {"lines":[{"en":"Keep testing your soil from time to time.","hi":"समय-समय पर मिट्टी जांच कराते रहें।"}]}
        }
      ],
      "listen_text": {"en":"Not known yet. Keep testing your soil from time to time.","hi":"अभी पता नहीं। समय-समय पर मिट्टी जांच कराते रहें।"}
    },
    "sections": {
      "header": {
        "number": 1,
        "key": "header",
        "title": {"en":"Report header","hi":"रिपोर्ट की जानकारी"},
        "empty_state": null,
        "farm": {"id":1,"name":"non error"},
        "crop": null,
        "variety": null,
        "season": null,
        "district": {"en":"Jaipur","hi":"Jaipur"},
        "area": {
          "scope": "farm",
          "label": {"en":"Entire farm","hi":"पूरा खेत"},
          "cultivated_area": "5",
          "area_unit": "hectare",
          "text": {"en":"5 Hectare","hi":"5 हेक्टेयर"}
        },
        "generated_at": "2026-11-24T06:00:00+00:00",
        "generated_at_label": {"en":"24 Nov 2026","hi":"24 नव. 2026"},
        "assessed_at": null,
        "assessed_at_label": {"en":"Not done","hi":"नहीं हुआ"},
        "soil_test": null,
        "soil_test_date_label": {"en":"Not available","hi":"उपलब्ध नहीं"}
      },
      "basis": {
        "number": 2,
        "key": "basis",
        "title": {"en":"Report basis","hi":"रिपोर्ट का आधार"},
        "empty_state": null,
        "basis": "limited",
        "label": {"en":"Limited information","hi":"सीमित जानकारी"},
        "sentence": {
          "en": "No assessment and no usable soil test yet. General crop guidance only.",
          "hi": "अभी न आकलन हुआ, न उपयोग लायक मिट्टी जांच है। सिर्फ़ सामान्य फसल सलाह।"
        },
        "soil_test_note": {
          "en": "A soil test is optional. It can make the fertilizer advice match your own soil.",
          "hi": "मिट्टी जांच वैकल्पिक है। इससे खाद की सलाह आपकी अपनी मिट्टी के हिसाब से हो सकती है।"
        }
      },
      "soil_condition": {
        "number": 3,
        "key": "soil_condition",
        "title": {"en":"Soil condition","hi":"मिट्टी की स्थिति"},
        "empty_state": null,
        "answers": [],
        "answers_empty_state": {"en":"Soil assessment not completed. You can do it any time.","hi":"मिट्टी का आकलन नहीं हुआ। आप कभी भी कर सकते हैं।"},
        "lab": [],
        "lab_empty_state": {
          "en": "Lab nutrients (N, P, K, pH…) not tested. They cannot be seen by eye.",
          "hi": "लैब पोषक तत्व (N, P, K, pH…) की जांच नहीं हुई। ये आँख से नहीं दिखते।"
        }
      },
      "problems": {
        "number": 4,
        "key": "problems",
        "title": {"en":"Soil problems","hi":"मिट्टी की समस्याएँ"},
        "empty_state": {
          "en": "Do the soil assessment or add a soil test to check for problems.",
          "hi": "समस्या जानने के लिए मिट्टी का आकलन करें या मिट्टी जांच जोड़ें।"
        },
        "findings": [],
        "not_confirmed": [],
        "not_confirmed_text": null
      },
      "treatments": {
        "number": 5,
        "key": "treatments",
        "title": {"en":"Soil treatments","hi":"मिट्टी के उपचार"},
        "empty_state": {"en":"Do the soil assessment first to see treatments.","hi":"उपचार देखने के लिए पहले मिट्टी का आकलन करें।"},
        "by_problem": []
      },
      "fertilizer": {
        "number": 6,
        "key": "fertilizer",
        "title": {"en":"Fertilizer guidance","hi":"खाद की सलाह"},
        "empty_state": {"en":"Select a crop to see crop fertilizer guidance.","hi":"फसल की खाद सलाह देखने के लिए फसल चुनें।"},
        "state": "no_crop",
        "recommendation_id": null,
        "warning": null,
        "soil_test_rows": [],
        "general_rows": [],
        "unavailable": [],
        "crop_total_note": null,
        "products": [],
        "product_amount_note": {
          "en": "Product amount and cost: not available yet. Never add general and soil-test amounts together.",
          "hi": "खाद (product) की मात्रा और खर्च: अभी उपलब्ध नहीं। सामान्य और जांच आधारित मात्रा कभी न जोड़ें।"
        },
        "update_report": false
      },
      "next_actions": {
        "number": 7,
        "key": "next_actions",
        "title": {"en":"Next actions","hi":"आगे क्या करें"},
        "empty_state": null,
        "actions": [
          {"key":"add_soil_test","available":true,"label":{"en":"Add soil test (optional)","hi":"मिट्टी जांच जोड़ें (वैकल्पिक)"},"optional":true},
          {"key":"review_soil_test","available":false,"label":{"en":"Review soil test","hi":"मिट्टी जांच देखें"},"pending_count":0},
          {"key":"new_assessment","available":true,"label":{"en":"Do soil assessment","hi":"मिट्टी का आकलन करें"}},
          {"key":"update_report","available":false,"label":{"en":"Update report","hi":"रिपोर्ट अपडेट करें"},"highlight":false},
          {
            "key": "ask_expert",
            "available": true,
            "label": {"en":"Not sure? Ask your agriculture expert or KVK.","hi":"शंका हो तो कृषि सलाहकार या KVK से पूछें।"}
          }
        ]
      },
      "technical": {
        "number": 8,
        "key": "technical",
        "title": {"en":"Technical details","hi":"तकनीकी जानकारी"},
        "empty_state": null,
        "collapsed": true,
        "measurements": [],
        "matched_rules": [],
        "not_confirmed_rules": [],
        "standards": [],
        "recommendation": null,
        "engine_version": "3",
        "snapshot_version": 3,
        "generated_at": "2026-11-24T06:00:00+00:00"
      }
    }
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

</details>

`POST` on a live report: `200`, `"message": "Your report is already up to date."`, `data` is the same live report.

### 12.7 The summary block

`summary`: `{title, questions[4], listen_text}`. Each question is `{key, question, answer}`.

| `key` | `answer` |
|---|---|
| `soil_status` | `light`, `status_label`, `basis_sentence`, `note` ("not a guarantee", only when green). **Grey**: basis `limited`. **Green**: no findings. **Red**: a `lab_supported` finding with high or critical priority. **Yellow**: anything else. |
| `problems` | `items[]` (up to 3: `soil_problem_id`, `name`, `evidence`, `evidence_label`, `light`), `more_count`, `empty_text` ("We cannot tell yet…" when limited, else "No problem found…") |
| `what_when` | `tasks[]` (up to 4: `treatment_id`, `name`, `timing_label`, `for_label`), `more_count`, `empty_text` ("First do the soil assessment." when limited, else "No task needed now…"). Tasks are the non-conditional treatments, each once, ordered by plan column, then `application_days`, then the order of the problem they are described under. |
| `take_care` | `lines[]`, only those that apply, in this order: the fertilizer warning (or "Update the report to see fertilizer guidance" for a v1/v2 report); "Do these only after a soil test: …"; "Ask an expert first: …" (non-conditional treatments that need expert review); "Your soil test of {date} is {age} old…". None → "Keep testing your soil from time to time." |

`listen_text {en, hi}`: the status, the problem names, the numbered tasks and the take-care lines, each sentence ended with the language's full stop (`.` / `।`).

### 12.8 Localization keys

In `lang/en|hi/soil_report.php` and `lang/en|hi/soil_problem_rules.php`; the en and hi key sets are identical. **Source** says where the Hindi came from: "Prototype v5 / prompt" means copied from `soil-health-report-prototype-v5.html` or the v3 prompt; **"For review" marks the 43 Hindi strings written for this change, which need a native-speaker check.**

`soil_report.php`:

| Key | English | Hindi | Source |
|---|---|---|---|
| `summary.title` | What to do? | क्या करना है? | Prototype v5 / prompt |
| `summary.questions.soil_status` | How is my soil? | मेरी मिट्टी कैसी है? | Prototype v5 / prompt |
| `summary.questions.problems` | What problems were found? | मिट्टी में क्या समस्या मिली? | Prototype v5 / prompt |
| `summary.questions.what_when` | What should I do, and when? | मुझे क्या करना है और कब? | Prototype v5 / prompt |
| `summary.questions.take_care` | What should I be careful about? | किस बात का ध्यान रखें? | Prototype v5 / prompt |
| `summary.status.red` | Needs attention soon | जल्दी ध्यान दें | Prototype v5 / prompt |
| `summary.status.yellow` | Needs some care | थोड़ी देखभाल चाहिए | Prototype v5 / prompt |
| `summary.status.green` | No problem found | कोई समस्या नहीं मिली | Prototype v5 / prompt |
| `summary.status.grey` | Not known yet | अभी पता नहीं | Prototype v5 / prompt |
| `summary.not_a_guarantee` | This is not a guarantee that the soil is fully healthy. | इसका मतलब यह नहीं कि मिट्टी पूरी तरह स्वस्थ है। | Prototype v5 / prompt |
| `summary.no_evidence` | We cannot tell yet. Do the soil assessment. | अभी पता नहीं चल सकता। मिट्टी का आकलन करें। | Prototype v5 / prompt |
| `summary.no_problems` | No problem found from your information. | आपकी जानकारी से कोई समस्या नहीं मिली। | Prototype v5 / prompt |
| `summary.assess_first` | First do the soil assessment. | पहले मिट्टी का आकलन करें। | Prototype v5 / prompt |
| `summary.no_tasks` | No task needed now. See the fertilizer guidance below. | अभी कोई काम ज़रूरी नहीं। नीचे खाद की सलाह देखें। | Prototype v5 / prompt |
| `summary.full_stop` | . | । | **For review** |
| `summary.care.after_soil_test` | Do these only after a soil test: :names. | ये काम सिर्फ़ मिट्टी जांच के बाद करें: :names। | Prototype v5 / prompt |
| `summary.care.ask_expert` | Ask an expert first: :names. | पहले विशेषज्ञ से पूछें: :names। | Prototype v5 / prompt |
| `summary.care.old_test` | Your soil test of :date is :age old. A new test gives better advice. | आपकी :date की मिट्टी जांच :age पुरानी है। नई जांच से बेहतर सलाह मिलेगी। | **For review** |
| `summary.care.keep_testing` | Keep testing your soil from time to time. | समय-समय पर मिट्टी जांच कराते रहें। | Prototype v5 / prompt |
| `soil_test_cta.text` (changed) | A soil test is optional. Upload your soil test report and confirm its values; your report will then use them. | मिट्टी जांच वैकल्पिक है। अपनी मिट्टी जांच रिपोर्ट अपलोड करें और उसके मान पक्के करें; तब आपकी रिपोर्ट उनका उपयोग करेगी। | — |
| `disclaimer.assessment_only` | A guide based on your observations and verified farming rules, not a laboratory result. This report is based on your assessment of :date. | यह आपके अवलोकनों और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है, प्रयोगशाला का परिणाम नहीं। यह रिपोर्ट :date के आपके आकलन पर आधारित है। | **For review** |
| `disclaimer.combined` | A guide based on your observations, your soil test and verified farming rules. This report is based on your assessment of :date and your soil test of :test_date. | यह आपके अवलोकनों, आपकी मिट्टी जांच और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है। यह रिपोर्ट :date के आपके आकलन और :test_date की मिट्टी जांच पर आधारित है। | **For review** |
| `disclaimer.lab_only` | A guide based on your soil test of :test_date and verified farming rules. | यह :test_date की आपकी मिट्टी जांच और सत्यापित कृषि नियमों पर आधारित मार्गदर्शन है। | **For review** |
| `disclaimer.limited` | General crop guidance only: there is no assessment or usable soil test yet. | सिर्फ़ सामान्य फसल सलाह: अभी न आकलन हुआ है, न उपयोग लायक मिट्टी जांच है। | **For review** |
| `disclaimer.saved` | It changes only when you choose Update report. | यह तभी बदलती है जब आप “रिपोर्ट अपडेट करें” चुनते हैं। | **For review** |
| `disclaimer.live` | It is made from your latest information each time you open it. | यह हर बार खोलने पर आपकी नई जानकारी से बनती है। | **For review** |
| `newer_evidence` | Newer information is available. Update the report to use it. | नई जानकारी उपलब्ध है। उसे शामिल करने के लिए रिपोर्ट अपडेट करें। | **For review** |
| `sections.header.title` | Report header | रिपोर्ट की जानकारी | Prototype v5 / prompt |
| `sections.basis.title` | Report basis | रिपोर्ट का आधार | Prototype v5 / prompt |
| `sections.soil_condition.title` | Soil condition | मिट्टी की स्थिति | Prototype v5 / prompt |
| `sections.soil_condition.empty_state.no_assessment` | Soil assessment not completed. You can do it any time. | मिट्टी का आकलन नहीं हुआ। आप कभी भी कर सकते हैं। | Prototype v5 / prompt |
| `sections.soil_condition.empty_state.not_tested` | Lab nutrients (N, P, K, pH…) not tested. They cannot be seen by eye. | लैब पोषक तत्व (N, P, K, pH…) की जांच नहीं हुई। ये आँख से नहीं दिखते। | Prototype v5 / prompt |
| `sections.problems.title` | Soil problems | मिट्टी की समस्याएँ | Prototype v5 / prompt |
| `sections.problems.empty_state.no_evidence` | Do the soil assessment or add a soil test to check for problems. | समस्या जानने के लिए मिट्टी का आकलन करें या मिट्टी जांच जोड़ें। | **For review** |
| `sections.problems.empty_state.none_found` | No problem found from your information. This is not a guarantee of healthy soil. | आपकी जानकारी से कोई समस्या नहीं मिली। यह स्वस्थ मिट्टी की गारंटी नहीं है। | Prototype v5 / prompt |
| `sections.treatments.title` | Soil treatments | मिट्टी के उपचार | Prototype v5 / prompt |
| `sections.treatments.empty_state.no_evidence` | Do the soil assessment first to see treatments. | उपचार देखने के लिए पहले मिट्टी का आकलन करें। | Prototype v5 / prompt |
| `sections.treatments.empty_state.no_problems` | No treatment to show — no problem was found. | दिखाने के लिए कोई उपचार नहीं — कोई समस्या नहीं मिली। | Prototype v5 / prompt |
| `sections.treatments.empty_state.none_available` | No verified treatment is available for these problems yet. Ask your local agriculture expert. | इन समस्याओं के लिए अभी कोई सत्यापित उपचार उपलब्ध नहीं है। अपने स्थानीय कृषि सलाहकार से पूछें। | **For review** |
| `sections.fertilizer.title` | Fertilizer guidance | खाद की सलाह | Prototype v5 / prompt |
| `sections.next_actions.title` | Next actions | आगे क्या करें | Prototype v5 / prompt |
| `sections.technical.title` | Technical details | तकनीकी जानकारी | Prototype v5 / prompt |
| `header.not_done` | Not done | नहीं हुआ | Prototype v5 / prompt |
| `header.not_available` | Not available | उपलब्ध नहीं | Prototype v5 / prompt |
| `header.date_unknown` | Date not known | तारीख पता नहीं | **For review** |
| `age.months` | {0} less than a month\|{1} 1 month\|[2,*] :count months | {0} एक महीने से कम\|{1} 1 महीना\|[2,*] :count महीने | **For review** |
| `age.years` | {1} 1 year\|[2,*] :count years | {1} 1 साल\|[2,*] :count साल | **For review** |
| `basis.labels.combined` | Assessment + soil test | आकलन + मिट्टी जांच | Prototype v5 / prompt |
| `basis.labels.assessment_only` | Assessment only | सिर्फ़ आकलन | Prototype v5 / prompt |
| `basis.labels.lab_only` | Soil test only | सिर्फ़ मिट्टी जांच | Prototype v5 / prompt |
| `basis.labels.limited` | Limited information | सीमित जानकारी | Prototype v5 / prompt |
| `basis.sentences.combined` | Based on your assessment of :date and your soil test of :test_date. | आपके :date के आकलन और :test_date की मिट्टी जांच के अनुसार। | Prototype v5 / prompt |
| `basis.sentences.assessment_only` | Based on your assessment of :date. No soil test values were used — that is okay, the report is complete. | आपके :date के आकलन के अनुसार। मिट्टी जांच के किसी मान का उपयोग नहीं हुआ — कोई बात नहीं, रिपोर्ट पूरी है। | **For review** |
| `basis.sentences.lab_only` | Based on your soil test of :test_date. Assessment not done. | :test_date की मिट्टी जांच के अनुसार। आकलन नहीं हुआ। | Prototype v5 / prompt |
| `basis.sentences.limited` | No assessment and no usable soil test yet. General crop guidance only. | अभी न आकलन हुआ, न उपयोग लायक मिट्टी जांच है। सिर्फ़ सामान्य फसल सलाह। | **For review** |
| `basis.soil_test_optional` | A soil test is optional. It can make the fertilizer advice match your own soil. | मिट्टी जांच वैकल्पिक है। इससे खाद की सलाह आपकी अपनी मिट्टी के हिसाब से हो सकती है। | Prototype v5 / prompt |
| `soil_condition.states.pending` | Waiting for your confirmation | आपकी पुष्टि बाकी | Prototype v5 / prompt |
| `soil_condition.states.unclassified` | Cannot be compared | तुलना नहीं हो सकी | Prototype v5 / prompt |
| `soil_condition.states.not_tested` | Not tested | जांच नहीं हुई | Prototype v5 / prompt |
| `soil_condition.could_not_compare` | Could not compare: :reason | तुलना नहीं हो सकी: :reason | Prototype v5 / prompt |
| `soil_condition.reasons.no_standard` | no approved standard for this crop | इस फसल के लिए स्वीकृत मानक नहीं | **For review** |
| `soil_condition.reasons.ambiguous` | more than one standard fits | एक से अधिक मानक लागू होते हैं | **For review** |
| `soil_condition.reasons.unit_unknown` | unit not known | इकाई पता नहीं | **For review** |
| `soil_condition.reasons.unit_mismatch` | unit does not match the standard | इकाई मानक से मेल नहीं खाती | **For review** |
| `soil_condition.reasons.basis_unknown` | reporting basis not known | रिपोर्टिंग आधार पता नहीं | **For review** |
| `soil_condition.reasons.basis_mismatch` | reporting basis does not match the standard | रिपोर्टिंग आधार मानक से मेल नहीं खाता | **For review** |
| `soil_condition.reasons.method_unknown` | test method not known | जांच का तरीका पता नहीं | Prototype v5 / prompt |
| `soil_condition.reasons.method_mismatch` | test method does not match the standard | जांच का तरीका मानक से मेल नहीं खाता | **For review** |
| `soil_condition.reasons.no_number` | the value is not a number | मान संख्या में नहीं है | **For review** |
| `soil_condition.reasons.approximate` | the value is approximate | मान अनुमानित है | **For review** |
| `soil_condition.reasons.crosses_boundary` | the value could be in more than one level | मान एक से अधिक स्तर में हो सकता है | **For review** |
| `soil_condition.reasons.outside_ranges` | the value is outside the standard’s ranges | मान मानक की सीमाओं से बाहर है | **For review** |
| `lab_statuses.low` | Low | कम | **For review** |
| `lab_statuses.medium` | Okay | ठीक-ठाक | Prototype v5 / prompt |
| `lab_statuses.high` | Good | अच्छा | Prototype v5 / prompt |
| `lab_statuses.very_high` | Very high | बहुत ज़्यादा | **For review** |
| `lab_statuses.deficient` | Low | कम | **For review** |
| `lab_statuses.sufficient` | Enough | पर्याप्त | Prototype v5 / prompt |
| `lab_statuses.excess` | Too much | ज़रूरत से ज़्यादा | **For review** |
| `problems.not_confirmed` | Your answers pointed to :problems, but your soil test does not confirm it. No action needed for now. | आपके उत्तरों से :problems का अंदेशा था, पर मिट्टी जांच से इसकी पुष्टि नहीं हुई। अभी कुछ करने की ज़रूरत नहीं। | **For review** |
| `treatments.conditional` | Do this only after a soil test confirms it. | यह काम सिर्फ़ मिट्टी जांच से पुष्टि होने के बाद करें। | Prototype v5 / prompt |
| `fertilizer.warning_title` | General advice — use with caution | सामान्य सलाह — सावधानी से उपयोग करें | Prototype v5 / prompt |
| `fertilizer.warning` | No soil laboratory test is available. Fertilizer advice is a general crop recommendation, not based on your own soil. Confirm with a soil test or an agriculture expert before use. | मिट्टी की लैब जांच उपलब्ध नहीं है। खाद की सलाह सामान्य फसल अनुशंसा पर आधारित है, आपकी मिट्टी की जांच पर नहीं। उपयोग से पहले मिट्टी जांच या कृषि विशेषज्ञ से पुष्टि करें। | Prototype v5 / prompt |
| `fertilizer.warning_partial` | These nutrients use general advice because the soil test could not be used for them: :nutrients. Confirm with an expert before use. | इन पोषक तत्वों के लिए जांच का उपयोग नहीं हो सका, इसलिए सामान्य सलाह है: :nutrients। उपयोग से पहले विशेषज्ञ से पुष्टि करें। | Prototype v5 / prompt |
| `fertilizer.basis.soil_test` | Soil test | जांच आधारित | Prototype v5 / prompt |
| `fertilizer.basis.general` | General | सामान्य | Prototype v5 / prompt |
| `fertilizer.basis.unavailable` | Not available | उपलब्ध नहीं | Prototype v5 / prompt |
| `fertilizer.quantity` | :quantity :unit per :area_unit | :quantity :unit प्रति :area_unit | **For review** |
| `fertilizer.units.kg` | kg | किलो | Prototype v5 / prompt |
| `fertilizer.area_units.ha` | hectare | हेक्टेयर | Prototype v5 / prompt |
| `fertilizer.none_needed` | None needed | ज़रूरत नहीं | Prototype v5 / prompt |
| `fertilizer.crop_total` | For your :area crop: about :total :unit | आपकी :area फसल के लिए: लगभग :total :unit | **For review** |
| `fertilizer.no_crop_total.unknown_area` | A total for your crop is not shown because its area is not known. | फसल का क्षेत्रफल पता नहीं है, इसलिए कुल मात्रा नहीं दिखाई गई। | **For review** |
| `fertilizer.no_crop_total.unsupported_unit` | A total for your crop is not shown: its area unit (:area) has no approved conversion. | फसल की कुल मात्रा नहीं दिखाई गई: इसकी क्षेत्रफल इकाई (:area) बदलने का स्वीकृत तरीका नहीं है। | **For review** |
| `fertilizer.reasons.no_soil_test` | No soil test | मिट्टी जांच नहीं | Prototype v5 / prompt |
| `fertilizer.reasons.no_soil_test_rows` | No soil-test advice for this nutrient | इस पोषक तत्व की जांच आधारित सलाह नहीं | Prototype v5 / prompt |
| `fertilizer.reasons.not_tested` | Not tested | जांच नहीं हुई | Prototype v5 / prompt |
| `fertilizer.reasons.pending` | Value not confirmed yet | मान अभी पक्का नहीं किया | Prototype v5 / prompt |
| `fertilizer.reasons.no_status_row` | No advice for the “:status” level | “:status” स्तर की सलाह उपलब्ध नहीं | **For review** |
| `fertilizer.reasons.ambiguous` | More than one soil-test advice fits | एक से अधिक जांच आधारित सलाह लागू होती है | **For review** |
| `fertilizer.reasons.no_rows` | No approved advice for this nutrient | इस पोषक तत्व की स्वीकृत सलाह उपलब्ध नहीं | Prototype v5 / prompt |
| `fertilizer.select_crop` | Select a crop to see crop fertilizer guidance. | फसल की खाद सलाह देखने के लिए फसल चुनें। | **For review** |
| `fertilizer.unavailable.no_recommendation` | No approved fertilizer recommendation is available for this crop yet. | इस फसल के लिए अभी कोई स्वीकृत खाद अनुशंसा उपलब्ध नहीं है। | **For review** |
| `fertilizer.unavailable.conflicting` | Fertilizer guidance is not available: more than one recommendation fits this crop. Ask your agriculture expert. | खाद सलाह उपलब्ध नहीं: इस फसल पर एक से अधिक अनुशंसा लागू होती हैं। कृषि सलाहकार से पूछें। | **For review** |
| `fertilizer.update_needed` | Update the report to see fertilizer guidance. | खाद की सलाह देखने के लिए रिपोर्ट अपडेट करें। | **For review** |
| `fertilizer.product_conditional` | Only after a soil test | सिर्फ़ जांच के बाद | Prototype v5 / prompt |
| `fertilizer.product_usable` | Can be used | उपयोग कर सकते हैं | Prototype v5 / prompt |
| `fertilizer.product_amount_unavailable` | Product amount and cost: not available yet. Never add general and soil-test amounts together. | खाद (product) की मात्रा और खर्च: अभी उपलब्ध नहीं। सामान्य और जांच आधारित मात्रा कभी न जोड़ें। | Prototype v5 / prompt |
| `next_actions.add_soil_test` | Add soil test (optional) | मिट्टी जांच जोड़ें (वैकल्पिक) | Prototype v5 / prompt |
| `next_actions.review_soil_test` | Review soil test | मिट्टी जांच देखें | Prototype v5 / prompt |
| `next_actions.do_assessment` | Do soil assessment | मिट्टी का आकलन करें | Prototype v5 / prompt |
| `next_actions.new_assessment` | New assessment | नया आकलन | Prototype v5 / prompt |
| `next_actions.update_report` | Update report | रिपोर्ट अपडेट करें | Prototype v5 / prompt |
| `next_actions.ask_expert` | Not sure? Ask your agriculture expert or KVK. | शंका हो तो कृषि सलाहकार या KVK से पूछें। | Prototype v5 / prompt |
| `disclaimer` (changed: a string became the six parts above) | — | — | — |
| `basis_note` (removed key; the response field now carries `sections.basis.sentence`) | — | — | — |

`soil_problem_rules.php` (admin texts; all Hindi **for review**):

| Key | English | Hindi |
|---|---|---|
| `lab_operators.equals` | is | है |
| `lab_condition` | :parameter is :status | :parameter :status है |
| `validation.soil_test_unavailable` (changed) | Soil test conditions are not available yet: no soil test parameter has an approved standard with ranges. | मिट्टी जाँच की शर्तें अभी उपलब्ध नहीं हैं: किसी भी मिट्टी जाँच पैरामीटर का सीमाओं सहित स्वीकृत मानक नहीं है। |
| `validation.soil_test_parameter` | Soil test parameter “:parameter” has no approved standard with ranges. | मिट्टी जाँच पैरामीटर “:parameter” का सीमाओं सहित कोई स्वीकृत मानक नहीं है। |
| `validation.soil_test_operator` | A soil test condition can only check that the status equals a value. | मिट्टी जाँच की शर्त केवल यह जाँच सकती है कि स्थिति किसी मान के बराबर है। |
| `validation.soil_test_status` | Status “:status” is not a status of this parameter’s approved standard. | स्थिति “:status” इस पैरामीटर के स्वीकृत मानक में नहीं है। |
| `validation.soil_test_repeated` | This soil test condition is already used in this rule. | यह मिट्टी जाँच शर्त इस नियम में पहले से है। |
| `validation.never_matches_lab` | This rule can never match: one soil test parameter cannot have two statuses at the same time. | यह नियम कभी मेल नहीं खाएगा: मिट्टी जाँच के एक पैरामीटर की एक समय में दो स्थितियाँ नहीं हो सकतीं। |
| `warnings.soil_test_unavailable` | Soil test condition “:condition” has no approved standard. | मिट्टी जाँच शर्त “:condition” का कोई स्वीकृत मानक नहीं है। |

No `treatments.expert` key was added: the treatment card's existing `expert_review_label` is used.

### 12.9 Tests and results

New files:

- `tests/Feature/SoilHealthReportTest.php` (15 tests).
- `tests/Feature/SoilTestClassifierTest.php` (20 tests).

Updated files: `SoilReportTest` (new keys), `SoilProblemRuleControllerTest` and `SoilProblemRuleEvaluatorTest` (soil-test conditions), `SoilTestExtractionTest` (typed values are confirmed), and the fixtures `SoilTestFixtures` (`soilStandard()`, `useSoilStandards()`) and `SoilProblemRuleFixtures` (`'nitrogen=low'` conditions).

| Prompt §8 | Covered by |
|---|---|
| 1 Assessment only | All 8 sections in order with `number/key/title/empty_state`; General rows + full warning; the conditional treatment in Q4, not Q3; Compost conditional; GET makes no write. |
| 2 Lab only | Live report, never stored (GET and POST write nothing); assessment "not done"; `lab_supported` finding; status row per nutrient by its own standard; P2O5 General + partial warning. |
| 3 Combined | Not-confirmed moves Waterlogging; an unknown lab rule (potassium not tested) does not move Soil Compaction; potassium "not tested" card. |
| 4 Neither | Farm and crop: limited, grey, empty states, General rows + full warning, the invites, `no_crop` for the farm. |
| 5 Classification | Boundaries (0, 9.999999, 10, 19.999999, 20); `<`, `<=`, `>`, `>=`, `~`; "Trace" is not zero; a standard with a gap is not approved; unit/basis/method unknown or mismatched; crop applicability; two fitting standards ambiguous; unconfirmed values pending and excluded. |
| 6 Fertilizer | Most specific recommendation; equal overlap → `conflicting`; none → `no_recommendation`; soil-test row by the row's standard; `no_status_row` → General + partial warning; ambiguous rows of two standards → General; explicit zero = "None needed"; a tested nutrient without rows is unavailable, not zero; never both rows for one nutrient; crop total from the crop's own area (1.36 acre → 44.03 kg) and none for an unconverted unit (`bigha`). No fertilizer code uses `recommendation_type` (it is only the problem–treatment group type). |
| 7 Summary | Light rule; task order and de-duplication; at most 3 problems and 4 tasks with `more_count`; take-care lines; `listen_text` in both languages. |
| 8 Revisions | `newer_evidence_available` after a soil test, a corrected confirmed value and a new assessment; Update creates revision 2 and keeps revision 1 superseded; a second Update is unchanged; GET never writes. |
| R3, R4, R8, R10 | Another crop's unknown-area test is not used, its own crop's is; pending values with **Review soil test**, then saving confirms them; v2 report shows `update_needed` and Update makes a v3 version; old-test warning follows the config. |
| 9 Regression | Ownership and draft 404s; the existing Soil Report, Soil Test, Rule and Fertilizer Recommendation suites. |

Results (8 Dec 2026, SQLite in memory):

- `SoilHealthReportTest` and `SoilTestClassifierTest`: **35 passed (617 assertions)**.
- Regression: every Soil Assessment, Soil Problem, Soil Problem Rule, Soil Treatment, Soil Report, Soil Test, Fertilizer, Fertilizer Recommendation, Farm Crop and timeline file, including the two new ones. **1377 passed, 21 skipped (opt-in native-database tests), 28 failed (12012 assertions).**
- The 28 failures are pre-existing and use no report code:
  - 27 in `FertilizerImageTest`: its setup rolls back a migration whose `down()` refuses ("This upgrade removes legacy scientific fields…").
  - 1 in `FarmerSmartTimelinePreviewTest` › "missing source relationships are diagnosed without creating estimates or activities", the same failure as in §8 and §11.8.
- `vendor/bin/pint --dirty --format agent`: passed.
- `php artisan route:list --path=soil-health-report`: the 4 routes.
- The MariaDB tests were not run for v3, which has no schema change.
- The full application suite was not run here; run `php artisan test --compact`.

### 12.10 Unit, basis and method pairs that did not match

> **Resolved in §13.2:** typed and read results can now carry the standards' basis and method, so they are rated. The tables below describe the state before that change.

Strict exact matching (R5) means **no farmer-typed result can be rated today**, and none of the local results can either. These are the pairs for a scientific reviewer to decide on; no mapping was invented.

**A. What a typed result can carry vs the approved standards**

| Parameter | Approved standard needs (unit / basis / method) | A typed result can carry | Outcome |
|---|---|---|---|
| nitrogen | `n_v1`: `kg_ha` / `available_n` / `alkaline_permanganate` | unit `kg_ha`, `mg_kg` or `ppm`; **no basis** (the registry has no basis list for nitrogen, so the field is prohibited); method as free text | Never rated: `basis_unknown` |
| potassium | `k_v1`: `kg_ha` / `available_k` / `neutral_ammonium_acetate` | basis `k` or `k2o` only | Never rated: `basis_mismatch` (`k`/`k2o` ≠ `available_k`) or `basis_unknown` |
| phosphorus | none approved (`p_v1` is not verified; it would need `kg_ha` / `available_p` / `olsen`) | basis `p` or `p2o5` only | `no_standard`; once approved, `basis_mismatch` |
| soil_ph, electrical_conductivity, organic_carbon, sulphur, zinc, iron, copper, manganese, boron | none approved (every `*_v1` and `*_v2` is unverified or inactive, also `n_v2`, `k_v2`) | — | `no_standard` |
| any | the method must equal the standard's code exactly | free text, e.g. "Alkaline KMnO4" | `method_mismatch` |

**B. The local database (18 confirmed results, 3 AI-extracted tests × 6 parameters)**

| Parameter | Unit | Basis | Method | Results | Reason |
|---|---|---|---|---|---|
| potassium | `kg_ha` | NULL | NULL | 3 | `basis_unknown` against `k_v1` (`available_k`, `neutral_ammonium_acetate`) |
| phosphorus | `kg_ha` | `p` | NULL | 3 | `no_standard` (against `p_v1`: `p` ≠ `available_p`, method unknown) |
| soil_ph | `unitless` | NULL | NULL | 3 | `no_standard` |
| electrical_conductivity | `ds_m` | NULL | NULL | 3 | `no_standard` |
| organic_carbon | `percent` | NULL | NULL | 3 | `no_standard` |
| zinc | `ppm` | NULL | NULL | 3 | `no_standard` |

Questions for the reviewer:

1. May a reported elemental K in kg/ha (basis `k`) be read as `available_k` when the method is neutral ammonium acetate? May a `k2o` value be compared at all (`k_v1`'s notes say to classify elemental K)?
2. Do `p` / `p2o5` map to `available_p` once `p_v1` is approved?
3. How should the basis and method reach a result? The registry offers no `available_*` basis to the farmer, and the extraction stores neither.
4. Which method spellings count as `alkaline_permanganate`, `neutral_ammonium_acetate` and `olsen`?

### 12.11 Open questions

1. **Freshness.** No scientific validity period exists. 24 months is a product setting (`soil_report.old_test_warning_months`) for a warning line only; an older test is still used.
2. **v1/v2 ambiguity.** `config/soil_test_standards.php` has `*_v1` and `*_v2` per parameter. If two approved standards fit one result, it is not rated (`ambiguous`), and recommendation rows of two standards that both match fall back to General. Which version should win: retire v1 when v2 is approved, or separate them by applicability?
3. **Area conversion.** Totals use `config/area_units.php`; Kaccha and Pakka Bigha have fixed definitions there and are converted. Are they approved for fertilizer totals in every region? A unit with no approved definition gets no total, with the reason.
4. **Product allocation.** Products are listed without amounts or costs ("not available yet"). Turning nutrient kg/ha into product amounts needs approved nutrient contents and allocation rules.
5. **Lights.** `very_high` → yellow and `excess` → red were chosen here; please confirm.
6. **Another crop's or the farm's assessment.** On a crop, such a report is shown live (not stored), and Update report there returns "already up to date"; the stored report stays with its own crop or farm. Please confirm.
7. **Farmer-facing fields.** No need required a new field. When admins leave `short_description` empty, the UI can fall back to `description`.

### 12.12 Deployment notes

1. No migration. Deploy `config/soil_report.php`; set `SOIL_REPORT_OLD_TEST_WARNING_MONTHS` only to change 24. Clear the config cache if it is cached.
2. Existing v1/v2 reports keep working: the fertilizer section asks for an update, and **Update report** rebuilds them as v3.
3. Older typed soil test values stay unconfirmed until the farmer saves them again (**Review soil test**); only the values a save submits are confirmed (§13.3).
4. Frontend: use `sections` and `summary`; hide version history when `version_label` is `"live"`; show `newer_evidence_notice` with the highlighted **Update report**.

## 13. v3 corrections — classification without blockage, evidence and complete fertilizer guidance

No migration, table, column, package or new service. Changes stay in the existing config files, `SoilTestParameters`, `SoilTestClassifier`, `SoilTestService`, `ExtractionNormalizer`/`ExtractionSchema`, `SoilProblemRuleEvaluator`, `SoilFertilizerGuidance`, `SoilReportBuilder`/`Presenter`/`Sections` and `SoilHealthReportController`. The snapshot stays version 3 (v3 was not released before these corrections).

### 13.1 Root cause

Classification compared exact codes, but the farmer could not supply them: nitrogen had no basis option (the field was prohibited), potassium offered only `k`/`k2o` (never `available_k`), the method was free text compared with a code (`alkaline_permanganate`), and extraction mapped only `p`/`p2o5`/`k`/`k2o`. So no typed or read value was ever rated (§12.10). The thresholds and the strict comparison were right; the capture side was missing.

### 13.2 Classification integration

| Piece | Change |
|---|---|
| `config/soil_test.php` | Each parameter's basis options are `basis` plus `standard_bases` (`SoilTestParameters::basisOptions()`). Added the bases the pH, EC and OC standards use (`water_suspension`, `water_extract_25c`, `water_extract`, `organic_carbon`) to `standard_bases`. Labels in `lang/{en,hi}/soil_test.php` (`basis.*`). |
| `config/soil_test_standards.php` | New `method_aliases`: names printed for the same procedure as a standard's `test_method`, from the cited source only (alkaline permanganate / Subbiah & Asija; neutral normal ammonium acetate). |
| `SoilTestClassifier` | The method matches by code or alias, case- and space-insensitive. Unit and basis still match exactly. Never inferred from the nutrient or unit. |
| Dialog (`GET …/soil-test`) | Each parameter has `method_options` (methods of its approved standards, with labels from `soil_test.methods.*`) next to `basis_options`. Free text is still accepted. |
| Extraction | `ExtractionSchema` asks for the basis and method exactly as printed and never inferred. `ExtractionNormalizer` maps a printed basis ("Available N", "K₂O") to a basis code of the parameter; anything else stays null for the farmer to set in review. |

Each confirmed result is rated on its own: `classified`, `pending` (not confirmed), `unclassified` with a reason (`no_standard`, `ambiguous`, `unit_*`, `basis_*`, `method_*`, `no_number`, `approximate`, `crosses_boundary`, `outside_ranges`) or `not_tested`. A failure for one parameter never stops another, and missing data is never Low or Sufficient.

**All 24 standards, reviewed individually** (checked with the approval checks run as if verified):

| Standard | Technical state now | Why it stays unavailable |
|---|---|---|
| `n_v1`, `k_v1` | complete | **Approved and used.** |
| `s_v1`, `zn_v1`, `cu_v1`, `mn_v1`, `b_v1` | complete (unit, basis, method, gap-free ranges) | Not scientifically verified: local calibration and the equality convention at the cutoff (`s_v1`: usual 10 within 8–30 ppm; `zn_v1`: 0.6 within 0.4–1.2). Needs a reviewer to set `is_verified`/`is_active`. |
| `p_v1` | `applicability.soil_reaction` is not a supported restriction | Olsen applies to neutral/alkaline soils; the elemental P basis is unconfirmed. Needs a soil-reaction applicability rule (code change, needs approval) and verification. |
| `oc_v1` | no `test_method` | Table 1 does not name the OC method. |
| `fe_v1` | no ranges | The published critical level is a range (2.5–4.5); a cutoff must be chosen by review. |
| `ph_v1` | no ranges | Published classes need a precision and boundary decision. |
| `ec_v1` | no ranges | The printed table has a gap (2–4) and an overlap (8). |
| `n_v2`, `p_v2`, `k_v2`, `oc_v2` | no `test_method` | Method, soil mass/depth basis and (P, K) elemental vs oxide basis are unresolved. |
| `s_v2`, `zn_v2`, `fe_v2`, `cu_v2`, `b_v2` | no `test_method`; ranges leave the cutoff value itself unrated | Equality at the cutoff is unspecified; STL and meter critical levels differ. |
| `mn_v2` | no `test_method`, no ranges | Conflicting cutoffs (2.0 ppm vs 2.5 mg/kg). |
| `ph_v2`, `ec_v2` | no `test_method`, no ranges | Overlapping/incomplete published classes; EC extraction ratio and soil type unresolved. |

`ppm` and `mg_kg` are not treated as equal: some labs print the extract concentration as ppm, so the equivalence needs a scientific decision.

### 13.3 Confirmation

`SoilTestService::saveResults()` no longer confirms the report's other waiting values: Confirm & Save (create or PATCH results) and Verify & Save confirm exactly the submitted values, inside the existing transaction. Confirmation does not make a value comparable. Newly confirmed values change `newer_evidence_available` on a saved report; saved versions are never modified.

### 13.4 Problem evidence

- A soil test never removes a finding. When every soil-test rule of a problem without lab support is proved false by classified, confirmed values, the finding stays with `evidence: "requires_confirmation"`, its original `evidence_all`, its treatments and `contradicting_lab` (`parameter_code`, `status`, `standard_code`, `expected`). The snapshot's `not_confirmed` list and "No action needed for now" are gone.
- Untested or unclassified values are unknown, never evidence against a problem.
- A rule counts as lab supported only when a true soil-test condition sits in a condition group that holds; an assessment-only match in another "any" group stays `suspected`.
- Each finding has `lab_note`: `requires_confirmation` text, or "This problem was indicated by your soil assessment. The available laboratory test does not provide enough information to confirm or rule it out." when a soil test exists but says nothing about it; null with lab support or without a test.
- One finding per problem with every matched rule; the strongest evidence is shown.

### 13.5 Fertilizer guidance

| Situation | Nutrient row |
|---|---|
| No soil test | General, `reason: no_soil_test`, full warning |
| Classified, status row exists | Soil Test Based (`basis: soil_test`) |
| Not tested / waiting for confirmation | General, `not_tested` / `pending`, warning |
| Unit/basis/method mismatch, no approved standard | General, `unclassified` + `reason_detail`, warning |
| Status known, no row for it | General shown apart, `no_status_row` + level, labelled "Status-specific recommendation unavailable for “Low”"; never as the status row |
| Two standards' rows both fit | General, `ambiguous` (Soil Test Based unavailable) |
| Explicit zero | `none_needed: true` |
| No row at all | `basis: unavailable`, `no_rows` |

Each row carries `row_id`, `standard_code` (the row's), `compared_standard_code` (the standard the value was compared with, also when unusable), `reason`, `reason_detail`; the section carries `recommendation_id`. The full warning (new SRS text) is shown when no lab value could be compared at all; otherwise the partial warning names the General nutrients.

New, in the snapshot's `fertilizer` and the section:

- `nutrient_products`: published fertilizers containing a needed nutrient (a shown, non-zero row), with their full `composition`, `composition_label` and `supplies`. Alternatives, never a plan; `nutrient_products_note` says so.
- `product_quantity: {state: "unavailable", reason: "no_approved_allocation_rule"}` and `product_amount_note`. No product amount is calculated. Cost is out of scope.
- `timing`: the crop's own timeline activities whose template has the `fertilizer_recommendation` or `fertilizer_record` smart action (title, stage, current and planned window, status) with `state: "timeline"`, or `state: "requires_confirmation"` without any. No nutrient split is invented and no activity is created or changed.
- `existing_plans`: the crop's `farm_crop_fertilizer_plans` (name, planned quantity, unit; no price fields) with the note that they are not subtracted.
- `states`: the list of what applies, from `approved_quantity_available` (at least one nutrient amount comes from a recommendation row), `product_info_only` (products are listed without amounts), `quantity_unavailable` (no product amount), `timing_unavailable` (no timeline fertilizer activity), `lab_confirmation_required`, `expert_review_required` and `conflicting` (two equally specific recommendations).
- `products` (unchanged): products linked to the report's treatments, kept apart from the crop's needs, with their conditions.

### 13.6 Live reports and the basis

- `POST …/soil-health-report` on a report built on read now answers 200 with `soil_report.regenerate.live` ("This report is built from your latest information each time you open it…") instead of "already up to date". Saved reports are unchanged (201 new version / 200 `unchanged`).
- `sections.basis.soil_test`: `state` (`none`, `pending`, `not_comparable`, `used`), `confirmed_count`, `classified_count`, `pending_count`, `used_for` (`soil_condition`, `problems`, `fertilizer`) and a `label`.

### 13.7 Frontend contract changes

| Where | Change |
|---|---|
| Soil test dialog `parameters[]` | `basis_options` now include the standards' bases; new `method_options` `[{code, label}]`. Send the chosen `reporting_basis` and `test_method` (a code or the lab's text). |
| `findings[]` (report and `problems` section) | `evidence` may be `requires_confirmation`; new `contradicting_lab[]`, `lab_note`. |
| `sections.problems` | `not_confirmed` and `not_confirmed_text` removed. |
| `sections.technical.matched_rules[]` | adds `evidence`, `supporting_lab`, `contradicting_lab`; `not_confirmed_rules` removed. |
| `sections.basis` | new `soil_test` block. |
| `sections.fertilizer` | new `states`, `nutrient_products`, `nutrient_products_note`, `product_quantity`, `timing`, `existing_plans`; rows add `compared_standard_code`, `reason_detail`. |
| `POST …/soil-health-report` (live) | message `soil_report.regenerate.live`. |

### 13.8 Tests

- `tests/Feature/SoilHealthReportFlowTest.php` (new, 23): end to end through the farmer APIs with the configured `n_v1`/`k_v1`: manual Confirm & Save; a mocked extraction (`tests/Fixtures/soil-test-extraction/mock/lab_report.json`, no external call) checked, corrected and saved; every unclassified reason; K₂O/elemental K never compared with available K; an unsupported unit refused; ambiguous standards; a level without a row; a nutrient without rows; explicit zero; confirmation scope; a disagreeing soil test (requires confirmation) beside physical problems; the four report modes with Update report; another farmer's crop; timeline timing and planned fertilizer.
- `SoilProblemRuleEvaluatorTest`: requires confirmation, the "any" group guard. `SoilTestClassifierTest`: method aliases. `ExtractionNormalizerTest`: printed basis mapping. `SoilTestSmartActionTest`: basis and method options.
- Helpers moved to `tests/SoilHealthReportFixtures.php`; `healthReportSoilTest()` now saves the basis through the API instead of writing it to the database.
- Results (2026-12-08): the soil suites (flow, report, health report, evaluator, rules controller, smart action, classifier, extraction) pass, 252 tests. Full suite: 260 failed, 26 skipped, 3570 passed. The same suite at HEAD `e0adf2d` gives 260 failed, 26 skipped, 3485 passed, and the failing tests are the same by name: 12 files outside the soil work (CropActivityTemplateController 135, CropImage 32, KnowledgeSourceAttachment 29, FertilizerImage 27, CategoryObserver 16, CropVarietyController 10, ActivityCategoryController 3, CropCategoryPublication 3, CategoryController 2, AdminUserPassword 1, CropStageController 1, FarmerSmartTimelinePreview 1).

### 13.9 Remaining dependencies (not implemented; each needs approval)

1. **Scientific verification** of the standards in §13.2, one by one, and of the `method_aliases` lists.
2. **Product allocation rule** (minimum change: an approved per-nutrient allocation config, e.g. which product covers which nutrient first, with the source) before any product amount.
3. **Nutrient timing split** (basal/top dressing per nutrient): needs approved data; the timeline activities have no nutrient link today.
4. **Applied fertilizer** is not recorded anywhere (`fertilizer_record` has no write API), so nothing can be subtracted.
5. **`p_v1` soil-reaction applicability** needs code support for a pH-dependent restriction.
6. **ppm ≡ mg/kg** for micronutrient and sulphur standards.
