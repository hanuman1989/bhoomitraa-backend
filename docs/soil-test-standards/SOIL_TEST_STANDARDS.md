# Soil test standards

A soil test standard says how a lab value of one parameter is rated: for which unit, reporting basis, test method and region, and which value range gives which status (Low, Medium, High, …). Standards are database rows, managed by admins through the API below. The soil test classifier, the Soil Health Report and fertilizer recommendations read them from the database.

The registry of parameters, methods and statuses (what a standard may use) stays in `config/soil_test.php`. Standards do not repeat it. Which nutrient a standard rates is not config: it is the standard's links in `soil_test_standard_nutrients`.

## Tables

| Table | Holds |
| --- | --- |
| `soil_test_standards` | One standard: `code` (unique), `parameter_code`, `unit_code`, `reporting_basis`, `test_method` (nullable until verification), `region_scope` (`all` or `specific`), `knowledge_source_id` (nullable), `review_notes`, `is_verified`, `is_active` |
| `soil_test_standard_ranges` | The ranges of a standard: `status_code` (unique per standard), `min_value` / `min_operator` (`>`, `>=`), `max_value` / `max_operator` (`<`, `<=`), `light_override` (`red`, `amber`, `green`, `grey`), `sort_order`. Values are `decimal(14,4)`; a missing bound is open |
| `soil_test_standard_regions` | The states of a `specific` standard. An `all` (All India) standard has no rows |
| `soil_test_standard_nutrients` | The fertilizer nutrient codes (`N`, `P2O5`, `K2O`, …) a standard rates for fertilizer recommendations |

Ranges, regions and nutrients are deleted with their standard. A knowledge source in use cannot be deleted.

## Config (`config/soil_test.php`)

Config holds app settings and the fixed vocabulary that code and validation rely on. Data an admin manages (standards, their ranges, states and nutrient links) is in the database.

Each parameter lists what its standards may use:

- `group`, `icon`, `symbol`: how the farmer's soil test form shows the parameter.
- `units`, `basis`, `standard_bases`, `max`: allowed unit and reporting basis codes, and the highest value.
- `methods`: allowed test method codes.
- `statuses`: the status set of the parameter. Nutrients use `low`, `medium`, `high`; micronutrients add the ICAR six-class set (`acute_deficient` … `high`); pH and EC have their own sets. A range may only use its parameter's statuses, and together they are the allowlist of recommendation row statuses. The levels offered per nutrient come from its linked standard's ranges.
- `nutrient_code`: the fertilizer nutrient the parameter usually measures (`N` for nitrogen, `P2O5` for phosphorus, …), or `null` for soil properties (pH, EC, organic carbon). **It is used in the standards admin only**: the suggested link ("Matches this parameter"), the rule that pH, EC and organic carbon take no nutrients, and the mismatch warning. Nothing at runtime reads it: the recommendation form and the farmer report find a nutrient's standard, and so its lab parameter, through the database links.

Top level:

- `methods`: `code => [label, aliases]`. A lab report's method text matches a standard by its code or any alias.
- `statuses`: `code => [light, order]`. The light is the default tile colour of the status; a range's `light_override` replaces it.
  pH: extremely/strongly acidic and strongly alkaline red, moderately acidic/alkaline amber, slightly acidic and neutral green. EC: non-saline and very slightly saline green, slightly saline amber, moderately/strongly saline red.
- `lights`: `red`, `amber`, `green`, `grey`.
- `max_value`, `max_decimals`: limits of a lab value.
- `files`, `notes_max_length`, `history_per_page`, `idempotency_hours`: soil test upload and history settings. (Report extraction has its own `config/soil_test_extraction.php`.)

Status and unit names are in `lang/{en,hi}/soil_test.php` under `statuses` and `units`; there is no separate unit list in config.

## Code

Laravel creates the code when a standard is created; it never changes.

`{parameter}[_{method}]_{region}`

- `{method}` only when the parameter allows more than one method (phosphorus: `olsen`, `bray_1`).
- `{region}` is `in` for All India, the state's slug for one state, or the first state's slug (by English name) plus `_plus{n}` for `n` more states.
- A taken code gets `_2`, `_3`, …

Examples: `nitrogen_in`, `phosphorus_olsen_in`, `nitrogen_rajasthan`, `nitrogen_gujarat_plus2`, `nitrogen_in_2`.

## Which standard rates a value

`SoilTestClassifier::classify()` loads all standards once per request and picks one for each confirmed result:

1. Only verified and active standards of the result's parameter.
2. The result must match the standard's unit, reporting basis and method (code or alias). The first mismatch is the reason (`unit_mismatch`, `basis_mismatch`, `method_mismatch`).
3. Region: a `specific` standard whose states include the farm's state wins over the All India standard. A farm without a known state uses All India.
4. No standard left: `not_applicable`. More than one: `ambiguous`.
5. The range holding the value gives the status. A value in a gap between ranges is unclassified with reason `gap`; a qualified value (`<`, `>`) that crosses a boundary is `crosses_boundary`.

A rated result keeps `standard_code` and the matched `range` (bounds and light). The report snapshot also keeps the definition of each standard used, so a saved report keeps its level and range after an admin edits the standard.

## Saving

- Create and update write the standard, its ranges, regions and nutrients in one transaction.
- A new standard is unverified and inactive.
- `parameter_code` cannot change after creation.
- A scientific change (unit, basis, method, region scope or states, nutrients, a range value, operator or light) makes the standard unverified and inactive again. Notes and the knowledge source do not.
- Validation (422): every value must be allowed for the parameter in the config; a range needs at least one bound; each value comes with its operator; the minimum is below the maximum (equal only with `>=` and `<=`); ranges may not overlap; a `specific` standard needs at least one state (region type `state`); an `all` standard has none; a soil property takes no nutrients; unknown fields are refused.

## Verify and activate

- **Verify** needs a test method and at least one range, with no range errors.
- **Unverify** also deactivates.
- **Activate** needs a verified standard and no other active standard for the same parameter, method and region: both All India, or both specific with a shared state. Deactivate the other one first.
- **Delete** needs an inactive standard that no fertilizer recommendation row names.

Every route needs an admin token (`auth:admin`, `abilities:admin`, `admin.active`) and the `manage-crops` ability.

## Warnings

Create and update responses carry `data.warnings`, notes that do not block saving:

- `Gap between 280 and 300: a value there stays unclassified.`
- `Nutrient K2O is not this parameter's own nutrient (N).`
- `Active standard nitrogen_in covers the same parameter, method and region. Only one can be active.`
- On update: `Levels removed that recommendations still use: medium (3 recommendations). Their rows will show as stale.` Only levels this update removes are named.

Update, unverify and deactivate also carry `data.impact`; see [Impact](#impact). Nothing is blocked by it.

## Fertilizer recommendations

A recommendation holds, per nutrient, a General quantity and **one quantity per level of the nutrient's linked standard**: the active, verified All India standard linked to the nutrient through `soil_test_standard_nutrients`. N, P2O5 and K2O have the levels low, medium and high; S, Zn, Fe, Cu, Mn and B have acute_deficient, deficient, latent_deficient, marginally_sufficient, adequate and high. The allowed statuses come from `config/soil_test.php` (`parameters.*.statuses`); there is no separate list. Level names come from `lang/*/soil_test.php` (`statuses`), the only source of status names.

- **Configuration.** `GET /api/admin/fertilizer-recommendations/configuration` (and `/options`) gives each dose nutrient in `resolved_standard_by_nutrient.{code}`, which has only `nutrient_code` and `soil_test`: the standard, its levels in `sort_order` (name in en/hi, final light, range label), or `available: false` with the reason. The admin then fills only the General quantity. Both endpoints return the same keys; only `nutrient_codes` differs: `/configuration` lists the 14 dose nutrients and `/options` all 15, with `OC`, for the fertilizer composition editor.
- **Save.** A soil-test row's `soil_status` must be a level of the linked standard, once per nutrient. Its quantity is a decimal ≥ 0; `0` means "not needed". A level sent with `recommended_quantity` null or empty is not saved, and a saved row sent blank is removed. The General quantity stays required. `soil_test_standard_code` may be left out: the backend fills in the linked code. Without a usable standard, soil-test rows are refused (422 on `nutrients.{n}.soil_test_standard_code`) with the reason. Changing a quantity of a recommendation farmers use is still refused with 409.
- **Read.** The `nutrients` list is unchanged, and each row adds `status_code`, `status_name`, `light`, `stale` and `stale_message`. `nutrient_groups` lists, per nutrient, the General row, the soil-test rows in the standard's level order, `levels` and `soil_test`, so the edit form shows a column for every level, filled or empty.
- **Stale rows.** A saved row whose level is no longer in its standard, whose standard cannot be used now, or whose code is not the linked one, is returned with `stale: true` and a message, never an error. It sorts last. An update without that row removes it.
- **Farmer report.** A nutrient's lab parameter is the parameter of its linked All India standard (the same standard the admin form uses, from `soil_test_standard_nutrients`; config is not read). A lab result of that parameter is matched to a row by status: the row's standard must belong to the parameter and its status must equal the result's status. A result rated `deficient` by a Rajasthan Zn standard uses the recommendation's `deficient` Zn row, even though the row names `zinc_in`. No row for the level: the General row (`basis: general`, reason `no_status_row`). An explicit `0`: "Not needed". A row whose code no standard has any more is never matched (reason `retired_standard`). A nutrient without an active, verified All India standard linked to it (unlinked, inactive, unverified, or two linked) uses its General row (reason `no_linked_standard`). A nutrient the soil test measured but the recommendation has no row for is listed as unavailable only while its standard is linked to it. A saved report keeps what it showed until it is updated.

**Soil-test quantities for a nutrient need its All India standard to be active and verified. A state standard only changes how a farmer's value is rated; quantities still come from the recommendation rows.**

Reasons, per nutrient:

| Code | Message |
|---|---|
| `no_association` | No soil test standard is linked to Zn. |
| `ambiguous_association` | More than one active All India standard is linked to Zn. |
| `not_verified` | The Zn standard is not verified. |
| `inactive` | The Zn standard is not active. |

Configuration for Zn (shortened):

```http
GET /api/admin/fertilizer-recommendations/configuration
```

```json
{
  "status": true,
  "data": {
    "resolved_standard_by_nutrient": {
      "Zn": {
        "nutrient_code": "Zn",
        "soil_test": {
          "available": true,
          "standard": { "code": "zinc_in", "parameter_label": "Zinc (Zn)", "method_label": "DTPA", "unit_label": "mg/kg" },
          "levels": [
            { "status_code": "acute_deficient", "name": { "en": "Acute deficient", "hi": "गंभीर कमी" }, "light": "red", "range_label": "≥ 0 and ≤ 0.3" },
            { "status_code": "deficient", "name": { "en": "Deficient", "hi": "कमी" }, "light": "red", "range_label": "> 0.3 and ≤ 0.6" },
            { "status_code": "latent_deficient", "name": { "en": "Latent deficient", "hi": "छिपी कमी" }, "light": "amber", "range_label": "> 0.6 and ≤ 0.9" },
            { "status_code": "marginally_sufficient", "name": { "en": "Marginally sufficient", "hi": "सीमांत पर्याप्त" }, "light": "amber", "range_label": "> 0.9 and ≤ 1.2" },
            { "status_code": "adequate", "name": { "en": "Adequate", "hi": "पर्याप्त" }, "light": "green", "range_label": "> 1.2 and ≤ 1.8" },
            { "status_code": "high", "name": { "en": "High", "hi": "अधिक" }, "light": "green", "range_label": "> 1.8" }
          ],
          "reason": null
        }
      },
      "Fe": { "nutrient_code": "Fe", "soil_test": { "available": false, "standard": null, "levels": [], "reason": "The Fe standard is not verified." } }
    },
    "nutrient_codes": [{ "value": "N", "label": "Nitrogen (N)", "group": "primary", "group_label": "Primary" }, "..."],
    "...": "coverage_options, variety_scopes, season_scopes, region_scopes, irrigation_conditions, unit_codes, area_unit_codes, nutrient_groups, nutrients_by_group"
  },
  "pagination": null,
  "message": "Fertilizer recommendation configuration retrieved successfully."
}
```

**Removed fields.** `/configuration` and `/options` no longer return `soil_test_standards`, `soil_test_standards_catalog`, `soil_test_standards_by_nutrient`, `default_standard_code_by_nutrient`, `soil_statuses_by_nutrient`, `soil_test_nutrient_codes`, `soil_test_based_available` or `soil_test_based_unavailable_reason`. `resolved_standard_by_nutrient.{code}` no longer has `standard_code`, `available`, `unavailable_reason_code`, `unavailable_reason` or `standard`: read `soil_test` instead (`soil_test.standard.code`, `soil_test.available`, `soil_test.reason`). A nutrient's statuses are General plus `soil_test.levels[].status_code`. Standard resolution, validation (including the default standard code filled in on save) and the farmer report are unchanged.

Save Zn with some levels blank:

```http
POST /api/admin/fertilizer-recommendations
```

```json
{
  "crop_id": 4, "variety_scope": "all", "season_scope": "all", "region_scope": "all", "irrigation_condition": null,
  "nutrients": [
    { "nutrient_code": "Zn", "soil_status": "general", "recommended_quantity": "5", "unit_code": "kg", "area_unit_code": "ha" },
    { "nutrient_code": "Zn", "soil_status": "deficient", "recommended_quantity": "8", "unit_code": "kg", "area_unit_code": "ha" },
    { "nutrient_code": "Zn", "soil_status": "latent_deficient", "recommended_quantity": null, "unit_code": "kg", "area_unit_code": "ha" },
    { "nutrient_code": "Zn", "soil_status": "adequate", "recommended_quantity": "0", "unit_code": "kg", "area_unit_code": "ha" }
  ]
}
```

The response (201) saves three rows; `latent_deficient` is not saved. In `data.nutrient_groups`:

```json
[{
  "nutrient_code": "Zn", "nutrient_label": "Zinc (Zn)",
  "general": { "id": 51, "soil_status": "general", "recommended_quantity": "5.0000", "status_name": { "en": "General", "hi": "सामान्य" }, "light": null, "stale": false, "stale_message": null, "...": "" },
  "soil_test_rows": [
    { "id": 52, "soil_status": "deficient", "soil_test_standard_code": "zinc_in", "recommended_quantity": "8.0000", "status_code": "deficient", "status_name": { "en": "Deficient", "hi": "कमी" }, "light": "red", "stale": false, "stale_message": null, "...": "" },
    { "id": 53, "soil_status": "adequate", "soil_test_standard_code": "zinc_in", "recommended_quantity": "0.0000", "status_code": "adequate", "light": "green", "stale": false, "...": "" }
  ],
  "levels": ["the six levels, as in the configuration"],
  "soil_test": { "available": true, "...": "as in the configuration" }
}]
```

A stale row reads, for example, `"stale": true, "stale_message": "This level is no longer in the Zn standard. Review it."`, or `"This row uses zinc_in, which is no longer the Zn standard. Review it."`.

## Seeded standards

`SoilTestStandardSeeder` adds the 12 All India standards that were in the old config files: `nitrogen_in`, `phosphorus_olsen_in`, `potassium_in`, `organic_carbon_in`, `sulphur_in`, `zinc_in`, `iron_in`, `copper_in`, `manganese_in`, `boron_in`, `soil_ph_in`, `electrical_conductivity_in`. Only `nitrogen_in` and `potassium_in` are verified and active. The old source text is in `review_notes`; `knowledge_source_id` is empty until an admin links a knowledge source. The seeder only creates a code that does not exist yet: running it again never updates or deletes an existing standard, so admin changes to its ranges, regions, nutrient links, source and flags stay. A deleted seeded code is created again.

## API

Base path: `/api/admin/soil-test-standards`. Responses use the standard envelope: `status`, `data`, `pagination`, `message` (and `errors` on 422).

| Method | Path | Does |
| --- | --- | --- |
| GET | `/` | List. Filters: `parameter_code`, `region_id`, `status` (`active`, `inactive`, `verified`, `unverified`), `search` (code), `page`, `per_page` (max 100) |
| GET | `/options` | Parameters with their units, bases, methods, statuses and nutrient; methods; statuses with names and lights; lights; region scopes; states; nutrients; knowledge sources |
| POST | `/` | Create |
| GET | `/{id}` | Show |
| PUT/PATCH | `/{id}` | Update (whole standard, ranges replaced) |
| DELETE | `/{id}` | Delete |
| POST | `/{id}/verify` | Verify |
| POST | `/{id}/unverify` | Unverify (and deactivate) |
| POST | `/{id}/activate` | Activate |
| POST | `/{id}/deactivate` | Deactivate |

### Create

```http
POST /api/admin/soil-test-standards
```

```json
{
  "parameter_code": "nitrogen",
  "unit_code": "kg_ha",
  "reporting_basis": "available_n",
  "test_method": "alkaline_permanganate",
  "region_scope": "specific",
  "region_ids": [12],
  "nutrient_codes": ["N"],
  "knowledge_source_id": 3,
  "review_notes": "Rajasthan state lab norms, 2024.",
  "ranges": [
    { "status_code": "low", "min_value": null, "min_operator": null, "max_value": "250", "max_operator": "<" },
    { "status_code": "medium", "min_value": "250", "min_operator": ">=", "max_value": "500", "max_operator": "<=" },
    { "status_code": "high", "min_value": "500", "min_operator": ">", "max_value": null, "max_operator": null, "light_override": null }
  ]
}
```

`201 Created`:

```json
{
  "status": true,
  "data": {
    "id": 13,
    "code": "nitrogen_rajasthan",
    "parameter_code": "nitrogen",
    "parameter_label": "Nitrogen (N)",
    "unit_code": "kg_ha",
    "unit_label": "kg/ha",
    "reporting_basis": "available_n",
    "reporting_basis_label": "Available N",
    "test_method": "alkaline_permanganate",
    "test_method_label": "Alkaline permanganate",
    "region_scope": "specific",
    "regions": [{ "id": 12, "name": "Rajasthan" }],
    "nutrient_codes": ["N"],
    "ranges": [
      { "id": 40, "status_code": "low", "status_name": { "en": "Low", "hi": "कम" }, "range_label": "< 250", "min_value": null, "min_operator": null, "max_value": "250", "max_operator": "<", "light_override": null, "light": "red", "sort_order": 0 },
      { "id": 41, "status_code": "medium", "status_name": { "en": "Medium", "hi": "मध्यम" }, "range_label": "≥ 250 and ≤ 500", "min_value": "250", "min_operator": ">=", "max_value": "500", "max_operator": "<=", "light_override": null, "light": "amber", "sort_order": 1 },
      { "id": 42, "status_code": "high", "status_name": { "en": "High", "hi": "अधिक" }, "range_label": "> 500", "min_value": "500", "min_operator": ">", "max_value": null, "max_operator": null, "light_override": null, "light": "green", "sort_order": 2 }
    ],
    "knowledge_source": { "id": 3, "title": "Rajasthan soil testing manual" },
    "review_notes": "Rajasthan state lab norms, 2024.",
    "is_verified": false,
    "is_active": false,
    "created_at": "2026-12-13T10:00:00.000000Z",
    "updated_at": "2026-12-13T10:00:00.000000Z",
    "warnings": []
  },
  "pagination": null,
  "message": "Soil test standard created successfully. It stays unverified and inactive until reviewed."
}
```

### Update

`PUT /api/admin/soil-test-standards/13` takes the same body; `parameter_code` may be left out. The response has the shape of Create with status `200` and message `Soil test standard updated successfully.`, plus `impact`. A scientific change returns `is_verified: false` and `is_active: false`. Removing a level that recommendation rows use adds a warning; it does not block the update.

### List

```http
GET /api/admin/soil-test-standards?parameter_code=nitrogen&status=active&per_page=15
```

```json
{
  "status": true,
  "data": [{ "id": 1, "code": "nitrogen_in", "parameter_code": "nitrogen", "region_scope": "all", "regions": [], "is_verified": true, "is_active": true, "...": "as in Create, without warnings" }],
  "pagination": { "current_page": 1, "last_page": 1, "per_page": 15, "total": 1, "from": 1, "to": 1, "next_page_url": null, "prev_page_url": null },
  "message": "Soil test standards retrieved successfully."
}
```

### Show

`GET /api/admin/soil-test-standards/13` returns `data` as in Create, without `warnings`, and the message `Soil test standard retrieved successfully.`

### Options

```http
GET /api/admin/soil-test-standards/options
```

```json
{
  "status": true,
  "data": {
    "parameters": [
      { "code": "phosphorus", "label": "Phosphorus (P)", "units": [{ "code": "kg_ha", "label": "kg/ha" }], "bases": [{ "code": "available_p", "label": "Available P" }], "methods": ["olsen", "bray_1"], "statuses": ["low", "medium", "high"], "nutrient_code": "P2O5" }
    ],
    "methods": [{ "code": "olsen", "label": "Olsen (sodium bicarbonate)" }],
    "statuses": [{ "code": "low", "name": { "en": "Low", "hi": "कम" }, "light": "red", "order": 1 }],
    "lights": ["red", "amber", "green", "grey"],
    "region_scopes": ["all", "specific"],
    "states": [{ "id": 12, "name": "Rajasthan" }],
    "nutrients": [{ "code": "N", "label": "Nitrogen (N)" }],
    "knowledge_sources": [{ "id": 3, "title": "Rajasthan soil testing manual" }]
  },
  "pagination": null,
  "message": "Soil test standard options retrieved successfully."
}
```

(Lists shortened.)

### Verify, unverify, activate, deactivate

`POST /api/admin/soil-test-standards/13/activate` with no body returns the standard (as in Show) and `Soil test standard activated successfully.` When another active standard covers the same scope:

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": { "is_active": ["Active standard nitrogen_rajasthan_2 already covers this parameter, method and region. Deactivate it first."] }
}
```

Unverify and deactivate also return `data.impact` (see [Impact](#impact)); they are never blocked by it.

### Delete

`DELETE /api/admin/soil-test-standards/13`:

```json
{
  "status": true,
  "data": { "impact": { "recommendations": 0, "active_recommendations": 0, "items": [], "levels_in_use": [] } },
  "pagination": null,
  "message": "Soil test standard deleted successfully."
}
```

An active standard (`errors.is_active`) or one a fertilizer recommendation row names (`errors.code`) is refused with 422.

### Impact

The fertilizer recommendations whose soil-test rows use the standard's code: shown to the admin before a change that can leave rows stale. It counts all of them and lists at most 20; `levels_in_use` follows the standard's level order, and a level no longer in it comes last.

```http
GET /api/admin/soil-test-standards/13/impact
```

```json
{
  "status": true,
  "data": {
    "recommendations": 4,
    "active_recommendations": 3,
    "items": [
      { "id": 12, "crop": "Wheat", "nutrients": ["N"], "is_active": true },
      { "id": 15, "crop": "Mustard", "nutrients": ["N"], "is_active": false }
    ],
    "levels_in_use": ["low", "medium", "high"]
  },
  "pagination": null,
  "message": "Soil test standard impact retrieved successfully."
}
```

Update, unverify, deactivate and delete all return this object in `data.impact`. Delete computes it before the standard is removed.
