Removed on 15 Dec 2026; kept as reference for the rebuild.

# Farmer Soil Report — Current backend implementation

Bhoomitraa exposes a **Soil Report for a saved assessment** and a **Soil Health Report for a crop or farm**. Both use the same report engine and response presenter, and return the v4 payload of prototype v7 (section 8). The assessment-history API returns the current saved version of a specific completed assessment. The crop and farm APIs can also build a live report from the evidence available for that area.

The **Soil Test** smart action handles lab report uploads, manual entry, OCR review, result confirmation, and corrections. The report engine consumes applicable confirmed lab readings. See the [Soil Test backend flow](SOIL_TEST_BACKEND_FLOW.md) and the [report read walkthrough](SOIL_REPORT_READ_FLOW.md) for those request flows.

## 1. API routes and access

All paths below start with `/api/account`. Use a farmer bearer token. The route group uses `auth:user`, `abilities:frontend`, and `user.active`. Ownership rules apply in addition to authentication. IDs are numeric.

### Assessment-specific report

Use either assessment base path.

| Entry point | Base path |
| --- | --- |
| Crop Timeline activity | `/api/account/crop-activities/{activity}/smart-actions/soil-assessment` |
| Farm Manager | `/api/account/farms/{farm}/soil-assessment` |

| Method | Path after the assessment base | Behavior |
| --- | --- | --- |
| `POST` | `/drafts/{draft}/finalize` | Saves the assessment and attempts first-time report generation after commit. Returns `200` with `data.report`. |
| `GET` | `/history/{assessment}/report` | Returns the current saved report with `200`. Returns `404` when the assessment is unavailable or has no saved report. |
| `POST` | `/history/{assessment}/report` | Creates a missing report with `201` or returns the existing current report with `200`. |
| `POST` | `/history/{assessment}/report/regenerate` | Rebuilds the report. Returns `201` when saving its first version or a new revision, and `200` when keeping the current version. |

`{activity}` is a timeline activity ID. Its template must offer `soil_assessment`. `{assessment}` is the ID of a completed assessment owned by the farmer on the same farm. The lookup permits earlier crops and direct farm assessments on that farm. Reading, creating, or regenerating a report remains available for read-only crops and inactive farms. Assessment draft and finalize writes have their own writeability rules. Report create and regeneration requests take no required body fields.

### Crop or farm Soil Health Report

| Method | Full path | Behavior |
| --- | --- | --- |
| `GET` | `/api/account/farm-crops/{id}/soil-health-report` | Returns the crop's saved or live report. `{id}` is a crop cycle ID. |
| `POST` | `/api/account/farm-crops/{id}/soil-health-report` | Updates the crop report. |
| `GET` | `/api/account/farms/{farm}/soil-health-report` | Returns the whole-farm saved or live report. |
| `POST` | `/api/account/farms/{farm}/soil-health-report` | Updates the farm report. |

The crop endpoint excludes draft cycles. The farm endpoint works without a timeline activity. A health-report `POST` takes no required body fields and returns `201` when it writes a saved version. It returns `200` when the saved version is unchanged or the context still produces a live report. All report create and update routes share the `soil-report` limit of six requests per minute per farmer.

[Route definitions](../../routes/api.php#L289) · [Assessment controller](../../app/Http/Controllers/Account/SoilAssessmentSmartActionController.php) · [Health Report controller](../../app/Http/Controllers/Account/SoilHealthReportController.php) · [Rate limiter](../../app/Providers/AppServiceProvider.php#L97)

## 2. Report lifecycle and storage

### Finalize, read, create, and update

1. **Finalize the assessment.** Laravel completes the assessment transaction first. `generateSafely()` then tries to save the first report. If report generation throws, Laravel logs the assessment ID and exception type, keeps the saved answers, and returns `report.status: "failed"`. The farmer can retry with **Create report**.
2. **Open a specific assessment.** Laravel loads its current report or returns the report-missing `404`. It presents that report in the assessment's original crop context, or the farm context when the crop is unavailable. Opening through a later crop's timeline does not move the report to that crop.
3. **Open the crop or farm report.** Laravel resolves the newest applicable assessment, preferring the crop's own applicable assessment when in crop context. It returns that assessment's current saved report if the assessment belongs to the requested context and has one. Otherwise, it builds a live report. Live reports include soil-test-only reports, reports built with applicable shared assessment evidence, reports for an assessment without a saved version, and reports with limited evidence.
4. **Create or regenerate.** Create returns the current row if it already exists. Regenerate rebuilds from the assessment's saved answers, applicable lab evidence, and current published knowledge. It compares the canonical content hash inside a transaction. A changed snapshot supersedes the old row and increments the revision. The same content keeps the existing row and revision. A crop or farm without its own applicable assessment receives a live report from Update report.

Opening a report does not write report rows, farm data, or activity usage. Sanctum can update the bearer token's `last_used_at` during authentication. Report creation and regeneration write `farmer_soil_reports` and leave the assessment and timeline data intact.

### `farmer_soil_reports`

| Column or key | Current purpose |
| --- | --- |
| `id` | Report version ID. A new saved revision has its own ID. |
| `farmer_soil_assessment_id` | Required assessment foreign key with restricted deletion. |
| `farm_id`, `farm_crop_cycle_id` | Farm and optional crop cycle references. Farm deletion is restricted. Crop deletion can clear the crop reference. |
| `revision`, `current_slot`, `superseded_at` | Revisions start at `1`. The current row has `current_slot = 1`. Superseded rows have a null slot and a superseded timestamp. |
| `basis`, `engine_version` | Evidence mode (`assessment`, `soil_test`, `combined`, `none`) and engine identifier. Newly built reports use engine `"4"`. |
| `findings_count`, `treatments_count`, `locked_count` | Stored counts (columns kept unchanged). Since engine 4 nothing is locked: `locked_count` counts treatments whose alert is `needs_soil_test`. The API reads its counts from the snapshot, not from these columns. |
| `problem_ids`, `snapshot`, `content_hash` | Sorted problem IDs, JSON evidence and guidance, and a SHA-256 hash of the canonical snapshot. Canonicalization sorts object keys and preserves list order. |
| `generated_at`, `created_at`, `updated_at` | Date times stored at microsecond precision. |
| `uq_farmer_soil_report_current` | Unique key on `(farmer_soil_assessment_id, current_slot)`. Multiple superseded rows can retain a null slot. |
| `uq_farmer_soil_report_revision` | Unique key on `(farmer_soil_assessment_id, revision)`. |
| `idx_farmer_soil_reports_farm`, `idx_farmer_soil_reports_cycle` | Indexes on `(farm_id, generated_at)` and `farm_crop_cycle_id`. |

Snapshot version `4` stores `context`, `assessment`, `lab`, `findings`, `treatments`, `missing_categories`, `treatments_available`, and `fertilizer` alongside `version`. Stored lab references include standard definitions for the snapshot. Image references are resolved during presentation. Each treatment stores an `alert` (`needs_soil_test`, `needs_expert` or null) in place of the old `advisory`/`locked`. Snapshot versions 1–3 stay readable: `SoilReportLegacySnapshot` upgrades them in memory to the version 4 shape (an old `locked` or `information_only` becomes `needs_soil_test`; versions 1–2 have no lab block and show fertilizer as "update needed"), and the report carries `update_notice` so the farmer can choose **Update report**. Reading never rewrites a stored row. A live report uses the same presentation contract with null `id` and `revision` and has no version history.

[Report service](../../app/Services/SoilReport/SoilReportService.php) · [Report model](../../app/Models/FarmerSoilReport.php) · [Create migration](../../database/migrations/2026_12_05_134907_create_farmer_soil_reports_table.php) · [Versioning migration](../../database/migrations/2026_12_07_043613_add_versions_to_farmer_soil_reports_table.php)

## 3. Applicable evidence and classification

- **Assessment selection.** The context chooses a completed applicable assessment. A mapped area uses its boundary hash. An unmapped crop area is comparable only within the same crop cycle when the recorded cultivated area and unit are unchanged and both boundaries remain absent. Whole-farm assessment evidence can apply to a crop while the farm boundary matches. Crop-area evidence cannot supply a whole-farm assessment.
- **Lab selection.** The report engine uses the newest applicable soil test. Reports with test dates come first, ordered by latest test date, then save time and ID. A Crop Timeline upload records an `unknown` sample area and the crop's area snapshot. It can supply evidence for that original crop while the area still matches. A different crop or the whole farm needs an applicable sample boundary. The displayed test in the Soil Test dialog can differ from the test selected for analysis.
- **Confirmation.** Manual create and result corrections confirm the submitted readings only. OCR candidates enter the results table after farmer review and confirmation. Older unconfirmed values remain pending. Omitted parameters remain untested.
- **Classification.** Each confirmed parameter is evaluated independently against its approved standard: the active, verified standard for the farm's state, else the All India one (see [Soil test standards](../soil-test-standards/SOIL_TEST_STANDARDS.md)). Units, reporting basis, and method or approved alias must match. Capture preserves the reported value and units. Classification does not convert units or treat elemental and oxide bases as interchangeable. Approximate values, unreadable numbers, results outside ranges, or qualified intervals crossing a boundary can remain unclassified.
- **Age.** `SOIL_REPORT_OLD_TEST_WARNING_MONTHS` defaults to 24. The report shows a warning when the recorded age reaches the configured threshold. Age alone does not exclude an otherwise applicable test.

The seeded standards (`SoilTestStandardSeeder`) have active, verified All India standards `nitrogen_in` and `potassium_in`; the other ten wait for review. Fertilizer recommendation rows name these codes. Current nitrogen requires `kg_ha`, `available_n`, and `alkaline_permanganate` or an approved alias. Current potassium requires `kg_ha`, `available_k`, and `neutral_ammonium_acetate` or an approved alias. Potassium's lab basis is elemental available K. `K2O` is the associated fertilizer nutrient code. Standards live in the `soil_test_standards` tables and are managed through the admin API.

| `data.basis` | Evidence used | `data.basis_line.en` |
| --- | --- | --- |
| `assessment` | Applicable assessment evidence | Made from your soil assessment |
| `soil_test` | At least one classifiable lab reading | Made from your soil test report · test: 20 Nov 2026 |
| `combined` | Assessment evidence and at least one classifiable lab reading | Made from your soil assessment and soil test · test: 20 Nov 2026 |
| `none` | Neither an applicable assessment nor a classifiable lab reading | Not enough information yet |

The test date is added only when the soil test was used. The rating of every lab value (state, status, reason, standard) is in `technical.measurements`; the farmer tiles are in `soil.lab`.

[Area rules](../../app/Services/SoilAssessment/SoilAssessmentContext.php#L65) · [Lab record selection](../../app/Services/SoilTest/SoilTestService.php#L107) · [Classifier](../../app/Services/SoilTest/SoilTestClassifier.php) · [Parameters, methods and statuses](../../config/soil_test.php) · [Soil test standards](../soil-test-standards/SOIL_TEST_STANDARDS.md)

## 4. Findings, treatments, and fertilizer guidance

### Findings and treatments

The rule evaluator combines saved assessment answers and classified lab statuses. It groups matched rules into one finding per soil problem. `lab_supported` requires a true lab condition in a group that actually matched. When applicable classified lab evidence disproves the problem's lab rules and the problem has no lab support, an existing finding is marked `requires_confirmation` with `contradicting_lab`. The evaluator never removes a finding. Untested and unclassified measurements are treated as unknown. Findings sort by priority, evidence, name in the default language, and problem ID.

The report still exposes matched rule entries with `id`, `version`, and `evidence` under `technical.matched_rules`. New evaluations return `version: null` because the rule version column was removed. Saved historical snapshots can still carry their original version values. [Rule schema migration](../../database/migrations/2026_12_09_105713_drop_version_columns_from_soil_problem_rules_table.php)

Treatment links must be active and verified and point to a published treatment. A link qualifies when one or more of its allowed evidence values appear in `evidence_all`. Nothing is locked. Every treatment keeps its full content, images and products, and can carry one alert:

| `alert` | When |
| --- | --- |
| `needs_soil_test` | The treatment requires a soil test, and no finding that uses it has lab support. It takes priority over `needs_expert`. |
| `needs_expert` | The treatment requires an expert review (and no soil test is missing). |
| `null` | Neither. |

The first finding using a treatment shows the full card (`reference: false`). Other findings list it with `reference: true`. Within a finding, treatments follow the group order: confirm first, main, also helps, instead, prevent. Next steps list every treatment once, sorted in real field order: by plan column (Now, before sowing, at sowing, after sowing, during crop, before harvest, at harvest, after harvest, between seasons, when needed); inside a column a step with a day count comes before one without; columns counted back from an event (before sowing, before harvest) put the most days first (5 days before sowing, then 2), the others the fewest days first (10 days after sowing, then 30); equal steps keep the order of their first problem. Treatments without a timing fall in the "when needed" column, last. The order is applied when the report is read, so saved reports show it at once; what is stored and the order of `problems` do not change.

### Fertilizer guidance

The crop report selects the single most specific applicable approved recommendation. Equally specific recommendations are `conflicting` and are never combined. Without one recommendation, or without a crop (whole-farm report), `fertilizer.available` is false and `fertilizer.reason` says why (no recommendation, conflicting, select a crop, or "update needed" for a version 1–2 snapshot). The expert alert, the precautions and the treatment products are still returned.

| Evidence or row | `fertilizer.nutrients[]` |
| --- | --- |
| Confirmed, classifiable lab result and an approved row for its current standard and status | `basis: "soil_test"`, `basis_label` "Your soil: Low", `level`, `light` |
| Missing or unusable lab evidence, retired standard, or no row for the tested status, with a General row | `basis: "general"`, `basis_label` "General advice", `level` and `light` null |
| No usable row and no General row | `basis: "unavailable"`, `crop_total` null, `unavailable_label` "Ask expert" |
| Approved row with an explicit zero | `not_needed: true`, `crop_total_label` "Not needed" |
| Approved rate and a crop area with a supported conversion | `crop_total` (exact decimal string) and `crop_total_label` "82.6 kg for your 1.36 Acre" (rounded to 2 places) |
| Approved rate without a convertible crop area | `crop_total` null, `crop_total_label` with the approved rate "80 kg per hectare" |

The General row and the soil-test row of one nutrient are never added together. `basis_note` is the General note, the soil-test note, or the mixed note that names the General nutrients. The row used and its reason (`no_soil_test`, `not_tested`, `pending`, `unclassified`, `no_status_row`, `retired_standard`, `no_soil_test_rows`, `no_rows`) are in `technical.recommendation.nutrients`.

`crop_products` lists, for each needed nutrient (a shown, non-zero row), every published product whose composition gives it, highest content of that nutrient first (content in % w/w; another unit sorts after it), equal content by the lower product ID, as `choice: "any_one"`. There is no limit. Each group has `visible_count` (at most `SoilFertilizerGuidance::VISIBLE_PRODUCTS`, 3) and `more_label` (`{en, hi}` "See 2 more options" / "और 2 विकल्प देखें", or null when nothing is hidden); the frontend shows the first `visible_count` items and expands the rest. Each item has `gives`, `also_gives` (its other nutrients), `amount: null` and the label "Amount: ask expert". `treatment_products` lists the products of each treatment with its alert, in the treatment's own order, with no limit and no `visible_count`. `counts.fertilizers` counts each unique product in both lists once. No product quantity is ever calculated. `timing` comes from the crop's own fertilizer timeline activities (`fertilizer_recommendation` or `fertilizer_record` smart action) with their current window. `timing_note` says there is no split per nutrient, or asks to confirm the timing with an expert when the timeline has none. `precautions` follow what is shown, in the order urea and lime, seed contact, urea and moisture: seed contact when any product is shown; urea and moisture when a urea product is shown; urea and lime when a urea product is shown and the report has a lime treatment; none when no product is shown. Urea is recognised by fertilizer slug (`soil_report.urea_fertilizer_slugs`: `urea`, `neem-coated-urea`; nano urea is a foliar spray and is left out) and lime by treatment slug (`soil_report.lime_treatment_slugs`: `agricultural-liming`), never by name or nutrient content. The snapshot keeps each product's slug. A report saved before slugs were kept cannot tell urea apart, so while any product is shown it keeps all three lines, as before; **Update report** brings the slug rule. The urea and lime slugs are matched exactly: an administrator who renames one of these fertilizers or treatments must update `config/soil_report.php` too, or the urea lines stop showing for it. A report build checks that the configured slugs exist at most once a day (cache key `soil_report.precaution_slugs_check`) and, when the check runs and a slug is missing, writes one `Log::warning` ("Soil report precaution slugs are missing from the database.") listing it. The cache is not cleared when a fertilizer or treatment changes (there is no observer for them), so a fixed slug stops the warning within a day, or at once after `php artisan cache:forget soil_report.precaution_slugs_check`; what the farmer sees does not change. A test checks every configured slug against the seeded master data. Recorded fertilizer plans are not shown and are never subtracted.

[Rule evaluator](../../app/Services/SoilProblemRules/SoilProblemRuleEvaluator.php) · [Treatment recommender](../../app/Services/SoilReport/SoilTreatmentRecommender.php) · [Timing](../../app/Services/SoilReport/SoilReportTiming.php) · [Fertilizer guidance](../../app/Services/SoilReport/SoilFertilizerGuidance.php)

## 5. Frontend contract

### One report summary everywhere

| Source | Field |
| --- | --- |
| Crop Timeline | The `soil_assessment` **and** `soil_test` smart actions both carry the same `soil_report_summary`. It is computed once per crop cycle per request, and is present also for a crop with only a soil test or with no evidence (`status: "none"`). |
| Soil Assessment dialog | `data.latest_report`, or null when no assessment is saved for this crop or directly for this farm. It remains available while a new draft is open. |
| Soil Assessment history | Each assessment row has `report`. |
| Successful finalize | `data.report` contains `status` (`ready` or `failed`), `id`, `message`, and `summary`. |

All four use one shape:

| Field | Meaning |
| --- | --- |
| `status` | `ready`; `none` when the report has no evidence; `missing` when a saved assessment has no report yet (then `basis`, `basis_line`, `counts` and `version_label` are null and `can_create` is true). |
| `basis`, `basis_line` | Evidence mode and its line. |
| `counts`, `counts_labels` | `{problems, treatments, fertilizers}`: shown problems, unique treatments, unique fertilizer IDs across crop products and treatment products. The same numbers as the full report and its listen text. |
| `top_problems` | The first three problems: `soil_problem_id`, `name`, `colour` (`red` for high/critical, else `amber`), `evidence`. |
| `version_label` | `saved` or `live`. |
| `newer_evidence_available` | On the timeline, whether newer evidence exists; null for dialog, history and finalize rows (checked when the report is opened). |
| `report_route` | `{crop_cycle_id, farm_id}` to open the report. |
| `can_create`, `assessment_id`, `report_id` | Create-report flag and IDs. |

A finalize failure returns `data.report.status: "failed"` with `data.report.summary.status: "missing"` and `can_create: true`.

### Full report

The response uses the standard `status`, `data`, `pagination`, and `message` envelope. Single reports use `pagination: null`. Every text is `{en, hi}`. Raw values, names, identifiers, booleans, and nulls keep their own types. The translated controller message uses the locale selected by `X-Locale` or `Accept-Language`, defaulting to English.

| Field | Content |
| --- | --- |
| Identity | `id`, `assessment_id`, `version_label`, `engine_version`, `snapshot_version`, `revision`, `basis`, `title`, `generated_at(_label)`, `updated_label`, `assessed_at(_label)`, `area_scope`, `area_label` |
| Freshness and versions | `is_latest`, `latest_report`, `older_notice`, `newer_evidence_available`, `newer_evidence_notice`, `can_regenerate`, `regenerate_texts`, `update_notice` (versions 1–3 only), `comparison` |
| Header | `basis_line`, `counts`, `counts_labels`, `context` (`crop`, `farm`, `crop_area_label`) |
| `soil` | `lab` tiles (`parameter_code`, `label`, `value_label`, `state`, `light`, `level`, `reason`), with untested parameters as `not_tested`; the six `answers` (`category`, `label`, `value`); `tip` while no lab value could be used; `old_test_note` |
| `problems` | `number`, `soil_problem_id`, `name`, `meaning`, `colour`, `evidence`, `evidence_label`, `why` chips (lab first, then answers), `message` (soil test disagrees or cannot confirm), nested `treatments` (`treatment_id`, `reference`), `no_treatment_text`, `details` (`causes`, `crop_impact`, `signs`, `how_to_confirm`) |
| `not_confirmed` | Problems the soil test disagrees with. They also stay in `problems` and in the count. |
| `treatments` | JSON object keyed by treatment ID (`{}` when empty): `name`, `timing_label`, `short_description`, `alert`, `alert_text`, `fertilizers` (`choice: "any_one"`, items with `fertilizer_id`, `name`, `image_url`), `how_to` (`guidance` and `precautions` with their line breaks, `image_urls`) |
| `fertilizer` | Section 4 above |
| `next_steps` | Every treatment once in time order: `treatment_id`, `timing_label`, `name`, `ask_expert` (it has an alert) |
| `actions` | `soil_test` (`add` or `view`), `assessment` (`do` or `new`), `update` (`update` for a saved report, `refresh` for a live one) |
| `listen_text` | What the report is made from, the three counts with the problem names, for each nutrient the first `visible_count` crop product names followed by the more-options line, and the fertilizer expert alert |
| `technical` | `measurements`, `standards`, `matched_rules`, `recommendation` (row used and reason per nutrient), `engine_version`, `snapshot_version`; collapsed on screen |

Image URLs are resolved when read; a file that is gone is left out (treatment images) or null (fertilizer image). JavaScript reorders integer object keys, so render treatments from `problems[].treatments` and `next_steps`, which carry the order.

[Report resource](../../app/Http/Resources/Account/SoilReportResource.php) · [Assessment summary resource](../../app/Http/Resources/Account/SoilReportSummaryResource.php) · [Presenter](../../app/Services/SoilReport/SoilReportPresenter.php) · [Legacy snapshots](../../app/Services/SoilReport/SoilReportLegacySnapshot.php)

## 6. Response examples

Complete responses generated by the test fixtures (1 ha wheat crop; nitrogen 8 kg/ha rated low; problems Nitrogen deficiency, Waterlogging, Soil Compaction; Urea and DAP published) are in [v7/examples](v7/examples): [assessment only](v7/examples/report-assessment.json), [soil test only](v7/examples/report-soil-test.json), [both](v7/examples/report-combined.json), [none](v7/examples/report-none.json), with the matching timeline summaries (`summary-*.json`).

### Finalize succeeds but report generation fails

Finalize still returns HTTP 200. This excerpt shows `data.report` for assessment `51`.

```json
{
  "report": {
    "status": "failed",
    "id": null,
    "message": {
      "en": "We could not prepare the soil report. Your assessment is saved; please try again.",
      "hi": "हम मिट्टी की रिपोर्ट तैयार नहीं कर सके। आपका आकलन सहेजा गया है; कृपया फिर से कोशिश करें।"
    },
    "summary": {
      "status": "missing",
      "basis": null,
      "basis_line": null,
      "counts": null,
      "counts_labels": {
        "problems": { "en": "Problems found", "hi": "समस्याएँ मिलीं" },
        "treatments": { "en": "Treatments", "hi": "उपचार" },
        "fertilizers": { "en": "Fertilizers", "hi": "खाद" }
      },
      "top_problems": [],
      "version_label": null,
      "newer_evidence_available": null,
      "report_route": { "crop_cycle_id": 7, "farm_id": 3 },
      "can_create": true,
      "assessment_id": 51,
      "report_id": null
    }
  }
}
```

### Timeline summary of a combined report

```json
{
  "status": "ready",
  "basis": "combined",
  "basis_line": {
    "en": "Made from your soil assessment and soil test · test: 20 Nov 2026",
    "hi": "आपके आकलन और मिट्टी जांच से बनी · जांच: 20 नव. 2026"
  },
  "counts": { "problems": 3, "treatments": 3, "fertilizers": 3 },
  "counts_labels": {
    "problems": { "en": "Problems found", "hi": "समस्याएँ मिलीं" },
    "treatments": { "en": "Treatments", "hi": "उपचार" },
    "fertilizers": { "en": "Fertilizers", "hi": "खाद" }
  },
  "top_problems": [
    { "soil_problem_id": 2, "name": { "en": "Nitrogen deficiency", "hi": "नाइट्रोजन की कमी" }, "colour": "red", "evidence": "lab_supported" },
    { "soil_problem_id": 3, "name": { "en": "Waterlogging", "hi": "जलभराव" }, "colour": "red", "evidence": "reported" },
    { "soil_problem_id": 1, "name": { "en": "Soil Compaction", "hi": "मिट्टी का संघनन" }, "colour": "amber", "evidence": "reported" }
  ],
  "version_label": "saved",
  "newer_evidence_available": false,
  "report_route": { "crop_cycle_id": 1, "farm_id": 1 },
  "can_create": false,
  "assessment_id": 1,
  "report_id": 1
}
```

### Saved assessment with no generated report

The assessment-history GET returns HTTP 404 with this English payload. **Create report** is a POST to the same URL.

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "No soil report has been created for this assessment yet."
}
```

| Other status | Meaning |
| --- | --- |
| `401` | Missing, invalid, expired, or incompatible bearer token. |
| `403` | Inactive farmer account or missing `frontend` ability. |
| `404` | Unknown or out-of-scope activity, farm, crop, or assessment. Draft crop cycles are unavailable on the crop Health Report route. Draft assessments are unavailable in report history. |
| `422` | The activity template does not offer Soil Assessment. Validation details appear in `errors.action`. |
| `429` | The shared report write limit was reached. |

[English labels](../../lang/en/soil_report.php) · [Hindi labels](../../lang/hi/soil_report.php) · [Exception rendering](../../bootstrap/app.php)

## 7. Deployment and verification

- The report table and revision keys come from the migrations above. The v4 refactor adds no table, column or migration. The versioning migration marks prior report rows current and backfills their content hashes. It does not create reports for assessments that never had one. It refuses rollback while an assessment has multiple saved versions.
- Report generation is synchronous for finalize, create, and update. Local OCR uses the separate queue and recovery flow documented in [Soil Test backend flow](SOIL_TEST_BACKEND_FLOW.md#8-responses-errors-and-operations).
- [Report configuration](../../config/soil_report.php) controls the old-test warning. Approved standards are database rows managed through the admin API ([Soil test standards](../soil-test-standards/SOIL_TEST_STANDARDS.md)).
- The native [MariaDB report test](../../tests/Feature/SoilReportMariaDbTest.php) is opt-in via `SOIL_REPORT_MARIADB=1`. It uses a temporary isolated database and copies schema from `SOIL_REPORT_SOURCE_DATABASE`, which defaults to `bhoomitraa`.

```text
vendor/bin/pest --compact tests/Feature/SoilReportTest.php tests/Feature/SoilHealthReportTest.php tests/Feature/SoilHealthReportFlowTest.php
```

These three files (68 cases) cover the four modes, the absence of locking fields, the counts in the report, listen text and both timeline actions, the fertilizer cases, treatment nesting and alerts, the timeline query count, legacy versions 1–3, and the existing versioning, concurrency, throttle, ownership and comparison behaviour. `SoilProblemRuleEvaluatorTest` (5 cases that still insert a rule `version`) and `FertilizerRecommendationControllerTest` (36 cases about the standards catalog) fail identically on a clean checkout of `HEAD`. [Project API requirements](../../AI_GUIDELINES.md) · [Smart action requirements](../../SMART_ACTIONS.md)

## 8. v4 refactor (prototype v7)

Spec: [v7/claude-code-prompt-soil-report-v4-refactor-backend.md](v7/claude-code-prompt-soil-report-v4-refactor-backend.md) · prototype: [v7/soil-report-prototype-v7.html](v7/soil-report-prototype-v7.html).

The report API now returns what prototype v7 shows: no locked treatments, expert alerts in their place, nested treatments, one fertilizer section and one summary shape. Engine `"4"` and snapshot version `4` are new; versions 1–3 stay readable. Saved and live reports, revisions, `newer_evidence_available`, the content hash and the throttle are unchanged. The Soil Assessment wizard and finalize, the Soil Test flow, admin modules, `SoilContextService`, other smart actions and the timeline generator are untouched.

| Class | v4 |
| --- | --- |
| `SoilReportPresenter` | Rewritten. Builds the whole v4 report and the one summary (`contextSummary` for the timeline, `assessmentSummary` for dialog, history and finalize). Absorbs `SoilReportSections` and `SoilReportSummary`. |
| `SoilReportSections`, `SoilReportSummary` | Deleted. |
| `SoilReportLegacySnapshot` | New. Upgrades version 1–3 snapshots to the version 4 shape in memory. |
| `SoilTreatmentRecommender` | `advisory` (`information_only`/`recommended`) replaced by `alert` (`needs_soil_test`/`needs_expert`/null). |
| `SoilReportBuilder` | Snapshot version 4: treatment `alert`, stored basis `assessment`/`soil_test`/`combined`/`none`, slimmer content and no option images. |
| `SoilReportService` | Engine `"4"`. `locked_count` counts `needs_soil_test` treatments. |
| `SoilFertilizerGuidance` | New `section()` and `fertilizerIds()`; drops the warning and the recorded fertilizer plans. |
| `SoilReportTiming` | Plan column and real field day order for next steps. |
| `SoilReportText` | New `area()` label (AreaHelper). |
| `FarmCropTimelinePresenter` | Summary on both `soil_assessment` and `soil_test`, memoised per cycle. |
| Resources, `SoilAssessmentPresenter` | Use the new summary. |

**Removed response fields:** `sections` (all eight), `summary` (four questions), `plan`, `plan_note`, `findings`, `answers`, `missing_categories`, `missing_notice`, `no_findings`, `not_checked`, `soil_test_cta`, `basis_note`, `disclaimer`, `locked_label`, `summary_label`, `assessed_at_time_label`, `treatments_available`; per treatment `type`, `type_label`, `timing`, `plan_key`, `timing_date_label`, `requires_soil_test`, `requires_expert_review`, `expert_review_label`, `advisory`, `advisory_label`, `conditional`, `conditional_label`, `warning`, `details_title`, `details_unavailable`, `locked`, `locked_notice`, `content`, `missing_images_count`, `fertilizer_title`, `fertilizer_options`, `products_note`, `owner_finding_index`, `helps_problem_ids`, `for_problems_label`; problem images; fertilizer `state`, `warning`, `soil_test_rows`, `general_rows`, `unavailable`, `nutrient_products`, `products`, `product_quantity`, `existing_plans`, `crop_total_note`, `states`; summary `revision`, dates, `findings_count`, `treatments_count`, `locked_count`, `locked_label`, `summary_label`, `top_findings`, `more_count`, `changes`; counts keys `findings`, `locked`.

**Removed lang key groups:** `priorities`, `groups`, `plan_note`, `dates`, `summary`, `missing_notice`, `and`, `no_findings`, `advisory`, `warning`, `details_title`, `fertilizer_title`, `locked_label`, `expert_review`, `products_note`, `for_problems`, `not_checked`, `soil_test_cta`, `disclaimer`, `sections`, `header`, `age.months`, `basis`, `treatments.conditional`, `fertilizer.warning_title`, `fertilizer.warning`, `fertilizer.warning_partial`, `fertilizer.basis`, `fertilizer.none_needed`, `fertilizer.no_crop_total`, `fertilizer.product_*`, `fertilizer.products_note`, `fertilizer.composition_item`, `fertilizer.content_units`, `fertilizer.supplies`, `fertilizer.existing`, `next_actions` (121 keys).

**New lang keys** (en / hi):

| Key | English | Hindi |
| --- | --- | --- |
| `counts_labels.problems` / `.treatments` / `.fertilizers` | Problems found / Treatments / Fertilizers | समस्याएँ मिलीं / उपचार / खाद |
| `listen.problems` | {0} No problems found\|{1} 1 problem found: :names\|[2,*] :count problems found: :names | {0} कोई समस्या नहीं मिली\|{1} 1 समस्या मिली: :names\|[2,*] :count समस्याएँ मिलीं: :names |
| `listen.treatments` | {0} No treatments\|{1} 1 treatment\|[2,*] :count treatments | {0} कोई उपचार नहीं\|[1,*] :count उपचार |
| `listen.fertilizers` | {0} No fertilizers\|{1} 1 fertilizer\|[2,*] :count fertilizers | {0} कोई खाद नहीं\|[1,*] :count खाद |
| `full_stop` | . | । |
| `basis_line.assessment` | Made from your soil assessment | आपके मिट्टी आकलन से बनी |
| `basis_line.soil_test` | Made from your soil test report | आपकी मिट्टी जांच रिपोर्ट से बनी |
| `basis_line.combined` | Made from your soil assessment and soil test | आपके आकलन और मिट्टी जांच से बनी |
| `basis_line.none` | Not enough information yet | अभी पूरी जानकारी नहीं |
| `basis_line.with_test_date` | :basis · test: :date | :basis · जांच: :date |
| `update_notice` | Update the report to see the full report. | पूरी रिपोर्ट देखने के लिए रिपोर्ट अपडेट करें। |
| `soil.ask_expert` | Ask expert | विशेषज्ञ से पूछें |
| `soil.tip` | A soil test is not required. If you get one, upload it and the report will show your exact nutrient levels. | मिट्टी जांच ज़रूरी नहीं है। अगर करवाएँ तो रिपोर्ट डालें — तब रिपोर्ट आपकी मिट्टी के सही पोषक तत्व बताएगी। |
| `soil.old_test` | Your soil test of :date is :age old. A new test gives better advice. | आपकी :date की मिट्टी जांच :age पुरानी है। नई जांच से बेहतर सलाह मिलेगी। |
| `why_lab` | :parameter: :level | :parameter: :level |
| `alerts.needs_soil_test` | Get a soil test or ask an expert before doing this. | यह करने से पहले मिट्टी जांच कराएँ या विशेषज्ञ से पूछें। |
| `alerts.needs_expert` | Ask an expert before doing this. | यह करने से पहले विशेषज्ञ से पूछें। |
| `fertilizer.expert_alert.title` | Ask an expert before using fertilizer | खाद डालने से पहले विशेषज्ञ से पूछें |
| `fertilizer.expert_alert.text` | Before buying or using any fertilizer, ask your agriculture expert or KVK about the right amount for your field. | कोई भी खाद खरीदने या डालने से पहले, अपने खेत के लिए सही मात्रा कृषि विशेषज्ञ या KVK से पूछें। |
| `fertilizer.basis_notes.general` | This advice is general for your crop — it is not from a soil test of your field. | यह सलाह आपकी फसल के लिए सामान्य है — आपके खेत की मिट्टी जांच पर आधारित नहीं। |
| `fertilizer.basis_notes.soil_test` | This advice is based on your soil test report. | यह सलाह आपकी मिट्टी जांच रिपोर्ट पर आधारित है। |
| `fertilizer.basis_notes.mixed` | This advice is based on your soil test, except :nutrients: for these it is general advice for your crop. | यह सलाह आपकी मिट्टी जांच पर आधारित है, सिवाय :nutrients के — इनके लिए फसल की सामान्य सलाह है। |
| `fertilizer.your_soil` | Your soil: :level | आपकी मिट्टी: :level |
| `fertilizer.general_advice` | General advice | सामान्य सलाह |
| `fertilizer.ask_expert` | Ask expert | विशेषज्ञ से पूछें |
| `fertilizer.not_needed` | Not needed | ज़रूरत नहीं |
| `fertilizer.for` | For :name | :name के लिए |
| `fertilizer.also_gives` | Also gives :nutrients | साथ में :nutrients भी देता है |
| `fertilizer.amount_label` | Amount: ask expert | मात्रा: विशेषज्ञ से |
| `fertilizer.precautions.urea_lime` | Do not apply urea together with lime; keep a gap. | यूरिया और चूना एक साथ न डालें; बीच में अंतर रखें। |
| `fertilizer.precautions.seed_contact` | Do not let fertilizer touch the seed directly. | खाद को बीज से सीधे न छूने दें। |
| `fertilizer.precautions.urea_moisture` | Apply urea when there is moisture in the soil. | यूरिया तब डालें जब मिट्टी में नमी हो। |

**Changed texts:** `evidence.reported` You told us / आपने बताया; `evidence.suspected` Possible / हो सकता है; `evidence.lab_supported` Confirmed by soil test / जांच से पक्का; `fertilizer.crop_total` :total :unit for your :area / आपके :area के लिए :total :unit; `fertilizer.timing.requires_confirmation` Confirm the timing with your expert. / समय अपने विशेषज्ञ से पक्का करें।

**Open questions**

1. **Product option limit.** Resolved: every product is returned, highest content first, with `visible_count` 3 and a `more_label`.
2. **Fertilizer timing coverage.** Timing comes only from crop timeline activities with a fertilizer smart action. Most crop templates may have none, so most reports will show "Confirm the timing with your expert."
3. **Precaution texts.** Resolved: precautions follow the products shown, with urea and lime identified by slug (the texts still need agronomist review).
4. **Next-step order inside a column.** Resolved: before-sowing steps put the most days first, after-sowing steps the fewest, so next steps follow the field.
5. **No-evidence fertilizer count.** A crop with no evidence but an approved recommendation shows General products, so its summary has `status: "none"` with a non-zero `fertilizers` count.
6. **`not_confirmed`.** The evaluator never removes a finding, so problems the soil test disagrees with appear both in `problems` (and the count) and in `not_confirmed`.
