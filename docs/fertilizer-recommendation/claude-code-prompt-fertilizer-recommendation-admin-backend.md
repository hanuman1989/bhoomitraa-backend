# Claude Code Prompt — Fertilizer Recommendation Admin (Backend)

**Repo:** `bhoomitraa-backend` · **Date:** 16 December 2026
**Follow:** `AGENTS.md` and `AI_GUIDELINES.md`.
**Phase 1 = admin only.** The farmer side (soil report suggestions) is built later with the Soil Report rebuild.
**Design reference:** Design canvas "Create Fertilizer Recommendation (new)".

## 1. Goal

Rebuild the admin Fertilizer Recommendation module (removed on 15 Dec 2026). An admin records, for one crop and context, **how much of each nutrient** to apply:
- a **General** quantity (always required);
- optionally, one quantity per **soil test level** of the nutrient's linked soil test standard (for example Low, Medium, High).

## 2. Rules

- **Clean, readable code.** Thin controllers, Form Requests, API Resources and the existing models. **No new classes, helpers, traits or enums** unless Step 0 shows one is truly needed (for example one service for the save transaction). No packages.
- **No new tables or columns without my approval.** Use `fertilizer_recommendations`, `fertilizer_recommendation_nutrients` and `fertilizer_recommendation_regions`, and any existing variety, season or source pivots. If something cannot be stored, stop and report in Step 0.
- **Single sources:**
  - nutrient codes: `FertilizerNutrient::doseCodes()` (config `soil_test.fertilizers`);
  - soil test levels: `soil_test_standards` → `soil_test_standard_nutrients` → `soil_test_standard_ranges`;
  - labels: lang files (en and hi).
- The backend decides everything (validation, levels, coverage, labels). The frontend only renders.
- Never invent quantities. Seeders must not create recommendation rows.
- **Do not commit.**

## 3. Decisions (do not re-open)

| Topic | Decision |
|---|---|
| Phase | Admin only. No farmer endpoint. |
| General quantity | **Required** for every nutrient added. |
| Levels | Optional. A blank level saves no row (the farmer later gets General). `0` is saved and means "not needed". |
| Where levels come from | The nutrient's linked standard that is `region_scope = all`, `is_active` and `is_verified`. None: only General is allowed, with a reason. More than one: ambiguous, only General. |
| Units | **One quantity unit and one area unit per nutrient**, used by its General and level rows. |
| Regions | **All India, or specific states** (`regions.region_type = state`). No districts. |
| Knowledge source | **Optional**, also for verification. |
| Publication | Saved as not verified and inactive. Verify and Activate are separate actions. Activate requires verified. Any scientific change resets both. |

## 4. Behaviour

### 4.1 Form options — `GET /admin/fertilizer-recommendations/options`

Returns everything the form needs, in one response:
- crops, irrigation conditions, and states (only what the form uses; reuse existing option sources where they exist);
- the quantity and area units allowed for recommendations (from the existing config or lang; Step 0 finds them);
- `nutrients`: every dose code, in config order, with:

```json
{
  "code": "N", "label": "Nitrogen (N)", "group": "primary", "group_label": "Primary",
  "soil_test": {
    "available": true,
    "standard": { "code": "nitrogen_in", "parameter_label": "Nitrogen (N)", "method_label": "Alkaline KMnO₄", "unit_label": "kg/ha" },
    "levels": [ { "status_code": "low", "label": "Low", "light": "red", "range_label": "< 280" } ],
    "reason": null
  }
}
```

  - `levels` follows the standard's range `sort_order`. `light` is the final light (override, else the default).
  - `range_label` is built by the backend from the range's operators and values (for example "< 280", "280–560", "> 560"). One short private method; no helper class.
  - When there is no usable standard: `available: false`, `standard: null`, `levels: []`, and `reason` is a translated sentence:
    - "No soil test standard is linked to {nutrient}."
    - "No active soil test standard for {nutrient}. Use the General quantity only."
    - "More than one All India standard is linked to {nutrient}. Use the General quantity only."

### 4.2 Create and update

- **Applicability:**
  - `crop_id` (required);
  - variety scope (`all` or specific varieties of that crop);
  - season scope (`all` or specific seasons);
  - region scope (`all`, or specific states);
  - irrigation condition (optional);
  - knowledge source (optional).

  Use the existing columns and pivots; Step 0 reports them.
- **Nutrients:** a list, each with `nutrient_code` (a dose code, unique in the recommendation), `unit_code`, `area_unit_code`, `general_quantity` (required, decimal ≥ 0), and `levels` (an object of `status_code → quantity`, optional).
- **Validation:**
  - Every level `status_code` must be a level of that nutrient's usable standard. With no usable standard, any level → 422 with the `reason`.
  - At least one nutrient.
  - Quantities ≥ 0 with the existing decimal precision.
- **Storage:** one General row per nutrient (the existing "general" marker, Step 0 confirms), plus one row per filled level with `soil_status` = status_code and `soil_test_standard_code` = the standard's code (filled by the backend). Every row of a nutrient carries the same unit and area unit.
- **Transaction:** the parent, nutrient rows and pivots are written in one transaction. Update replaces the nutrient rows and pivots of that recommendation.
- **Scientific change:** any change to crop, applicability or nutrient rows resets `is_verified` and `is_active`. Changing only the knowledge source or notes does not. Step 0 lists the exact fields.

### 4.3 Read

- **Detail:** applicability with names, the knowledge source, and per nutrient:
  - unit and area unit;
  - General quantity;
  - `levels` from the **current** standard (so the edit form shows every level, filled or empty);
  - saved level rows, each marked `stale: true` when its status is no longer a level of the current usable standard or its standard code differs.
- **Coverage per nutrient:** `"general_plus": {"filled": 2, "total": 3}`, or "General only".
- **List:** paginated; filters for crop, verification, active and coverage; each row with crop, applicability summary, nutrient count, coverage summary, verified, active and updated date.

### 4.4 Actions

- Verify, unverify, activate, deactivate, duplicate (the copy starts unverified and inactive) and delete.
- **Activate is refused (422)** when not verified, or when another **active** recommendation has exactly the same crop, variety scope, season scope, region scope and irrigation condition (a duplicate). Partial overlaps are allowed and returned as a `warnings` list on activate (the farmer side will pick the most specific later).
- Authorization: the existing admin ability for crop or fertilizer masters (Step 0 confirms which).

### 4.5 Stale rows

On edit, stale rows are returned with `stale: true`. Saving the form without them removes them (they are not part of the submitted levels). Removing only stale rows is **not** a scientific change and does not reset verification.

## 5. Step 0 — investigate and plan (no code)

Report, with file:line or column names:
1. The full columns, keys and indexes of `fertilizer_recommendations`, `fertilizer_recommendation_nutrients` and `fertilizer_recommendation_regions`, and any variety, season or source pivot or column. Can every item in section 4 be stored without a schema change? If not, list exactly what is missing and **stop**.
2. How "General" is stored today (`soil_status` value or null) and the existing unit and area unit codes (config or lang).
3. The existing models (the removed ones were deleted; what is left), migrations' comments about these tables, and the delete guard in `SoilTestStandardController` that reads these tables.
4. Existing option sources for crops, varieties, seasons, states, irrigation conditions and knowledge sources that this module can reuse.
5. The admin ability and route group to use, and the route names.
6. The plan: routes, files to add or change, the response examples (options, detail and list), and the test list.

**Wait for my OK.**

## 6. Tests (Pest, in-memory SQLite)

- **Options:** N with an active verified standard shows its levels with `range_label`; a nutrient with no link, an unverified standard or two linked All India standards shows `available: false` with the right reason; Mo, Cl, Ni, Ca and Mg show General only.
- **Create:**
  - General required;
  - a blank level saves no row; `0` saves a row;
  - a level not in the standard → 422;
  - a level for a nutrient without a usable standard → 422 with the reason;
  - duplicate nutrient → 422;
  - one unit per nutrient on every row;
  - states only (a district → 422).
- **Update:** a scientific change resets verified and active; a notes or source-only change does not; removing only stale rows does not reset.
- **Read:** levels come from the current standard; stale rows flagged; coverage numbers.
- **Actions:** activate needs verified; an exact duplicate active is refused; partial overlap returns warnings; duplicate starts unverified and inactive.
- **Authorization:** guests and farmers are refused.
- **Transactions:** a failure leaves no partial rows.

## 7. Verification

- The full suite: **0 failed, 23 skipped** (plus the new tests).
- Pint on changed files; `route:list` shows only the new routes.
- No change under `database/migrations` unless approved in Step 0.

## 8. Final report

- The changed and new files, each with one line on what changed.
- The final routes and names.
- Full JSON examples: options (one nutrient with levels, one without), detail and list.
- Test results and a commit message suggestion.
