# Bhoomitraa — Seed Management Final Database Structure

Version 1.0 · 1 December 2026 · Status: **finalized design (approved for implementation)**

Supersedes the seed sections of the 21 Nov 2026 schema snapshot and refines
`claude-code-prompt-seed-management-refactoring.md` with two improvements:
`seeds_per_gram` → `thousand_unit_weight_g`, and a new `seeds.sort_order`.

Target: MySQL 8.4 LTS, InnoDB, utf8mb4 / utf8mb4_0900_ai_ci. The current development
database may be MariaDB 10.4: verify collation, CHECK and index behaviour before migrating.

---

## 1. Goal and requirements covered

The farmer must be told **how much seed / planting material is needed for the crop area**,
in **kg** when the material is sold by weight and as a **count** when it is sold per plant,
for every crop type (field crops, vegetables, fruits, plantation, flowers, mushrooms) and
every environment (open field, polyhouse, net house, shade net, tunnels, indoor, hydroponics).

| # | Requirement | Covered by |
|---|---|---|
| R1 | Seed required for crop area, shown in kg | Area (`farm_crop_cycles`) × density (layout JSON) → units → `thousand_unit_weight_g` → kg |
| R2 | Works for every crop category | Calculation keyed on establishment type + layout + material type, never on crop category |
| R3 | Transplanted crops (tomato, chilli, onion…) | Seedling count + nursery seed g (`material_type` seed of nursery, germination) |
| R4 | Vegetative crops (potato, garlic, sugarcane, ginger…) | Piece count → kg via `thousand_unit_weight_g` |
| R5 | Fruits / orchards / pole systems (mango, banana, dragon fruit, grapes) | Position / pole layouts → plant count |
| R6 | Polyhouse, net house, shade net, tunnels, hydroponics, racks, bags | `farming_type` + `growing_system` on layouts; structure-based counts in farmer layout JSON |
| R7 | Farm-saved / local seed | Seed count always; kg via optional "similar seed" weight reference (not saved) |
| R8 | Choose Seed Smart Action | `seeds`, `seed_translations`, `seed_images` → `farm_crop_cycles.seed_id`, `seed_source` |
| R9 | Seed Record Smart Action (actual usage) | `farm_crop_cycles` five seed fields; `seed_quantity` = actual only |
| R10 | No fabricated values | All agronomic values nullable; missing → `count_only` / `insufficient_data` |
| R11 | English / Hindi | `seed_translations` + bilingual registries |
| R12 | Simple, light schema | 3 seed tables, no rates / lots / prices / verification / wizard |

---

## 2. Final seed tables (3 tables · 30 columns)

| Table | Columns |
|---|---|
| seeds | 16 |
| seed_translations | 7 |
| seed_images | 7 |
| **Total** | **30** |

### 2.1 `seeds` — 16 columns

| # | Column | Type | Null | Default | Purpose |
|---|---|---|---|---|---|
| 1 | id | BIGINT UNSIGNED | No | AUTO_INCREMENT | PK |
| 2 | crop_id | BIGINT UNSIGNED | No | — | FK → crops.id |
| 3 | crop_variety_id | BIGINT UNSIGNED | Yes | NULL | FK → crop_varieties.id; NULL = suitable for any variety of the crop |
| 4 | slug | VARCHAR(220) | No | — | Unique, permanent |
| 5 | producer_name | VARCHAR(200) | Yes | NULL | Company / producer |
| 6 | brand_name | VARCHAR(150) | Yes | NULL | Brand / product name on pack |
| 7 | material_type | VARCHAR(40) | No | — | Registry code (§4.1) — seed, seedling, tuber, cutting… |
| 8 | treatment_status | VARCHAR(30) | Yes | NULL | Registry code (§4.2) |
| 9 | default_unit_code | VARCHAR(20) | No | — | Registry code (§4.4); must match material quantity basis |
| 10 | **thousand_unit_weight_g** | DECIMAL(14,3) | Yes | NULL | Weight of 1,000 units in grams (1000-seed / test weight; 1000 tubers, setts, cloves…). Replaces `seeds_per_gram` |
| 11 | germination_reference_pct | DECIMAL(5,2) | Yes | NULL | Germination / sprouting / survival % (label by material), > 0 and ≤ 100 |
| 12 | **sort_order** | INT UNSIGNED | No | 0 | Display order in admin list and Choose Seed |
| 13 | is_active | TINYINT(1) | No | 0 | Publication |
| 14 | created_at | DATETIME(6) | No | — | |
| 15 | updated_at | DATETIME(6) | No | — | |
| 16 | deleted_at | DATETIME(6) | Yes | NULL | SoftDeletes |

```sql
CREATE TABLE seeds (
  id                        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  crop_id                   BIGINT UNSIGNED NOT NULL,
  crop_variety_id           BIGINT UNSIGNED NULL,
  slug                      VARCHAR(220) NOT NULL,
  producer_name             VARCHAR(200) NULL,
  brand_name                VARCHAR(150) NULL,
  material_type             VARCHAR(40)  NOT NULL,
  treatment_status          VARCHAR(30)  NULL,
  default_unit_code         VARCHAR(20)  NOT NULL,
  thousand_unit_weight_g    DECIMAL(14,3) NULL,
  germination_reference_pct DECIMAL(5,2)  NULL,
  sort_order                INT UNSIGNED NOT NULL DEFAULT 0,
  is_active                 TINYINT(1)   NOT NULL DEFAULT 0,
  created_at                DATETIME(6)  NOT NULL,
  updated_at                DATETIME(6)  NOT NULL,
  deleted_at                DATETIME(6)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY seeds_slug_unique (slug),
  KEY idx_seeds_crop_variety_active (crop_id, crop_variety_id, is_active),
  KEY idx_seeds_variety (crop_variety_id),
  KEY idx_seeds_material_type (material_type),
  CONSTRAINT seeds_crop_id_foreign
    FOREIGN KEY (crop_id) REFERENCES crops (id),
  CONSTRAINT seeds_crop_variety_id_foreign
    FOREIGN KEY (crop_variety_id) REFERENCES crop_varieties (id),
  CONSTRAINT chk_seeds_thousand_unit_weight
    CHECK (thousand_unit_weight_g IS NULL OR thousand_unit_weight_g > 0),
  CONSTRAINT chk_seeds_germination_pct
    CHECK (germination_reference_pct IS NULL
           OR (germination_reference_pct > 0 AND germination_reference_pct <= 100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

Notes:
- The composite index `(crop_id, crop_variety_id, is_active)` also serves the `crop_id` FK, so a separate `crop_id` index is not required.
- CHECK constraints are a safety net; Laravel FormRequest validation remains authoritative.
- Slug stays unique across soft-deleted rows (slugs are permanent; do not reuse).

### 2.2 `seed_translations` — 7 columns

| # | Column | Type | Null | Purpose |
|---|---|---|---|---|
| 1 | id | BIGINT UNSIGNED | No | PK |
| 2 | seed_id | BIGINT UNSIGNED | No | FK → seeds.id ON DELETE CASCADE |
| 3 | locale | VARCHAR(10) | No | en, hi, … |
| 4 | name | VARCHAR(200) | No | Display name |
| 5 | description | TEXT | Yes | Short farmer-facing description |
| 6 | created_at | DATETIME(6) | No | |
| 7 | updated_at | DATETIME(6) | No | |

```sql
CREATE TABLE seed_translations (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  seed_id     BIGINT UNSIGNED NOT NULL,
  locale      VARCHAR(10)  NOT NULL,
  name        VARCHAR(200) NOT NULL,
  description TEXT NULL,
  created_at  DATETIME(6)  NOT NULL,
  updated_at  DATETIME(6)  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY seed_translations_seed_id_locale_unique (seed_id, locale),
  KEY idx_seed_translations_locale_name (locale, name),
  CONSTRAINT seed_translations_seed_id_foreign
    FOREIGN KEY (seed_id) REFERENCES seeds (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

### 2.3 `seed_images` — 7 columns (unchanged)

| # | Column | Type | Null | Default | Purpose |
|---|---|---|---|---|---|
| 1 | id | BIGINT UNSIGNED | No | AI | PK |
| 2 | seed_id | BIGINT UNSIGNED | No | — | FK → seeds.id ON DELETE CASCADE |
| 3 | image_path | VARCHAR(500) | No | — | Storage path |
| 4 | alt_text | VARCHAR(255) | Yes | NULL | |
| 5 | sort_order | INT UNSIGNED | No | 0 | First by (sort_order, id) = primary image |
| 6 | created_at | DATETIME(6) | No | — | |
| 7 | updated_at | DATETIME(6) | No | — | |

```sql
CREATE TABLE seed_images (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  seed_id    BIGINT UNSIGNED NOT NULL,
  image_path VARCHAR(500) NOT NULL,
  alt_text   VARCHAR(255) NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME(6)  NOT NULL,
  updated_at DATETIME(6)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_seed_images_order (seed_id, sort_order, id),
  CONSTRAINT seed_images_seed_id_foreign
    FOREIGN KEY (seed_id) REFERENCES seeds (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

---

## 3. `farm_crop_cycles` — seed fields (5)

Only these seed fields remain on the existing table. No other column of `farm_crop_cycles` changes.

| Column | Type | Null | Meaning | Written by |
|---|---|---|---|---|
| seed_id | BIGINT UNSIGNED | Yes | FK → seeds.id; only when `seed_source = catalogue` | Choose Seed, Seed Record |
| seed_source | VARCHAR(30) | Yes | Registry §4.3 | Choose Seed, Seed Record |
| seed_quantity | DECIMAL(14,4) | Yes | **Actual** quantity used | Seed Record only |
| seed_quantity_unit | VARCHAR(20) | Yes | Registry §4.4, matches material basis | Seed Record only |
| seed_notes | TEXT | Yes | Farmer note | Choose Seed, Seed Record |

Removed: `seed_lot_id` with its FK and index.

Rules:
- The Seed Calculator **never writes** to `farm_crop_cycles`; its result is computed live.
- A cycle that references a later deactivated or soft-deleted seed still displays it (load with trashed); it cannot be newly chosen.

---

## 4. Code registries (backend config / enum classes, **not** tables)

Verify existing stored codes before finalizing; map old values in the migration so every
existing row still validates.

### 4.1 `material_type`

| Code | English | Hindi | Quantity basis | Default unit | Viability label | Establishment types |
|---|---|---|---|---|---|---|
| seed | Seed | बीज | weight | kg | Germination % | direct_sowing, transplanting (nursery) |
| seedling | Seedling | पौध | count | count | Survival % | transplanting |
| sapling | Sapling | पौधा | count | count | Survival % | transplanting |
| grafted_sapling | Grafted sapling | कलमी पौधा | count | count | Survival % | transplanting |
| tissue_culture_plant | Tissue culture plant | टिशू कल्चर पौधा | count | count | Survival % | transplanting |
| cutting | Cutting | कटिंग | count | count | Survival % | vegetative_planting |
| rooted_cutting | Rooted cutting | जड़युक्त कटिंग | count | count | Survival % | vegetative_planting |
| sucker | Sucker | सकर | count | count | Survival % | vegetative_planting |
| runner | Runner | रनर | count | count | Survival % | vegetative_planting |
| slip | Slip | स्लिप | count | count | Survival % | vegetative_planting |
| vine_cutting | Vine cutting | बेल कटिंग | count | count | Survival % | vegetative_planting |
| tuber | Tuber | कंद | weight | kg | Sprouting % | vegetative_planting |
| bulb | Bulb | बल्ब (गांठ) | weight | kg | Sprouting % | vegetative_planting |
| corm | Corm | घनकंद | weight | kg | Sprouting % | vegetative_planting |
| clove | Clove | कली | weight | kg | Sprouting % | vegetative_planting |
| rhizome | Rhizome | प्रकंद | weight | kg | Sprouting % | vegetative_planting |
| sett | Sett | सेट (टुकड़ा) | weight | kg | Sprouting % | vegetative_planting |
| spawn | Spawn | स्पॉन | count | count | — | other |

### 4.2 `treatment_status`

| Code | English | Hindi |
|---|---|---|
| untreated | Untreated | अनुपचारित |
| treated | Treated | उपचारित |
| unknown | Unknown | पता नहीं |

### 4.3 `seed_source` (farm_crop_cycles)

| Code | English | Hindi | seed_id |
|---|---|---|---|
| catalogue | Seed Catalogue | बीज सूची से | Required |
| farm_saved | Farm-Saved Seed | अपने खेत का बीज | NULL |
| local | Local Seed | स्थानीय बीज | NULL |
| other | Other | अन्य | NULL |
| unknown | Unknown | पता नहीं | NULL |

### 4.4 Quantity units

| Code | English | Hindi | Basis |
|---|---|---|---|
| g | Gram | ग्राम | weight |
| kg | Kilogram | किलोग्राम | weight |
| quintal | Quintal | क्विंटल | weight |
| count | Number | संख्या | count |

Reuse the existing unit service / codes if they already exist; do not create parallel codes.

---

## 5. Related tables used by seed features (no column changes)

| Table | Role |
|---|---|
| crops, crop_varieties | Seed applicability; Choose Seed filtering |
| sowing_methods.establishment_type | Selects calculator branch and material compatibility |
| farm_crop_cycles (area, area_unit, sowing_method) | Crop area and chosen method |
| crop_field_layouts.configuration (JSON) | Admin density keys (§5.1) |
| farm_crop_layouts.configuration (JSON) + farming_type + growing_system | Farmer accepted layout and farm-specific keys (§5.2) |

### 5.1 Admin layout keys — `crop_field_layouts.configuration`

New keys are optional; `configuration_version` stays 1. Cite sources in `reference_note`.

| Key | Layout types | Type | Admin label (by establishment type) |
|---|---|---|---|
| units_per_m2 *(new)* | random_distribution | decimal > 0 | Seeds / units per m² |
| units_per_metre *(new)* | continuous_row; trench, ridge_furrow when no plant spacing | decimal > 0 | Seeds / setts per metre of row |
| units_per_position *(new)* | individual_row, square, rectangular, triangular, paired_row, grouped_row, flat_bed, raised_bed_single_row, raised_bed_multi_row, ridge_furrow, trench, trellis_based, bower | integer ≥ 1 | Seeds per hill / Seedlings / Pieces per position |
| plants_per_support *(existing)* | pole_based | integer ≥ 1 | Plants per support |
| plants_per_container *(existing)* | grow_bag, container | integer ≥ 1 | Plants per container |
| sites_per_channel / sites_per_raft / sites_per_tower *(existing)* | channel_based, floating_raft, vertical_tower | integer ≥ 1 | Planting sites per unit |
| levels_per_rack, units_per_level, units_per_support *(existing)* | rack_shelf, hanging_bag | integer ≥ 1 | Growing units |
| cells_per_tray *(existing)* | tray | integer ≥ 1 | Cells per tray |
| units_per_site *(new, optional)* | channel_based, floating_raft, vertical_tower, tray | integer ≥ 1 | Seeds / plants per site |
| gap_filling_pct *(new, optional)* | any | decimal 0–100 | Extra for replacement (sourced; empty = none) |

Derived values (plants or units per m², per acre, per hectare) are **calculated and shown**, never stored.

### 5.2 Farmer layout keys — `farm_crop_layouts.configuration`

| Key | Purpose |
|---|---|
| usable_area_pct | 1–100, default 100: paths, margins, irrigation lines on this farm |
| Edited per-position value | Farmer may change `units_per_position`, `plants_per_support`, `plants_per_container` |
| bag_count, container_count, rack_count, support_count, channel_count, raft_count, tower_count, tray_count | Actual structure counts for structure-based layouts |

`units_per_m2` and `units_per_metre` stay admin-only.

---

## 6. Validation rules

**seeds**
- crop_id required, exists. crop_variety_id optional, must belong to crop_id.
- slug required, unique (including soft-deleted), max 220.
- producer_name ≤ 200, brand_name ≤ 150 (optional).
- material_type required, registry §4.1. treatment_status optional, registry §4.2.
- default_unit_code required and must match the material's quantity basis (weight → g/kg/quintal; count → count).
- thousand_unit_weight_g optional, > 0; shown and accepted only for weight materials.
- germination_reference_pct optional, > 0 and ≤ 100.
- sort_order integer ≥ 0. is_active boolean.
- Translations: existing multilingual rules; name required for each required locale. Images: existing image rules.
- Parent, translations and images saved in one transaction.

**farm_crop_cycles (seed fields)**
- seed_source registry §4.3. seed_id required when catalogue, NULL otherwise.
- seed must match the cycle's crop, and its variety or have NULL variety; newly chosen seed must be active and not deleted.
- seed_quantity > 0 when provided; seed_quantity_unit required with quantity and must match the material basis (non-catalogue sources: farmer chooses weight or count).

---

## 7. Calculation rules (Seed Calculator, read-only)

```
1  Establishment type ← farm_crop_cycles.sowing_method → sowing_methods.establishment_type
2  Basis              ← layout type: area-based or structure-based
3  Units
     area-based       effective area = cultivated_area (m², via unit service) × usable_area_pct
                      broadcast     = effective area × units_per_m2
                      rows          = (effective area ÷ row spacing) × units_per_metre
                      positions     = floor(effective area ÷ area per position) × units per position
                      pole_based    = floor(effective area ÷ (support_row_spacing × support_spacing)) × plants_per_support
     structure-based  = actual structure count × sites / units per structure × units_per_site
4  Extra (optional)   ← gap_filling_pct
5  Viability          ← farmer test (not saved) → seeds.germination_reference_pct → none (warning)
6  Output by material quantity basis
     weight → kg = units ÷ (viability) × thousand_unit_weight_g ÷ 1,000,000  (rounded up to 0.1 kg; g below 1 kg)
     count  → units (transplanting also: nursery seed g and optional tray count)
7  Weight source      ← chosen seed; for farm_saved / local an optional "similar seed" (not saved)
8  Status             ← calculated / count_only / insufficient_data (with reasons) / not_applicable
```

Labels: "Minimum required — estimate"; field losses not included unless `gap_filling_pct` is set.

---

## 8. Removed

**Tables (5):** crop_seed_rates, crop_seed_rate_regions, seed_lots, seed_prices, seed_price_regions.

**Columns**
- seeds (16 removed): sku, seed_type, propagation_method, seed_class, is_f1_hybrid, is_organic, is_pelleted, reference_pack_quantity, reference_pack_unit_code, purity_reference_pct, source_id, verification_status, requested_is_active, setup_status, completed_step, **seeds_per_gram** (converted, §9).
- seed_translations: planting_instructions.
- farm_crop_cycles: seed_lot_id (+ FK, index).

**Columns added:** seeds.thousand_unit_weight_g, seeds.sort_order.

---

## 9. Migration notes

- New migration only; never edit executed migrations; no migrate:fresh / reset; do not disable FK checks globally.
- **Convert before dropping:** `thousand_unit_weight_g = ROUND(1000 / seeds_per_gram, 3)` where `seeds_per_gram > 0`; then drop `seeds_per_gram`.
- Add `sort_order` (default 0); optionally seed it from current name order.
- Map any existing `material_type` / `treatment_status` / `seed_source` values outside the registries before enforcing validation.
- Drop order: FK/index of farm_crop_cycles.seed_lot_id → column → crop_seed_rate_regions → seed_price_regions → crop_seed_rates → seed_prices → seed_lots → seeds FKs/indexes/columns → seed_translations.planting_instructions → add/convert new columns → verify indexes.
- Old `planning_snapshot` JSON may contain old rates/prices/lots: keep as history; never query removed tables.
- Back up and confirm the environment before destructive steps; rollback cannot restore dropped data.

---

## 10. Acceptance checklist

- [ ] seeds = 16 columns, seed_translations = 7, seed_images = 7 (30 total) with the listed keys and indexes.
- [ ] Five removed tables absent; removed columns absent; `seeds_per_gram` values converted.
- [ ] farm_crop_cycles has the five seed fields; `seed_lot_id` removed; other fields untouched.
- [ ] Admin seed form: Basic Information (crop, variety, slug, producer, brand, material type, treatment, default unit, sort order), Seed Properties (1000-unit weight, germination/sprouting/survival %), Translations, Images, Publication.
- [ ] Registries for material type, treatment, seed source and units return bilingual labels.
- [ ] Existing Smart Actions (Crop Details, Sowing / Planting Method, Field Layout & Spacing, Soil Assessment, Soil Test), Crop Manager and Crop Timeline still work.
- [ ] Calculator examples (maths fixtures only): wheat broadcast, mustard rows, potato positions → kg; tomato transplant → seedlings + nursery g; dragon fruit pole 3 × 3 × 4 on 1 acre → 449 poles, 1,796 plants; polyhouse grow bags → seedlings.
