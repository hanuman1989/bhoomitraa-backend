# Seed refactor and layout density API handoff

Date: 2 December 2026.

The seed module now uses plain CRUD and three seed tables. Field Layout supplies optional planting-unit density and actual structure counts. The Seed Calculator, Choose Seed and Seed Record actions remain unreleased.

Implementation and isolated migration verification are complete. The persistent local database has not been migrated. Its old schema must not be used to assess the new APIs before the coordinated deployment. The complete suite is not green; see verification and deployment limitations below.

All JSON examples use illustrative IDs and math fixtures. They are not agricultural recommendations or deployed master data.

## Schema and migration status

Final schema was verified on SQLite and on an isolated MariaDB 10.4.32 schema copied without records from the current development database.

| Table | Final columns |
| --- | --- |
| seeds | id, crop_id, crop_variety_id, slug, producer_name, brand_name, material_type, treatment_status, default_unit_code, thousand_unit_weight_g, germination_reference_pct, sort_order, is_active, created_at, updated_at, deleted_at |
| seed_translations | id, seed_id, locale, name, description, created_at, updated_at |
| seed_images | id, seed_id, image_path, alt_text, sort_order, created_at, updated_at |

The totals are 16 + 7 + 7 = 30. IDs and crop/variety foreign keys remain. Slug remains unique across soft-deleted rows. Weight is nullable DECIMAL(14,3), viability nullable DECIMAL(5,2), order unsigned INT default 0, status false by default, and timestamps DATETIME(6). Treatment is now nullable.

Seed indexes: unique slug; (crop_id, crop_variety_id, is_active); crop_variety_id; material_type. Translation indexes: unique (seed_id, locale), (locale, name). Image order: (seed_id, sort_order, id). Translation/image foreign keys cascade on a legitimate hard deletion; ordinary seed deletion remains soft.

Checks enforce nullable weight > 0 and nullable viability > 0 and <= 100. MySQL/MariaDB use CHECK constraints; SQLite tests use equivalent insert/update triggers, matching the repository pattern.

The five cycle seed fields remain seed_id, seed_source, seed_quantity, seed_quantity_unit and seed_notes. Only seed_lot_id, its foreign key and supporting index are removed from farm_crop_cycles. Actual quantity is never populated from a calculation.

Removed tables: crop_seed_rate_regions, seed_price_regions, crop_seed_rates, seed_prices, seed_lots. Removed seed columns: sku, seed_type, propagation_method, seed_class, is_f1_hybrid, is_organic, is_pelleted, reference_pack_quantity, reference_pack_unit_code, purity_reference_pct, source_id, verification_status, requested_is_active, setup_status, completed_step and seeds_per_gram. seed_translations.planting_instructions is removed.

Removed seed indexes include seeds_sku_unique, seeds_setup_status_is_active_index, seeds_verification_status_index and seeds_source_id_foreign. The source FK is removed before its index/column. The old standalone crop_id index is replaced by the composite index. Existing translation/image indexes are retained.

Migrations, in order:

1. `database/migrations/2026_12_02_075828_add_weight_and_sort_order_to_seeds.php`
2. `database/migrations/2026_12_02_075831_normalize_seed_registry_codes.php`
3. `database/migrations/2026_12_02_075833_drop_seed_lot_from_farm_crop_cycles.php`
4. `database/migrations/2026_12_02_075834_drop_seed_rate_price_lot_tables.php`
5. `database/migrations/2026_12_02_075836_simplify_seeds_columns.php`
6. `database/migrations/2026_12_02_075838_add_final_seed_indexes_and_checks.php`

Weight conversion precedes removal: ROUND(1000 / seeds_per_gram, 3) for positive values. A conversion rounding to zero, invalid viability, ambiguous registry codes or incompatible material units stops migration for review. Lot numbers append a separate “Lot: <number>” line while preserving existing notes. Existing identical lot lines are not duplicated; the appended count is logged.

Each down migration documents its limits. Removed tables/columns can be recreated, but dropped content cannot be recovered. Restoring non-null treatment can require recovery from backup if new nullable values exist. Use the database backup and matching code for recovery, not a promise of lossless rollback.

### Persistent data preflight

The local environment is local; database bhoomitraa; engine MariaDB 10.4.32; InnoDB; utf8mb4_unicode_ci. No production MySQL 8.4 instance was tested. The MariaDB deployment retains its compatible collation.

| Current table | Rows before deployment |
| --- | ---: |
| seeds | 2 |
| seed_translations | 4 |
| seed_images | 4 |
| seed_lots | 0 |
| seed_prices | 1 |
| seed_price_regions | 0 |
| crop_seed_rates | 0 |
| crop_seed_rate_regions | 0 |
| farm_crop_cycles | 3 |
| farm_crop_edit_drafts | 1 |
| crop_field_layouts | 9 |
| farm_crop_layouts | 2 |

Persistent rows changed by this work: zero. Pending conversion: one seed, 24.400 seeds/gram to 40.984 g/1,000 units. Pending cycle lot-note updates: zero. Both existing seeds are active; that status is preserved. One existing edit draft contains a legacy lot key and remains untouched.

The final read-only preflight confirmed the same counts, zero applied seed-refactor migrations and zero remaining disposable test databases.

Stored codes: material seed (2); treatment unknown (2); default unit kg (2). Cycle source: catalogue (1), farm_saved (1), NULL (1). Cycle quantity unit: kg (1), NULL (2). No current code requires normalization.

| Legacy code | Migration mapping |
| --- | --- |
| grafted_plant | grafted_sapling |
| piece or plant, on seed default/cycle seed quantity units | count |
| Existing supported codes and nullable cycle values | Preserved |
| Ambiguous other material or unrecognized codes | Fail preflight for explicit review |

No arbitrary material or agricultural value is inferred.

## API conventions and routes

All paths below include the /api prefix. Admin authentication, active-admin checks and manage-seeds/manage-crop-field-layouts gates remain. Farmer ownership and Smart Action availability checks remain.

Locale uses X-Locale, then Accept-Language, with English fallback. Responses retain status, data, pagination and message in that order; 422 additionally includes a field-keyed errors object. Single-resource pagination is null. Lists use length-aware pagination, default 15 and maximum 100.

### Removed routes

| Base | Methods and suffixes | Names |
| --- | --- | --- |
| /admin/crop-seed-rates | GET/POST collection; GET/PUT/PATCH/DELETE /{cropSeedRate}; PATCH /{cropSeedRate}/status | admin.crop-seed-rates.index, store, show, update, destroy, status |
| /admin/seed-prices | GET/POST collection; GET/PUT/PATCH/DELETE /{seedPrice}; PATCH /{seedPrice}/status | admin.seed-prices.index, store, show, update, destroy, status |
| /admin/seed-lots | GET/POST collection; GET/PUT/PATCH/DELETE /{seedLot}; PATCH /{seedLot}/status; PATCH /{seedLot}/verification; GET /{seedLot}/report | admin.seed-lots.index, store, show, update, destroy, status, verification, report |
| /account/crop-seed-rates | GET | account.crop-seed-rates.list |
| /account/seed-prices | GET | account.seed-prices.list |
| /account/seed-lots | GET | account.seed-lots.list |
| /admin/seeds/step-1 | POST | admin.seeds.step-one.store |
| /admin/seeds/{seed}/step-1 | PUT/PATCH | admin.seeds.step-one.update |
| /admin/seeds/{seed}/step-2 | PUT/PATCH | admin.seeds.step-two |
| /admin/seeds/{seed}/step-3 | POST/PUT/PATCH | admin.seeds.step-three |
| /admin/seeds/{seed}/review | GET | admin.seeds.review |
| /admin/seeds/{seed}/finalize | POST | admin.seeds.finalize |

For grouped resource names, each suffix is appended to the base name shown.

### Seed routes

| Method | Path | Name |
| --- | --- | --- |
| GET | /admin/seeds | admin.seeds.index |
| GET | /admin/seeds/options | admin.seeds.options |
| POST | /admin/seeds | admin.seeds.store |
| GET | /admin/seeds/{seed} | admin.seeds.show |
| PUT/PATCH | /admin/seeds/{seed} | admin.seeds.update |
| DELETE | /admin/seeds/{seed} | admin.seeds.destroy |
| PATCH | /admin/seeds/{seed}/status | admin.seeds.status |
| POST/PUT/PATCH | /admin/seeds/{seed}/images | admin.seeds.images.update |
| GET | /account/seeds | account.seeds.list |
| GET | /account/seeds/options | account.seeds.options |

No restore route existed, so none was introduced. Deactivate an active seed before soft deletion. Historical references can still display soft-deleted seeds.

Admin list filters: keyword, crop_id, crop_variety_id, material_type, is_active, page, per_page. Search resolves the requested/fallback name and searches brand/producer with literal wildcard escaping. Order is sort_order, resolved name, id. Removed seed-type/class/setup/verification filters are retired.

Farmer catalogue retains search, crop/variety, material, brand/producer and supported sorting filters. It lists active, non-deleted eligible seeds, includes generic varieties, and orders first by sort_order. Removed type/class/SKU fields and filters are retired.

### Layout and other changed routes

Existing admin layout options, step-1, step-2, show, review and finalize keep their names and publication/draft rules. Step-2 accepts only master configuration keys. Show/finalize responses include density_preview when valid; review includes layout_configuration.fields and layout_configuration.density_preview. An incomplete configuration returns null preview.

POST /admin/crop-field-layouts/preview is new, named admin.crop-field-layouts.preview, with the existing admin gate and throttle:120,1. It accepts layout_type and master configuration and calculates on one acre.

Farmer paths remain:

| Method | Path suffix under /account/crop-activities/{activity}/smart-actions/field-layout-spacing | Name |
| --- | --- | --- |
| GET | empty | account.crop-activities.smart-actions.field-layout-spacing |
| POST | /preview | account.crop-activities.smart-actions.field-layout-spacing.preview |
| PUT | empty | account.crop-activities.smart-actions.field-layout-spacing.update |

Crop Details keeps account.crop-activities.smart-actions.crop-details. Farm Crop responses keep their route names. They add the retained seed block. Admin sowing-method update/destroy keep their names; reference protection now uses cycles and crop_field_layouts rather than seed rates or JSON history.

## Seed payload examples

POST /admin/seeds request:

```json
{
  "crop_id": 7,
  "crop_variety_id": null,
  "slug": "example-seed",
  "material_type": "seed",
  "treatment_status": "unknown",
  "default_unit_code": "kg",
  "thousand_unit_weight_g": 40,
  "germination_reference_pct": null,
  "sort_order": 10,
  "is_active": true,
  "translations": {
    "en": {
      "name": "Example seed",
      "description": null
    },
    "hi": {
      "name": "उदाहरण बीज",
      "description": null
    }
  }
}
```
Creation returns HTTP 201:

```json
{
  "status": true,
  "data": {
    "id": 101,
    "seed_id": 101,
    "crop_id": 7,
    "crop_variety_id": null,
    "slug": "example-seed",
    "producer_name": null,
    "brand_name": null,
    "material_type": "seed",
    "treatment_status": "unknown",
    "default_unit_code": "kg",
    "thousand_unit_weight_g": "40.000",
    "germination_reference_pct": null,
    "sort_order": 10,
    "is_active": true,
    "material_type_label": "Seed",
    "treatment_status_label": "Unknown",
    "default_unit_label": "Kilogram",
    "quantity_basis": "weight",
    "viability_label": "Germination %",
    "name": "Example seed",
    "crop_name": "Example crop",
    "crop_color": null,
    "crop_variety_name": null,
    "primary_image": null,
    "created_at": "2026-12-02T00:00:00.000000Z",
    "updated_at": "2026-12-02T00:00:00.000000Z",
    "description": null,
    "translations": {
      "en": {
        "name": "Example seed",
        "description": null
      },
      "hi": {
        "name": "उदाहरण बीज",
        "description": null
      }
    },
    "images": []
  },
  "pagination": null,
  "message": "Seed created successfully."
}
```
GET /admin/seeds/{seed} returns the same detail shape with “Seed retrieved successfully.” under message. All translations are keyed by locale; omitted update locales/fields are preserved. English is required on creation, and a newly added locale needs a name.

Admin list example:

```json
{
  "status": true,
  "data": [
    {
      "id": 101,
      "seed_id": 101,
      "crop_id": 7,
      "crop_variety_id": null,
      "slug": "example-seed",
      "producer_name": null,
      "brand_name": null,
      "material_type": "seed",
      "treatment_status": "unknown",
      "default_unit_code": "kg",
      "thousand_unit_weight_g": "40.000",
      "germination_reference_pct": null,
      "sort_order": 10,
      "is_active": true,
      "material_type_label": "Seed",
      "treatment_status_label": "Unknown",
      "default_unit_label": "Kilogram",
      "quantity_basis": "weight",
      "viability_label": "Germination %",
      "name": "Example seed",
      "crop_name": "Example crop",
      "crop_color": null,
      "crop_variety_name": null,
      "primary_image": null,
      "created_at": "2026-12-02T00:00:00.000000Z",
      "updated_at": "2026-12-02T00:00:00.000000Z"
    }
  ],
  "pagination": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 15,
    "total": 1,
    "from": 1,
    "to": 1,
    "next_page_url": null,
    "prev_page_url": null
  },
  "message": "Seeds retrieved successfully."
}
```
Example 422 when a count material is given a weight:

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": {
    "thousand_unit_weight_g": [
      "1000-unit weight is only allowed for materials measured by weight."
    ]
  }
}
```
Weight materials accept g, kg or quintal. Count materials accept count and reject a non-null thousand-unit weight. Viability is optional but, when supplied, greater than zero and at most 100. Changing material/unit is validated against the merged saved state, so an incompatible old weight must be explicitly cleared.

Create/update can save seed fields, every supplied translation and gallery metadata in one transaction. Image uploads use multipart images[key]; retained/removed IDs must belong to this seed. image_order contains all retained/new tokens exactly once, such as id:31 and new:front. alt_texts uses those same tokens. Maximum eight images; JPG/PNG/WebP; maximum 5,120 KiB per file. Generated paths and public URLs are preserved. Replaced files are removed after commit; failed writes and outer rollbacks compensate new uploads.

Use POST for multipart uploads; use the normal method override when updating seed fields. JSON cannot supply arbitrary storage paths.

### Registry payload

Both options endpoints return the same data. Each material has value, localized label, labels.en/hi, quantity_basis, default_unit_code, unit_codes, viability_label and establishment_types. This example shows two material entries; the endpoint returns all 18.

```json
{
  "status": true,
  "data": {
    "material_types": [
      {
        "value": "seed",
        "label": "Seed",
        "labels": {
          "en": "Seed",
          "hi": "बीज"
        },
        "quantity_basis": "weight",
        "default_unit_code": "kg",
        "unit_codes": [
          "g",
          "kg",
          "quintal"
        ],
        "viability_label": "Germination %",
        "establishment_types": [
          "direct_sowing",
          "transplanting"
        ]
      },
      {
        "value": "sapling",
        "label": "Sapling",
        "labels": {
          "en": "Sapling",
          "hi": "पौधा"
        },
        "quantity_basis": "count",
        "default_unit_code": "count",
        "unit_codes": [
          "count"
        ],
        "viability_label": "Survival %",
        "establishment_types": [
          "transplanting"
        ]
      }
    ],
    "treatment_statuses": [
      {
        "value": "unknown",
        "label": "Unknown",
        "labels": {
          "en": "Unknown",
          "hi": "पता नहीं"
        }
      }
    ],
    "seed_sources": [
      {
        "value": "catalogue",
        "label": "Seed Catalogue",
        "labels": {
          "en": "Seed Catalogue",
          "hi": "बीज सूची से"
        }
      }
    ],
    "quantity_units": [
      {
        "value": "kg",
        "label": "Kilogram",
        "labels": {
          "en": "Kilogram",
          "hi": "किलोग्राम"
        },
        "quantity_basis": "weight"
      },
      {
        "value": "count",
        "label": "Number",
        "labels": {
          "en": "Number",
          "hi": "संख्या"
        },
        "quantity_basis": "count"
      }
    ],
    "supported_locales": {
      "en": "English",
      "hi": "हिन्दी"
    },
    "default_locale": "en"
  },
  "pagination": null,
  "message": "Seed options retrieved successfully."
}
```
The other registry lists above are also excerpts. Full codes:

- Materials: seed, seedling, sapling, grafted_sapling, tissue_culture_plant, cutting, rooted_cutting, sucker, runner, slip, vine_cutting, tuber, bulb, corm, clove, rhizome, sett, spawn.
- Weight basis: seed, tuber, bulb, corm, clove, rhizome, sett. Others use count.
- Viability: germination for seed; sprouting for other weight materials; survival for count materials except spawn, whose label is null.
- Treatments: untreated, treated, unknown.
- Sources: catalogue, farm_saved, local, other, unknown.
- Quantity units: g, kg, quintal, count. Existing conversions are reused; unrelated legacy unit consumers are preserved.

### Crop wizard and Crop Details

The current wizard already has crop_selection, boundary and review_save. The approved implementation preserves those three steps before and after this refactor; it does not restore the obsolete seed_sowing step or add seed write actions. There is no current seed recommendation key, so it remains absent.

Existing selection request, unchanged:

```json
{
  "farm_id": 2,
  "crop_id": 7,
  "crop_variety_id": null,
  "season_id": 3,
  "sowing_date": "2026-12-01"
}
```
Farm Crop list/detail and Crop Details expose this read-only seed block:

```json
{
  "seed": {
    "id": 101,
    "name": "Example seed",
    "source": "catalogue",
    "source_label": "Seed Catalogue",
    "quantity": "12.5000",
    "quantity_unit": "kg",
    "quantity_unit_label": "Kilogram",
    "notes": "Actual quantity used"
  }
}
```
If there is no seed, its id/name are null; source, actual quantity/unit and notes still come from the cycle. Historical seed names load with trashed. No lot, rate or price is exposed.

Old draft/snapshot JSON remains stored as history. Obsolete attributes are filtered before model persistence. Historical maturity fallback under planning_snapshot.seed is preserved. New crop operations do not query removed tables or generate seed rates/prices/lots.

## Layout configuration and calculations

Configuration version stays 1. New calculations use calculation_version 2. Saved version-1 results remain unchanged on reads.

Master keys are optional: units_per_m2 for random_distribution; units_per_metre for continuous_row and ridge/trench without plant spacing; units_per_position for position layouts; units_per_site for channels/rafts/towers/trays; gap_filling_pct for every supported type. Existing plants_per_support and plants_per_container remain.

Farmer keys: usable_area_pct on area-based layouts, default 100 when absent; container_count for both grow_bag and container; support_count for hanging_bag; rack_count, channel_count, raft_count, tower_count, tray_count for their respective types. The more specific backend prompt uses container_count rather than a separate bag_count alias.

Farmer edits remain available for geometry and editable multipliers. units_per_m2, units_per_metre and gap_filling_pct are read-only. Arbitrary overrides return 422. Requests can echo a trusted accepted snapshot value or the current master value. Omitted optional values on an existing plan preserve its accepted configuration, including historical density.

Fields expose scope, farmer_editable, editable, localized label/label_alt, establishment label_variants, units, min/max/step, help_text and existing conditional metadata. Admin fields include only master scope. Labels use the crop's saved sowing method even when the selected layout is generic.

Example field metadata for direct sowing:

```json
{
  "key": "units_per_position",
  "label": "Seeds per hill",
  "label_alt": "बीज प्रति स्थान",
  "label_variants": {
    "direct_sowing": {
      "en": "Seeds per hill",
      "hi": "बीज प्रति स्थान"
    },
    "transplanting": {
      "en": "Seedlings per position",
      "hi": "पौध प्रति स्थान"
    },
    "vegetative_planting": {
      "en": "Pieces per position",
      "hi": "टुकड़े प्रति स्थान"
    }
  },
  "type": "integer",
  "canonical_unit": "count",
  "storage_unit": "count",
  "display_unit": "count",
  "unit_label": "units",
  "required": false,
  "required_when": null,
  "default": null,
  "min": 1,
  "max": 65535,
  "step": 1,
  "scope": "master",
  "farmer_editable": true,
  "editable": true,
  "help_text": "Use a verified value; leave empty when unavailable.",
  "choices": []
}
```
Newly enabled types: paired_row, grouped_row, flat_bed, raised_bed_single_row, ridge_furrow, trench, triangular, bower, floating_raft. There are now 25 supported types. quincunx, contour and custom remain deferred.

Effective area is cultivated square metres multiplied by usable_area_pct/100. A reduction adds usable_area_pct_applied. Existing bed geometry accounts for its path width; do not deduct that same path share again in the farmer's percentage.

Counts floor for capacity. Positions/supports floor before multiplying by units per position/support. Row density uses unrounded row length internally. Only planting_units_with_extra rounds up; decimal arithmetic prevents an exact 10% extra from producing a spurious additional unit.

units_per_m2_effective is realized planting units divided by effective area. units_per_acre and units_per_hectare use gross reference areas before usable percentage and extras, with whole positions/supports. They are null when density is unknown. Structure layouts do not expose area-derived densities.

| Layout family | Planting units when available |
| --- | --- |
| random_distribution | floor(effective area × units_per_m2) |
| continuous_row; ridge/trench without plant spacing | floor(full-precision row length × units_per_metre) |
| individual/square/rectangular/triangular/paired/grouped/bed/ridge/trench/trellis/bower positions | whole positions × units_per_position |
| pole_based | whole supports × plants_per_support |
| grow_bag/container | container_count × plants_per_container |
| rack_shelf | rack_count × levels_per_rack × units_per_level |
| hanging_bag | support_count × units_per_support |
| channel/raft/tower | count × sites per structure × units_per_site |
| tray | tray_count × cells_per_tray × units_per_site |
| floor_bed | Existing growing-area geometry; planting_units remains null without a defined density |

If units_per_site is absent, sites still show and planting units are null. Structure counts produce estimated status when present and manual_required when absent. Missing density preserves geometry and returns density_not_set with a localized warning. No area for an area-based calculation returns insufficient_data. No seed kg calculation is implemented.

### Admin preview and review

POST /admin/crop-field-layouts/preview:

```json
{
  "layout_type": "pole_based",
  "configuration": {
    "support_row_spacing_m": 3,
    "support_spacing_m": 3,
    "plants_per_support": 4
  }
}
```
```json
{
  "status": true,
  "data": {
    "status": "estimated",
    "result_type": "supports_and_plants",
    "values": {
      "supports": 449,
      "plants": 1796,
      "plants_per_support": 4,
      "planting_units": 1796,
      "planting_units_with_extra": null,
      "units_per_m2_effective": 0.44380126511502893,
      "units_per_acre": 1796,
      "units_per_hectare": 4444
    },
    "area_sqm": "4046.8564224",
    "effective_area_sqm": "4046.8564224",
    "assumptions": [],
    "warnings": [],
    "calculation_version": 2
  },
  "pagination": null,
  "message": "Estimate updated."
}
```
Admin review includes this layout_configuration section beside its existing basic_details, translations and wizard sections:

```json
{
  "layout_type": "pole_based",
  "configuration": {
    "support_row_spacing_m": 3,
    "support_spacing_m": 3,
    "plants_per_support": 4
  },
  "configuration_version": 1,
  "reference_note": null,
  "fields": [
    {
      "key": "plants_per_support",
      "label": "Plants per Support",
      "scope": "master",
      "farmer_editable": true,
      "editable": true
    }
  ],
  "density_preview": {
    "status": "estimated",
    "result_type": "supports_and_plants",
    "values": {
      "supports": 449,
      "plants": 1796,
      "plants_per_support": 4,
      "planting_units": 1796,
      "planting_units_with_extra": null,
      "units_per_m2_effective": 0.44380126511502893,
      "units_per_acre": 1796,
      "units_per_hectare": 4444
    },
    "area_sqm": "4046.8564224",
    "effective_area_sqm": "4046.8564224",
    "assumptions": [],
    "warnings": [],
    "calculation_version": 2
  }
}
```
The fields array above is an excerpt; the API includes all applicable field metadata.

### Farmer GET, preview and save

GET retains permissions, requires_sowing_method, sowing_method, sowing_method_activity_id, layouts, plan, empty_reason and notes_max_length. The sowing_method block now includes establishment_type. Each layout retains its configuration, fields and display labels. Master density fields are included with editable: false; farmer-scope keys and editable multipliers use editable: true.

Example GET excerpt, wrapped in the ordinary envelope:

```json
{
  "status": true,
  "data": {
    "permissions": {
      "can_edit": true,
      "read_only_message": null
    },
    "requires_sowing_method": false,
    "sowing_method": {
      "code": "broadcast",
      "establishment_type": "direct_sowing",
      "title": "Broadcast",
      "title_alt": "छिटकवां",
      "is_available": true
    },
    "sowing_method_activity_id": 50,
    "layouts": [
      {
        "id": 12,
        "layout_type": "random_distribution",
        "title": "Broadcast",
        "title_alt": "छिटकवां",
        "configuration": {
          "units_per_m2": 10,
          "gap_filling_pct": 5
        },
        "fields": [
          {
            "key": "units_per_m2",
            "label": "Seeds per m²",
            "label_alt": "बीज प्रति वर्ग मीटर",
            "scope": "master",
            "farmer_editable": false,
            "editable": false
          },
          {
            "key": "usable_area_pct",
            "label": "Usable area (%)",
            "scope": "farmer",
            "farmer_editable": true,
            "editable": true,
            "default": 100
          }
        ]
      }
    ],
    "plan": null,
    "empty_reason": null,
    "notes_max_length": 1000
  },
  "pagination": null,
  "message": "Field layout retrieved successfully."
}
```
The layout and fields above are excerpts. Preview accepts crop_field_layout_id and configuration; PUT adds revision and optional notes. Required geometry fields must still be submitted. revision is 0 before a first save.

Complete captured examples include GET, preview request/response and save request/response. These were produced by passing HTTP tests and contain test fixtures only:

- [Broadcast](seed-density-random_distribution-example.json): 100 m², 10 units/m², 5% extra; 1,000 planting units and 1,050 with extra.
- [Continuous rows](seed-density-continuous_row-example.json): 100 m², 0.25 m row spacing, 10 units/metre; 4,000 planting units.
- [Pole](seed-density-pole_based-example.json): one acre, 3 × 3 m supports and 4 plants/support; 449 supports and 1,796 plants.
- [Grow bags](seed-density-grow_bag-example.json): 1,000 containers and 2 plants/container; 2,000 planting units.

The examples include complete localized fields, editable flags, summary labels, activity mutations and saved plan snapshots. Each PUT returns the existing activity mutation plus field_layout. GET and preview record no usage. A successful save records field_layout_spacing usage, may start a pending activity, never completes it and never regenerates the timeline.

Master density changes leave accepted plans/calculation results untouched and do not mark them stale; template_changed is informational. Method changes still remove dependent plans and their usage through the existing Sowing Method action. Area, boundary, variety and method context rules remain. Completed/cancelled crops allow reads but writes return 409; another farmer receives 404; an unavailable action/configuration receives 422.

## Verification and known limitations

- Final focused regression run: 978 passed, 1 skipped, 7,778 assertions (147.51 seconds). It covers seed CRUD/images/registries/schema, Crop Manager/Timeline, Field Layout, Sowing Method, fertilizer, Soil Assessment, Soil Test/extraction, irrigation, Farm Manager, crop color and season presentation. The existing skip was retained.
- Disposable MariaDB migration up/down: 1 passed, 194 assertions. The test creates a uniquely named database, copies schema only, inserts its own fixtures, checks conversions/constraints and drops only that database.
- Full suite: 2,797 passed, 261 failed, 15 skipped, 18,131 assertions. This is not a green suite.
- Baseline comparison reproduced 260 failing test cases on untouched HEAD: 257 across the main failing groups and 3 crop-category publication cases. Matching test identifiers were compared through JUnit reports. The remaining initial failure was a soil migration fixture assuming the last two migrations were soil migrations; it now explicitly exercises its two target migrations and passes.
- The final focused run includes the corrected soil migration fixture. The complete suite was not rerun after this correction; the full-suite figures above remain the actual earlier run.
- Four farmer HTTP scenarios supplied the complete JSON examples and remain included in the final run. Their export hook was removed after capture; the behavioral tests remain.
- Pint --dirty --format agent completed successfully. Route listing and git diff --check passed.
- No static-analysis command is configured. MySQL 8.4 was not available for execution.

A fresh MariaDB installation currently fails an older migration, 2026_11_19_101201_upgrade_crop_activity_templates_for_applicability, when it drops idx_activity_templates_crop_season_active while that index supports a foreign key. That executed migration was not edited. The six new migrations were instead verified against a schema-only copy of the current database, which matches this deployment's upgrade path.

Many existing image tests attempt a rollback through 2026_11_19_160820_upgrade_crop_stage_timelines_for_multi_applicability, whose down method intentionally refuses lossless rollback. Obsolete singular-season test assumptions also exist in Crop Activity Template tests. These failures must not be described as successful regression verification.

### Existing baseline failure groups

| Test file | Failures reproduced on HEAD |
| --- | ---: |
| ActivityCategoryControllerTest | 3 |
| AdminUserPasswordTest | 1 |
| CategoryControllerTest | 2 |
| CategoryObserverTest | 16 |
| CropActivityTemplateControllerTest | 135 |
| CropImageTest | 32 |
| CropStageControllerTest | 1 |
| CropVarietyControllerTest | 10 |
| FarmerSmartTimelinePreviewTest | 1 |
| FertilizerImageTest | 27 |
| KnowledgeSourceAttachmentTest | 29 |
| CropCategoryPublicationTest | 3 |
| Total | 260 |

No unrelated tests were removed or explicitly skipped to obtain these results.

## Deployment and recovery

Persistent migrations remain pending explicit approval. Before applying them:

1. Recheck local/production connection identity, current affected counts, registry codes and conversion validity.
2. Stop application writes and relevant workers for the coordinated backend/frontend cutover.
3. Export a full consistent database backup to private storage and verify it can be read/restored; preserve seed-image and legacy report storage.
4. Obtain explicit approval identifying the database, five dropped tables, removed columns and backup location.
5. Apply the six migrations in order, deploy the matching client contract, refresh configuration/route caches as used by deployment, and restart workers.
6. Verify final column lists, foreign keys, checks, image URLs, seed catalogue/history and Field Layout read/preview/save behavior.

Do not use migrate:fresh/reset or disable global foreign-key checks. Dropped rates/prices/lots and column content require the backup for recovery. No commit was created.

## File inventory

The following inventory excludes pre-existing Farm Manager files and the two supplied task documents. FarmCropTimelinePresenter includes the new seed block while preserving the user's existing Farm Manager additions.

| Change | File |
| --- | --- |
| Deleted | `app/Http/Controllers/Account/CropSeedRateController.php` |
| Changed | `app/Http/Controllers/Account/FarmCropController.php` |
| Changed | `app/Http/Controllers/Account/FertilizerPriceController.php` |
| Changed | `app/Http/Controllers/Account/FertilizerRecommendationController.php` |
| Changed | `app/Http/Controllers/Account/SeedController.php` |
| Deleted | `app/Http/Controllers/Account/SeedLotController.php` |
| Deleted | `app/Http/Controllers/Account/SeedPriceController.php` |
| Changed | `app/Http/Controllers/Admin/CropFieldLayoutController.php` |
| Deleted | `app/Http/Controllers/Admin/CropSeedRateController.php` |
| Changed | `app/Http/Controllers/Admin/SeedController.php` |
| Deleted | `app/Http/Controllers/Admin/SeedLotController.php` |
| Deleted | `app/Http/Controllers/Admin/SeedPriceController.php` |
| Changed | `app/Http/Requests/Admin/SaveSeedMediaRequest.php` |
| Deleted | `app/Http/Requests/Admin/SaveSeedTranslationsRequest.php` |
| Deleted | `app/Http/Requests/Admin/StoreCropSeedRateRequest.php` |
| Deleted | `app/Http/Requests/Admin/StoreSeedLotRequest.php` |
| Deleted | `app/Http/Requests/Admin/StoreSeedPriceRequest.php` |
| Deleted | `app/Http/Requests/Admin/StoreSeedStepOneRequest.php` |
| Deleted | `app/Http/Requests/Admin/UpdateCropSeedRateRequest.php` |
| Deleted | `app/Http/Requests/Admin/UpdateCropSeedRateStatusRequest.php` |
| Deleted | `app/Http/Requests/Admin/UpdateSeedLotRequest.php` |
| Deleted | `app/Http/Requests/Admin/UpdateSeedLotStatusRequest.php` |
| Deleted | `app/Http/Requests/Admin/UpdateSeedLotVerificationRequest.php` |
| Deleted | `app/Http/Requests/Admin/UpdateSeedPriceRequest.php` |
| Deleted | `app/Http/Requests/Admin/UpdateSeedPriceStatusRequest.php` |
| Changed | `app/Http/Requests/Admin/UpdateSeedStatusRequest.php` |
| Deleted | `app/Http/Requests/Admin/UpdateSeedStepOneRequest.php` |
| Changed | `app/Http/Resources/Account/FarmCropLayoutResource.php` |
| Changed | `app/Http/Resources/Account/FarmCropResource.php` |
| Changed | `app/Http/Resources/Account/FieldLayoutOptionResource.php` |
| Changed | `app/Http/Resources/Account/RegionalRecordResource.php` |
| Deleted | `app/Http/Resources/Account/SeedLotResource.php` |
| Changed | `app/Http/Resources/Account/SeedResource.php` |
| Changed | `app/Http/Resources/Admin/CropFieldLayoutResource.php` |
| Deleted | `app/Http/Resources/Admin/CropSeedRateResource.php` |
| Deleted | `app/Http/Resources/Admin/SeedLotResource.php` |
| Deleted | `app/Http/Resources/Admin/SeedPriceResource.php` |
| Changed | `app/Http/Resources/Admin/SeedResource.php` |
| Changed | `app/Models/Crop.php` |
| Deleted | `app/Models/CropSeedRate.php` |
| Changed | `app/Models/CropVariety.php` |
| Changed | `app/Models/FarmCropCycle.php` |
| Changed | `app/Models/FertilizerPrice.php` |
| Changed | `app/Models/FertilizerRecommendation.php` |
| Changed | `app/Models/FertilizerRecommendationNutrient.php` |
| Changed | `app/Models/KnowledgeSource.php` |
| Changed | `app/Models/Region.php` |
| Changed | `app/Models/Season.php` |
| Changed | `app/Models/Seed.php` |
| Deleted | `app/Models/SeedLot.php` |
| Deleted | `app/Models/SeedPrice.php` |
| Changed | `app/Models/SeedTranslation.php` |
| Changed | `app/Providers/AppServiceProvider.php` |
| Changed | `app/Services/CropFieldLayoutOptions.php` |
| Changed | `app/Services/CropTimeline/FarmCropTimelinePresenter.php` |
| Changed | `app/Services/FieldLayout/FieldLayoutCalculator.php` |
| Changed | `app/Services/FieldLayout/FieldLayoutLabels.php` |
| Changed | `app/Services/FieldLayout/FieldLayoutService.php` |
| Changed | `app/Services/SowingMethodManager.php` |
| Changed | `config/farm_crops.php` |
| Changed | `config/filesystems.php` |
| Deleted | `config/seed_lots.php` |
| Deleted | `config/seed_prices.php` |
| Deleted | `database/factories/CropSeedRateFactory.php` |
| Changed | `database/factories/FertilizerPriceFactory.php` |
| Changed | `database/factories/SeedFactory.php` |
| Deleted | `database/factories/SeedLotFactory.php` |
| Deleted | `database/factories/SeedPriceFactory.php` |
| Changed | `database/factories/SeedTranslationFactory.php` |
| Changed | `lang/en/field_layout.php` |
| Changed | `lang/hi/field_layout.php` |
| Changed | `routes/api.php` |
| Changed | `tests/Feature/CropColorTest.php` |
| Changed | `tests/Feature/CropFieldLayoutControllerTest.php` |
| Deleted | `tests/Feature/CropSeedRateConcurrencyTest.php` |
| Deleted | `tests/Feature/CropSeedRateControllerTest.php` |
| Changed | `tests/Feature/FarmerCropCatalogueTest.php` |
| Changed | `tests/Feature/FertilizerRecommendationControllerTest.php` |
| Changed | `tests/Feature/FieldLayoutSmartActionTest.php` |
| Changed | `tests/Feature/SeasonPresentationTest.php` |
| Changed | `tests/Feature/SeedControllerTest.php` |
| Changed | `tests/Feature/SeedImageTest.php` |
| Deleted | `tests/Feature/SeedLotControllerTest.php` |
| Deleted | `tests/Feature/SeedLotReportTest.php` |
| Deleted | `tests/Feature/SeedPriceConcurrencyTest.php` |
| Deleted | `tests/Feature/SeedPriceControllerTest.php` |
| Changed | `tests/Feature/SowingMethodControllerTest.php` |
| Added | `app/Http/Requests/Admin/PreviewCropFieldLayoutRequest.php` |
| Added | `app/Http/Requests/Admin/StoreSeedRequest.php` |
| Added | `app/Http/Requests/Admin/UpdateSeedRequest.php` |
| Added | `app/Http/Resources/Account/FarmCropSeedResource.php` |
| Added | `app/Services/SeedManager.php` |
| Added | `app/Services/SeedOptions.php` |
| Added | `config/fertilizer_prices.php` |
| Added | `database/migrations/2026_12_02_075828_add_weight_and_sort_order_to_seeds.php` |
| Added | `database/migrations/2026_12_02_075831_normalize_seed_registry_codes.php` |
| Added | `database/migrations/2026_12_02_075833_drop_seed_lot_from_farm_crop_cycles.php` |
| Added | `database/migrations/2026_12_02_075834_drop_seed_rate_price_lot_tables.php` |
| Added | `database/migrations/2026_12_02_075836_simplify_seeds_columns.php` |
| Added | `database/migrations/2026_12_02_075838_add_final_seed_indexes_and_checks.php` |
| Added | `lang/en/seeds.php` |
| Added | `lang/hi/seeds.php` |
| Added | `tests/Feature/FieldLayoutDensityTest.php` |
| Added | `tests/Feature/SeedOptionsTest.php` |
| Added | `tests/Feature/SeedRefactorMariaDbTest.php` |
| Added | `tests/Feature/SeedRefactorSchemaTest.php` |
| Added | `tests/FieldLayoutFixtures.php` |
| Added | `docs/seeds-changes/seed-refactor-layout-density-api-handoff.md` |
| Changed | `tests/Feature/SoilTestSmartActionTest.php` |
| Added | `docs/seeds-changes/seed-density-random_distribution-example.json` |
| Added | `docs/seeds-changes/seed-density-continuous_row-example.json` |
| Added | `docs/seeds-changes/seed-density-pole_based-example.json` |
| Added | `docs/seeds-changes/seed-density-grow_bag-example.json` |
