# Claude Code Prompt — Soil Test Extraction with Tesseract (Backend)

**Repo:** `bhoomitraa-backend` (Laravel API) · **Date:** 19 December 2026 (v2: simple synchronous flow)
**Follow:** `AGENTS.md`, `AI_GUIDELINES.md` and the repo's existing conventions.
**Run first.** The frontend prompt depends on your final report.

## 1. Goal

Bring back reading values from an uploaded soil test report. It was removed on 15 December 2026. This time it is small and simple:

- **Tesseract only**, offline, through `mayaram/laravel-ocr` (driver `tesseract`). No AI provider, no API key, and nothing leaves the server.
- **One reusable extractor class.** It takes a report file and returns candidate values. It saves nothing, so a controller, a job or any later API can call it.
- **No queue, no polling, no recovery command, no scheduler.** One request reads the report and returns the values.
- The farmer always checks the values in the existing **Add or Update Results** form, then taps **Confirm & Save**. OCR never writes final results.

## 2. The farmer flow (already designed in the frontend)

1. **Upload Soil Test Report** dialog: the farmer picks **one photo or one PDF** and taps **Save Report**. The existing save endpoint saves the report and file, unchanged.
2. If extraction is available for that report, the frontend at once calls the new **read** endpoint and shows the existing full-screen loader.
3. **The read endpoint** runs the extractor, stores the candidates on the report, and returns them in the same request.
4. The **Add or Update Results** dialog opens, prefilled with the candidates (value, unit, method, basis when found). Values not found stay blank.
5. The farmer checks and corrects the values and taps **Confirm & Save**. The existing results save endpoint saves them with the same validation as manual entry, plus provenance (§4.3).
6. **If reading fails**, the same dialog opens empty with a short message. This is plain manual entry, and the report stays saved.
7. **Reopening later:** if the report has unconfirmed candidates, the form opens prefilled again. Nothing is read twice.

## 3. Rules (strict)

- **Clean, readable code.** No extra classes, interfaces, DTOs, managers or helpers beyond §6. Short typed methods, early returns.
- **No new table or column without my approval.** Reuse the extraction columns kept on 15 Dec (`soil_tests.extraction_*`, and on `soil_test_results` the `entry_source`, `source_reference` and `confirmed_at` columns). If something is missing, propose it in Step 0 and wait.
- **The package creates three tables** (`ocr_templates`, `ocr_template_fields`, `ocr_processed_documents`). Do not publish or run its migrations unless Step 0 proves `extract()` needs them. We use no templates and no `save_to_database`.
- **Never run** `migrate`, `migrate:fresh`, `db:wipe`, seeders, `config:cache` or `optimize` on my machine without asking. Tests use the in-memory SQLite guard.
- Ask before adding any package other than `mayaram/laravel-ocr`.
- Do not change the manual Soil Test path's behaviour, Soil Assessment, other Smart Actions or the Soil Test Standards.
- **Do not commit.**

## 4. What to build

### 4.1 The extractor (`app/Services/SoilTest/SoilTestExtractor.php`, proposed)

```php
public function extract(string $path, ?int $stateId = null): array   // OCR the file, then parse()
public function parse(string $text, ?int $stateId = null): array     // pure: text → candidates
```

- `$path` is the absolute path of the report's private file (image or PDF).
- `$stateId` is the crop's state, so units and methods come from the same state-aware options as manual entry (`SoilTestParameters::definitions($stateId)`).
- `extract()` calls `LaravelOcr::extract($path, [...])` with the language from config (`hin+eng`). OCR errors (binary missing, timeout, unreadable file) are caught and returned as a failure code, never a 500.
- It returns a plain array:

```json
{
  "status": "read",
  "error": null,
  "candidates": [
    {"parameter_code": "phosphorus", "reported_value": "35.00", "unit_code": "kg_ha",
     "reporting_basis": null, "test_method": null, "reading_status": "clear",
     "evidence": "उपलब्ध फास्फोरस (P) 35.00 kg/ha", "page": 1}
  ],
  "not_reported": ["boron"],
  "metadata": {"test_date": null, "laboratory_name": null, "report_number": null},
  "warnings": [{"code": "unit_unrecognized", "parameter_code": "zinc"}]
}
```

`status` is `read` or `failed`. On failure, `error` holds one code: `ocr_unavailable`, `unreadable`, `no_values_found`, `timeout` or `unsupported_file`.

### 4.2 Parsing rules (`parse()`)

1. **Parameters:** only the 12 Soil Test parameter codes. Match printed names with aliases in Hindi and English (for example "उपलब्ध फास्फोरस", "Available Phosphorus", "P"). Keep the aliases in `config/soil_test.php` under a new `extraction` key, so a new alias needs no code change.
2. **Value:** as printed. Clean OCR noise only: Devanagari digits `०–९` → `0–9`, `%%` → `%`, extra spaces. Use the **existing value parser**, so the qualifier and number match manual entry.
3. **Ignore:**
   - reference ranges (श्रेणी, Normal, Range);
   - ratings (Low/Medium/High, दर-निर्धारण);
   - the whole recommendation area (संस्तुति, उर्वरक, DAP, Urea, MOP, FYM, Gypsum);
   - numbers inside labels such as `1:2.5`.
4. **Not reported:** "उपलब्ध नहीं है", "NA", "-" or blank → the code goes in `not_reported`. Never a candidate with 0.
5. **Unit:** map printed text to an allowed unit for that parameter from the options (kg/ha, किग्रा/हेक्टेयर → `kg_ha`; dS/m → `ds_m`; ppm; mg/kg; %). If the unit is unknown or not allowed, set `null` and add the warning `unit_unrecognized`. pH is unitless. **Never guess a unit.**
6. **Basis and method:** only when printed and allowed by the options; otherwise null. Never guessed from the unit or the parameter.
7. **Unsure:** in these cases set `reading_status: ambiguous` and add a warning. The value is never averaged or picked:
   - a value outside the parameter's limits;
   - a range such as `10 – 25`;
   - two different values for one code.
8. **Metadata:** test date, lab name and report number, as printed. Hindi month names are allowed; no future dates. **Never extract** the farmer's name, phone, address, Aadhaar, khasra/survey number or GPS.
9. **Empty text** → `unreadable`. Zero candidates → `no_values_found`.

### 4.3 Endpoints

Base `B` = the existing Soil Test smart-action prefix. Use the real routes and names from Step 0.

| Method | Path | What it does |
|---|---|---|
| POST | `B/reports` (existing save) | Unchanged. The report response gains `extraction: {available: bool, status, reason}`. `available` is true when extraction is enabled and the file is eligible. |
| POST | `B/reports/{soilTest}/extraction` (**new: read**) | Runs `SoilTestExtractor::extract()` **in this request** and stores the result in `extraction_result`. Status becomes `review_required` (values found) or `failed`. Returns the candidates or the error. |
| GET | `B/reports/{soilTest}` (existing) | Also returns `extraction` with the candidates while they are not yet confirmed, so a reopened form can prefill. |
| existing results save | (manual Save Results) | Accepts an optional `extraction_attempt_id`. When present and it matches, the server sets `entry_source` on each row (`ocr_extracted` if unchanged, `ocr_corrected` if changed, `manual` if there was no candidate), `source_reference` and `confirmed_at`, and the status becomes `completed`. **The same validation as manual entry.** Without the field, it behaves exactly as today. |

**Read endpoint rules:**
- **Ownership:** through the activity, crop cycle, farm and user. Cross-owner → 404. A read-only crop → 409.
- **Already read:** if the report already has candidates for the same file (`review_required` or `completed`), return the stored result and do not run OCR again.
- **Double tap:** use `Cache::lock` per report. If it is busy → 409.
- **Disabled, ineligible or out of retries** → 422 with a reason. Retries are capped in config, for a failed report only.
- **Time:** the request time limit comes from config (default 90 s). The Tesseract timeout (default 60 s) is shorter than it.
- **Usage and timeline:** follow the existing rules. Only a successful results save records usage; the read never does.

**Later changes (existing endpoints):** adding a file clears unconfirmed candidates (`not_requested` + warning `files_changed`). `PATCH /results` on a confirmed report clears the farmer confirmation, as before.

### 4.4 Config (`config/soil_test.php`, new `extraction` key)

- `enabled`: from `SOIL_TEST_OCR_ENABLED`, default false. Turn it on once Tesseract with the Hindi data is installed.
- `language`: from `TESSERACT_LANGUAGE`, default `hin+eng`.
- Limits: one photo or one PDF of at most 2 pages; at most 10 MB.
- `max_retries`, `request_time_limit`.
- Parameter aliases and unit aliases.

## 5. Step 0 — investigate and plan (no code)

Report with file:line, then **wait for my OK**:

1. **What the 15 Dec removal left:**
   - the extraction columns, with types and defaults;
   - `entry_source`, `source_reference`, `confirmed_at`;
   - any leftover extraction jobs in `jobs` / `failed_jobs` (count only, delete nothing).
2. **Soil Test today:**
   - the save route and the file field;
   - how to get a stored file's local path;
   - the results save endpoint and its validation;
   - the value parser;
   - `SoilTestParameters::definitions($stateId)`, with units, methods and basis;
   - where the one-file limit is enforced;
   - usage and `ActivityMutationData`.
3. **The package:**
   - the version that fits our `composer.json`;
   - what it pulls in;
   - whether `extract()` works without its migrations;
   - how it reads a PDF (Imagick, Ghostscript or other);
   - which option sets the language;
   - how to mock its facade in Pest.
4. **My machine** (Windows, XAMPP):
   - is `tesseract` installed, and which version;
   - `tesseract --list-langs` (is `hin` there);
   - the PDF tools;
   - PHP `max_execution_time`.

   If anything is missing, give me the install steps and stop. Install nothing yourself.
5. **The plan:**
   - files;
   - config and `.env` keys;
   - routes and route names;
   - the status mapping onto the existing column values;
   - the starting alias lists for the 12 parameters;
   - the test list;
   - open questions.

## 6. Files (proposed; match the repo's real folders)

- `app/Services/SoilTest/SoilTestExtractor.php`: `extract()` and `parse()`. The only new service.
- The read action: a method on the existing Soil Test controller, or one small controller if that is the repo's pattern. Saving the result goes in the existing Soil Test service.
- The results save: the existing FormRequest gains the optional `extraction_attempt_id`.
- `config/soil_test.php` (`extraction` key), and `lang/en` and `lang/hi` (status labels, error codes, warnings, the failed-reading message).
- Tests.

No job class now. If a queue is needed later, it calls the same `extract()`.

## 7. Tests (Pest, no real Tesseract call)

- **`parse()` with text fixtures:** a Rajasthan Soil Health Card in Hindi, a private lab report in English, and a mixed one. Check:
  - Devanagari digits are cleaned;
  - ranges, ratings and the recommendation area are ignored;
  - NA / "उपलब्ध नहीं है" give no candidate;
  - units are mapped, and an unknown unit gives null + a warning;
  - pH is unitless;
  - basis is kept only when printed;
  - conflicts and out-of-limit values are ambiguous;
  - Hindi dates are read;
  - no personal data in the output.
- **`extract()`** with the facade mocked: success; an OCR exception becomes a failure code.
- **Read endpoint:**
  - returns candidates and stores them;
  - a second call returns the stored result without OCR;
  - a lock gives 409;
  - disabled or ineligible gives 422;
  - failure gives `failed` and the report stays;
  - cross-owner 404; read-only crop 409.
- **Report GET:** candidates while unconfirmed; none after confirm.
- **Results save:**
  - with `extraction_attempt_id`: same validation; `entry_source` is extracted, corrected or manual; `confirmed_at` is set; status is `completed`;
  - a wrong or stale id → 409;
  - without the field: unchanged behaviour.
- **Regressions:** adding a file clears candidates; manual Soil Test, Soil Assessment and Smart Action tests still pass.
- Run the new tests, Pint, then the full suite (0 failed).

## 8. Final report

- Files created and changed, config and `.env` keys, routes and route names.
- JSON examples:
  - the save response, with `extraction.available` true and false;
  - the read endpoint: success, failed, already read, 409 and 422;
  - the report GET with candidates;
  - the results save with `extraction_attempt_id`.
- Install steps for Tesseract and the Hindi data (Windows for development, Ubuntu for the server), plus the server time limits to set.
- Test results, and anything not done.
