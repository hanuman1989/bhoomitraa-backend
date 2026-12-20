# Claude Code Prompt — Soil Test Standards: Clarity and Cleanup Audit (Backend + Frontend)

**Repos:** `bhoomitraa-backend`, then `bhoomitraa-frontend` · **Date:** 15 December 2026
**Run after:** the Soil Test options work is committed.

## 1. Goal

Soil Test Standards are the base for the rebuilt soil report and fertilizer recommendation. Their code must have **one clear source for every concept, clear names, no dead code and up-to-date docs**, so nobody has to guess where a value comes from.

This is an **audit first**. Nothing changes until I approve the plan.

## 2. Rules

- No new tables, columns or migrations. No new packages. No new classes unless Step 0 shows one is needed.
- No behaviour change for farmers or admins unless I approve it.
- Clean, readable code: short methods, clear names, comments only where a rule is not obvious.
- Keep en/hi translation parity.
- **Do not commit.**

## 3. Known confusion points to check

Each point: report what the code does today, with file:line, and propose the clearest fix.

1. **Two basis lists in config:** `parameters.{code}.basis` (what a lab may write) and `parameters.{code}.standard_bases` (what standards may use). `basisOptions()` merges both for farmers; the standards admin validates against `standard_bases`. Are the names and comments clear enough? Should they become one list, or stay two with clearer names and a short comment?
   - **The basis list mixes two ideas.** Phosphorus offers "Available P" (which fraction was extracted) next to "P (elemental)" and "P₂O₅" (which chemical form the value is written in; a P₂O₅ value is about 2.29 times the P value). A report often states both ("Available P₂O₅"), but the farmer can pick only one. Report how each parameter's list mixes extraction and form, and propose a clearer model. Do not change behaviour without my OK.
   - **pH "In water"** does not record the soil:water ratio (1:2.5, 1:2, 1:5), which changes the value slightly. Report whether the standards and labs need it.
2. **Methods:** the vocabulary (labels, aliases) is in config or lang, while farmer method options come from the `test_method` values of the standards. Is the path from a lab's written method to a standard (via aliases) written down in one place?
3. **Nutrient link:** config `parameters.{code}.nutrient_code` (an admin suggestion) versus `soil_test_standard_nutrients` (the real link). Is it clear in the code and the admin UI which one counts? Is the config key still needed?
4. **Status colours:** config `statuses.{code}.light` (default) versus `soil_test_standard_ranges.light_override`. Is the rule "override wins, else the default" in one place?
5. **Verification and activation:** `is_verified`, `is_active`, and "a scientific edit resets both". Is the list of scientific fields defined once, and used by both the backend and the frontend warning?
6. **Region scope:** `region_scope` (`all` or `specific`) plus `soil_test_standard_regions`. Are mismatches (a `specific` standard with no state, or `all` with states) rejected?
7. **Dead code after the removal:** model methods, scopes, casts, resource fields, request rules, lang keys and frontend types or components that nothing uses any more.
8. **Naming:** classes, methods and response keys that still say "report", "impact", "level" or "recommendation" in a way that no longer matches what they do.
9. **Docs:** `docs/soil-test-standards/SOIL_TEST_STANDARDS.md` in both repos, `SMART_ACTIONS.md`, and `AGENTS.md` and `AI_GUIDELINES.md` where they mention standards. List every outdated sentence (soil report, impact, fertilizer recommendation levels, classifier).
10. **Seeder:** `SoilTestStandardSeeder` creates only missing codes, with N and K active and 10 pending. Confirm this is still true and documented.
11. **Frontend:** the standards admin pages and the Soil Test form. Are there local copies of parameter, unit, basis, method or status lists that should come from the API?

## 4. Step 0 — what to post

1. A table for points 1–11: today (file:line) · problem · proposed fix · behaviour change? (yes/no) · risk.
2. **"Where each concept lives":** one table, one row per concept (parameter, unit, basis, method, method alias, status, light, nutrient link, region, verification), with its single source and every reader.
3. The list of dead code to delete.
4. The doc changes, as exact old and new sentences.
5. Decisions you need from me, with your recommendation for each.

**Wait for my OK.**

## 5. After my OK

- Apply only the approved items.
- **Backend:** full suite with 0 failed and 23 skipped; Pint on changed files; `route:list` unchanged unless approved.
- **Frontend:** tsc, ESLint and Prettier on changed files, `node --test` with 0 failures, `npm run build`, en/hi parity.
- **Final report:** the changed files, the final "where each concept lives" table, the doc changes, test results, and a commit message suggestion.
