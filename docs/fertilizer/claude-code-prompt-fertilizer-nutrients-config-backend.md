# Claude Code Prompt — Move Fertilizer Nutrient Vocabulary into `config/soil_test.php` (Backend)

**Repo:** `bhoomitraa-backend` · **Date:** 16 December 2026
**Follow:** `AGENTS.md` and `AI_GUIDELINES.md` in this repo.

## 1. Goal

The fertilizer nutrient vocabulary (codes, groups, content units) is hard-coded as constants in `App\Models\FertilizerNutrient` (`CODES`, `CODE_GROUPS`, `GROUPS`, `CONTENT_UNITS`), while every soil test vocabulary lives in `config/soil_test.php`.

Move the fertilizer vocabulary into **`config/soil_test.php` under a new `fertilizers` key**, so every vocabulary lives in one file.

**This is a refactor: no API response, validation result, stored value or behaviour may change.**

## 2. Rules

- **Clean and readable code.** No new classes, services, helpers, traits, enums or packages. Keep `FertilizerNutrient`'s existing public methods (`doseCodes()`, `options()`) and add only the small read methods listed in 3.2.
- **No database changes:** no migration, no table or column change, no data change.
- **Codes never change.** `N`, `P2O5`, `K2O`, `S`, `Ca`, `Mg`, `Zn`, `Fe`, `Mn`, `Cu`, `B`, `Mo`, `Cl`, `Ni` and `OC` are stored in `fertilizer_nutrients`, `soil_test_standard_nutrients` and `fertilizer_recommendation_nutrients`. Keep them, their order and their groups exactly.
- **Labels stay** in `lang/{en,hi}/fertilizers.php`. Do not move or rename any lang key.
- Comments only where a rule is not obvious.
- **Do not commit.**

## 3. Target

### 3.1 Config

Add to `config/soil_test.php`, as its own top-level key (the exact layout may follow the file's existing style):

```php
'fertilizers' => [
    // Display order. Codes are stored in the database: never rename or remove one.
    'nutrients' => [
        'N' => 'primary', 'P2O5' => 'primary', 'K2O' => 'primary',
        'S' => 'secondary', 'Ca' => 'secondary', 'Mg' => 'secondary',
        'Zn' => 'micronutrient', 'Fe' => 'micronutrient', 'Mn' => 'micronutrient', 'Cu' => 'micronutrient',
        'B' => 'micronutrient', 'Mo' => 'micronutrient', 'Cl' => 'micronutrient', 'Ni' => 'micronutrient',
        'OC' => 'organic',
    ],
    'groups' => ['primary', 'secondary', 'micronutrient', 'organic'],
    // Allowed in a product's composition, but not a dose (not in standards or recommendations).
    'non_dose' => ['OC'],
    'content_units' => ['percent_ww', 'percent_wv', 'g_per_l'],
],
```

**Important:** the order of `CODES` today is `N, P2O5, K2O, S, Zn, Fe, Mn, Cu, B, Mo, Cl, Ni, Ca, Mg, OC`. If any output or test depends on that order (for example `options()` or a dropdown), keep today's order in `nutrients` instead of the grouped order shown above. Step 0 decides this.

Update the comment at the top of `config/soil_test.php` with one line saying it also holds the fertilizer nutrient vocabulary, shared by soil test standards, fertilizer composition and fertilizer recommendations.

### 3.2 Model

In `FertilizerNutrient`:
- Remove the constants `CODES`, `CODE_GROUPS`, `GROUPS` and `CONTENT_UNITS`.
- Add only these small static methods, reading the config:
  - `codes()`: the nutrient codes in order;
  - `contentUnits()`: the content unit codes.
- `doseCodes()`: `codes()` minus `non_dose`.
- `options()`: same output as today, reading groups and codes from config.

### 3.3 Callers

Replace every use of the removed constants with the methods above. Known callers:
- `SaveFertilizerNutrientsRequest` (`CODES`, `CONTENT_UNITS`)
- `Account/FertilizerController` (`CODES`)
- `SoilTestStandardController` (`doseCodes()`, unchanged)
- `StoreSoilTestStandardRequest` (`doseCodes()`, unchanged)

Step 0 lists the rest: factories, seeders, resources, tests and lang usage.

## 4. Step 0 — investigate and plan (no code)

Report, with file:line:
1. Every reference to `FertilizerNutrient::CODES`, `CODE_GROUPS`, `GROUPS` and `CONTENT_UNITS` in `app`, `database`, `routes`, `config` and `tests`.
2. Whether any output or test depends on the current order of `CODES` (see the note in 3.1).
3. The current response of `GET /admin/nutrients/options` and every other endpoint that returns nutrient codes, groups or content units. Say whether content units (with labels) are returned anywhere. The frontend needs this answer.
4. Whether the frontend repo (`bhoomitraa-frontend`, read only) hard-codes nutrient codes, groups or content units. List file:line only; do not change it.
5. Where `config/soil_test.php` is cached or read at boot, if anywhere.
6. The plan: changed files, the final config block, and the tests.

**Wait for my OK.**

## 5. Tests

Add to an existing related test file where one fits:
1. Every `parameters.*.nutrient_code` in `config/soil_test.php` is in `fertilizers.nutrients` and not in `non_dose`.
2. Every nutrient's group is in `fertilizers.groups`.
3. Every nutrient code and group has a label in `lang/en/fertilizers.php` and `lang/hi/fertilizers.php`.
4. The code list equals the 15 codes above (guards against an accidental rename or removal).
5. `doseCodes()` is the 14 codes without `OC`.
6. `GET /admin/nutrients/options` returns exactly the same JSON as before the change (capture it in Step 0 and compare).

Existing tests that cover composition saving, standards nutrient links and the account fertilizer filter must pass unchanged.

## 6. Verification

- The full suite: **0 failed, 23 skipped** (the known opt-in database tests).
- Pint on changed files.
- `route:list` unchanged.
- `git status`: no change under `database/`, `composer.*` or `.env*`.

## 7. Final report

- The changed files, each with one line on what changed.
- The final `fertilizers` config block.
- Confirmation that every API response is byte-for-byte the same (point 6 of section 5).
- Frontend findings from Step 0 item 4, for the frontend prompt.
- Test results and a commit message suggestion.
