Removed on 15 Dec 2026; kept as reference for the rebuild.

# Bhoomitraa Soil Test Report — Backend Flow

The **Soil Test** smart action captures a farmer's laboratory report. The farmer can type readings, upload report files for local OCR, or attach files and enter readings in one request. Manual readings are confirmed when saved. OCR candidates become measurements after the farmer reviews and confirms them.

The **Soil Health Report** is a separate analysis based on a saved Soil Assessment, applicable confirmed lab readings, or both. A saved Soil Health Report is a snapshot. **Update report** can create a new version when the evidence or generated content changes.

```text
Crop Timeline activity → Open Soil Test
    ├─ Manual entry → Save report and confirmed readings
    └─ Upload report → Save private files → Queue local OCR
         ├─ Review required → Farmer confirms → Save confirmed readings
         └─ Failed → Retry if available, or enter readings manually

Applicable, confirmed readings → Soil Health Report → Findings and guidance
```

## 1. Entry point, authentication, and IDs

An admin enables `soil_test` on the crop activity template. It appears as a required smart action on timeline activities generated from that template.

All Soil Test endpoints share this base URL.

```text
/api/account/crop-activities/{activity}/smart-actions/soil-test
```

| Placeholder | ID to send |
| --- | --- |
| `{activity}` | Crop Timeline activity ID |
| `{soilTest}` | Lab report ID returned by the Soil Test API |
| `{file}` | File UUID from the report's `files` array |
| `{cropCycleId}` | Farmer's crop cycle ID for a crop Soil Health Report |
| `{farmId}` | Farmer's farm ID for a farm Soil Health Report |
| `{assessment}` | Saved Soil Assessment ID for an assessment-specific report |

Send `Authorization: Bearer <farmer_access_token>` and `Accept: application/json`. Use `X-Locale: en` or `X-Locale: hi` to select the response language explicitly. The account routes use `auth:user`, `abilities:frontend`, and `user.active`. Laravel checks activity ownership and whether the activity template offers `soil_test`. Report lookups are scoped to the activity's farm. Reads remain available for eligible activities on inactive crops. Soil Test writes require an active crop.

## 2. Complete Soil Test API reference

The paths below are relative to the Soil Test base URL.

| Method | Path | Success | Purpose |
| --- | --- | --- | --- |
| `GET` | Base URL | `200` | Open the dialog with the displayed report, permissions, parameter definitions, and upload limits. |
| `POST` | `/reports` | `201` | Create a report with files, manual results, or both. |
| `GET` | `/history?filter=all&page=1` | `200` | List the farm's reports, 10 per page. Filters are `all`, `farm`, and `crop`. |
| `GET` | `/reports/{soilTest}` | `200` | Read the full report, including measurements, files, and its `updated_at` revision. |
| `PATCH` | `/reports/{soilTest}/results` | `200` | Add, correct, or remove individual measurements. |
| `POST` | `/reports/{soilTest}/files` | `200` | Append files to an existing report. |
| `GET` | `/reports/{soilTest}/files/{file}` | `200` | Stream a private report file to the authenticated owner. |
| `GET` | `/reports/{soilTest}/extraction` | `200` | Read OCR status, candidates, warnings, and available actions. |
| `POST` | `/reports/{soilTest}/extraction` | `202` | Start an eligible extraction or retry a failed attempt when allowed. |
| `POST` | `/reports/{soilTest}/extraction/confirm` | `200` | Save the farmer's reviewed OCR results. |

[API routes](../../routes/api.php#L328) · [Soil Test controller](../../app/Http/Controllers/Account/SoilTestSmartActionController.php)

## 3. Open the dialog and select the displayed report

The initial `GET` returns `activity`, `context`, `permissions`, `has_reports`, `history_available`, `displayed_report`, `banner`, `parameters`, and `upload_limits`. Build the measurement form using `parameters`, including the allowed units, reporting bases, and method options. `method_options` lists the methods of every standard of the parameter, verified or not, active or not, each once; the farmer may also choose "Not written" or type the method as the report writes it. `displayed_report` can be `null` while the farm still has reports in history.

Laravel chooses the displayed report in this order.

1. The current crop's newest report.
2. The newest applicable whole-farm report.
3. The newest applicable report from another crop whose recorded area matches.

Dated reports sort by `test_date`, newest first. Undated reports follow, ordered by save time. A shared report retains its original ID and crop. Opening the action or displaying a report leaves its timeline usage unchanged.

## 4. Create a report

Send `POST /reports` with a UUID in the `Idempotency-Key` header. Generate a fresh UUID for a new submission and reuse it when retrying that same submission. Laravel retains the key for 24 hours. Reusing a key with different content returns `409`.

### Manual entry

Send `Content-Type: application/json`. The example assumes the lab explicitly printed the unit, basis, and method shown.

```json
{
  "test_date": "2026-12-10",
  "sample_collected_at": "2026-12-08",
  "laboratory_name": "Example Soil Testing Lab",
  "report_number": "LAB-2026-001",
  "notes": "Measurements copied from the lab report.",
  "results": {
    "soil_ph": {
      "reported_value": "7.4",
      "unit_code": "unitless"
    },
    "nitrogen": {
      "reported_value": "210",
      "unit_code": "kg_ha",
      "reporting_basis": "available_n",
      "test_method": "alkaline_permanganate"
    }
  }
}
```

### File upload or combined submission

Send `multipart/form-data` with a `files[]` field for each uploaded page or file. To include manual results, use nested form fields such as `results[soil_ph][reported_value]` and `results[soil_ph][unit_code]`.

- Accepted files are JPG, PNG, WebP, and PDF. Laravel validates the file MIME type and extension. The storage limit is 10 files per report and 10 MB per file.
- A new report needs at least one file or one result. Dates, lab name, report number, and notes are optional. Dates use `YYYY-MM-DD` and must be on or before today. If both dates are supplied, the collection date must be on or before the test date.
- `results` is keyed by parameter code. `reported_value` is a string and can contain values such as `"7.4"`, `"< 0.1"`, `"Trace"`, or `"Not detected"`. Numeric readings allow up to six decimal places. Use the unit and basis printed by the lab when available. Laravel supplies `unitless` for pH.
- The primary parameters are `soil_ph`, `electrical_conductivity`, `organic_carbon`, `nitrogen`, `phosphorus`, and `potassium`. The additional parameters are `sulphur`, `zinc`, `iron`, `copper`, `manganese`, and `boron`.

### What Laravel saves

| Storage | Contents |
| --- | --- |
| `soil_tests` | One row per report, including farm and crop cycle IDs, sample details, crop area snapshot, private file references, and extraction state. |
| `soil_test_results` | One row per report and parameter, with the reported text, numeric value and qualifier, unit, reporting basis, test method, provenance, and confirmation timestamp. |
| `farm_crop_activity_smart_actions` | Usage of the required Soil Test action on the timeline activity. |
| Private file storage | Report files under `soil-tests/{farmId}/`, served through the authenticated file endpoint. |

For example, `"< 0.1"` keeps its reported text and stores `0.1` with qualifier `lt`. A qualitative value such as `"Trace"` has a null numeric value. An omitted parameter stays untested.

The transaction saves the report, confirms the submitted manual readings, and records Soil Test usage. A pending activity that tracks status can move to `in_progress`. If the write fails, Laravel cleans up files stored by that request. On success, `data.report` contains the saved report and `data.soil_test` contains the refreshed dialog. The response also contains `data.activity`, `data.stats`, `data.current_stage_id`, and `data.section` for the timeline.

[Create request](../../app/Http/Requests/Account/StoreSoilTestRequest.php) · [Parameter configuration](../../config/soil_test.php) · [Persistence service](../../app/Services/SoilTest/SoilTestService.php#L157)

## 5. OCR, farmer review, and confirmation

### Queue and read the report

Laravel starts extraction after the upload commits when the files and report are eligible. OCR has a smaller limit than storage. Extraction supports up to five images or one PDF of up to five pages. A newly created report with already-confirmed manual readings normally skips automatic OCR.

The job receives the report ID and attempt ID. It reads images with local Tesseract and digital PDFs with a PDF text parser. Scanned PDF pages require Imagick/Ghostscript. It stores recognized text, candidate values, source evidence, suggested metadata, and warnings as extraction metadata. The farmer's confirmation writes the actual measurements.

| Extraction state | Client behavior |
| --- | --- |
| `not_requested` | Read `reason` and `can_start`. Offer manual entry or start extraction when allowed. |
| `pending` | Poll the status endpoint while the job waits in the queue. |
| `processing` | Continue polling while the worker reads the report. |
| `review_required` | Show the candidates, evidence, and warnings. Let the farmer correct the readings and submit the values they confirm. |
| `completed` | Show the confirmed measurements from the saved report. |
| `failed` | Show the error and offer manual entry. Offer retry when `can_retry` is true. |

`GET /reports/{soilTest}/extraction` is read-only and limited to 60 requests per minute. Start/retry and confirmation each have a route throttle of 10 requests per minute. The default configuration allows two manual retries. A queue dispatch failure leaves the uploaded report available. A worker discards stale OCR output when the pinned file references or saved measurements change during processing.

### Confirm the reviewed readings

Send `POST /reports/{soilTest}/extraction/confirm`. Copy `attempt_id` and `report_revision` from the latest extraction response. Replace the placeholders in this example.

```json
{
  "attempt_id": "<attempt_id from the extraction response>",
  "report_revision": "<report_revision from the extraction response>",
  "confirmed": true,
  "metadata": {
    "laboratory_name": "Example Soil Testing Lab",
    "report_number": "LAB-2026-001"
  },
  "results": {
    "soil_ph": {
      "reported_value": "7.4",
      "unit_code": "unitless"
    }
  }
}
```

Send at least one reviewed result. Optional `metadata` can also include `test_date` and `sample_collected_at`. Include `confirm_shared_correction: true` when confirming changes to a shared report.

Laravel checks that the attempt is ready for review and that the attempt ID and report revision still match. It writes the submitted readings and their confirmation timestamps in one transaction. Provenance is `tesseract_extracted` for an unchanged candidate, `tesseract_corrected` for an edited candidate, and `manual` for a reading without an OCR candidate. Extraction becomes `completed`, and the database report verification status becomes `verified`. The response returns `data.extraction`, `data.report`, and `data.activity_id`.

[Extraction job](../../app/Jobs/ExtractSoilTestReportJob.php) · [Extraction service](../../app/Services/SoilTest/Extraction/SoilTestExtractionService.php)

## 6. Correct measurements, add pages, and open files

For `PATCH /reports/{soilTest}/results`, fetch the report detail first. Send its exact `updated_at` as `expected_updated_at`.

```json
{
  "expected_updated_at": "<updated_at from the report detail>",
  "confirm_shared_correction": false,
  "results": {
    "soil_ph": {
      "reported_value": "7.2",
      "unit_code": "unitless"
    },
    "boron": {
      "remove": true
    }
  }
}
```

Only listed parameters are changed. For each measurement being edited, resend the unit, reporting basis, and method when known because omitted optional fields for that measurement are saved as null. After the edit, the report must still contain at least one file or result. A stale revision returns `409`. Fetch the latest report before retrying the correction. Use `confirm_shared_correction: true` when editing a shared report.

Use `POST /reports/{soilTest}/files` with multipart `files[]` and a new `Idempotency-Key` to append pages. Set `confirm_shared_correction` to `1` in multipart form data when modifying a shared report. A changed file set can invalidate an older extraction attempt and start a new one while keeping saved measurements. Use the authenticated stream endpoint with the file UUID to open a file. Storage keys stay private. Individual measurements can be removed through the PATCH route. Report and file deletion are unavailable.

[Result and file operations](../../app/Services/SoilTest/SoilTestService.php#L191)

## 7. How the Soil Health Report uses the lab results

| Method | Endpoint | Behavior |
| --- | --- | --- |
| `GET` | `/api/account/farm-crops/{cropCycleId}/soil-health-report` | Read the crop's report. |
| `POST` | `/api/account/farm-crops/{cropCycleId}/soil-health-report` | Update the crop's report. Send an empty body. |
| `GET` | `/api/account/farms/{farmId}/soil-health-report` | Read the whole-farm report. |
| `POST` | `/api/account/farms/{farmId}/soil-health-report` | Update the whole-farm report. Send an empty body. |

When building a Soil Health Report, Laravel selects the newest lab report applicable to the area. This can differ from the report displayed in the Soil Test dialog. Crop Timeline uploads store a crop area snapshot and set the sample area to `unknown`. Such a report can supply evidence for its original crop while the recorded area still matches. For other crops and the whole farm, Laravel checks the recorded sample boundaries.

Laravel evaluates each confirmed reading against an approved standard. The reading must match the standard's unit, reporting basis, and test method or approved alias; the standard for the farm's state is used before the All India one. Measurements that cannot be compared remain visible with their reason. Classifiable lab evidence can contribute to soil condition, problem findings, and fertilizer guidance.

| `basis` | Evidence used |
| --- | --- |
| `assessment` | Saved assessment evidence |
| `soil_test` | At least one classifiable lab measurement |
| `combined` | Both assessment and classifiable lab evidence |
| `none` | Limited evidence |

`GET` returns the current saved snapshot when one exists for the context's own applicable assessment. Otherwise, it builds a live report without storing it. The response exposes `version_label: "saved"` or `"live"`. A saved report can signal changes through `newer_evidence_available`. `POST` returns `201` when it creates a saved version, or `200` when the version is unchanged or the result remains live. Older saved versions are retained in `farmer_soil_reports`. Report writes share a rate limit of six requests per minute per farmer.

[Soil Health Report controller](../../app/Http/Controllers/Account/SoilHealthReportController.php) · [Evidence selection and versioning](../../app/Services/SoilReport/SoilReportService.php) · [Soil test standards](../soil-test-standards/SOIL_TEST_STANDARDS.md)

### Assessment-specific Soil Report

Finalizing a Soil Assessment saves the answers first, then attempts to generate its report. If generation fails, the assessment remains saved and report generation can be retried. The routes below are available under both `/api/account/crop-activities/{activity}/smart-actions/soil-assessment` and `/api/account/farms/{farmId}/soil-assessment`.

| Method | Path relative to the assessment base | Purpose |
| --- | --- | --- |
| `GET` | `/history/{assessment}/report` | Read the saved assessment's current report. Returns `404` while it has none. |
| `POST` | `/history/{assessment}/report` | Create a missing report or return the existing one. |
| `POST` | `/history/{assessment}/report/regenerate` | Rebuild from the saved answers and current evidence. Store a new revision if the content changes. |

[Assessment report implementation](SOIL_REPORT_IMPLEMENTATION.md)

## 8. Responses, errors, and operations

JSON responses use `status`, `data`, `pagination`, and `message`. History supplies pagination metadata. Single-record responses use `pagination: null`. Validation failures also include an `errors` object with field paths such as `results.nitrogen.reported_value`. The file view streams the file directly.

| Status | Common case |
| --- | --- |
| `401` | Missing or invalid farmer token. |
| `403` | Inactive account or insufficient token ability. |
| `404` | Missing activity, report, or file, including resources outside the farmer's scope. |
| `409` | Read-only crop, stale revision or attempt, wrong extraction state, or conflicting idempotency key. Soil Test conflict responses include a reason under `errors.reload`. |
| `422` | Invalid values or files, missing shared-report confirmation, action unavailable on the template, or extraction ineligible. |
| `429` | Request rate limit reached. |

Run a Laravel queue worker for the deployed queue connection and run Laravel's scheduler every minute. The scheduler runs `soil-test:recover-extractions`, which can re-dispatch a stale pending attempt once and mark expired processing attempts failed. Configure `SOIL_TEST_EXTRACTION_ENABLED`, `SOIL_TEST_OCR_TIMEOUT`, `TESSERACT_BINARY`, `TESSERACT_LANGUAGE`, and `TESSERACT_TIMEOUT`. On Windows, set `TESSERACT_BINARY` to the installed executable's absolute path. The default job timeout is 80 seconds and the database queue's default `retry_after` is 90 seconds.

[Extraction configuration](../../config/soil_test_extraction.php) · [Tesseract configuration](../../config/laravel-ocr.php) · [Recovery schedule](../../routes/console.php)

## Verification

The five feature test files covering Soil Test, extraction, Soil Health Report, and report versioning passed with **90 tests and 2,891 assertions**. Those checks exercise Laravel's workflow with fixtures and OCR reader test doubles. The deployed Tesseract binary and scanned-PDF conversion runtime require their own environment verification.
