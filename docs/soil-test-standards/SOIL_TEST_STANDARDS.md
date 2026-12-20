# Soil test standards

A soil test standard says how a lab value of one parameter is rated: for which unit, reporting basis, test method and region, and which value range gives which status (Low, Medium, High, …). Standards are database rows, managed by admins through the API below. Today they order the farmer's soil test options, set the default unit and give soil problem rules their statuses. Nothing rates a farmer's value yet.

The registry of parameters, methods and statuses (what a standard may use) stays in `config/soil_test.php`. Standards do not repeat it. Which nutrient a standard is linked to is not config: it is the standard's links in `soil_test_standard_nutrients`.

## Tables

| Table | Holds |
| --- | --- |
| `soil_test_standards` | One standard: `code` (unique), `parameter_code`, `unit_code`, `reporting_basis`, `test_method` (nullable until verification), `region_scope` (`all` or `specific`), `knowledge_source_id` (nullable), `review_notes`, `is_verified`, `is_active` |
| `soil_test_standard_ranges` | The ranges of a standard: `status_code` (unique per standard), `min_value` / `min_operator` (`>`, `>=`), `max_value` / `max_operator` (`<`, `<=`), `light_override` (`red`, `amber`, `green`, `grey`), `sort_order`. Values are `decimal(14,4)`; a missing bound is open |
| `soil_test_standard_regions` | The states of a `specific` standard. An `all` (All India) standard has no rows |
| `soil_test_standard_nutrients` | The fertilizer nutrient codes (`N`, `P2O5`, `K2O`, …) a standard is linked to. Only the standards admin reads them today |

Ranges, regions and nutrients are deleted with their standard. A knowledge source in use cannot be deleted.

## Config (`config/soil_test.php`)

Config holds app settings and the fixed vocabulary that code and validation rely on. Data an admin manages (standards, their ranges, states and nutrient links) is in the database.

Each parameter lists what its standards may use:

- `group`, `icon`, `symbol`: how the farmer's soil test form shows the parameter.
- `units`, `max`: allowed unit codes, and the highest value.
- `lab_bases`: the chemical forms a lab may state on a report (P or P₂O₅, K or K₂O); only phosphorus and potassium have them. `standard_bases`: the reporting bases a standard may use. The farmer chooses from both lists.
- `methods`: allowed test method codes.
- `statuses`: the status set of the parameter. Nutrients use `low`, `medium`, `high`; micronutrients add the ICAR six-class set (`acute_deficient` … `high`); pH and EC have their own sets. A range may only use its parameter's statuses.
- `nutrient_code`: the fertilizer nutrient the parameter usually measures (`N` for nitrogen, `P2O5` for phosphorus, …), or `null` for soil properties (pH, EC, organic carbon). **It is used in the standards admin only**: the suggested link ("Matches this parameter"), the rule that pH, EC and organic carbon take no nutrients, and the mismatch warning. The real link is in `soil_test_standard_nutrients`.

Top level:

- `methods`: `code => [aliases]`. Aliases are other names for the same method, kept for matching lab reports. Nothing reads them yet.
- `statuses`: `code => [light, order]`. The light is the default tile colour of the status; a range's `light_override` replaces it.
  pH: extremely/strongly acidic and strongly alkaline red, moderately acidic/alkaline amber, slightly acidic and neutral green. EC: non-saline and very slightly saline green, slightly saline amber, moderately/strongly saline red.
- `lights`: `red`, `amber`, `green`, `grey`.
- `max_value`, `max_decimals`: limits of a lab value.
- `files`, `notes_max_length`, `history_per_page`, `idempotency_hours`: soil test upload and history settings.

Status, unit, basis and method names are in `lang/{en,hi}/soil_test.php` under `statuses`, `units`, `basis` and `methods`; config holds only their codes. Every config method needs a label in both languages (tested).

## Code

Laravel creates the code when a standard is created; it never changes.

`{parameter}[_{method}]_{region}`

- `{method}` only when the parameter allows more than one method (phosphorus: `olsen`, `bray_1`).
- `{region}` is `in` for All India, the state's slug for one state, or the first state's slug (by English name) plus `_plus{n}` for `n` more states.
- A taken code gets `_2`, `_3`, …

Examples: `nitrogen_in`, `phosphorus_olsen_in`, `nitrogen_rajasthan`, `nitrogen_gujarat_plus2`, `nitrogen_in_2`.

## Which standard orders the farmer's options

`SoilTestParameters::definitions()` picks one standard per parameter. Its unit, basis and method come first in the farmer's options, and its unit is the default:

1. The verified and active standard of the farm's state.
2. Else the verified and active All India standard.
3. Else any All India standard, as a default needs no approval.

Without one, the config order and its first unit are used. Standards never add or remove a unit or basis, and no basis or method is preselected.

## Saving

- Create and update write the standard, its ranges, regions and nutrients in one transaction.
- A new standard is unverified and inactive.
- `parameter_code` cannot change after creation.
- A scientific change (unit, basis, method, region scope or states, nutrients, a range value, operator or light) makes the standard unverified and inactive again. Notes and the knowledge source do not. The list is `SoilTestStandardService::SCIENTIFIC_FIELDS`; `/options` sends it to the admin form as `scientific_fields`.
- Validation (422): every value must be allowed for the parameter in the config; a range needs at least one bound; each value comes with its operator; the minimum is below the maximum (equal only with `>=` and `<=`); ranges may not overlap; a `specific` standard needs at least one state (region type `state`); an `all` standard has none; a soil property takes no nutrients; unknown fields are refused.

## Verify and activate

- **Verify** needs a test method and at least one range, with no range errors.
- **Unverify** also deactivates.
- **Activate** needs a verified standard and no other active standard for the same parameter, method and region: both All India, or both specific with a shared state. Deactivate the other one first.
- **Delete** needs an inactive standard that no saved fertilizer recommendation row names.

Every route needs an admin token (`auth:admin`, `abilities:admin`, `admin.active`) and the `manage-crops` ability.

## Warnings

Create and update responses carry `data.warnings`, notes that do not block saving:

- `Gap between 280 and 300: a value there stays unclassified.`
- `Nutrient K2O is not this parameter's own nutrient (N).`
- `Active standard nitrogen_in covers the same parameter, method and region. Only one can be active.`

## Seeded standards

`SoilTestStandardSeeder` adds the 12 All India standards that were in the old config files: `nitrogen_in`, `phosphorus_olsen_in`, `potassium_in`, `organic_carbon_in`, `sulphur_in`, `zinc_in`, `iron_in`, `copper_in`, `manganese_in`, `boron_in`, `soil_ph_in`, `electrical_conductivity_in`. Only `nitrogen_in` and `potassium_in` are verified and active. The old source text is in `review_notes`; `knowledge_source_id` is empty until an admin links a knowledge source. The seeder only creates a code that does not exist yet: running it again never updates or deletes an existing standard, so admin changes to its ranges, regions, nutrient links, source and flags stay. A deleted seeded code is created again.

## API

Base path: `/api/admin/soil-test-standards`. Responses use the standard envelope: `status`, `data`, `pagination`, `message` (and `errors` on 422).

| Method | Path | Does |
| --- | --- | --- |
| GET | `/` | List. Filters: `parameter_code`, `region_id`, `status` (`active`, `inactive`, `verified`, `unverified`), `search` (code), `page`, `per_page` (max 100) |
| GET | `/options` | Parameters with their units, bases, methods, statuses and nutrient; methods; statuses with names and lights; lights; scientific fields; region scopes; states; nutrients; knowledge sources |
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
      { "id": 40, "status_code": "low", "status_name": { "en": "Low", "hi": "कम" }, "min_value": null, "min_operator": null, "max_value": "250", "max_operator": "<", "light_override": null, "light": "red", "sort_order": 0 },
      { "id": 41, "status_code": "medium", "status_name": { "en": "Medium", "hi": "मध्यम" }, "min_value": "250", "min_operator": ">=", "max_value": "500", "max_operator": "<=", "light_override": null, "light": "amber", "sort_order": 1 },
      { "id": 42, "status_code": "high", "status_name": { "en": "High", "hi": "अधिक" }, "min_value": "500", "min_operator": ">", "max_value": null, "max_operator": null, "light_override": null, "light": "green", "sort_order": 2 }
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

`PUT /api/admin/soil-test-standards/13` takes the same body; `parameter_code` may be left out. The response has the shape of Create with status `200` and message `Soil test standard updated successfully.` A scientific change returns `is_verified: false` and `is_active: false`.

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
    "scientific_fields": ["unit_code", "reporting_basis", "test_method", "region_scope", "region_ids", "nutrient_codes", "ranges"],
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

### Delete

`DELETE /api/admin/soil-test-standards/13`:

```json
{
  "status": true,
  "data": null,
  "pagination": null,
  "message": "Soil test standard deleted successfully."
}
```

An active standard (`errors.is_active`) or one a saved fertilizer recommendation row names (`errors.code`) is refused with 422.

## Known open items

To decide with a soil expert when value rating is rebuilt:

- **P and K: extraction and chemical form are mixed.** The farmer chooses one basis from a list that holds both the extraction ("Available P") and the chemical form ("P", "P₂O₅"), so "Available P₂O₅" cannot be recorded. The P and K standards expect elemental P and K. A P₂O₅ value entered as P reads about 2.29 times too high (K₂O as K: about 1.2 times). Codes such as `available_p2o5` would fix this without a new column.
- **pH and EC: the soil : water ratio.** pH records the ratio only as its method (`ph_water_1_2`), and its basis says only "In water". Other ratios, such as 1:2.5 and 1:5, can only be typed as free text. EC has one method, the saturated paste extract. The unused method labels `cacl2` and `ec_water_1_2` were removed from `lang/{en,hi}/soil_test.php`; restore them from git if this work needs them.
