# Claude Code task (Backend): Seed module — admin cleanup and existing-feature check — Laravel

**Repo:** `bhoomitraa-backend` (Laravel REST API, Sanctum, Admin + Account areas).
**Requirement:** "Bhoomitraa — Seed Calculator & Seed Record Requirements v1.0" (20 Dec 2026). The parts this task needs are repeated below.
**Builds on:** the seed refactor of 2–3 Dec 2026 (`docs/seeds-changes/seed-refactor-layout-density-api-handoff.md`). Where this prompt differs from that handoff, this prompt wins.
**Run this first.** The admin frontend prompt and the Seed Calculator / Seed Record tasks depend on the contract you report at the end.

## 0. Goal

1. **Check that the existing seed and layout features work** before changing anything, and record the current test baseline.
2. **Simplify the seed master for its only remaining use, the Seed Calculator:**
   - remove the slug, soft delete and image alt text;
   - remove the seed-source registry;
   - remove the seed selector from Crop Stage Timelines;
   - add a "Calculator ready" indicator to the admin Seeds and Field Layout lists.
3. **Remove the five unused seed columns from `farm_crop_cycles`.** Seeds no longer have any link to farmer crops, and the foreign key on these columns blocks seed deletion.

**Not in this task** (later tasks, do not start them):
- the `farm_crop_seed_records` table;
- the Seed Calculator and Seed Record APIs;
- the expense sync;
- the "informational" Smart Action flag;
- the Crop Details Seed Record summary.

**The most important rule: no existing feature may break.** These must all keep working:
- Crop Manager, Add / Edit Crop wizard, edit drafts, planning snapshots;
- Crop Timeline (dialog and page);
- every built Smart Action (Crop Details, Sowing / Planting Method, Field Layout & Spacing, Soil Assessment, Soil Test);
- Irrigation Manager, Farm Manager;
- fertilizer modules and every admin master.

## 1. Ground rules

1. **Read first:** `AGENTS.md`, `SMART_ACTIONS.md`, `docs/seeds-changes/seed-refactor-layout-density-api-handoff.md`, `docs/seeds-changes/seed-management-final-database-structure.md`.
2. **Inspect the real code before changing it.** Never assume a file, class, route, column, config key or enum name. Use the real names and say where they differ from this prompt.
3. **Follow existing patterns:**
   - Admin and Account folders;
   - FormRequests, Resources, services;
   - the error envelope (`status`, `data`, `pagination`, `message`, `errors`);
   - route naming, the migration style and Pest tests.
4. **Keep the code simple:**
   - thin controllers and early returns;
   - no new packages, repositories, events or generic layers.
5. **Migrations:**
   - write new migrations only; never edit executed ones;
   - no `migrate:fresh` or `migrate:reset`; never disable foreign-key checks globally;
   - the development database is disposable (no data migration needed), but report row counts before any destructive step and **wait for my OK** before running it on the persistent database.
6. **Do not commit.**

## 2. Step 0 — check and plan (no code changes)

### 2.1 Existing-feature health check
1. Run the full Pest suite and save the result as the **baseline**. Record the failing test names, grouped by file. The 2 Dec handoff reported 260 baseline failures; say whether that is still true.
2. Run the focused seed and layout tests and say whether they pass:
   - `SeedControllerTest`, `SeedImageTest`, `SeedOptionsTest`;
   - `SeedRefactorSchemaTest`, `SeedRefactorMariaDbTest`;
   - `FieldLayoutDensityTest`, `FieldLayoutSmartActionTest`, `CropFieldLayoutControllerTest`;
   - `FarmerCropCatalogueTest`.
3. Check the six seed-refactor migrations (`2026_12_02_0758*`) against the live dev database:
   - the `migrations` table lists them;
   - `seeds` has the 16 columns listed in the handoff.
   Report any drift.
4. Hit these routes in a test or tinker and report status code and shape:
   - `GET /api/admin/seeds`, `GET /api/admin/seeds/options`;
   - `GET /api/account/seeds`, `GET /api/account/seeds/options`;
   - `POST /api/admin/crop-field-layouts/preview`.

### 2.2 Dependencies to find (file paths and what each does)
1. **`seeds.slug`:**
   - route model binding (`getRouteKeyName`);
   - validation and unique rules, search, resources;
   - factories, seeders, tests;
   - any frontend-facing payload that sends or receives `slug`.
2. **Soft delete on `seeds`:**
   - the `SoftDeletes` trait, `withTrashed` / `onlyTrashed` calls;
   - the "load with trashed" code for historical names;
   - the current `destroy` behaviour;
   - the actual cause of the "seed in use cannot be deleted" error (the FK `farm_crop_cycles_seed_id_foreign`?).
3. **`seed_images.alt_text`:**
   - the `alt_texts` request input, resources, gallery save service.
4. **`seed_sources` registry:**
   - `SeedOptions` (or similar), config, lang files;
   - every consumer in admin and account APIs.
5. **Crop Stage Timelines seed selector:**
   - the endpoint, options payload or relation that lets admins pick seeds as "related records" (the frontend type was `LotSeedProduct` and read `sku`, `setup_status`, packaging);
   - validation, storage (column, pivot or JSON), resources, tests.
6. **`farm_crop_cycles` seed columns** (`seed_id`, `seed_source`, `seed_quantity`, `seed_quantity_unit`, `seed_notes`):
   - why `FarmCropController` (or similar) marks them "legacy";
   - the model's fillable, casts and relations;
   - `FarmCropSeedResource`, the `seed` block in farm crop list/detail, Crop Details and `FarmCropTimelinePresenter`;
   - crop wizard requests, draft handling, `planning_snapshot` builder;
   - the "historical maturity fallback under `planning_snapshot.seed`": does it read `seed_id`, the seed relation, or only snapshot JSON?
   - seeders, factories, tests.
7. **Field Layout registry (`CropFieldLayoutOptions` or similar):**
   - for each layout type, which density key the calculation needs;
   - whether the registry already exposes this as metadata.
8. **Expense:**
   - the current `farm_crop_expenses.expense_category` values and where they are defined. Report only; nothing changes here.

### 2.3 Plan to post
- Files to delete, change and add.
- Migration names and order.
- Every route or payload change, as before → after.
- Risks to existing features, and how each is handled.
- Open questions.

**Wait for my OK before writing code.**

## 3. Decisions already made (do not re-open)

| # | Topic | Decision |
|---|---|---|
| 1 | Seeds vs farmer crops | No relationship. `seeds` is used only by the Seed Calculator. |
| 2 | `farm_crop_cycles` seed columns | Drop `seed_id` (with FK and index), `seed_source`, `seed_quantity`, `seed_quantity_unit`, `seed_notes`. They are unused; the frontend already removed them. |
| 3 | Seed delete | Hard delete. Drop `seeds.deleted_at` and the `SoftDeletes` trait. Allowed only for an inactive seed. |
| 4 | Slug | Drop `seeds.slug` and its unique index. Records are addressed by `id`. |
| 5 | Image alt text | Drop `seed_images.alt_text`. |
| 6 | Seed source registry | Remove completely (admin and account options). |
| 7 | Crop Stage Timelines | Remove the seed selector. That information is entered manually. |
| 8 | Seed master fields kept | `crop_id`, `crop_variety_id`, `producer_name`, `brand_name`, `material_type`, `treatment_status`, `default_unit_code`, `thousand_unit_weight_g`, `germination_reference_pct`, `sort_order`, `is_active`, timestamps; translations (name, description); images (max 8). Material registry, unit rules and viability labels are unchanged. |
| 9 | Seed Record (later task) | Will use its own new table and write to `farm_crop_expenses`. It never links to `seeds`. |

## 4. Database

Final columns after this task:

| Table | Columns |
|---|---|
| `seeds` (14) | id, crop_id, crop_variety_id, producer_name, brand_name, material_type, treatment_status, default_unit_code, thousand_unit_weight_g, germination_reference_pct, sort_order, is_active, created_at, updated_at |
| `seed_translations` (7) | unchanged |
| `seed_images` (6) | id, seed_id, image_path, sort_order, created_at, updated_at |
| `farm_crop_cycles` | every existing column except the five seed columns |

Migration steps (adjust to the real dependencies):
1. Drop the FK `farm_crop_cycles_seed_id_foreign` and its index, then the five seed columns from `farm_crop_cycles`.
2. Drop the `seeds_slug_unique` index, then `seeds.slug`. Drop `seeds.deleted_at`. If rows are soft-deleted, report them; they will be hard-deleted together with their translations, images and files only after my OK.
3. Drop `seed_images.alt_text`.
4. Keep these unchanged:
   - indexes `(crop_id, crop_variety_id, is_active)`, `crop_variety_id`, `material_type`;
   - the CHECK constraints;
   - the translation and image indexes;
   - the cascade FKs.

Write `down()` to recreate structure only, with a comment that dropped data cannot be restored. Verify the migrations on a schema-only copy (as in the 2 Dec handoff), then report.

## 5. Backend code

### 5.1 Seeds admin API
- **Model:**
  - remove `SoftDeletes` and `slug` from fillable and casts;
  - remove any custom route key so binding uses `id`;
  - remove the relation to `FarmCropCycle`.
- **Store / Update requests:**
  - remove `slug` and `alt_texts`;
  - keep the strict unknown-field rejection;
  - all other rules unchanged (variety belongs to crop, unit matches material basis, weight only for weight materials, viability > 0 and ≤ 100, sort order, translations, images).
- **List:**
  - search name, brand, producer (no slug);
  - filters and order unchanged.
- **Destroy:**
  - refuse an active seed (keep the current error);
  - otherwise delete the seed, translations and image rows in one transaction;
  - delete the image files **after commit**;
  - success message unchanged.
- **Resource:**
  - remove `slug`, `alt_text` and anything soft-delete related;
  - add the two fields below.
- **New list and show fields:**
  - `calculator_ready` (bool);
  - `calculator_issues` (array of codes, with localized `calculator_issue_labels`).

  Rules:

  | Code | When |
  |---|---|
  | `inactive` | seed is inactive |
  | `crop_unpublished` | its crop, crop category or (when set) variety is inactive, so farmers cannot see it |
  | `weight_missing` | weight material without `thousand_unit_weight_g` |
  | `viability_missing` | weight material without `germination_reference_pct` (warning only: does **not** make it not ready) |

  `calculator_ready` = no blocking issue (`inactive`, `crop_unpublished`, `weight_missing`). Count materials need no weight. Reuse the existing "published seed" query used by `GET /account/seeds`; do not write a second version of that rule.
- **Images endpoint:** unchanged except that alt text is gone.

### 5.2 Seed options
- Remove `seed_sources` from `GET /admin/seeds/options` and `GET /account/seeds/options`.
- Keep `material_types`, `treatment_statuses`, `quantity_units`, `supported_locales`, `default_locale` unchanged.
- Remove the matching lang keys.

### 5.3 Crop Stage Timelines
- Remove the seed selector completely: its options payload, validation, storage, resource fields, tests and lang keys.
- If seeds are stored in a pivot or a JSON key, report the storage and its row count before removing it, and wait for my OK.
- Every other part of Crop Stage Timelines is unchanged.

### 5.4 Field Layout admin list and show
- Add `calculator_ready` and `calculator_issues` to the admin layout list and show resources:

  | Code | When |
  |---|---|
  | `inactive` | layout inactive |
  | `not_supported` | layout type is quincunx, contour, custom or floor_bed |
  | `density_missing` | the density key this layout type needs is empty: `units_per_m2` (random_distribution); `units_per_metre` (continuous_row, and ridge_furrow / trench without plant spacing); `units_per_position` (position layouts); `plants_per_support`; `plants_per_container`; `units_per_site` (channel, raft, tower, tray) |

- Read "which key" from the registry. If the registry has no such metadata, add one small per-type property (for example `density_key`) instead of a hard-coded list in the resource.
- Add an admin list filter `calculator_ready=0|1` only if the existing filter pattern makes it trivial; otherwise report it as a follow-up.
- No change to the layout wizard, calculation or farmer layout APIs.

### 5.5 Farmer side (only what the column drop requires)
- `FarmCropCycle`: remove the five seed fields from fillable and casts, and remove the `seed` relation.
- Remove `FarmCropSeedResource` and the `seed` block from:
  - the farm crop list and detail;
  - Crop Details;
  - `FarmCropTimelinePresenter`.

  This is a contract change; list it in the final report so the frontend removes `CropDetailsSeed`.
- Crop wizard, drafts and `planning_snapshot`:
  - no seed field is read or written;
  - old draft or snapshot JSON with seed keys still opens and saves (ignore the keys);
  - the maturity fallback keeps working without `seed_id` (if it depends on it, report it and propose the smallest fix).
- Keep `GET /account/seeds` and `GET /account/seeds/options` working; the Seed Calculator will use them. Remove `slug` from their payloads.

### 5.6 Clean-up
Search the codebase (runtime code, not executed migrations) for these and leave none behind:
- `slug` on seeds;
- `alt_text` on seed images;
- `seed_sources`;
- `SoftDeletes` / `withTrashed` on seeds;
- the five `farm_crop_cycles` seed columns;
- `FarmCropSeedResource`;
- the Crop Stage Timeline seed selector.

Update factories and seeders the same way.

## 6. Pest tests

1. **Schema:** exact columns of `seeds` (14), `seed_translations` (7) and `seed_images` (6); the five seed columns and the FK are absent from `farm_crop_cycles`; the kept indexes and CHECKs are present.
2. **Seed CRUD:**
   - create, update, list and show without slug;
   - a request with `slug` or `alt_texts` gets 422 as an unknown field;
   - all existing validation cases still pass.
3. **Delete:**
   - an active seed is refused;
   - an inactive seed is removed with its translations, image rows and files;
   - files stay on disk when the transaction fails.
4. **Options:** no `seed_sources` key in the admin or account options.
5. **Seed `calculator_ready`:**
   - weight seed with weight → ready;
   - without weight → `weight_missing`;
   - without viability → warning only;
   - inactive → `inactive`;
   - inactive crop or category or variety → `crop_unpublished`;
   - count material (sapling) with no weight → ready.
6. **Layout `calculator_ready`:** continuous_row with and without `units_per_metre`, random_distribution with `units_per_m2`, pole_based, grow_bag, quincunx (`not_supported`), inactive.
7. **Crop Stage Timelines:** the existing tests pass without the seed selector; a request still sending it gets the documented response (422 or ignored — state which).
8. **Farmer regression:**
   - create and edit a crop; open an old draft that has seed keys;
   - Crop Details and the farm crop detail have no `seed` key;
   - timeline generation, Sowing Method, Field Layout, Soil Assessment and Soil Test tests pass.
9. **Full suite:** compare with the Step 0 baseline by test name. There must be no new failures, and no unrelated test may be deleted or skipped.

Run Pint and report the real results only.

## 7. Final report (needed by the admin frontend prompt — be complete)

1. Step 0 findings: the baseline result, the drift found, and the dependency list.
2. The final table structures as migrated, migration file names, and rollback notes.
3. Files deleted, changed and added.
4. Routes and payloads changed, as before → after.
5. JSON examples:
   - admin seed list item and seed show, with `calculator_ready` / `calculator_issues`;
   - create request and response;
   - delete success, and delete refused for an active seed;
   - seed options;
   - admin layout list item with `calculator_ready`;
   - Crop Stage Timeline payload without seeds;
   - Crop Details and farm crop detail without `seed`.
6. Frontend changes required, as a list:
   - slug field; alt text;
   - soft-delete wording; `seed_sources`;
   - the Crop Stage Timeline seed selector;
   - `CropDetailsSeed` and the farm crop `seed` type;
   - the new ready chips.
7. Test, Pint and full-suite comparison with the baseline.
8. Open issues and the manual deployment steps (backup, migration order, cache clear).

Clearly separate completed work from pending work. Never claim a migration, test or check passed unless it actually ran.
