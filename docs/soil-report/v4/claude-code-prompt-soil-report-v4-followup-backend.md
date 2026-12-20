# Claude Code task (Backend): Soil Report v4: three small follow-up fixes

**Repo:** `bhoomitraa-backend`. The v4 report refactor is done and its tests pass. This task answers three of its open questions (`docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md`, "Open questions" 1, 3 and 4). It keeps the report contract: field names, routes and the summary stay the same. The only additions are two display fields on each `crop_products` group: `visible_count` and `more_label`.

## Ground rules

- Read `AGENTS.md`, `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md`, `SoilFertilizerGuidance`, `SoilReportTiming`, `SoilTreatmentRecommender`, the report builder that makes `next_steps` and `counts`, and the existing report tests.
- No new tables, columns or migrations. No new packages.
- Keep `engine_version` / snapshot version "4". Saved reports keep their saved snapshot. A saved report shows the new behaviour after the farmer taps **Update report**. Live reports change at once.
- Do not touch the Soil Assessment and Soil Test flows, the problem rules, the treatments themselves, the timeline or other smart actions.
- Use small, readable, named methods. Put limits in one place (a class constant or `config/soil_report.php` if one already exists). Do not commit.

## Step 0: check first and report (no code)

1. **Products:** where `crop_products` is built, and where a fertilizer's nutrient content per nutrient comes from (`fertilizer_nutrients`: the column name and unit).
2. **Urea:** how a fertilizer can be identified as urea **without matching its translated name**. Look for an existing stable field such as a code, slug or key, or a type or category. If no stable identifier exists, **stop and tell me**. Do not guess from the name or the N percentage.
3. **Timing:** how `SoilReportTiming` stores a treatment's column (before sowing / at sowing / after sowing / stage …) and its day count, including the sign convention for before-sowing days. Report how `next_steps` is sorted today.
4. List any other output that uses the same order or product list: `listen_text`, `counts.fertilizers`, summary `counts`, `technical`.

**Wait for my OK.**

## Fix 1: all products, best first (no limit)

- In `fertilizer.crop_products`, each nutrient group returns **all** eligible fertilizers, as today. **Do not add a limit.** Nothing is hidden from the farmer.
- Change only the order: **the highest content of that nutrient first**. If two have the same content, the lower fertilizer id comes first, so the order is stable.
- Only published, eligible products are returned, exactly as today.
- Each group gets one new display field, `visible_count`, set to the smaller of 3 and the number of items. The frontend shows that many first and puts the rest behind "More options". Keep the number 3 in one place (a class constant). This adds a field and changes nothing else.
- Each group also gets `more_label` when it has more items than `visible_count`, for example "See 5 more options" / "और 5 विकल्प देखें" (a new `lang/*/soil_report.php` line with `:count`). Otherwise `more_label` is null.
- `treatment_products` keep their current order and get no `visible_count`. They are the treatment's own linked fertilizers and are usually few.
- `counts.fertilizers` still counts **all** unique fertilizer ids in crop products + treatment products. A product in both is counted once. The report, the summary and `listen_text` must agree.
- `listen_text` reads at most the first `visible_count` names per nutrient, then the `more_label` sentence, so the audio stays short.

## Fix 3: show the urea precautions only when urea is suggested

- `fertilizer.precautions`:
  - `seed_contact`: shown whenever at least one fertilizer is shown, in crop products or treatment products.
  - `urea_moisture`: only when a urea product is shown.
  - `urea_lime`: only when a urea product is shown **and** the report includes a lime treatment. If the existing data has no stable way to know a treatment is lime, show it whenever urea is shown and say so in your report.
- If no product is shown at all, `precautions` is an empty array (the frontend hides the box).
- The order stays the same: urea_lime, seed_contact, urea_moisture.

## Fix 4: next steps in real time order

- `next_steps` must follow the order things happen in the field:
  1. **Before sowing:** the most days before comes first ("5 days before sowing" before "2 days before sowing").
  2. **At sowing.**
  3. **After sowing / by stage:** the fewest days comes first ("10 days after" before "30 days after"). Keep the existing stage order.
  4. **No timing** last.
  5. Ties keep the existing finding order (the problem order).
- Use the stored convention found in Step 0. Do not change what is stored, only the sort.
- Apply the same order wherever next steps are read in sequence: `listen_text` and anything listed in Step 0.
- Do not change the order of `problems` or of the treatments inside a problem.

## Docs and examples

- Update `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md`:
  - the product rule (all products, highest content first, `visible_count` / `more_label`);
  - the precaution rule;
  - the next-step order;
  - mark open questions 1, 3 and 4 as resolved, with one line each.
- Regenerate `docs/soil-report/v7/examples/*.json` (report and summary) so they match.

## Tests (add to the existing report tests)

1. A nutrient with 5 eligible products returns **all 5**, highest content first, with `visible_count: 3` and `more_label` "See 2 more options". A group with 2 items has `visible_count: 2` and `more_label: null`. An equal-content tie uses the lower id first.
2. `counts.fertilizers` equals the unique ids across all crop and treatment products, in the report, the summary and `listen_text`. A product in both is counted once.
3. `treatment_products` are unchanged: no limit and no `visible_count`.
3a. `listen_text` names at most 3 products per nutrient, then reads the more-options line.
4. Precautions:
   - no urea → no urea lines;
   - urea → `urea_moisture` (+ `urea_lime` per the rule);
   - no products → an empty array.
5. Next steps: before-sowing 5 and 2 days, at sowing, after sowing 10 and 30 days, and no timing come out in exactly that order. Ties keep the finding order.
6. A saved report keeps its old snapshot until it is regenerated. Regenerating applies the fixes.
7. The existing 68 report tests still pass.

Run the report test group, then Pint. **Report real results only.**

## Final report

Include:
- the Step 0 answers;
- the files changed;
- how urea (and lime, if found) is identified;
- the before and after of `next_steps` for one example;
- the test results;
- anything you could not do.
