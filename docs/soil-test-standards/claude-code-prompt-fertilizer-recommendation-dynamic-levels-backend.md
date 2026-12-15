# Claude Code task (Backend): Fertilizer Recommendation, one quantity per soil test level

**Repo:** `bhoomitraa-backend`. Soil Test Standards are done; read `docs/soil-test-standards/SOIL_TEST_STANDARDS.md` first.

## Goal

Today a Fertilizer Recommendation nutrient can only hold soil-test quantities for **Low / Medium / High**. Standards now have their own levels. Micronutrients (S, Zn, Fe, Cu, Mn, B) have 6 levels: acute_deficient, deficient, latent_deficient, marginally_sufficient, adequate, high.

Make the recommendation hold **one quantity per level of the nutrient's linked standard**, plus the General quantity. Also warn the admin when a change to a standard affects recommendations.

## 1. Ground rules

- Clean, readable code that follows the existing Fertilizer Recommendation code.
- **No new tables or columns** unless Step 0 proves one is needed (ask first).
  - `fertilizer_recommendation_nutrients` already has `soil_status`, `soil_test_standard_code`, `recommended_quantity`, `unit_code`, `area_unit_code`, and is unique on parent + nutrient + status.
- No new classes unless needed. Put logic in the existing model, service and controller methods.
- Keep the response shapes the frontend uses today; only **add** fields.
- Development phase: no data migration for old rows; there are no old rows.
- Do not commit. Report real results only.

## 2. Step 0: read, then report (no code)

Read the Fertilizer Recommendation module:
- the model and `FertilizerRecommendationNutrient` (`availableStandards`, `standardFor`, `standardError`);
- the controller (`configurationData`, `standardOptions`, store, update, verify, activate, and the 409 rule for recommendations farmers use);
- the request and resource;
- `SoilFertilizerGuidance` (`soilTestRow`, `testedNutrients`);
- `SoilTestStandardService` and the controller (update, unverify, deactivate, delete).

**Report:**
1. Where Low / Medium / High is still hard-coded (validation, configuration data, resource, guidance, tests, lang), with file:line.
2. Whether `soil_status` already accepts the 6 micronutrient levels end to end (save → farmer report), or exactly what blocks it.
3. What `configurationData` / `standardOptions` returns today for each nutrient.
4. How the farmer report matches a lab result to a row today (parameter + status), and whether a 6-level nutrient already works.
5. The smallest set of changes to reach the goal.

**Wait for my OK.**

## 3. Configuration for the admin form

In the existing configuration and standard options response, for each nutrient (N, P2O5, K2O, S, Zn, Fe, Cu, Mn, B, …) add:

```json
{
  "nutrient_code": "Zn",
  "soil_test": {
    "available": true,
    "standard": {"code": "zinc_in", "parameter_label": "Zinc (Zn)", "method_label": "DTPA extraction", "unit_label": "mg/kg"},
    "levels": [
      {"status_code": "acute_deficient", "name": {"en": "Acute deficient", "hi": "…"}, "light": "red", "range_label": "≤ 0.3"},
      {"status_code": "deficient", "name": {"en": "Deficient", "hi": "…"}, "light": "red", "range_label": "> 0.3 and ≤ 0.6"}
    ],
    "reason": null
  }
}
```

- `standard`: the **active, verified All India** standard linked to the nutrient (the current rule).
- `levels`: that standard's ranges in `sort_order`, with the status name, the final light, and a short range label built from the operators.
- When there is none: `available: false`, `standard: null`, `levels: []`, and `reason` set to one of:
  - "No soil test standard is linked to Zn."
  - "The Zn standard is not active."
  - "The Zn standard is not verified."

  The admin then fills only the General quantity.

## 4. Save and validate (store and update)

For each nutrient:
- **General row** (`soil_status` null): as today.
- **Soil-test rows:**
  - `soil_status` must be one of the linked standard's `levels`;
  - one row per level at most;
  - quantity is a decimal ≥ 0, where `0` means "not needed";
  - unit and area unit follow the existing rules;
  - `soil_test_standard_code` is filled by the backend with the linked standard's code (current behaviour).
- **Blank levels are allowed:** the admin may fill some levels and leave others empty. Do not save rows for empty levels.
- If the nutrient has no available standard, soil-test rows are refused with the `reason` above (current behaviour).
- Keep the existing rule: changing quantities on a recommendation that farmers already use is a scientific change (the 409 rule). Do not weaken it.

## 5. Read (resource)

Per nutrient, return:
- the General row;
- the soil-test rows, **ordered by the standard's level order**, each with `status_code`, the status name, light and quantity;
- `levels` (as in section 3), so the edit form shows a column for every level, filled or empty.

**Stale rows:** a saved row whose `soil_status` is no longer a level of the linked standard, or whose `soil_test_standard_code` is not the current linked code. Return it with `stale: true` and a message such as "This level is no longer in the Zn standard. Review it." Never a 500. Updating the recommendation without that row removes it.

## 6. Farmer report

Confirm, and test, that a lab result rated `deficient` by `zinc_in` uses the recommendation's `deficient` Zn quantity.
- Match by `parameter_code` + `status_code`, the current rule.
- No row for that level → the General quantity (with `basis: general`).
- An explicit 0 → "Not needed".

The same must work for a state standard, e.g. a Rajasthan Zn standard with the same level codes.

## 7. Impact warnings for Soil Test Standards

When an admin changes a standard, recommendations can lose their soil-test quantities. Tell the admin first.

1. **New endpoint** `GET /admin/soil-test-standards/{id}/impact`, under the same middleware:
   ```json
   {
     "recommendations": 4,
     "active_recommendations": 3,
     "items": [{"id": 12, "crop": "Wheat", "nutrients": ["N"], "is_active": true}],
     "levels_in_use": ["low", "medium", "high"]
   }
   ```
   - It counts recommendations whose soil-test rows use this standard's code.
   - Show at most 20 items, plus the total.
2. **Write responses:** update, unverify, deactivate, and delete when it is allowed include `impact` (the same shape) in their response or warnings.
   - On update, if a level used by recommendation rows was **removed** from the ranges, add a warning: "Levels removed that recommendations still use: medium (3 recommendations). Their rows will show as stale."
3. **Do not block** these actions. Only warn. Delete keeps its current block (in use → 422).

## 8. Lang

Level names come from the existing status names (en/hi). Add only the new messages (reasons, stale, impact) to the existing lang files, in en and hi.

## 9. Tests

- **Configuration:** Zn returns 6 levels in order, with lights and range labels; N returns 3; no standard, inactive and unverified each give the right `reason`.
- **Store and update:**
  - Zn with 6 levels saves;
  - an unknown level → 422;
  - a duplicate level → 422;
  - blank levels are not saved;
  - 0 is saved as "not needed";
  - no standard → 422 with the reason;
  - the 409 rule is unchanged.
- **Resource:** rows in level order; a stale row is flagged, not a 500.
- **Farmer report:** Zn `deficient` → the deficient quantity; a missing level → General; 0 → Not needed; a state standard with the same codes works.
- **Impact:** the counts and items are correct; update warns about removed levels in use; unverify and deactivate include impact; delete in use is still 422.
- The existing Fertilizer Recommendation, soil report and soil test standards tests still pass.

Run those test files and Pint; report the full suite separately (new failures only).

## 10. Docs and final report

- Update `SOIL_TEST_STANDARDS.md` (impact) and the Fertilizer Recommendation docs (levels from the standard, stale rows, the configuration shape) with one request and response example each.
- **Final report:**
  - the Step 0 answers;
  - files changed;
  - an example configuration for Zn;
  - an example impact response;
  - test results;
  - deviations.
