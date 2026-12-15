# Claude Code task: Slim down `GET /api/admin/fertilizer-recommendations/configuration`

**Repos:**
- **Backend:** `bhoomitraa-backend`. All changes are here.
- **Frontend:** `bhoomitraa-frontend`. Read it to confirm usage; change only types if needed.

## Why

The configuration response returns the same soil-test standard data in 8 different shapes. The admin form now reads only two of them:

| Field | Keep? | Reason |
|---|---|---|
| `nutrient_codes` | ✅ Keep | Fills the Nutrient dropdown, including General-only nutrients |
| `resolved_standard_by_nutrient` | ✅ Keep, **slimmed** | The form reads only `[code].soil_test` (levels, or the reason it is unavailable) |
| `soil_test_standards` | ❌ Remove | Flat list; no reader |
| `soil_test_standards_catalog` | ❌ Remove | local/testing diagnostic; no reader |
| `soil_test_standards_by_nutrient` | ❌ Remove | A duplicate of the resolved standard; no reader |
| `default_standard_code_by_nutrient` | ❌ Remove from the **response** | Used only inside Laravel; keep it as an internal variable if needed |
| `soil_statuses_by_nutrient` | ❌ Remove | The form builds inputs from `soil_test.levels` |
| `soil_test_nutrient_codes` | ❌ Remove | The form uses the full `nutrient_codes` list |

**Goal:** a smaller and clearer response, with **no change in behaviour**. Validation, standard resolution and the farmer report keep working exactly as today.

## 1. Ground rules

- Remove fields from the **response** only. Keep internal logic: resolving one standard per nutrient, validation, `standardFor`, `soilTestFor`, and so on.
- **Do not change `/api/admin/fertilizer-recommendations/options`** (or whichever endpoint shares the response builder) for its other consumers. In particular, the fertilizer composition editor uses a **broader** `nutrient_codes` list there; it must stay identical.
- No change to any other configuration field (crops, varieties, seasons, regions, units, coverage options, and so on) unless Step 0 proves a field unused **and** I approve.
- Clean, readable code. Delete dead helpers that only built the removed fields. No new classes.
- Do not commit. Report real results only.

## 2. Step 0: verify, then report (no code)

1. **Every reader of each of the 8 fields**, in both repos: grep the backend (controllers, resources, services, tests, docs) and the frontend (`src/`, tests, types). Give file:line for each hit, or "none".
2. **The shared response builder:** which endpoints use it (configuration, `/options`, any other), and which fields each endpoint's **frontend** consumer reads. Show how `nutrient_codes` differs between configuration and `/options` today.
3. **`resolved_standard_by_nutrient[code]`:** list its current keys (e.g. `nutrient_code`, `standard_code`, `available`, `unavailable_reason_code`, `unavailable_reason`, `standard`, `soil_test`), and which of them any client reads. The frontend now uses `soil_test.reason`; confirm nothing reads the parent-level reason or standard.
4. **Other API clients:** any other consumer of this endpoint (another app, scripts, Postman collections or docs in the repo). If none exists in the two repos, say so.
5. **Which backend tests assert the fields to be removed** (file:line).
6. Any other field in the configuration response with **no reader at all**. List only; do not remove without approval.

**Wait for my OK.**

## 3. Change (after approval)

### Backend
- **Configuration response:** return only `nutrient_codes` and a slim `resolved_standard_by_nutrient` (plus the other, non-soil-test fields that stay):
  ```json
  "resolved_standard_by_nutrient": {
    "Zn": {
      "nutrient_code": "Zn",
      "soil_test": {
        "available": true,
        "standard": {"code": "zinc_in", "parameter_label": "...", "method_label": "...", "unit_label": "..."},
        "levels": [ ... ],
        "reason": null
      }
    }
  }
  ```
  - The parent keeps only `nutrient_code` and `soil_test`. Drop parent keys that duplicate `soil_test`, **only if Step 0 confirms that no client reads them.**
  - `soil_test.reason` keeps the same text and the nutrient-specific messages as today. Keep `unavailable_reason_code` inside `soil_test` (as `reason_code`) if the frontend or tests need the code. Otherwise drop it.
- **Remove** the 6 fields from the response, and delete the private helpers used only to build them.
- **`/options` and the shared builder:** unchanged output. If the builder is shared, split it with one small parameter or method so each endpoint returns exactly what it returns today (`/options`) or the slim shape (configuration). **No duplicated code.**
- **Keep** `default_standard_code_by_nutrient` and similar maps as **internal** variables wherever Laravel still needs them (e.g. for `soil_test_based_available`, if that field stays).

### Frontend
- Remove the 6 fields (and any unused parent keys) from the configuration **types**.
- No UI change. If Step 0 finds a reader that was missed, stop and report instead.

### Docs
Update `SOIL_TEST_STANDARDS.md` (Fertilizer Recommendation configuration section) with the new slim example, and add a short "Removed fields" note.

## 4. Tests

**Backend:**
- Update the tests that asserted the removed fields. Assert they are **absent** from configuration.
- Assert the slim `resolved_standard_by_nutrient` shape for:
  - N: 3 levels;
  - Zn: active, 6 levels;
  - an unavailable nutrient, for each reason (no standard, not verified, inactive, ambiguous).
- Assert `/options` output is **unchanged**: snapshot the keys and the `nutrient_codes` list before and after.
- Store and update validation still pass unchanged, including the default standard fill and the "No active soil test standard for Zn…" refusal.
- Soil report and soil test standards tests still pass.

**Frontend:** `npx tsc --noEmit`, the Fertilizer Recommendation node tests and `npm run build`.

Run Pint. Report the full backend suite (new failures only; known baseline failures excluded).

## 5. Final report

- Step 0 answers (readers per field, the shared builder, other clients).
- The response **before and after** for one nutrient (Zn), and the approximate size reduction of the full configuration response (bytes or keys).
- Files changed; test results; anything left in place and why.
