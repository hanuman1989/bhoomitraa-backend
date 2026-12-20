# Claude Code Prompt — Farmer Soil Report (Backend)

**Repo:** `bhoomitraa-backend` (Laravel API) · **Date:** 19 December 2026
**Follow:** `AGENTS.md`, `AI_GUIDELINES.md`, `SMART_ACTIONS.md` and the repo's existing conventions.
**Run first.** The frontend prompt depends on your final report.

**Read before Step 0:**
- the project doc `claude/soil-report-rebuild-decisions.md` (chain and decisions D1–D8);
- the prototype `crop-timeline-soil-report-prototype.html` (attached). It shows what the farmer sees. All its values are **sample data**; the real ones come from the database.

## 1. Goal

Rebuild the farmer soil report that was removed on 15 December 2026. It is **one report per crop cycle**, built from whatever exists:
- the latest completed **Soil Assessment**;
- the latest **Soil Test** with farmer-confirmed results;
- **both**, or **neither**.

It has two outputs:
1. **The full report**, for the "पूरी रिपोर्ट देखें" dialog: what to do, the assessment answers, the soil test values with levels, problems and treatments, fertilizer guidance and technical details.
2. **A small summary** in the Crop Timeline payload, for every activity that has the `soil_assessment` or `soil_test` smart action (D8).

**The report is built live on each read.** It is never saved: no snapshot, no history, no PDF, no "update report" action. It always shows the current data.

## 2. Rules (strict)

- **Clean, readable code.** Few classes (§6), short typed methods, early returns, no repository layer, no event bus, no interfaces for one implementation.
- **No new table or column without my approval.** Reuse what exists. If something is truly missing, propose it in Step 0 and wait.
- **No invented agricultural numbers.** Every level, quantity, product and treatment comes from the database: standards, Fertilizer Recommendations, fertilizer compositions, problem rules and treatments. Missing data gives an explicit state with a reason, never a guessed value.
- **Never run** `migrate`, `migrate:fresh`, `db:wipe`, seeders, `config:cache` or `optimize` on my machine without asking. Tests use the in-memory SQLite guard.
- Do not change Soil Assessment saving, Soil Test saving or reading, the Soil Test Standards admin, the Fertilizer Recommendation admin or the Smart Action definitions.
- **Do not commit.**

## 3. The chain (from `soil-report-rebuild-decisions.md`)

### 3.1 Lab value → level

For each confirmed result row of the selected soil test:

- **Choose the standard** with the same order as the Soil Test options: approved standard for the crop's **state**, then approved **All India**. Reuse the existing logic (`SoilTestParameters::definitions($stateId)` or its source). Do not write a second copy.
- **Check compatibility:** the result's unit, basis and method must fit the standard. If they do not, the state is `not_comparable` with a reason (`unit_mismatch`, `basis_mismatch`, `method_mismatch`). Never convert units.
- **Find the range** that contains the value. The output is the level `code`, its label (en/hi), `light` and `range_label`.
- **Other states,** each with a translated reason:
  - `no_standard`;
  - `gap`: the value falls between ranges;
  - `qualitative`: values such as "BDL" that cannot be compared;
  - `not_tested`: the parameter has no result row.

### 3.2 Level → nutrient quantity

1. **Find the recommendation** for the crop cycle: active **and** verified, the same crop, and applicable to the cycle's variety, season, state and irrigation condition.
   - When several apply, the most specific one wins: a specific variety beats "all", a specific season beats "all", a state beats All India, a matching irrigation condition beats none.
   - Report in Step 0 what you would do on a tie. Do not average.
   - If none applies, the state is `no_recommendation`.
2. **For each recommended nutrient:**
   - find the standard linked to that `nutrient_code` (`soil_test_standard_nutrients`), take the level of that standard's result, and use the row with the same `soil_status`;
   - if there is no level, or no row for that level, use the **General** quantity;
   - return the basis: `soil_test` with the level, or `general` with why.

### 3.3 Quantity → products (D1–D3)

- **Products:** active fertilizers whose composition (`fertilizer_nutrients`) has that `nutrient_code`.
- **`percent_ww`:** product kg/ha = nutrient kg/ha ÷ (content % ÷ 100).
- **`percent_wv` and `g_per_l`:** no quantity; the state is `ask_expert` (D3).
- **Other nutrients** in the same product are listed as information only, never subtracted (D1, D2).
- **No product** for a nutrient: the state is `no_product`. The nutrient quantity still shows.
- **For the field:** multiply by the crop cycle's `cultivated_area` converted to hectares, with the project's existing unit conversion.
  - If the area unit has no defined conversion (for example a regional bigha), return per-hectare only, with the reason `area_unit_unknown`.
  - Never equate kaccha and pakka bigha.
- **Rounding** (put the numbers in config): nutrient to 1 decimal, product to whole kg.

### 3.4 Assessment → problems and treatments (D6, D7)

- **Problems:** evaluate the completed assessment with the existing `SoilProblemRuleEvaluator`. Each problem carries:
  - its translated name;
  - the answer it came from ("आपने बताया: …");
  - its evidence: `from_assessment`, plus `needs_check` when the rule says it is not certain.
- **Lab check (D6):** some problems can be confirmed or ruled out by a lab value. Salt build-up, for example, is ruled out when EC and pH are rated normal. In Step 0, report whether the problem or rule data can already say this.
  - If not, propose a **small config map** in `config/soil_test.php`: problem code → the parameters and the levels that rule it out.
  - A ruled-out problem **stays in the list** with the evidence `ruled_out_by_test` and the reason text, and its treatments are hidden.
- **Treatments:** from the existing problem–treatment links: name, timing and priority as stored.
  - A quantity is shown only if the treatment has a verified amount field. Otherwise use `amount_note: ask_expert` (D7).
  - Report the treatment fields in Step 0.

### 3.5 What to do (D5)

An ordered list, built on the server:
1. missing evidence: "Fill in the field assessment" / "Get a soil test";
2. the first treatment of each problem that is not ruled out;
3. "Ask an expert for fertilizer amounts" when there is no recommendation;
4. "Apply {nutrients} fertilizer";
5. "No product listed for {nutrient}".

Each item has a title and a short subtitle, translated.

## 4. API

### 4.1 Full report

- **Route:** `GET …/crop-activities/{activity}/soil-report`, or the repo's pattern for crop-cycle reads (Step 0).
- **Ownership:** through the activity, crop cycle, farm and user. Cross-owner → 404.
- **The activity must have** the `soil_assessment` or `soil_test` smart action, else 404.
- **Response sections** (labels in the request locale, en/hi):
  - `context`: crop, variety, season, place, area and unit;
  - `basis`: `both` | `test` | `assessment` | `none`, with a sentence;
  - `evidence`: the assessment date and the soil test date, or null;
  - `todo[]`;
  - `assessment`: the six answers and the date, or null;
  - `soil_test`: each of the 12 parameters with its value, unit, method and state (§3.1), or null;
  - `problems[]`: evidence, reason and treatments;
  - `fertilizer`: `status` (`ok` | `no_recommendation`), the recommendation id for technical details, and `nutrients[]` with quantity per ha, quantity for the field, basis and `products[]`;
  - `technical`: per parameter, the method, the standard code and the quantity basis.

### 4.2 Timeline summary

- Add `soil_report_summary` to the timeline payload, **only** on activities whose smart actions include `soil_assessment` or `soil_test`.
- **Build it once per crop cycle per timeline request** and reuse it for those activities. No per-activity rebuild, and no N+1.
- **Fields:**
  - `basis` and its label;
  - the two evidence chips (done or pending, with the date);
  - the counts: problems (not ruled out), treatments, fertilizer nutrients and test values;
  - `first_action`: the first `todo` item;
  - `updated_at`: the newest evidence date;
  - `report_url` or the route name for the full report.
- Use the same builder as the full report. Do not write a second calculation.

## 5. Step 0 — investigate and plan (no code)

Report with file:line, then **wait for my OK**:
1. **What is left after 15 Dec:**
   - `SoilContextService`: how it picks the latest assessment and soil test for a crop cycle, including farm-level reuse;
   - `SoilProblemRuleEvaluator`;
   - the problem, rule and treatment tables and their fields;
   - the old report table (it stays unused);
   - `soil_report_summary` traces in the timeline presenter.
2. **Standards:**
   - tables and fields (ranges, states, units, basis, methods, nutrient links);
   - where the "reference standard" choice lives today;
   - how a range is stored (min/max, inclusive or exclusive), and what happens at a gap.
3. **Fertilizer Recommendations:**
   - the scope fields;
   - how `irrigation_condition` and the crop cycle's irrigation compare;
   - the tie rule you propose.
4. **Area:** the `cultivated_area` / `area_unit` values in use, and the existing conversion helper.
5. **Treatments:** the fields (timing, priority, amount, verified), and whether a lab check (D6) can be expressed with existing data.
6. **The plan:**
   - classes (§6);
   - routes and route names;
   - the response shape, with one JSON example per basis;
   - config keys;
   - the test list;
   - open questions.

## 6. Files (proposed; match the repo's real folders)

- `app/Services/SoilReport/SoilReportBuilder.php`: `build(FarmCropCycle $cycle): array` and `summary(FarmCropCycle $cycle): array`. It calls the two pieces below and the existing services.
- `app/Services/SoilReport/SoilTestRating.php`: §3.1 (one public method that rates one result). Reuse the reference-standard logic.
- `app/Services/SoilReport/FertilizerGuidance.php`: §3.2 and §3.3.
- Problems, treatments and the `todo` list stay inside the builder unless they grow large.
- **Reuse:**
  - `SoilContextService`;
  - `SoilProblemRuleEvaluator`;
  - the Soil Test options;
  - `config/soil_test.php`, including the `fertilizers` vocabulary.
- A controller method for §4.1 on the existing farmer side, one Resource (or a plain array, following the repo's pattern), `lang/en` and `lang/hi` keys, and tests.

## 7. Tests (Pest)

- **Rating:**
  - state standard beats All India;
  - unit, basis or method mismatch → `not_comparable`;
  - gap, qualitative, `no_standard` and `not_tested`;
  - range edges follow the stored inclusivity.
- **Recommendation choice:**
  - most specific wins;
  - inactive or unverified ones are ignored;
  - none → `no_recommendation`.
- **Quantity:**
  - the level row is used, else General;
  - the standard comes through `nutrient_code` → `soil_test_standard_nutrients`.
- **Products:**
  - `percent_ww` maths (for example 60 kg P₂O₅ with DAP 46 % → 130 kg/ha);
  - liquid → `ask_expert`;
  - other nutrients are listed and not subtracted;
  - `no_product`;
  - field amount from the area;
  - unknown area unit → per-hectare only.
- **Problems:**
  - from the assessment;
  - `needs_check`;
  - ruled out by normal EC and pH: stays, with no treatments;
  - a treatment without an amount → `ask_expert`.
- **Basis and `todo` order (D5)** for all four bases.
- **API:**
  - the full report for each basis;
  - cross-owner 404;
  - an activity without the smart actions → 404;
  - the timeline summary only on the right activities;
  - the summary is built once (query count);
  - en and hi labels.
- **Regressions:** Soil Assessment, Soil Test, the extraction, the Standards admin, the Fertilizer Recommendation admin and the timeline tests still pass.
- Run the new tests, Pint, then the full suite (0 failed).

## 8. Final report

- Files created and changed, routes and route names, config keys and language keys.
- JSON examples:
  - the full report for `both`, `test`, `assessment`, `none` and `no_recommendation`;
  - one timeline activity with `soil_report_summary`.
- Data gaps found in my development database (missing compositions, standards without levels, recommendations missing), so I can fill them.
- Test results, and anything not done.
