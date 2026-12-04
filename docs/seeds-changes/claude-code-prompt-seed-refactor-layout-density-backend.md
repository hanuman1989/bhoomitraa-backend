# Claude Code task (Backend): Seed Management refactor + Field Layout seed density — Laravel

**Repo:** `bhoomitraa-backend` (Laravel REST API, Sanctum, admin + farmer Account areas).
**Run this first.** The frontend prompt depends on the API contract you publish at the end.
**Supersedes:** `claude-code-prompt-seed-management-refactoring.md`.
**Source of truth for tables:** `seed-management-final-database-structure.md` (1 Dec 2026). The essentials are repeated below.

## 0. Goal

Two parts, one task:

**Part A — Seed Management refactor.** Seed Management was built on tables that are now dropped. Remove that functionality completely and move the module to the final, simpler structure: 3 seed tables (30 columns) + 5 seed fields on `farm_crop_cycles`. Two new columns: `seeds.thousand_unit_weight_g` (replaces `seeds_per_gram`) and `seeds.sort_order`.

**Part B — Field Layout & Spacing seed density.** Add optional density and farm-specific keys to the layout registry, admin layout APIs, the farmer Field Layout Smart Action and the layout calculation, so the upcoming Seed Calculator can work for every crop and environment.

**Not in this task:** the Seed Calculator, Choose Seed and Seed Record Smart Actions. Only prepare the data and APIs.

**The most important rule: no existing feature may break.** Crop Manager, Add/Edit Crop wizard, Crop Timeline, crop edit drafts, planning snapshots, Smart Actions (Crop Details, Sowing / Planting Method, Field Layout & Spacing, Soil Assessment, Soil Test, soil report extraction), Irrigation Manager, Farm Manager, fertilizer and all admin masters must keep working.

## 1. Ground rules (read first)

1. **Read before coding:** `AGENTS.md`, `SMART_ACTIONS.md`, `seed-management-final-database-structure.md`, the Field Layout backend task (`claude-code-prompt-field-layout-backend.md`) and the Sowing Method / Field Layout technical requirements (registry, sections 9–12 and 19–20).
2. **Inspect the real code first.** Never assume file, class, route, column or enum names. If a name below differs from the real one, use the real one and say so.
3. **Follow existing patterns exactly:** Account and Admin folders, FormRequests, Resources, policies, services, error envelope, route naming, migration path, Pest test style.
4. **Simple, clean code.** Thin controllers, small services, early returns. No new packages, no repositories, no events, no formula engine.
5. **No fabricated agricultural values.** Every agronomic field is nullable. Missing data returns `insufficient_data` / `not available`, never a guessed number.
6. **Migrations:** new migrations only. Never edit executed migrations. No `migrate:fresh` / `migrate:reset`. Never disable foreign key checks globally.
7. **Destructive steps:** before running them on any persistent database, report the environment, row counts of affected tables/columns and the backup step, and **wait for my explicit OK**. Run them first on a test database.
8. **Do not commit.**

## 2. Step 0 — investigate and post a plan (no code yet)

Inspect and report:

1. **Every dependency on the removed tables and columns** (§4.2), across: migrations, models, relationships, fillable/casts, scopes, controllers, services, FormRequests, Resources, routes, policies, enums, constants, config, seeders, factories, observers, jobs, commands, tests, translations. Give file paths and what each does.
2. **Indirect users of seed data — list each and say how it will be kept working:**
   - Add / Edit Crop wizard seed & sowing step (seed list, seed lot, seed-rate recommendation, quantity), `wizard_progress` keys (e.g. `seed_sowing`), `farm_crop_edit_drafts` payloads, `planning_snapshot` builder.
   - Crop Details Smart Action and crop detail / listing Resources (seed info, lot, rate, price).
   - Sowing Method admin "code is referenced, can't change/delete" check (it may query `crop_seed_rates.sowing_method`).
   - Field Layout admin or farmer code reading `crop_seed_rates` (reference spacing).
   - Knowledge Sources (relations or usage counts from seed rates, seed prices, `seeds.source_id`).
   - Dashboard / stats / admin menu config, public crop endpoints, exports, seeders.
3. **Current values** stored in `seeds.material_type`, `seeds.treatment_status`, `seeds.default_unit_code`, `farm_crop_cycles.seed_source`, `seed_quantity_unit` (distinct values + counts), and how many rows have `seeds_per_gram` and `farm_crop_cycles.seed_lot_id` set.
4. **Field Layout:** the real registry class (`CropFieldLayoutOptions` or similar), its validator, admin layout endpoints (step-2 save, review, finalize, any preview), the farmer `field-layout-spacing` endpoints, `FieldLayoutCalculationService`, and whether `farm_crop_layouts` exists.
5. **Engine:** MariaDB 10.4 vs MySQL 8.4; how CHECK constraints, JSON and DATETIME(6) are handled in existing migrations.

**The plan must list:** files to delete / change / add, migration names, every route removed or changed, the mapping for old codes, risks to existing features and how each is handled, and open questions. **Wait for my OK.**

## 3. Decisions already made (do not re-open)

| Topic | Decision |
|---|---|
| Seed tables | Exactly `seeds` (16), `seed_translations` (7), `seed_images` (7). No other seed tables. |
| Cycle fields | `farm_crop_cycles` keeps `seed_id`, `seed_source`, `seed_quantity`, `seed_quantity_unit`, `seed_notes`. Drop `seed_lot_id`. No other cycle column changes. |
| `seed_quantity` | Means **actual** quantity used. Nothing calculated is ever written to it. |
| Weight | `thousand_unit_weight_g` = weight of 1,000 units in grams (seeds, tubers, setts, cloves…). Converted from `seeds_per_gram`: `ROUND(1000 / seeds_per_gram, 3)` where `seeds_per_gram > 0`. |
| Removed features | Seed rates, regional seed rates, seed lots/batches/certification, seed prices, regional prices, SKU, packaging, seed verification, seed knowledge-source links, seed setup wizard, publication request workflow. Removed completely — no replacement tables. |
| Where removed data was shown | Show nothing, or an explicit "not available" state. Never a guessed value. |
| History | Old `planning_snapshot` / draft JSON may contain old rates, prices or lots. Keep it untouched; never query removed tables to render it; tolerate the extra keys. |
| Seed lot history | Before dropping `seed_lot_id`, append `Lot: <lot_number>` to `seed_notes` of cycles that had a lot (keep existing notes). Report the count. |
| Code lists | Backend registry (config / enum class), not tables: material type, treatment status, seed source, quantity units (§5). |
| Density | Lives in Field Layout configuration JSON — **not** in `seeds`. |
| Seed Smart Actions | Not implemented here. Their keys stay unreleased / under progress exactly as today. |

## 4. Part A — database

### 4.1 Final `seeds` (16 columns)

```
id                        BIGINT UNSIGNED PK AI
crop_id                   BIGINT UNSIGNED NOT NULL      FK crops.id
crop_variety_id           BIGINT UNSIGNED NULL          FK crop_varieties.id
slug                      VARCHAR(220) NOT NULL         UNIQUE
producer_name             VARCHAR(200) NULL
brand_name                VARCHAR(150) NULL
material_type             VARCHAR(40)  NOT NULL
treatment_status          VARCHAR(30)  NULL
default_unit_code         VARCHAR(20)  NOT NULL
thousand_unit_weight_g    DECIMAL(14,3) NULL            > 0
germination_reference_pct DECIMAL(5,2)  NULL            > 0 and ≤ 100
sort_order                INT UNSIGNED NOT NULL DEFAULT 0
is_active                 TINYINT(1) NOT NULL DEFAULT 0
created_at, updated_at    DATETIME(6) NOT NULL
deleted_at                DATETIME(6) NULL              SoftDeletes
Indexes: UNIQUE(slug), (crop_id, crop_variety_id, is_active), (crop_variety_id), (material_type)
CHECKs (if the engine supports them): weight > 0, germination > 0 and ≤ 100
```

`seed_translations` (7): id, seed_id (FK CASCADE), locale, name, description, timestamps; UNIQUE(seed_id, locale), INDEX(locale, name).
`seed_images` (7): unchanged; INDEX(seed_id, sort_order, id).

### 4.2 Removed

- **Tables:** `crop_seed_rate_regions`, `seed_price_regions`, `crop_seed_rates`, `seed_prices`, `seed_lots` (+ any other table found in Step 0 that exists only for removed features — report first, don't drop without my OK).
- **`seeds` columns:** sku, seed_type, propagation_method, seed_class, is_f1_hybrid, is_organic, is_pelleted, reference_pack_quantity, reference_pack_unit_code, purity_reference_pct, source_id (+FK), verification_status, requested_is_active, setup_status, completed_step, seeds_per_gram (after conversion) — plus any other column not in §4.1.
- **`seed_translations`:** planting_instructions.
- **`farm_crop_cycles`:** seed_lot_id (+FK, index).

### 4.3 Migration order (adjust to real dependencies)

1. Add `seeds.thousand_unit_weight_g`, `seeds.sort_order`; convert `seeds_per_gram`; set `sort_order` from current name order (optional).
2. Map stored codes outside the registries (§5) to registry codes; report the mapping.
3. Append lot numbers to `farm_crop_cycles.seed_notes`; drop `seed_lot_id` FK, index, column.
4. Drop region pivots, then `crop_seed_rates`, `seed_prices`, `seed_lots`.
5. Drop removed `seeds` FKs/indexes, then columns; drop `planting_instructions`.
6. Add/verify final indexes and CHECKs; verify final column lists.

Use separate, clearly named migrations (e.g. `add_weight_and_sort_order_to_seeds`, `drop_seed_lot_from_farm_crop_cycles`, `drop_seed_rate_price_lot_tables`, `simplify_seeds_columns`). `down()` recreates structure only and must say in a comment that dropped data cannot be restored.

## 5. Part A — registries (config / enum, not tables)

Expose them through the existing options/lookup endpoint pattern (admin and farmer), with en/hi labels.

**material_type** — code · quantity basis · default unit · viability label · establishment types

| Code | Basis | Unit | Viability label | Establishment |
|---|---|---|---|---|
| seed | weight | kg | Germination % | direct_sowing, transplanting (nursery) |
| seedling, sapling, grafted_sapling, tissue_culture_plant | count | count | Survival % | transplanting |
| cutting, rooted_cutting, sucker, runner, slip, vine_cutting | count | count | Survival % | vegetative_planting |
| tuber, bulb, corm, clove, rhizome, sett | weight | kg | Sprouting % | vegetative_planting |
| spawn | count | count | — | other |

Hindi: बीज, पौध, पौधा, कलमी पौधा, टिशू कल्चर पौधा, कटिंग, जड़युक्त कटिंग, सकर, रनर, स्लिप, बेल कटिंग, कंद, बल्ब (गांठ), घनकंद, कली, प्रकंद, सेट (टुकड़ा), स्पॉन.

**treatment_status:** untreated (अनुपचारित), treated (उपचारित), unknown (पता नहीं).
**seed_source:** catalogue (बीज सूची से), farm_saved (अपने खेत का बीज), local (स्थानीय बीज), other (अन्य), unknown (पता नहीं).
**quantity units:** g, kg, quintal (weight), count (संख्या). Reuse existing unit codes/service if present — don't create parallel codes.

## 6. Part A — backend code

### 6.1 Remove completely
Models, relationships, controllers, services, requests, resources, routes, policies, enums, seeders, factories, tests, translation keys and menu/config entries for every removed feature (§3). Remove `Seed` relationships to lots, prices, rates and knowledge sources; remove `KnowledgeSource` relations/counters to seed rates and prices (keep everything else in Knowledge Sources).

### 6.2 Admin Seeds API (simplified CRUD)
- Replace the multi-step setup wizard endpoints with plain **list / show / store / update / destroy (soft) / restore if it exists today** + image upload/remove/reorder (keep the existing image mechanism).
- List: search (name, brand, producer), filters crop, variety, material type, status; sort by `sort_order`, then name; pagination.
- Store/update in **one transaction**: seed + all locale translations + images metadata.
- Validation:
  - crop_id required/exists; crop_variety_id optional and must belong to the crop
  - slug required, unique (including soft-deleted), ≤ 220
  - producer_name ≤ 200, brand_name ≤ 150
  - material_type required (registry); treatment_status optional (registry)
  - default_unit_code required and must match the material's quantity basis
  - thousand_unit_weight_g optional, > 0, **only for weight materials** (reject for count materials)
  - germination_reference_pct optional, > 0 and ≤ 100
  - sort_order integer ≥ 0; is_active boolean
  - translations / images: existing rules
- Resource returns only retained fields + localized registry labels (material, treatment, unit, viability label).

### 6.3 Keep these working (update, don't remove)
- **Add / Edit Crop wizard seed & sowing step:** keep seed source, seed selection (active, non-deleted seeds of the crop; variety match or NULL), seed quantity + unit, notes. Remove lot fields and the seed-rate recommendation; where the UI expected a recommendation, return `seed_recommendation: null` (or remove the key if the frontend is updated in the same release — state which). Keep `wizard_progress` keys and step numbering unchanged. Validation: `seed_id` required only when `seed_source = catalogue`, NULL otherwise.
- **Drafts and snapshots:** reading an old draft/snapshot with `seed_lot_id`, rate or price keys must not fail; ignore those keys. New snapshots stop writing them.
- **Crop Details / crop Resources:** show seed name (load trashed), source, actual quantity + unit, notes. No lot, rate or price.
- **Sowing Method admin:** "code is referenced" check now uses `farm_crop_cycles.sowing_method` and `crop_field_layouts.sowing_method_id` only.
- Anything else Step 0 finds: replace the dependency with a "not available" state.

## 7. Part B — Field Layout & Spacing seed density

### 7.1 Registry keys (all optional; `configuration_version` stays 1; reject unknown keys as today)

**Master keys** (`crop_field_layouts.configuration`, admin):

| Key | Layout types | Type | Farmer may edit |
|---|---|---|---|
| units_per_m2 | random_distribution (was `{}`; now `{}` or `{units_per_m2}`) | decimal > 0 | No |
| units_per_metre | continuous_row; ridge_furrow, trench (used only when no plant spacing) | decimal > 0 | No |
| units_per_position | individual_row, square, rectangular, triangular, paired_row, grouped_row, flat_bed, raised_bed_single_row, raised_bed_multi_row, ridge_furrow, trench, trellis_based, bower | integer ≥ 1 | Yes |
| plants_per_support (existing) | pole_based | integer ≥ 1 | Yes |
| plants_per_container (existing) | grow_bag, container | integer ≥ 1 | Yes |
| units_per_site | channel_based, floating_raft, vertical_tower, tray | integer ≥ 1 | Yes |
| gap_filling_pct | all except custom | decimal 0–100 | No |

**Farmer-only keys** (`farm_crop_layouts.configuration`; rejected in master configuration):

| Key | Layout types | Type |
|---|---|---|
| usable_area_pct | all area-based layouts | decimal 1–100, default 100 when absent |
| container_count | grow_bag, container | integer ≥ 1 |
| support_count | hanging_bag | integer ≥ 1 |
| rack_count | rack_shelf | integer ≥ 1 |
| channel_count / raft_count / tower_count | channel_based / floating_raft / vertical_tower | integer ≥ 1 |
| tray_count | tray | integer ≥ 1 |

Registry metadata per key: `scope` (master | farmer), `farmer_editable`, label en/hi, **label variants by establishment type** (direct_sowing → "Seeds per hill" / "बीज प्रति स्थान"; transplanting → "Seedlings per position" / "पौध प्रति स्थान"; vegetative_planting → "Pieces per position" / "टुकड़े प्रति स्थान"; generic when unknown), display unit, min/max/step, help text. Same pattern for `units_per_m2` (seeds/units per m²) and `units_per_metre` (seeds/setts per metre).

Old saved masters and plans without these keys stay valid.

### 7.2 Calculation (`FieldLayoutCalculationService`)
Extend, don't rewrite. Set `calculation_version: 2` for new results; old saved results keep version 1.

- Effective area `A = area_m2 × usable_area_pct / 100` (default 100). Add the assumption `usable_area_pct_applied` when < 100.
- Keep existing geometry results (row length, positions, supports, growing area).
- Add **`planting_units`** when the density is known:

| Layout | planting_units |
|---|---|
| random_distribution | A × units_per_m2 (was manual_required; now estimated when set) |
| continuous_row, ridge/trench without plant spacing | row length × units_per_metre |
| position layouts | positions × units_per_position |
| pole_based | supports × plants_per_support (existing plants) |
| grow_bag, container | container_count × plants_per_container |
| rack_shelf | rack_count × levels_per_rack × units_per_level |
| hanging_bag | support_count × units_per_support |
| channel / raft / tower | count × sites_per_* × units_per_site (units_per_site absent → planting_units null; sites still shown) |
| tray | tray_count × cells_per_tray × units_per_site |

- Structure layouts with farmer counts now return `estimated` (previously `manual_required`); without counts they stay `manual_required`.
- If density is missing: geometry stays as today; `planting_units: null` with warning `density_not_set`.
- `gap_filling_pct` set → also `planting_units_with_extra = ceil(planting_units × (1 + pct/100))`.
- Add display values for area-based layouts: `units_per_m2_effective`, `units_per_acre`, `units_per_hectare` (gross, before usable %), using whole positions/supports where the layout has them.
- Round counts down for capacity; `ceil` only for the with-extra figure. Units are generic "planting units"; **no seed kg here**.
- Localized labels: e.g. "≈ 1,796 plants (449 supports × 4)", "≈ 39,674 seeds", "Seed density not set — ask your admin".

### 7.3 APIs
- **Admin layout step-2 save / review / finalize:** accept and validate the new master keys; review payload includes them with labels and derived density. Add (or reuse) **`POST /admin/crop-field-layouts/preview`** that returns the same derived values (per m², per acre, per hectare, planting units for 1 acre) from the calculation service, so the admin screen never calculates on its own.
- **Farmer `field-layout-spacing` GET / preview / PUT:** `fields[]` now includes farmer-scope keys and editable density keys with the establishment-type label of the saved sowing method; master-only keys are returned read-only (`editable: false`). Save validates farmer keys; existing revision, staleness, usage and status rules unchanged.
- **Staleness:** a master density change does **not** mark a saved plan stale (snapshot rule).

### 7.4 Localization
en/hi keys for all new labels, help texts, warnings and summary templates.

## 8. Pest tests

1. **Schema:** exact columns for seeds (16), seed_translations (7), seed_images (7); removed tables/columns absent; indexes and FKs; `seeds_per_gram` converted (e.g. 25 → 40.000, 300 → 3.333); lot numbers appended to notes.
2. **Seeds admin:** create/update/list/show/soft delete with translations and images; validation (variety of another crop, weight on a count material, germination 0 or 101, duplicate slug incl. trashed); sort order.
3. **Registries:** labels en/hi; unknown code rejected.
4. **Crop wizard:** create and edit a crop with catalogue seed, farm-saved seed and no seed; `seed_id` rule; old draft with `seed_lot_id`/rate keys still opens and saves; `wizard_progress` unchanged.
5. **Crop Details / crop Resources:** seed shown (including soft-deleted seed); no lot/rate/price keys.
6. **Sowing Method admin:** referenced-code check works without `crop_seed_rates`.
7. **Field Layout registry:** new keys valid on the right types only; farmer keys rejected in masters; `random_distribution` accepts `{}` and `{units_per_m2}`; old configs valid.
8. **Calculation:** wheat broadcast (A × units_per_m2); continuous rows × units per metre; rectangular positions × units per position; pole 1 acre 3×3×4 → 449 supports, 1,796 plants; usable 90 % → 404 / 1,616; grow bags 1,000 × 2 → 2,000; density missing → planting_units null + warning; gap filling ceil; calculation_version 2.
9. **Farmer Field Layout:** editable vs read-only keys; save with usable_area_pct and counts; stale rules unchanged; usage/status unchanged.
10. **Regression:** run the full suite — Crop Timeline, Crop Details, Sowing Method, Field Layout, Soil Assessment, Soil Test, extraction, Irrigation, Farm and admin master tests must pass. Do not delete or skip unrelated tests.
11. `grep` for removed table/column names outside historical migrations: none at runtime.

Run Pest, Pint and static analysis if configured. **Report real results only.**

## 9. Final report (needed by the frontend prompt — be complete)

1. Final table structures (as migrated) and row counts touched.
2. Removed tables, columns, FKs, indexes; migration file names; rollback notes.
3. Code-mapping table applied to stored values; lot notes appended count.
4. Files deleted / changed / added.
5. **Routes removed** and **routes changed/added**, with names.
6. JSON examples: admin seed list item, seed show, store request/response, validation error; registry/options payload; crop wizard seed step payload (before/after); Crop Details seed block; admin layout review with density; admin layout preview; farmer field-layout GET (fields with editable flags and labels), preview and save responses for broadcast, rows, pole and grow bag.
7. Calculation coverage table (version 2).
8. Features checked for regressions and how.
9. Test, lint and static-analysis results.
10. Open issues, limitations and manual deployment steps (backup, migration order, cache/config clear).

Clearly separate completed work from pending work. Never claim a migration, test or build passed unless it actually ran.
