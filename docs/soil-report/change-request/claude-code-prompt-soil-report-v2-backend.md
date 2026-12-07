# Claude Code task (Backend): Soil Report v2 — information-only treatments + Update report

**Repo:** `bhoomitraa-backend`. **Run this first**; the frontend prompt needs your final report.
This updates the **already built** Farmer Soil Report (`docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md`). Read that file first: it is the current contract.

## 0. Goal

Three changes requested after farmer testing:

1. **Show, but don't recommend.** A treatment with `requires_soil_test = true` (and no lab evidence) is no longer a bare "locked" card. The farmer sees its **full information** — description, benefits, how to apply, precautions, expected improvement, images and possible products — clearly marked **"Information only — do not use without a soil test"**. Still no quantities, and still never in the plan.
2. **Update report (regenerate).** A farmer can rebuild the report of a saved assessment so later admin changes (rules, problems, links, treatments) are reflected. The farmer's answers stay the same. Older versions are kept, not deleted.
3. **Honest soil-test text.** Lab-based reports are not built yet, so texts must not promise that uploading a soil test "unlocks" treatments.

## 1. Ground rules

1. Read `AGENTS.md`, `SMART_ACTIONS.md`, `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md` and the existing `app/Services/SoilReport/*` code and `tests/Feature/SoilReportTest.php` before changing anything.
2. **Clean, reusable code:** change the existing services (`SoilReportService`, `SoilTreatmentRecommender`, `SoilReportBuilder`, `SoilReportPresenter`, `SoilReportText`); do not create parallel ones. Thin controller methods, one FormRequest per new operation, early returns, comments only where a rule is not obvious. No new packages.
3. Keep every existing response field unless this prompt changes it; new fields are additive.
4. Never invent classes, routes or columns; verify and use the real names.
5. Do not commit.

## 2. Step 0 — plan first (no code)

Report: how `locked` is computed and stored today; snapshot `version` handling; the UNIQUE index name on `farmer_soil_assessment_id`; how the presenter reads snapshots; throttle conventions. Post files to change, the migration, new routes and open questions. **Wait for my OK.**

## 3. Decisions (do not re-open)

| Topic | Decision |
|---|---|
| Information-only treatment | `requires_soil_test = true` and the finding has no `lab_supported` → `advisory = "information_only"`. Otherwise `advisory = "recommended"`. Replaces `locked` (keep `locked` as a deprecated alias equal to `advisory === "information_only"` for one release). |
| Content for information-only | Store and return the **full** content, images and fertilizer options, exactly like a recommended treatment. Fertilizer options are labelled "Possible products after a soil test". No quantities anywhere. |
| Warning | Every information-only treatment carries `warning: {en, hi}`: "Do not use this without a soil test. This is based on your own observations. Using the wrong product or amount can harm your soil and crop. Get your soil tested or ask an agriculture expert first." / Hindi equivalent. |
| Plan | Information-only treatments stay **out** of `plan`. |
| Counts | `locked_count` column keeps its name; its meaning is "needs a soil test first". Label: "Need a soil test first". |
| Regenerate | Rebuilds from the **same saved answers** with today's verified knowledge. Creates a **new version row**; the previous row is kept and marked superseded. Only the current version is shown, summarised, compared and counted. |
| No change | If the new snapshot is identical to the current one (same content hash), no new row is created; respond "Your report is already up to date." |
| Who / where | The assessment owner, on the same routes as create; allowed on read-only crops and inactive farms (writes no farm data, no usage, no activity change). |
| Throttle | `throttle:6,1` on create and regenerate routes. |
| Old snapshots | Snapshots with `version: 1` (locked treatments without content) still render: information-only flag, short description, and `details_unavailable: true` so the UI can offer **Update report**. |
| Soil-test text | Remove "unlocks treatments" wording. Use the texts in section 6. |

## 4. Database (one incremental migration)

Change `farmer_soil_reports` to allow versions:

| Column | Type | Null | Notes |
|---|---|---|---|
| `revision` | SMALLINT UNSIGNED | No | default 1; increases per assessment |
| `current_slot` | TINYINT UNSIGNED | Yes | `1` for the current version, NULL for superseded ones |
| `superseded_at` | DATETIME(6) | Yes | set when a newer version replaces it |
| `content_hash` | CHAR(64) | No | SHA-256 of the canonical snapshot (sorted keys), used for "already up to date" |

- Drop the UNIQUE index on `farmer_soil_assessment_id`; add **UNIQUE (`farmer_soil_assessment_id`, `current_slot`)** (several NULLs allowed, one current row) and INDEX (`farmer_soil_assessment_id`, `revision`).
- Backfill existing rows: `revision = 1`, `current_slot = 1`, `superseded_at = NULL`, `content_hash` computed from the stored snapshot.
- Keep FKs unchanged. Test the migration on MariaDB 10.4 like the existing opt-in test. Provide a working `down()` only if no assessment has more than one row; otherwise fail with a clear message.

Model: `FarmerSoilReport::scopeCurrent()`; `FarmerSoilAssessment::report()` becomes the current report (`current_slot = 1`); add `reportVersions()`.

## 5. Services

### 5.1 `SoilTreatmentRecommender`
- Compute `advisory` per finding usage as in section 3 (a treatment is information-only if **every** finding that uses it lacks `lab_supported`).
- Return full content, images and eligible fertilizer options for both advisory types.

### 5.2 `SoilReportBuilder`
- Snapshot `version: 2`: each treatment has `advisory`, full `content`, `images`, `fertilizer_options`; findings unchanged.
- Provide `canonicalHash(array $snapshot): string` (stable key order, no timestamps).

### 5.3 `SoilReportService`
- `generateForAssessment()` — unchanged behaviour (idempotent create of revision 1).
- **`regenerate(FarmerSoilAssessment $assessment): array{report: FarmerSoilReport, changed: bool}`**
  1. Lock the current report row (`FOR UPDATE`); if none, behave like generate.
  2. Build a new snapshot from the assessment's answers.
  3. Same hash → return `changed: false` with the current report.
  4. Otherwise, in one transaction: set current row `current_slot = NULL`, `superseded_at = now`; insert the new row with `revision + 1`, `current_slot = 1`, new counts, `problem_ids`, hash, `generated_at = now`.
  5. Concurrency: the UNIQUE (`assessment`, `current_slot`) key makes a second parallel regenerate fail; catch it, re-read and return the current row.
- `previousComparableReport()` / summaries / history / timeline: use **current** rows only.

### 5.4 `SoilReportPresenter`
- Treatment fields: `advisory`, `advisory_label` ({en,hi}: "Information only" / "केवल जानकारी के लिए"), `warning`, `details_title` ("For information — after a soil test" / "जानकारी के लिए — मिट्टी जांच के बाद"), `fertilizer_title` ("Possible products after a soil test" / "मिट्टी जांच के बाद संभावित उत्पाद"), `products_note` (unchanged, no quantities), `details_unavailable` (true only for v1 snapshots of information-only treatments), keep `locked` alias.
- Report header fields: `revision`, `updated_label` ({en,hi}: "Updated on {date} · version {n}" when revision > 1, else null), `can_regenerate` (true for the owner's current report), `regenerate_hint` ({en,hi}: "Uses your same answers with the latest verified guidance.").
- `counts.locked` label: "Need a soil test first".

## 6. Texts (lang/en + lang/hi `soil_report.php`)

- `advisory.information_only`, `advisory.recommended`, `warning.information_only`, `details_title`, `fertilizer_title`.
- `not_checked.text` → "Nitrogen, phosphorus, potassium, pH and organic carbon cannot be judged from what you see. A soil test measures them." (remove "and unlocks treatments that need it").
- `soil_test_cta.text` → "Get your soil tested and upload the report. Reports based on lab results are coming soon; your report will then be checked against them." / Hindi.
- `regenerate.*`: `button` ("Update report"), `confirm_title`, `confirm_text` ("Your answers stay the same. The report is rebuilt with the latest verified guidance. The current version is kept in our records."), `updated` ("Your report has been updated."), `unchanged` ("Your report is already up to date."), `updated_label`.

## 7. Routes

Same groups and prefixes as the existing report routes (crop-activity and farm):

| Method | Path | Purpose |
|---|---|---|
| POST | `…/history/{assessment}/report/regenerate` | Regenerate. 201 when a new version is created (message `updated`), 200 when unchanged (message `unchanged`); returns the full current report. 404 rules as for GET. |

Add `throttle:6,1` to this route and to the existing `POST …/report`.

## 8. Tests (extend `SoilReportTest`)

1. Information-only: requires-soil-test treatment on a suspected finding returns full content, images, fertilizer options, `advisory`, `warning`; excluded from `plan`; `lab_supported` finding → `recommended`.
2. No quantities in any treatment or fertilizer payload.
3. v1 snapshot renders with `details_unavailable: true`.
4. Regenerate after an admin change (activate a link, rename a treatment) → revision 2, old row superseded, summary/timeline/history show revision 2, comparison uses current rows only.
5. Regenerate without changes → 200 unchanged, no new row.
6. Two parallel regenerates → one new row; the other returns it.
7. Ownership 404s; read-only crop and inactive farm allowed without touching activity/usage.
8. Throttle applied (route middleware check).
9. Migration backfill on MariaDB (opt-in test) and existing regressions.

## 9. Final report

Update `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md` (new section "v2") with: migration, changed fields, JSON examples (information-only treatment card, v1 fallback card, header with `updated_label` / `can_regenerate`, regenerate 201 and 200), lang keys, test results. Paste the same into your final message.

## 10. Notes for admins (no code)
- Every chemical problem (e.g. Aluminium Toxicity, Soil Acidity, Salinity) should have a **Confirm first** treatment such as "Soil pH and aluminium test" (`treatment_type = testing`, `requires_soil_test = false`, allowed evidence includes `suspected`) so farmers always get one action they can do.
- Rules for chemical problems should be soil-test based or very narrow; visual answers alone are weak evidence.
