Removed on 15 Dec 2026; kept as reference for the rebuild.

# Soil Report API — Read flow and versioning

This document describes how Laravel reads an assessment's saved Soil Report and how the crop and farm Soil Health Report endpoints select a saved report or build one live. The original lab document and captured readings belong to the separate [Soil Test smart action](SOIL_TEST_BACKEND_FLOW.md).

## 1. Routes and access

All routes below use the `/api/account` prefix. Send a farmer bearer token with the `frontend` ability and `Accept: application/json`. The account route group applies `auth:user`, `abilities:frontend`, and `user.active`. A valid token still needs access to the requested activity, crop or farm.

### Read a specific assessment's report

The same controller serves both route bases.

| Base path after `/api/account` | ID used by the base path |
| --- | --- |
| `/crop-activities/{activity}/smart-actions/soil-assessment` | Timeline activity ID |
| `/farms/{farm}/soil-assessment` | Farm ID |

| Method | Path relative to either base | Result |
| --- | --- | --- |
| `GET` | `/history/{assessment}/report` | `200` with that assessment's current saved report. `404` if the assessment cannot be found or has no report. |
| `POST` | `/history/{assessment}/report` | Create a missing report and return `201`, or return the existing report with `200`. |
| `POST` | `/history/{assessment}/report/regenerate` | Rebuild the report. Return `201` for a new saved revision or `200` when the current report stays the same. |

For example, `GET /api/account/crop-activities/58/smart-actions/soil-assessment/history/51/report` opens the current report for assessment `51` through timeline activity `58`. Numeric route constraints apply to the IDs.

### Read the crop or farm Soil Health Report

| Path after `/api/account` | `GET` | `POST` |
| --- | --- | --- |
| `/farm-crops/{id}/soil-health-report` | Read the crop's saved or live report. Here `{id}` is the crop cycle ID. | Update the crop's report. |
| `/farms/{farm}/soil-health-report` | Read the farm's saved or live report. | Update the farm's report. |

The crop route checks ownership and excludes draft crop cycles. The farm route checks farm ownership. These routes do not depend on a timeline activity or its template. Update requests take no required body fields. All report create and update routes share the `soil-report` limit of six requests per minute per farmer.

[Account routes](../../routes/api.php#L235) · [Report routes](../../routes/api.php#L302) · [Rate limiter](../../app/Providers/AppServiceProvider.php#L97)

## 2. Read a specific assessment's saved report

```text
Resolve the activity or farm → Find the completed assessment on that farm
  → Load its current saved report → Present the snapshot with read-time details
```

1. **Resolve access.** For an activity, Laravel follows the activity to its crop cycle and farm and checks the farm's owner. The activity's template must offer `soil_assessment` or the request returns `422` under `errors.action`. For the farm route Laravel resolves the owner's farm directly. The context resolver loads the relevant boundary as GeoJSON, derives the area scope, and prepares an area snapshot. A crop drawn from a mapped farm's own boundary has scope `farm`. Other crop areas have scope `crop_area`.
2. **Find the assessment.** Laravel queries `farmer_soil_assessments` for the requested ID, `setup_status = 'completed'`, the farmer, and the farm. The lookup has no crop-cycle filter. Farm history can open a completed assessment from an earlier crop or a whole-farm assessment on the same farm. The shared query eager-loads answer rows, translated answer options, and the historical crop.
3. **Load the current version.** The assessment's `report` relation reads `farmer_soil_reports` with `current_slot = 1`. If the assessment exists but no current report exists, `GET` returns the specific report-missing `404` shown below. A failed generation after finalize or a historical assessment saved before reports existed can lead to this state.
4. **Present the report.** The controller attaches the loaded assessment and resolves `SoilReportResource`. The presenter derives the report's own context from the assessment's original crop cycle, or from the farm if the crop reference is absent or the crop no longer exists. An activity used to open history can belong to a different crop from the one used for report headings, treatment dates, and evidence checks.

The history routes allow reading, creating, and regenerating reports for completed or cancelled crops and inactive farms, subject to account and ownership checks. Assessment draft and finalize operations apply their own area and writeability checks.

[Context resolver](../../app/Services/SoilAssessment/SoilAssessmentContextResolver.php) · [Assessment lookup](../../app/Services/SoilAssessment/SoilAssessmentService.php#L57) · [Report relation](../../app/Models/FarmerSoilAssessment.php#L66) · [History controller](../../app/Http/Controllers/Account/SoilAssessmentSmartActionController.php#L173)

### Read-time comparison and evidence checks

| Response fields | How Laravel calculates them |
| --- | --- |
| `is_latest`, `latest_report`, `older_notice` | Find newer completed assessments for the same farmer, farm, and area scope. Sort by `assessed_at` and ID, then use the newest that passes the area comparison. Its `report_id` can be null when that assessment has no report. |
| `comparison` | Find earlier assessments on the same farm and area scope that have a current report. Compare with the latest earlier report whose assessment describes the same area. The response groups problems into `added`, `removed`, and `still`. |
| `newer_evidence_available`, `newer_evidence_notice` | For a saved report, check whether the context resolves to a different applicable assessment or whether the latest applicable lab evidence differs from the snapshot. The comparison uses the lab report ID and confirmed readings as entered, including their units, bases, and methods. A lab report with no confirmed readings contributes no evidence to this check. Live reports return `false`. |

The assessment time and ID break ties for both older and newer comparisons. This comparison uses different assessments, each with its current report. Report revisions for a single assessment are retained independently.

Comparability requires the same farm and area scope. Whole-farm assessments compare by matching boundary hashes, or when both areas are unmapped. Mapped crop areas compare by boundary hash. Unmapped crop areas require the same crop cycle, cultivated area, and unit, with both boundaries still absent. These rules govern report-to-report comparisons. For **evidence selection**, a whole-farm assessment may also apply to a crop when the farm boundary still matches.

[Comparison and evidence service](../../app/Services/SoilReport/SoilReportService.php) · [Area matching](../../app/Services/SoilAssessment/SoilAssessmentContext.php#L65)

## 3. Read the crop or farm Soil Health Report

1. Resolve the requested crop or farm context. For a crop, prefer that crop's newest applicable completed assessment. If none applies, use the newest applicable assessment for the farm and area. For a whole-farm request, use the newest applicable whole-farm assessment.
2. If the applicable assessment belongs to this context and has a current saved report, return that report with `version_label: "saved"`.
3. Otherwise, build the report from the evidence available for this context and return `version_label: "live"`. Live reports have null `id` and `revision`. This path covers a missing saved report, evidence from a shared assessment, lab evidence alone, and limited evidence.
4. `POST` updates a report when the context has its own applicable assessment. It returns `201` if it saves a version and `200` if the existing version stays current. Without an applicable assessment belonging to that context, it returns `200` with a live report and the live-report message.

| `data.basis` | Evidence used |
| --- | --- |
| `assessment` | Applicable assessment evidence |
| `soil_test` | At least one lab reading that could be classified |
| `combined` | Applicable assessment evidence and at least one classifiable lab reading |
| `none` | Limited evidence |

For example, a crop with a confirmed and classifiable lab reading but no assessment can get a live report from `/soil-health-report`. The assessment-history API still requires a specific saved assessment and report.

[Soil Health Report controller](../../app/Http/Controllers/Account/SoilHealthReportController.php) · [Saved and live selection](../../app/Services/SoilReport/SoilReportService.php#L60) · [Assessment evidence selection](../../app/Services/SoilAssessment/SoilAssessmentService.php#L49)

## 4. How evidence becomes a snapshot

When the backend builds a live report, generates a missing saved report, or regenerates a version, it follows this flow.

1. **Select the lab report.** Choose the newest applicable test for the area. Dated tests sort first by test date, then by save time and ID. Crop Timeline uploads record `area_scope: unknown` and the crop's area snapshot. An unknown-area test may supply evidence for its original crop while the recorded area still matches. Other crops and the whole farm require applicable sample boundaries.
2. **Classify confirmed readings.** Check each parameter against its approved standard, including the unit, reporting basis, and test method or approved method alias. A state standard is used for a farm in that state, else the All India standard. Each rated reading keeps its matched `range`. Preserve the reported value and display any reason a reading could not be classified. Unconfirmed readings remain pending. Missing measurements remain untested.
3. **Evaluate problems and treatments.** Evaluate the assessment answers and classified lab evidence against soil problem rules. Preserve the finding's evidence, including supporting or contradicting lab readings when present. A contradictory lab reading can move a finding to `requires_confirmation`; no finding is removed. Nothing is locked: each treatment gets an `alert` instead — `needs_soil_test` while a treatment that requires a soil test has no lab-supported finding, else `needs_expert` when it requires an expert review, else none.
4. **Build fertilizer guidance.** Where applicable, select the single most specific approved recommendation for the crop. Choose an eligible status-specific row per nutrient, use an available General row as a fallback, or mark the nutrient unavailable. The report shows approved nutrient rates and crop totals for the cultivated crop area. A missing rate is "Ask expert" and an explicit zero is "Not needed". Product options are alternatives ("use any one") with `amount: null` ("Amount: ask expert"). Timing comes from the crop's own fertilizer timeline. Recorded fertilizer plans are not shown and never subtracted.
5. **Build the snapshot.** Newly generated reports use engine `"4"` and snapshot version `4`. The snapshot contains `version`, `context`, `assessment`, `lab`, `findings`, `treatments`, `missing_categories`, `treatments_available`, and `fertilizer`. The lab block records the standard definitions used so a saved snapshot keeps its meaning after an admin edits a standard. Versions 1–3 remain readable: `SoilReportLegacySnapshot` upgrades them in memory to the version 4 shape, and the response carries `update_notice` so the farmer can choose **Update report**, which saves an engine 4 revision and keeps the old row.

After assessment finalize commits, Laravel attempts to create the first saved report. If generation fails, the saved assessment is kept and the client can use **Create report**. **Update report** rebuilds from the same saved answers and applicable evidence. When the content hash changes, Laravel marks the previous row superseded and saves a new current revision in one transaction. The unique key on `(farmer_soil_assessment_id, current_slot)` allows one current report and multiple superseded reports with a null slot. An identical rebuild keeps the existing revision.

[Snapshot builder](../../app/Services/SoilReport/SoilReportBuilder.php) · [Soil test standards](../soil-test-standards/SOIL_TEST_STANDARDS.md) · [Fertilizer guidance](../../app/Services/SoilReport/SoilFertilizerGuidance.php) · [Versioning migration](../../database/migrations/2026_12_07_043613_add_versions_to_farmer_soil_reports_table.php)

## 5. Response contract and rendering

Success returns `status`, `data`, `pagination` and `message`. Single-report reads use `pagination: null`. This example shows selected fields from a saved report; complete responses for the four modes are in [v7/examples](v7/examples).

```json
{
  "status": true,
  "data": {
    "id": 12,
    "assessment_id": 51,
    "version_label": "saved",
    "engine_version": "4",
    "snapshot_version": 4,
    "revision": 2,
    "basis": "combined",
    "is_latest": true,
    "latest_report": null,
    "newer_evidence_available": false,
    "newer_evidence_notice": null,
    "can_regenerate": true,
    "update_notice": null,
    "basis_line": { "en": "Made from your soil assessment and soil test · test: 20 Nov 2026", "hi": "आपके आकलन और मिट्टी जांच से बनी · जांच: 20 नव. 2026" },
    "counts": { "problems": 3, "treatments": 3, "fertilizers": 3 },
    "actions": { "soil_test": "view", "assessment": "new", "update": "update" }
  },
  "pagination": null,
  "message": "Soil report retrieved successfully."
}
```

The full response follows prototype v7 top to bottom:

| Field | Contents |
| --- | --- |
| `basis_line`, `counts`, `context` | Header: what the report is made from, the three counts, crop, farm and crop area |
| `soil` | Lab tiles with a light and level ("Ask expert" when a value cannot be rated), the six answers, the soil-test tip, the old-test note |
| `problems`, `not_confirmed` | Problems with colour, evidence, `why` chips, the soil test's message, nested treatments (`reference: true` after their first problem) and details |
| `treatments` | Full cards keyed by treatment ID: timing, short description, alert, fertilizers ("use any one"), how to |
| `fertilizer` | Expert alert, basis note, nutrients, crop products (all, highest content first, with `visible_count` and `more_label`), treatment products, timing and its note, precautions for the products shown |
| `next_steps`, `actions` | Every treatment in time order with `ask_expert`, and the soil test, assessment and update actions |
| `listen_text` | Basis line, the three counts with the problem names, the first `visible_count` crop products per nutrient with the more-options line, and the fertilizer expert alert |
| `technical` | Measurements, standards, matched rules, the recommendation rows and reasons, versions |

The three counts are the same in the report, its listen text, the timeline `soil_report_summary` (on both `soil_assessment` and `soil_test`), the dialog's `latest_report`, history rows and the finalize summary: shown problems, unique treatments, and unique fertilizer IDs across crop and treatment products.

Saved snapshot content changes only when a new version is written. Presentation adds current context, image URLs, the comparison, newer-evidence notices and the version 1–3 update notice when read. The top-level `treatments` field is an object keyed by treatment ID, including `{}` when empty; its order is given by `problems[].treatments` and `next_steps`.

Every translated report text carries both `en` and `hi` in `data`. Identifiers, values, raw names, and nullable fields keep their own types. Laravel resolves the request language using `X-Locale` or `Accept-Language`, with English as the default. Translated controller messages use that locale. Generic framework error messages follow the application's exception renderer.

[Report presenter](../../app/Services/SoilReport/SoilReportPresenter.php) · [Legacy snapshots](../../app/Services/SoilReport/SoilReportLegacySnapshot.php) · [Fertilizer guidance](../../app/Services/SoilReport/SoilFertilizerGuidance.php) · [Treatment timing](../../app/Services/SoilReport/SoilReportTiming.php)

## 6. Database reads and errors

| Read group | Data used |
| --- | --- |
| Identity | `personal_access_tokens` and `users` |
| Access and context | `farm_crop_activities`, `crop_activity_templates`, `farm_crop_cycles`, `farms`, and crop, variety, season, and region records and translations as needed |
| Saved evidence and versions | `farmer_soil_assessments`, `farmer_soil_assessment_results`, answer options and translations, and `farmer_soil_reports` |
| Lab evidence | `soil_tests` and `soil_test_results` for applicable evidence and the saved report's change check |
| New or live report | Soil problem rules, problems, treatments, and fertilizer recommendations and related records as applicable |

The application GET paths do not create or regenerate reports, amend farm data, or record timeline usage. Sanctum can update `personal_access_tokens.last_used_at` during bearer authentication. Query counts vary with the route, data, and relationships loaded. The timeline builds its `soil_report_summary` once per crop cycle, so its query count does not grow with the number of activities that offer Soil Assessment or Soil Test.

When the assessment exists but has no current saved report, the history controller returns this English response with `404`.

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "No soil report has been created for this assessment yet."
}
```

| HTTP | Case |
| --- | --- |
| `401` | Missing or invalid farmer token. |
| `403` | The farmer token lacks the `frontend` ability, or the account is inactive. |
| `404` | Non-numeric or unknown ID, resource outside the farmer's ownership, incomplete assessment, draft crop on the crop Health Report route, or an assessment without a saved report on the history read route. |
| `422` | The activity's template does not offer Soil Assessment. The response includes `errors.action`. |
| `429` | The shared report write limit was reached. |
| `500` | The exception renderer returns a safe server error. Database exceptions use `Unable to complete the database operation. Please try again later.` when applicable. |

[API exception renderer](../../bootstrap/app.php) · [Write-count fixture with Sanctum tracking excluded](../../tests/SoilHealthReportFixtures.php#L143)

## 7. Related references

- [Soil Test backend flow](SOIL_TEST_BACKEND_FLOW.md) covers report files, manual entry, OCR, confirmation, and editing.
- [Soil Report implementation](SOIL_REPORT_IMPLEMENTATION.md) documents the current snapshot, frontend payloads, and support for legacy versions.
- [Smart action requirements](../../SMART_ACTIONS.md) describe the project requirements for Soil Assessment, Soil Test and timeline behavior.
- [Soil Report tests](../../tests/Feature/SoilReportTest.php), [Soil Health Report tests](../../tests/Feature/SoilHealthReportTest.php), and [end-to-end evidence tests](../../tests/Feature/SoilHealthReportFlowTest.php) exercise the route, response, comparison, evidence and versioning behavior.
