# Claude Code task (Backend): Farmer Soil Report from Soil Assessment — Laravel

**Repo:** `bhoomitraa-backend` (Laravel REST API, Sanctum, farmer Account area).
**Run this first.** The frontend prompt depends on the API contract you publish at the end.

## 0. Goal

After a farmer saves a Soil Assessment, the system builds a **Soil Report** from that assessment using the admin knowledge base:

`saved answers → Soil Problem Rules → Soil Problems → Soil Problem Treatments → Soil Treatments (+ images, fertilizer options)`

Each saved assessment can have **one report**, stored as an unchangeable **snapshot**. The farmer reaches reports from three places:
1. **Crop Timeline → Soil and Field Assessment → Smart Actions**: a "Soil report" panel for the **latest** assessment, below the Soil Assessment / Soil Test tiles.
2. **Assessment saved** summary dialog: a report banner and a **View report** button.
3. **Soil Assessment History**: a **View report** button (or **Create report**) on every assessment.

Reference (read if present; this prompt is complete without it):
- `docs/soil-report/soil-report-prototype.html` — clickable prototype of every screen and state, with a working sample engine. Read its source for behaviour; its data and colours are samples.
- `docs/soil-problem-rules/requirements.md` — rule evaluation semantics.

## 1. Ground rules (read first)

1. **Read before coding:** `AGENTS.md`, `SMART_ACTIONS.md` (all of it), the frontend `SMART_ACTIONS.md` for contract conventions, and the **finished Soil Assessment Smart Action** end to end (finalize, history, Resources, tests). This feature extends it.
2. **Follow existing conventions exactly:** Account folders for controllers / FormRequests / Resources / services, the registered Account migration path, route naming, ownership checks, error envelope, localization (`lang/en`, `lang/hi`), Pest style.
3. **Clean, reusable code is a requirement, not a nice-to-have:**
   - Thin controllers; one FormRequest per operation; explicit Resources.
   - Small single-purpose services with clear names (section 5). The report builder must **not** depend on the crop timeline, the HTTP request or the Smart Action, so it can be reused later from Farm Manager, Soil Test and an admin view.
   - **Reuse** the existing `SoilProblemRuleEvaluator` (and answer adapter, if it exists) from the Soil Problem Rules task. Do not write a second evaluator.
   - No repository layers, event buses, new packages or generic base classes. Short methods, early returns, comments only where a rule is not obvious.
4. **The backend owns everything shown:** findings, evidence, treatment eligibility, deduplication, plan by time, comparison, labels (en + hi), dates and permissions. The frontend only renders.
5. **Never invent classes, routes, columns or helpers.** Verify them; if a name below differs, use the real one and say so.
6. **Do not change unrelated behaviour.** The assessment wizard, finalize transaction, usage tracking, activity status and other Smart Actions keep working. **Never auto-complete an activity or create timeline activities.**
7. **Do not commit.**

## 2. Step 0 — investigate and post a plan (no code yet)

Report findings and a plan. **Wait for my OK.**

1. **Soil Assessment implementation.** The farmer assessment data lives in **`farmer_soil_assessments`** (one row per saved assessment) and **`farmer_soil_assessment_results`** (the selected answers). Report for both tables: every column, keys and FKs, and how they link to the farmer, farm, crop cycle, area and assessment date. For the results table: is there one row per selected option with `soil_assessment_type_id`, or one row per question? How are skipped questions, Other, Don't Know / Unknown and No Problem stored? Also report draft handling, the finalize service and its transaction, the history endpoints and Resources, and the main GET payload.
   - **Do not use or create `farm_soil_profiles` or `farm_soil_assessments`.** They came from an older design and are not part of this feature. If they exist in the repo, report them only.
2. **Knowledge tables and their state:** `soil_problems` (+translations), `soil_problem_rules`, `soil_treatments` (+translations, images), `soil_problem_treatments`, `soil_treatment_fertilizers`, `fertilizers`. For each: exists? model? seeded? Is `SoilProblemRuleEvaluator` implemented and tested?
   - If rules or problems are missing: **stop and report**.
   - If treatment tables are missing: plan to build reports with findings only (`treatments_available: false`) and say so.
3. **Crop timeline payload:** where an activity's Smart Action summary (`used_at_label`, `tools_remaining`) is built, so a small `soil_report_summary` can be added for the timeline panel without extra requests.
4. **Applicability:** how history decides that an assessment applies to the same farm / area (needed for "compared with previous assessment").
5. **Media:** how treatment images are stored and served; whether old images can be deleted by admin (reports keep image paths).
6. **Engine:** DB engine/version and how existing migrations declare JSON and DATETIME(6).

**The plan must list:** files to add/change, the migration, final routes and route names, Resource shapes, how finalize triggers generation, and open questions.

## 3. Decisions already made (do not re-open)

| Topic | Decision |
|---|---|
| Assessment tables | Read answers only from `farmer_soil_assessments` + `farmer_soil_assessment_results`. Never write to them from the report code. |
| One report per assessment | UNIQUE `farmer_soil_assessment_id`. Generation is idempotent: a second call returns the existing report. |
| Snapshot | The report stores everything needed to display it (en + hi text, labels, images paths, matched rule ids/versions). Later admin edits never change an existing report. |
| When generated | Right **after** the finalize transaction commits. A report failure **never** rolls back or blocks the saved assessment. |
| Failure | No report row is written. The finalize response says `report.status = "failed"`; the farmer retries with the generate endpoint. |
| Older assessments | Assessments saved before this feature have no report; history/summary offer **Create report** (same generate endpoint, built from that assessment's own answers with today's knowledge base, labelled with `generated_at`). |
| Basis | `assessment` only in this task. Soil Test / combined reports are future; keep `basis` and the builder ready for them. |
| Eligibility | Only verified + active rules, problems, mappings and treatments. A mapping is used when its `allowed_evidence` contains **any** evidence status the finding has from its matched rules (`evidence_all`), not only the displayed label. The displayed evidence (lab_supported > reported > suspected) is for display only. |
| Locked treatments | `requires_soil_test = true` and no lab evidence → treatment shown as **locked**: name, timing, short description only; no application guidance or products. |
| Expert review | `requires_expert_review = true` → flag "Ask an expert first"; content still shown. |
| No doses | Fertilizer links are shown as options only; never quantities. |
| No timeline writes | The report never creates or completes activities. |
| Languages | Every farmer-visible text is returned in **both en and hi** (the assessment UI shows both). |

## 3a. Confirmed decisions (answers to the implementation questions — these override any example below)

1. **Both languages, one style.** Every farmer-visible text in the report endpoints (snapshot, read-time labels, dates, plan, comparison, summaries) is `{ "en": …, "hi": … }`. Do **not** use `name_hi` / `label_hi` fields; the `name_hi` / `label_hi` in the examples below are superseded. Dates also include the raw ISO value next to the label (`assessed_at` + `assessed_at_label: {en, hi}`). Do not refactor the existing Soil Assessment endpoints to this style; only the new report payloads and the new `report` fields use it.
2. **Evidence unlocks a treatment by any match.** A link is used when its `allowed_evidence` contains any status in the finding's `evidence_all`. The displayed evidence is for display only. Verified/active checks and `requires_soil_test` locking still apply.
3. **Read-only crops and inactive farms:** reading reports and **generating a missing report for an existing assessment** are allowed (no farm data is written, no usage is recorded, the activity status does not change). Creating or saving an assessment there still returns 409. Ownership checks are unchanged.
4. **Comparison = same area only.** Compare only with the most recent earlier report on the same farm with the same `area_scope` and an applicable area, using the existing history applicability rules (no new tolerance):
   - `farm` scope ↔ earlier `farm` scope reports.
   - `crop_area` with a boundary ↔ earlier crop-area reports whose area snapshot the existing rules treat as the same area.
   - `crop_area` without a boundary ↔ earlier reports of the **same crop cycle** only.
   - Whole-farm and crop-area reports are never compared. If applicability is uncertain → `comparison: null`.
5. **One summary shape everywhere.** History rows, the saved-summary `latest_report`, the timeline `soil_report_summary` and the finalize response `report.summary` all use `SoilReportSummaryResource`. `changes` is included **only** for the timeline panel (latest assessment); history rows and other places omit it to avoid one lookup per row. Finalize returns `report: { status, id, summary }` so the frontend needs no extra request.
6. **Plan dates only with a real anchor.** Show a date only when the anchor exists: the crop's recorded sowing date for sowing-relative timing; for harvest-relative timing, the expected harvest date range shown as a range (e.g. "between 10 and 20 Mar 2027"), never a single invented date. If only a planned (not actual) sowing date exists, use it and label it "planned". No anchor → relative label only ("5 days after sowing"). `now`, `during_crop`, `between_seasons` and `condition_based` never get dates.
7. **Final report file:** also save the final report (contract, JSON examples, decisions, test results) to `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md`, matching the rules task. The frontend prompt is pasted with this file's contents.

## 4. Database (one incremental migration in the Account path)

### 4.1 `farmer_soil_reports` (13 columns)

| Column | Type | Null | Notes |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | PK |
| farmer_soil_assessment_id | BIGINT UNSIGNED | No | FK farmer_soil_assessments.id, RESTRICT; **UNIQUE** |
| farm_id | BIGINT UNSIGNED | No | FK farms.id, RESTRICT; copied from the assessment (fast ownership + farm history) |
| farm_crop_cycle_id | BIGINT UNSIGNED | Yes | FK, ON DELETE SET NULL; copied from the assessment when it has a crop cycle |
| basis | VARCHAR(20) | No | `assessment` (future: `soil_test`, `combined`) |
| engine_version | VARCHAR(20) | No | e.g. `1` — bump when report logic changes |
| findings_count | SMALLINT UNSIGNED | No | for lists and the timeline panel |
| treatments_count | SMALLINT UNSIGNED | No | unique treatments |
| locked_count | SMALLINT UNSIGNED | No | treatments locked until soil test |
| problem_ids | JSON | No | sorted soil_problem ids, for "compared with previous" |
| snapshot | JSON | No | section 4.2 |
| generated_at | DATETIME(6) | No | |
| created_at / updated_at | DATETIME(6) | No | |

Indexes: UNIQUE (farmer_soil_assessment_id), (farm_id, generated_at), (farm_crop_cycle_id). Follow the engine in use for JSON (MariaDB 10.4: LONGTEXT + JSON check like existing migrations). Match the FK column types to the real `farmer_soil_assessments.id`, `farms.id` and `farm_crop_cycles.id`. If `farmer_soil_assessments` has no `farm_id` / `farm_crop_cycle_id`, read them through its real relation and say so in the plan; do not add columns to the assessment tables.

### 4.2 Snapshot shape (stored JSON; keep it flat and versioned)

```json
{
  "version": 1,
  "assessment": { "id": 42, "assessed_at": "…", "area_scope": "farm", "area_label": {"en":"Entire farm","hi":"पूरा खेत"},
    "answers": [ { "category": "soil_problems", "label": {"en":"Soil Problems","hi":"मिट्टी की समस्याएँ"}, "value": {"en":"Hard Soil, Subsoil Hardpan","hi":"…"}, "image_key": "…" } ] },
  "findings": [ {
    "soil_problem_id": 12, "slug": "soil-compaction",
    "name": {"en":"Soil Compaction","hi":"मिट्टी का संघनन"}, "type": "physical", "priority": "high",
    "evidence": "suspected", "evidence_all": ["suspected"], "matched_rules": [ {"id":501,"version":2,"evidence":"suspected"} ],
    "supporting_options": [ {"id":6,"category":"soil_problems","name":{"en":"Hard Soil","hi":"कठोर मिट्टी"}} ],
    "content": { "short_description": {"en":"…","hi":"…"}, "possible_causes": {…}, "crop_impact": {…}, "identification_signs": {…}, "confirmation_guidance": {…} },
    "image": "path-or-null",
    "treatment_groups": [ { "recommendation_type": "confirmation", "treatment_ids": [31] }, { "recommendation_type": "primary", "treatment_ids": [27] } ]
  } ],
  "treatments": { "27": {
    "id": 27, "slug": "…", "name": {"en":"…","hi":"…"}, "type": "physical",
    "timing": { "application_timing": "after_sowing", "application_days": 5 },
    "requires_soil_test": false, "requires_expert_review": true, "locked": false,
    "content": { "short_description": {…}, "description": {…}, "benefits": {…}, "application_guidance": {…}, "precautions": {…}, "expected_improvement": {…} },
    "images": ["path1","path2"],
    "fertilizer_options": [ {"id":101,"name":{"en":"Farmyard Manure","hi":"…"},"image":"path-or-null"} ],
    "owner_finding_index": 0, "helps_problem_ids": [12, 14]
  } },
  "missing_categories": ["water_behavior"],
  "treatments_available": true
}
```

- Locked treatments store only name, type, timing, flags and short description.
- `owner_finding_index` = the first finding (in display order) that uses the treatment; other findings show a short reference.
- Store image **paths**, never signed URLs; the Resource turns them into URLs at read time and falls back to a placeholder flag if a file is gone.

## 5. Services (small, focused, reusable)

### 5.1 `SoilAssessmentAnswerAdapter` (reuse if it exists)
Reads one `farmer_soil_assessments` row with its `farmer_soil_assessment_results` rows (one eager-loaded query) and converts them into the evaluator input `{category_key: {state, option_ids}}`, including special options (Other / Don't Know / Unknown / No Problem) and skipped answers, exactly as the evaluator spec requires.

### 5.2 `SoilProblemRuleEvaluator` (reuse; do not duplicate)
Returns findings (one per problem, matched rules, display evidence, supporting option ids) and `not_evaluated` with missing categories.

### 5.3 `SoilTreatmentRecommender`
Input: findings. Output per finding: eligible treatment ids grouped by `recommendation_type` in this order: `confirmation, primary, supportive, alternative, preventive`; inside a group by mapping `sort_order`, then id.
- Eligible = mapping verified + active, `allowed_evidence` intersects the finding's `evidence_all` (any match), treatment verified + active.
- Marks `locked` (needs soil test and basis has no lab evidence).
- Computes `owner_finding_index` and `helps_problem_ids` for deduplication.
- Loads fertilizer options from `soil_treatment_fertilizers` (only active, eligible fertilizers) and ordered images.
- If treatment tables are missing → returns empty groups and `treatments_available = false`.

### 5.4 `SoilReportBuilder`
Pure assembly: assessment + findings + recommendations → snapshot array (section 4.2), with en + hi text read through the existing translation pattern, and findings ordered by priority (critical → low), then evidence (reported, suspected), then name. No database writes; easy to unit-test.

### 5.5 `SoilReportService`
- `generateForAssessment(FarmerSoilAssessment $assessment): FarmerSoilReport` — returns the existing report if one exists (idempotent, safe under concurrent calls via the UNIQUE key + retry read); otherwise evaluates, recommends, builds and inserts in one small transaction.
- `latestSummaryForActivity(...)` / `summaryFor(FarmerSoilAssessment $assessment)` — the small summary used by the timeline panel, summary dialog and history rows.
- `previousComparableReport(FarmerSoilReport $report)` — the most recent **earlier** report on the same farm whose assessment is applicable to the same area (reuse the history applicability rules); returns null if none.
- No HTTP, no timeline types inside.

### 5.6 Finalize integration
In the existing finalize flow, **after the transaction commits**:
- call `generateForAssessment` inside try/catch; log failures with the existing logger (no answers or personal data in logs);
- add `report: { "status": "ready" | "failed", "id": 77 | null }` to the finalize response, keeping the existing `ActivityMutationData` fields unchanged.

## 6. Routes (adapt names to `SMART_ACTIONS.md`; publish the final list)

Prefix: the existing Soil Assessment Smart Action prefix, e.g. `/account/crop-activities/{activity}/smart-actions/soil-assessment`.

| Method | Path | Purpose |
|---|---|---|
| GET | `/` (existing) | Add `latest_report` summary (5.5) for the saved-summary banner. |
| GET | `/history` (existing) | Each item gains `report` summary: `{ id \| null, findings_count, label, can_create }`. |
| GET | `/assessments/{assessment}/report` | Full report Resource (7.1). 404 when no report exists yet. |
| POST | `/assessments/{assessment}/report` | Generate (idempotent). 201 new / 200 existing. Used by Try again and Create report. |

**Crop timeline payload:** for an activity whose template has `soil_assessment`, add `soil_report_summary` to that activity's Smart Action data (only when the latest applicable assessment exists):

```json
{ "assessment_id": 42, "report_id": 77, "assessed_at_label": "4 Dec 2026", "area_label": "Entire farm",
  "findings_count": 2, "summary_label": "2 problems found",
  "top_findings": [ {"name":"Subsoil Hardpan","name_hi":"…","evidence":"reported","evidence_label":"Reported by you","image_url":"…"} ],
  "more_count": 0,
  "changes": { "since_label": "3 Dec 2026", "added": ["Subsoil Hardpan"], "removed": ["Soil Salinity"] },
  "can_create": false }
```

Load it without N+1 (eager-load latest assessment + report per activity in one query).

**Ownership on every route:** farmer → farm → cycle → activity → assessment → report. Another farmer's id → 404. Read-only crops: reading works; generating a report for an existing assessment is allowed (it writes no farm data) unless the existing read-only policy forbids all writes — state which in the plan.

## 7. Resources

### 7.1 Full report (`SoilReportResource`)
Built from the snapshot plus read-time fields:
- `id`, `assessment_id`, `generated_at_label`, `assessed_at_label`, `area_label`, `basis`, `is_latest`, `latest_report` (`{assessment_id, report_id}` when this one is older).
- `counts`: findings, treatments, locked.
- `answers` (for "View answers").
- `comparison`: `{ since_label, added[], removed[], still[] }` from `previousComparableReport`, or null.
- `missing_notice`: localized sentence when `missing_categories` is not empty.
- `findings[]`: everything from the snapshot plus `evidence_label` (en/hi), `priority_label`, `type_label`, `image_url`, `treatment_groups[]` with `label`/`help` (en/hi) and resolved treatment entries: full card data for the owner finding, or `{ "reference": true, "treatment_id": 27, "owner_name": "Waterlogging", "owner_index": 1 }`.
- `treatments{}` with `timing_label` (e.g. "5 days after sowing" / "Before sowing"; computed dates only if a sowing/harvest anchor exists, never invented), `image_urls[]`, flags, `fertilizer_options[]` with image URLs.
- `plan[]`: columns by timing in fixed order (Now, Before sowing, At sowing, After sowing, During the crop, Before harvest, At harvest, After harvest, Between seasons, When needed), each `{key, label, label_hi, items:[{treatment_id, name, timing_label, for_problems_label}]}`; locked treatments excluded; empty columns omitted.
- `not_checked` text and `disclaimer` text (en/hi) from lang files.
- `treatments_available`.

### 7.2 Summary (`SoilReportSummaryResource`)
Used by the timeline panel, saved-summary banner and history rows (shape in section 6).

## 8. Localization
Add en + hi keys (existing lang pattern) for: evidence labels (Reported by you / Possible / Confirmed by soil test), priority labels, recommendation group labels and help lines (Confirm first · check before treating; Main treatment · start here; Also helps; Or instead; To prevent it again), timing labels, "n problems found" / "No problems found", "Compared with your assessment on {date}", New / No longer found / Still found, missing-answers notice, locked text, product options note ("Quantity depends on your crop, area and product…"), not-checked text, disclaimer, older-report notice, generation failure message.

## 9. Pest tests (follow existing Account / Smart Action tests)

1. **Generation:** finalize creates a report after commit; report failure (force an exception) keeps the assessment saved and returns `report.status = failed`; generate endpoint then creates it; second call returns the same report (no duplicate, also under concurrency).
2. **Evaluation:** uses only verified + active rules/problems; one finding per problem with all matched rules; special answers and skipped answers handled as specified; `missing_categories` filled.
3. **Treatments:** grouping order; mapping `allowed_evidence` filter uses any match on `evidence_all` (a finding shown as Reported still gets a link allowed only for `suspected` when a suspected rule also matched); inactive/unverified mapping or treatment excluded; locked treatment hides guidance and products; expert flag; deduplication owner + references; fertilizer options limited to eligible fertilizers; treatment tables missing → `treatments_available = false`.
4. **Snapshot immutability:** editing a problem/treatment/rule after generation does not change the stored report output.
5. **Comparison:** added / removed / still against the previous applicable report; none when no previous; different area not compared.
6. **Summaries:** timeline `soil_report_summary` for the latest assessment, `can_create` for legacy assessments, history rows include report summaries; no N+1.
7. **Ownership:** another farmer's assessment/report → 404; read-only crop behaviour as planned.
8. **Resource:** en + hi labels present; plan columns order and content; image URL fallback when a file is missing.
9. **Regressions:** existing Soil Assessment, Crop Details and timeline tests still pass; finalize response keeps all existing fields.

Run Pest, Pint/format and static analysis if configured. **Report real results only.**

## 10. Final report (needed by the frontend prompt — be complete)

- Files created/changed; migration name; service class names.
- Final routes and names.
- JSON examples: finalize response (ready and failed), timeline `soil_report_summary` (with changes, without report/can_create), saved-summary `latest_report`, history item with and without report, full report (with comparison, locked treatment, reference treatment, missing notice, no findings), generate 201/200, 404 body.
- Localization keys added.
- Test results; open questions; deployment notes (no backfill job — older assessments use Create report).
