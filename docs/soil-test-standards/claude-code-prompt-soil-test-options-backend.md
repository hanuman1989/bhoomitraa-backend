# Claude Code Prompt — Soil Test Options from Standards (Backend)

**Repo:** `bhoomitraa-backend` · **Date:** 15 December 2026
**Design reference:** Claude Doc "Soil Test dropdowns from standards: flow, UI and code". Its code is a proposal and must be checked against the repo.

## 1. Goal

The Soil Test form's unit, basis and method dropdowns are ordered by the soil test standards, and the default unit comes from them. A new endpoint takes an optional `state_id`, so the same options serve the farmer form and, later, admin screens.

**Config still decides what is allowed.** Standards never add or remove an option; they only set the order and the default unit. Validation does not change.

## 2. Rules

- No new tables, columns or migrations. No new packages.
- **No new classes unless Step 0 shows one is needed.** Put the logic in `app/Services/SoilTest/SoilTestParameters.php`.
- Keep code clean: short methods, early returns, comments only where a rule is not obvious.
- Do not change: validation (`rules()`, `messages()`), `parse()`, `present()`, `ruleStatuses()`, the save, update and files endpoints, the standards admin, or the rules admin.
- **No ranges or levels in the response.** Rating stays a backend job for the future report.
- Development phase: no backward-compatible copy of the old payload is needed.
- **Do not commit.**

## 3. Behaviour

### 3.1 Reference standard (per parameter, first match wins)

1. Active and verified standard whose `region_scope` is `specific` and whose states include `state_id`
2. Active and verified All India standard (`region_scope = all`)
3. Any All India standard, pending included (a default needs no verification)
4. None

If two match at the same step, the lowest `id` wins. When `state_id` is empty, start at step 2.

### 3.2 Each option list

| List | Options (unchanged set) | Order | Default |
|---|---|---|---|
| `units` | `units($code)` from config | reference unit, then units any standard of this parameter uses, then the rest; each group in config order (stable sort) | `default_unit` = reference unit if it is in the list, else the first config unit; `null` for pH (unitless) |
| `basis_options` | `basisOptions($code)` | same rule with `reporting_basis` | **none** |
| `method_options` | `methodOptions($code)` | reference method first | **none** |

- Each option gets `has_standard` (bool): true when any standard of this parameter uses that value.
- **No `default_basis` or `default_method` key.** Basis and method sit behind "More details"; a preselected value would be saved on reports where the lab never wrote it.
- All other keys of `definitions()` stay exactly as they are.

### 3.3 Endpoint

```text
GET /api/account/soil-test/options?state_id={id}   farmer guard
GET /api/admin/soil-test/options?state_id={id}     admin guard (any authenticated admin)
```

- Both routes call **one** controller method. Put it in an existing controller if one fits; Step 0 proposes where.
- `state_id`: `nullable`, an integer, must exist in `regions` **and be a state-level region**. A district or tehsil id → 422. Empty → All India behaviour.
- Response: `{"data": {"parameters": [ ...definitions()... ]}}`.
- Route names follow the repo's convention, for example `account.soil-test.options` and `admin.soil-test.options`.

### 3.4 Remove the old source

Remove the `definitions()` output from `SoilTestSmartActionResource` (today around line 56). The frontend will read options from the new endpoint. Update its tests.

### 3.5 Tidy-up in the same change

- Make `units`, `basisOptions`, `methodOptions`, `unitLabel`, `max` and `valueError` **private** if no caller outside the class remains. The audit found none.
- Extend the class comment: validation rules live here because they use the same registry as the dialog options, and both `StoreSoilTestRequest` and `UpdateSoilTestResultsRequest` use them.
- `standards()` also eager-loads the standard's states, still once per request.
- **`standard_bases` (config):** if Step 0 shows `StoreSoilTestStandardRequest` validates `reporting_basis` against the config lists, replace `standard_bases` in `basisOptions()` with the bases used in the database and remove the config key. Otherwise keep it and report why.

## 4. Step 0 — investigate and plan (no code)

Report, with file:line:

1. The `SoilTestStandard` relation to `soil_test_standard_regions` (name, related key).
2. How a region's level (state, district, tehsil) is stored, for the `state_id` validation.
3. `SoilTestSmartActionResource`: where `definitions()` is sent, the response key, and every test that reads it.
4. Which list `StoreSoilTestStandardRequest` validates `reporting_basis` against (decides 3.5).
5. Existing route groups and naming for account and admin, and which controller should host the one method.
6. All callers of the six methods to be made private.
7. The plan: files to change, the final routes and names, the response example for Phosphorus with no state, and the test list.

**Wait for my OK.**

## 5. Tests (Pest, in-memory SQLite)

- State standard (active, verified) wins over All India.
- No `state_id`: the active, verified All India standard sets the default.
- Only a pending All India standard: it still sets the default.
- A pending state standard does not beat an approved All India one.
- No standard: config order and the first config unit.
- `units`, `basis_options` and `method_options` contain the same set as config, only reordered; `has_standard` is correct.
- No `default_basis` or `default_method` key; pH has empty `units` and `default_unit` null.
- `state_id` that is a district → 422; one that does not exist → 422; empty → 200.
- The farmer route rejects a guest; the admin route rejects a farmer token, and the reverse.
- Building all 12 definitions loads standards and their states without N+1 queries.
- `SoilTestSmartActionResource` no longer contains the definitions.
- A config unit with no standard still saves through `POST …/reports` (validation unchanged).

## 6. Verification

- Full suite: **0 failed**, and 23 skipped (the known opt-in database tests).
- Pint on the changed files.
- `route:list`: only the two new routes added.
- `git status`: no change under `database/migrations`, `composer.*` or `.env*`. `config/soil_test.php` changes only if 3.5 removes `standard_bases`.

## 7. Final report

- Changed files with one line each, and the final routes and names.
- A full response example for Phosphorus with `state_id` empty, and with a state.
- The removed key from `SoilTestSmartActionResource` (for the frontend prompt).
- The `standard_bases` decision and its reason.
- Test results.
