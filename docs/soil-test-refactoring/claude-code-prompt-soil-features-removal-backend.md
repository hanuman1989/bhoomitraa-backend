# Claude Code Prompt — Remove Soil Extraction, Generated Soil Report and Fertilizer Recommendation (Backend)

**Repo:** `bhoomitraa-backend` · **Date:** 15 December 2026 · **Type:** code removal only, no replacement

## 1. Goal

Remove the current implementation of these features. They will be rebuilt later with new requirements.

1. **Soil Extraction:** OCR reading of uploaded soil test reports.
2. **Generated Soil Health Report:** generation, snapshots, history, update, PDF and the timeline summary.
3. **Fertilizer Recommendation:** the admin module and every farmer-side use.
4. **Soil test value rating:** the standard resolver/classifier that turns a lab value into a level, and everything that depends on it.

This is not a redesign. Write no replacement logic. Add new code only where a removal would otherwise break retained code, for example a removed import or a null-safe check.

**Do not commit.**

## 2. Protected: do not touch

| Area | Rule |
| --- | --- |
| Database | No table, column, index, foreign key or constraint changes. No truncate, reset or record deletion (except the queued-job rows in 4.1, only after my OK). |
| Migrations | No new, edited, renamed or deleted migration. Never run `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `migrate:rollback`. |
| Smart Actions | Every key stays, including `soil_assessment`, `soil_test`, `fertilizer_recommendation` and `fertilizer_record`. Keep the registry, config, labels, icons, translations, template and timeline configuration, database records and usage tracking. |
| Uploaded files | Never delete soil test report files. |
| Config, package, env | Keep `config/soil_test.php`, `config/soil_test_extraction.php`, `config/laravel-ocr.php`, the Tesseract composer package, `composer.json`/`composer.lock` and the env keys exactly as they are. They will be reused. |

Removing a model never means removing its table or migration.

## 3. Keep: must work exactly as now

- **Soil Assessment:** catalogue, drafts, step save, finalize transaction, history, usage tracking and ownership checks. Only the report parts in 4.2 come out.
- **Soil Test:**
  - create with files and/or manual values (`Idempotency-Key`);
  - private storage and the authenticated file endpoint;
  - manual results saved with `confirmed_at` and `manual` provenance;
  - `PATCH …/reports/{soilTest}/results` and `POST …/reports/{soilTest}/files`;
  - history, the read-only crop guard, and the activity status move from pending to in progress.
- **Soil Test Standards:**
  - the admin manager: CRUD, verify/activate, ranges, states and nutrient links;
  - `SoilTestStandardSeeder` and the standards options;
  - the method options used by the Soil Test form.
- **Fertilizer master data:** fertilizers, translations, images, nutrients and prices; fertilizer record features.
- **Soil Problems, Soil Problem Rules, Soil Treatments, problem–treatment links and treatment–fertilizer links** (admin). These are subject to the check in 4.5.
- **Crop Timeline:** everything except `soil_report_summary` (4.2).

## 4. Remove

### 4.1 Soil Extraction

- **Routes:**
  - `GET …/reports/{soilTest}/extraction`
  - start/retry `POST …/reports/{soilTest}/extraction`
  - `POST …/reports/{soilTest}/extraction/confirm`
- **Code:** controller methods, Form Requests, the extraction service, OCR readers, PDF/image parsing used only for extraction, and `ExtractSoilTestReportJob`.
- **Commands and schedule:** the `soil-test:recover-extractions` command and its schedule entry in `routes/console.php`.
- **Upload flow:** the extraction dispatch, and the "files changed, extraction stale" logic when pages are added.
- **Responses:** the extraction fields in Soil Test Resources (state, attempts, candidates, `can_start`, `can_retry`, warnings).
- **Tests:** extraction tests.
- **Extraction columns:** after removal, create, `POST files` and `PATCH results` write **no** extraction columns (`extraction_status`, attempts, `extraction_result`, and similar). The columns stay and keep their database default. Report each column's default in Step 0.
- **Queued jobs:** in Step 0, count the rows in `jobs` and `failed_jobs` whose payload is `ExtractSoilTestReportJob`, or any report-generation job. Do not delete them. After my OK, delete **only those rows** with a one-off command you show me. Never clear a whole queue.

### 4.2 Generated Soil Health Report

- **Remove completely:**
  - the report builder/generator classes and snapshot read and write;
  - "newer evidence" and the Update action;
  - the report history endpoints and the `soil-health-report` routes;
  - the PDF export;
  - the legacy v1–v3 readers;
  - the fertilizer precaution slug check and its cache;
  - next steps, `listen_text`, report Resources and report tests.
- **Remove with partial cleanup** (the files stay; only the report part goes):
  - assessment finalize: remove the generation call and `data.report`. The finalize transaction and usage recording stay unchanged.
  - assessment dialog payload `latest_report` and the history row `report`.
  - Soil Test save and update responses: `report`.
  - the timeline presenter: remove `soil_report_summary` from the payload completely. The frontend keeps its card and hides it when the field is missing.
- **Report model:** remove it only if nothing retained uses it. The table stays.

**My decision rule for 4.2:** a report part may stay only if it reads plain data from the database and depends on nothing in 4.1, 4.3 or 4.4. The v4 builder uses the classifier and Fertilizer Recommendation, so I expect all of it to go. Confirm this in Step 0, and do not keep any report part without my OK.

### 4.3 Fertilizer Recommendation

- **Admin:**
  - routes, controllers, Form Requests and Resources;
  - the configuration and `/options` endpoints (`nutrient_groups`, `nutrients_by_group`, linked standard per nutrient);
  - level, stale-row and coverage logic;
  - models used only here;
  - tests.
- **Farmer side:** the recommendation lookup and quantity logic (General, per-level and `no_linked_standard`).
- **Standards impact endpoint:** `GET /admin/soil-test-standards/{id}/impact`, its controller method and its tests.
- **Fertilizer Recommendation Smart Action:** the definition stays. If a backend payload or endpoint for this action calls removed code, remove only that call. The action must then behave as it does today for an action with no implementation. Report which mechanism that is.

### 4.4 Soil test value rating

- **The resolver/classifier:** the class that matches a standard by parameter, method/alias, unit, basis and state, and returns level, light, matched range, `ambiguous` or `gap`. Remove it, its per-request cache and its tests.
- **Rating output fields:** every field produced only by rating (level/status, light, standard code, matched range, `unclassified`) in the Soil Test results Resource, the admin Soil Test Reports, and anywhere else.
- **Keep:** the standards CRUD and the method options for the Soil Test form.

### 4.5 Problem rules check (Step 0 decides)

Check whether `SoilProblemRuleEvaluator`, the rules admin, or the problem/treatment admins use anything from 4.4 or the standards tables, for example soil-test conditions.

- **If they do not:** keep them unchanged.
- **If they do:** report the exact methods and fields, and propose removing **only** those parts, for example soil-test condition evaluation and the soil-test options in the rule builder. Wait for my OK. Assessment-condition evaluation and the admin CRUD must keep working.

## 5. How to remove

- Classify every hit as **KEEP**, **REMOVE**, **PARTIAL** (mixed file: remove only the methods or blocks), **SHARED** (used by retained features: keep it, drop only dead references) or **PROTECTED**.
- Never decide by file name. "Add Soil Report" is the upload and stays.
- Check every layer:
  - controllers, Form Requests, Resources, routes and policies;
  - services, models, jobs, events, listeners, commands and the schedule;
  - enums, constants, helpers, traits, service providers;
  - factories, seeders, `lang/en` and `lang/hi`, and tests.
- Remove the language keys of removed features from both `lang/en` and `lang/hi`, so the two stay in parity.
- **Repo docs** in `docs/` for removed features: do not delete them. List them in the final report.
- Keep the code clean: no commented-out blocks, no unused imports, no dead config reads in code you touched.

## 6. Step 0: audit and plan (no code yet)

Post the following, then **wait for my OK**:

1. **An inventory table:** file · class/method/route · what it does · category (KEEP / REMOVE / PARTIAL / SHARED / PROTECTED) · reason.
2. **The routes to remove,** with their names.
3. **Response fields to remove,** per endpoint: Soil Test, assessment, timeline, admin Soil Test Reports. The frontend prompt needs this list.
4. **The 4.2 dependency answer:** what the report builder depends on, and whether any part qualifies to stay under my rule.
5. **The 4.5 answer:** does the rule evaluator or any problem admin use rating or standards?
6. **Extraction column defaults** and the list of upload code that writes them today.
7. **Queued and failed job rows** for the removed jobs, and the exact one-off command to delete only those rows.
8. **The Fertilizer Recommendation Smart Action:** what it calls today, and what it will do after the removal.
9. **Risks:** anything retained that could change, and the tests that guard it.
10. **The test baseline before any change:** the known baseline is 263 failures in 13 files.

## 7. Verification (after my OK and the removal)

- `php artisan route:list`: no removed route remains.
- `php artisan schedule:list`: no extraction command remains.
- A repo-wide search finds no reference to any removed class, route name, config read or language key.
- The full test suite shows **no new failures** compared with the baseline. Do not fix unrelated baseline failures. List the deleted test files.
- **Manual checks:**
  - assessment draft → finalize → history works, and the response has no `report`;
  - Soil Test upload, manual values, PATCH results and add files all work, and no extraction column is written;
  - the Standards manager CRUD, verify/activate and the seeder all work;
  - the timeline loads without `soil_report_summary`, and every Smart Action opens;
  - the fertilizer master and fertilizer records are unchanged.
- `git status` shows no change under `database/migrations`, `config/soil_test*.php`, `config/laravel-ocr.php`, `composer.*` or `.env*`.

## 8. Final report

- Deleted files and modified files, each with one line on what changed.
- Removed routes, controller methods, services, models, jobs, commands and language keys.
- **Removed response fields per endpoint** (for the frontend prompt).
- The job rows deleted, if approved.
- Test results compared with the baseline.
- Obsolete docs in `docs/`.
- Remaining dependencies or risks.
- An explicit confirmation that no table, migration, Smart Action definition, config file, package or env key changed.
