# Claude Code Prompt — Crop Season Mapping (Backend)

**Project:** Bhoomitraa (Laravel REST API backend)
**Module:** Admin → Crop Manager → Crops (Create / Edit / Details / Listing)
**Change:** Add **Applicable Seasons** (many-to-many) to the crop master
**Scope:** Backend only. Frontend will be done separately from the API contract you produce.

---

## 0. Role and working rules

You are working in the existing Bhoomitraa Laravel backend. Act as a senior Laravel API developer.

- Follow the **existing** project architecture, naming, folder structure, FormRequests, API Resources, services, response envelope, error format, admin guard/abilities, translation handling and test style. Read before you write.
- Keep it simple. No new packages, no repository layer, no pivot model, no event bus, no unrelated refactoring.
- Never present a guess as an existing fact. If a file, route, column or relation I mention does not exist or differs, follow the **real code** and report the difference.
- The project is in development, but this task still has to be backward compatible (section 11). Do not wipe, reseed or reset the database.

---

## 1. Goal

Today crops and seasons are independent. A crop can be grown in more than one season (e.g. maize in Kharif and Zaid), so a single `season_id` on `crops` is wrong.

Add a `crop_seasons` pivot and let admins set a crop's applicable seasons from the existing Create/Edit Crop form. This is **general crop-level applicability** only. It does **not** replace `crop_stage_timeline_seasons` or `crop_activity_template_seasons`.

Later consumers (not in this task): Farmer Crop Manager / selection wizard, Growth Stage Timeline Builder, Crop Activity Timeline Builder, Yield Benchmarks, Public Crop Catalogue.

---

## 2. Schema facts from the latest uploaded SQL dump (verify against live migrations)

These come from the project's SQL snapshot (MariaDB 10.4 export). Confirm each one against the actual migrations and models before relying on it.

**`crops`**: `id`, `category_id` (FK `crop_categories`), `slug` (unique), `scientific_name`, `crop_code` (unique), `image`, `is_active` (default 0), `ai_diagnosis_enabled`, `crop_color`, `is_recommendate` (existing spelling, **do not rename**), `created_at`, `updated_at` (`datetime`). Charset `utf8mb4`, collation `utf8mb4_unicode_ci`.

**`seasons`**: `id`, `slug` (unique), `is_active` (default 0, indexed), `start_month`, `end_month`, `icon`, timestamps. Seeded rows: `kharif`, `rabi`, `zaid`. **Use the live IDs, never hard-coded ones.**

**`season_translations`**: `season_id`, `locale`, `name`, `description`; unique (`season_id`, `locale`); FK cascades on season delete.

**Existing season pivots follow this convention, so match it:**

```sql
-- crop_activity_template_seasons / crop_stage_timeline_seasons
PRIMARY KEY (parent_id, season_id)
KEY idx_..._reverse (season_id, parent_id)
FK parent_id -> parent(id) ON DELETE CASCADE
FK season_id -> seasons(id)            -- no ON DELETE clause = RESTRICT
-- no id column, no timestamps
```

**Other tables that link a crop to a season (relevant to section 12):**
- `crop_activity_templates.crop_id` + `crop_activity_template_seasons.season_id` (templates also have a `season_scope` column: `all` / specific)
- `crop_stage_timelines.crop_stage_id` → `crop_stages.crop_id` + `crop_stage_timeline_seasons.season_id`
- `crop_yield_benchmarks.crop_id` + `crop_yield_benchmarks.season_id` (nullable)
- `farm_crop_cycles` references crop and season (**historical farmer data: never modify**)
- Fertilizer recommendations are matched by crop and season: **inspect** the real current tables/pivots, because that module was recently rebuilt.

---

## 3. Step 1: Inspect first and report before coding

Read and summarise, briefly, before making changes:

1. `composer.json` / `composer.lock`: Laravel and PHP versions.
2. `Crop` and `Season` models: relations, casts, translation relations/accessors, return-type style.
3. Admin crop routes in `routes/api.php` (or the included route files): exact URIs, HTTP verbs, and whether update is `PUT`/`PATCH` or `POST` + `_method` spoofing (multipart).
4. Admin crop controller(s), FormRequests (store/update), service(s), Resources (list item vs details), and how the listing builds search, category filter, active filter, sorting and pagination.
5. How the create/update currently handles the image upload and its cleanup on failure, and where the DB transaction starts and ends.
6. The Season Master admin API: routes, query params (does it support `is_active` / `status` / an options mode?), resource fields, pagination.
7. How season and crop names are resolved per locale (relation name, fallback logic, `X-Locale` / `Accept-Language` handling).
8. Existing tests for crops and seasons, factories, and how admin auth is set up in tests.
9. A `grep` of migrations and models for `season_id` to list **every** table that links seasons to crop-level configuration (confirms section 2 and finds fertilizer recommendation season scoping).
10. The crop delete flow, if one exists: is a crop hard-deleted, and do other FKs already block deletion?

**Stop and ask** instead of guessing if any of these is true:
- the crop create/update is not transactional and making it transactional needs a broader rewrite;
- the update endpoint is multipart and the frontend's array convention can't be determined;
- the Season Master API can't return active options without breaking current consumers.

---

## 4. Migration: `crop_seasons`

Create one new migration. Do not edit any already-run migration.

```php
Schema::create('crop_seasons', function (Blueprint $table) {
    $table->unsignedBigInteger('crop_id');
    $table->unsignedBigInteger('season_id');

    $table->primary(['crop_id', 'season_id']);
    $table->index(['season_id', 'crop_id'], 'idx_crop_seasons_reverse');

    $table->foreign('crop_id', 'fk_crop_seasons_crop')
        ->references('id')->on('crops')
        ->cascadeOnDelete();

    $table->foreign('season_id', 'fk_crop_seasons_season')
        ->references('id')->on('seasons')
        ->restrictOnDelete();
});
```

- Match the engine/charset/collation of the existing tables (InnoDB, `utf8mb4`, `utf8mb4_unicode_ci`), the way other recent migrations in this repo do it.
- Use the index and FK naming style the repo uses (`idx_*_reverse`, `fk_*`). Adjust the names above if the convention differs.
- **Delete policy:** cascade on crop delete (pivot rows belong to the crop; same as other crop-owned pivots) and restrict on season delete (same as `crop_activity_template_seasons` and `crop_stage_timeline_seasons`). If the repo's real conventions differ, follow them and report it.
- `down()`: `Schema::dropIfExists('crop_seasons');`
- No `id`, no timestamps, no `season_id` / JSON column on `crops`, no new season or translation table, and **no data backfill**.

---

## 5. Models

**Crop**

```php
public function seasons(): BelongsToMany
{
    return $this->belongsToMany(Season::class, 'crop_seasons', 'crop_id', 'season_id');
}
```

**Season**

```php
public function crops(): BelongsToMany
{
    return $this->belongsToMany(Crop::class, 'crop_seasons', 'season_id', 'crop_id');
}
```

Follow the existing import and return-type style. No pivot model and no `withTimestamps()`.

---

## 6. Request field and validation

### 6.1 Field

`season_ids`: array of season IDs. It is optional on update and conditionally required on create (see 6.3).

```json
{ "season_ids": [7, 8] }
```

### 6.2 Multipart / empty-array handling (important)

The Create/Edit Crop form uploads an image, so requests are probably `multipart/form-data`. Multipart cannot send an empty array, and `ConvertEmptyStringsToNull` turns `season_ids=` into `null`. Fix this in the FormRequest `prepareForValidation()`:

- Key **absent** → leave it absent. This means "preserve existing mappings" on update.
- Key **present** with `null`, `''` or `[]` → normalise to `[]`. This means "clear the selection".
- Array present → cast numeric strings to integers.

Document in the API contract exactly how the frontend sends "empty selection" in multipart: **`season_ids` sent once with an empty value**. If the existing update is JSON rather than multipart, keep the same normalisation anyway; it does no harm.

### 6.3 Rules

Base rules (create and update):

```php
'season_ids'   => ['sometimes', 'array'],   // create: see conditional rule below
'season_ids.*' => ['integer', 'distinct:strict', Rule::exists('seasons', 'id')],
```

Business rules: put them in `withValidator()` / `after()` or in the service, whichever the repo already uses. Compute:

- `existing` = the crop's current mapped season IDs (empty on create)
- `submitted` = normalised `season_ids` (only if the key is present)
- `final` = `submitted` if present, else `existing`
- `added` = `submitted − existing`
- `finalIsActive` = the crop's `is_active` after this request (submitted value, else the current value)
- `wasActive` = the crop's current `is_active` (false on create)

| # | Rule | Error key |
|---|---|---|
| R1 | Every season in `added` must be **active** (`seasons.is_active = 1`). Already-mapped inactive seasons may be kept. | `season_ids.{index}` |
| R2 | **Create** with `finalIsActive = true`: `season_ids` is required and must contain ≥ 1 season (all active by R1). | `season_ids` |
| R3 | **Create** with `finalIsActive = false`: `season_ids` optional; empty allowed. | — |
| R4 | **Activation** (`wasActive = false` → `finalIsActive = true`): `final` must contain ≥ 1 **active** season. | `season_ids` |
| R5 | **Configured active crop** (`wasActive = true`, `existing` not empty) and `season_ids` **submitted**: `final` must contain ≥ 1 **active** season. An explicit `[]` is rejected. | `season_ids` |
| R6 | **Legacy active crop** (`wasActive = true`, `existing` empty): omitted or `[]` is allowed (stays unconfigured); a non-empty list must satisfy R1 and contain ≥ 1 active season. | `season_ids` |
| R7 | `season_ids` **omitted** on update and no activation: no season checks at all, even if every mapped season has since become inactive. Unrelated edits must never be blocked or change mappings. | — |
| R8 | Inactive crop: any `final`, including empty. | — |
| R9 | Removing seasons must pass the dependency guard (section 12). | `season_ids` |

Use clear English messages, for example:
- "Season \"Zaid\" is inactive and cannot be newly assigned."
- "An active crop must have at least one active applicable season."
- "Select at least one active season before activating this crop."

---

## 7. Create flow

Inside the **existing** create transaction:

1. Create the crop (existing logic).
2. Save the translations (existing logic).
3. `$crop->seasons()->sync($seasonIds);` (skip if empty).
4. Any other existing DB writes.

Keep the existing image upload and failure cleanup exactly as it is. If any DB step fails, the whole transaction rolls back and the uploaded file is cleaned up by the existing mechanism. Never expose raw DB errors; use the existing error handling.

---

## 8. Update flow

In the existing update transaction:

- `season_ids` absent → do not touch the pivot.
- `season_ids` present → run the dependency guard (section 12) for `existing − submitted`, then `$crop->seasons()->sync($submitted)`.
- Lock the crop row (`lockForUpdate()`) when reading `existing`, if the repo already uses row locks for master updates. Otherwise just read inside the transaction.
- Never remove an inactive mapping implicitly. It is removed only when the admin's submitted list leaves it out.
- Seasons becoming inactive must not deactivate crops. No listener, observer or job for that.

---

## 9. Response: Crop Details / Edit and Crop Listing

Add two fields to **both** the details resource and the listing item resource. Keep every existing field and the envelope unchanged.

```json
{
  "season_ids": [7, 8],
  "seasons": [
    { "id": 7, "slug": "rabi", "name": "Rabi", "is_active": true },
    { "id": 8, "slug": "zaid", "name": "Zaid", "is_active": false }
  ]
}
```

- Include **active and inactive** mapped seasons. `is_active` is a real boolean.
- `name` is resolved through the existing season translation mechanism and fallback (admin UI is English).
- Order: `start_month` ascending, then `id` (Kharif, Rabi, Zaid order should come naturally); otherwise follow the Season Master's existing order. State which one you used.
- No mappings → `"season_ids": []`, `"seasons": []` (never `null`).
- Add `icon` only if the existing Season resource already exposes it. Don't invent fields.
- Use `whenLoaded('seasons')` so other endpoints that reuse the resource are unaffected; load seasons and their translations explicitly where needed.
- Eager load (`seasons` + the translation relation, constrained to the needed locale if the repo does that) on details, listing, and the create/update response. No N+1.

---

## 10. Crop Listing: `season_id` filter

Optional query parameter on the existing admin crop listing:

```
GET <existing-admin-crops-list-uri>?season_id=7
```

- Validate: `nullable|integer|exists:seasons,id`. **Inactive seasons are allowed** as a filter, so admins can find crops still mapped to them.
- Apply: `->whereHas('seasons', fn ($q) => $q->whereKey($seasonId))`, or the equivalent in the existing query builder style.
- It combines (AND) with the existing search, category, active/inactive filters, sorting and pagination. Without `season_id` the listing is identical to today, so crops without mappings stay visible.
- Optional: if the listing returns a `filters` / `meta` block, echo `season_id` the same way the other filters are echoed. Don't add a new block if none exists.

---

## 11. Backward compatibility (critical)

- No automatic season assignment, no automatic crop deactivation, nothing hidden from current APIs.
- Legacy active crops without mappings stay editable without `season_ids` (R6, R7).
- No changes to crop IDs, slugs, translations, images or publication flags beyond what the admin submits.
- No changes to `farm_crop_cycles`, farmer timelines, `crop_stage_timelines` and their pivots, `crop_activity_templates` and their pivots, yield benchmarks, fertilizer recommendations, seeds, or the public catalogue / farmer crop selection queries.
- Existing API consumers keep working: only additive response fields and one optional query param.

---

## 12. Dependency guard when removing seasons

When `removed = existing − submitted` is not empty, check for explicit crop-level configuration that still uses a removed season **for this crop**. Inspect the real relations first (step 3, item 9). Expected checks:

| Configuration | Query (per removed season S, crop C) |
|---|---|
| Crop activity templates | `crop_activity_templates.crop_id = C` joined to `crop_activity_template_seasons.season_id = S` (explicit pivot rows only; `season_scope = all` templates do not count) |
| Growth stage timelines | `crop_stage_timelines` → `crop_stages.crop_id = C` joined to `crop_stage_timeline_seasons.season_id = S` |
| Yield benchmarks | `crop_yield_benchmarks.crop_id = C AND season_id = S` |
| Fertilizer recommendations | Only if the current schema scopes them by season and crop: same idea, using the real table/pivot |

- Count active **and** inactive configuration rows: they still exist and still reference the season.
- Use one grouped `COUNT` query per configuration type (grouped by season), not a query per row.
- If anything is found, fail with **422** under `season_ids`, naming the season and the counts. Example:
  `"Cannot remove Kharif: it is used by 4 crop activity templates and 1 growth stage timeline for this crop. Update those first."`
- Never delete or modify dependent records.
- **`farm_crop_cycles` is not a blocker.** Historical and current farmer cycles keep their `season_id` unchanged. Removing crop-level applicability only affects future selection (later task).
- Adding the first mappings to a legacy crop is not a removal, so no guard applies, even if existing templates reference other seasons. Report such mismatches in your summary (section 16); don't block.

Put the guard in a small, focused method or class (for example `CropSeasonDependencyChecker` or a private method in the existing crop service), following the repo's service layout.

---

## 13. Season options for the frontend

The form needs: `id`, `slug`, `name`, `is_active`, ideally sorted like the response in section 9.

1. If the existing admin Season Master list already supports an active filter and/or unpaginated/large `per_page` and returns those fields → **reuse it** and document the exact call.
2. If it lacks only an active filter → add an **optional, backward-compatible** filter param in the existing style.
3. Only if neither is possible without breaking consumers → **stop and propose** one lightweight admin endpoint (e.g. `GET .../seasons/options`) with the reason, before implementing it.

Note: the Edit form must display mapped **inactive** seasons from the crop details response (section 9), even if the options list only returns active ones.

---

## 14. Security and performance

- Reuse the existing admin Sanctum guard, middleware and ability/policy checks for crop create/update/view. No new permission unless the repo has per-field abilities.
- Validate everything server-side; use Eloquent / query builder bindings only.
- Composite PK prevents duplicates; `distinct` rejects duplicate input.
- One transaction per write. Eager loading on reads. No extra queries per listing row.
- No internal error details in responses.

---

## 15. Tests

Follow the existing feature-test style, factories and admin auth helpers. Use live season factories/seeders, never hard-coded IDs.

**Database**
- Migration creates `crop_seasons` with the composite PK, reverse index and both FKs; rollback drops it.
- Duplicate `(crop_id, season_id)` insert fails.
- Deleting a crop cascades its pivot rows (only if crop deletion exists and is otherwise possible).
- Deleting a mapped season is blocked by the FK.

**Create**
- Active crop with one season; active crop with multiple seasons.
- Inactive crop without seasons.
- Reject active crop with no seasons / missing `season_ids`.
- Reject a non-existent ID, a non-integer, duplicate IDs, and an inactive season.
- Multipart request with `season_ids[]` works.
- A DB failure after crop insert rolls back the crop, translations and pivot (and the existing image cleanup still runs).

**Update**
- Add, remove, replace seasons.
- `season_ids` omitted → mappings unchanged (including an inactive mapped season).
- Keep an existing inactive mapping while adding an active one → OK.
- Newly add an inactive season → 422.
- Configured active crop with `season_ids` empty → 422.
- Configured active crop whose only remaining submitted season is inactive → 422 (R5).
- Activate an inactive crop with no active season → 422; with one → OK.
- Legacy active crop (no mappings): unrelated update without `season_ids` → OK; with `[]` → OK; with valid seasons → OK.
- Multipart "empty selection" convention clears mappings on an inactive crop.
- Removal blocked by an activity template / stage timeline / yield benchmark (and fertilizer recommendation if applicable) → 422 with the message; no rows changed.
- `farm_crop_cycles` referencing a removed season do **not** block, and are unchanged afterwards.
- A forced failure during sync rolls back the whole update.

**Read APIs**
- Details returns `season_ids` + `seasons` with `is_active` for active and inactive mappings; empty arrays when none.
- Listing returns the same fields per row, with no N+1 (assert the query count stays constant as rows grow, if the repo already does query-count assertions; otherwise eager-load check).
- `season_id` filter returns only mapped crops and combines with search, category, status, sort and pagination.
- An invalid `season_id` gives 422; an inactive season as filter is allowed.
- Crops without mappings stay in the default listing.
- Unauthenticated → 401; admin without the crop ability → 403 (per existing setup).

Run the full test suite. Report any failures that existed before your change separately from new failures.

---

## 16. Deliverables (report back)

1. Inspection summary (section 3), including every difference from this prompt.
2. New migration file and migration command (`php artisan migrate`); rollback command.
3. Modified models.
4. Modified/new FormRequests, services, controllers, Resources (file list + short purpose each).
5. Routes changed (expected: none, or only an optional filter).
6. Final **API contract** for the frontend, using real URIs:
   - Create request example (JSON and multipart form fields)
   - Update request examples: replace, clear (multipart convention), omit
   - Details response example
   - Listing response example (one row) + `season_id` filter example
   - Season options call: exact URI, params and response
   - Validation error examples (inactive season, active crop without seasons, dependency conflict)
7. Validation and backward-compatibility rules as implemented (the R1–R9 table with any changes).
8. Test results: totals, new tests, pre-existing failures.
9. Risks/blockers, including:
   - active crops currently with **no** season mappings (count), so data can be configured;
   - crops whose existing activity templates / stage timelines / yield benchmarks reference seasons that are not in the crop's mappings (counts per crop), to configure later;
   - any convention conflict found (FK policy, update verb, multipart handling).

Also write the contract to `docs/crop-seasons/CROP_SEASON_MAPPING_API.md` in the repo (same practice as earlier modules).

---

## 17. Out of scope

- Frontend changes.
- Behaviour changes in: Farmer Crop Manager, Farmer Crop Selection Wizard, Growth Stage Timeline Builder, Crop Activity Timeline Builder, farmer timeline generation, Crop Varieties, Seed Calculator/Seed Record, Fertilizer modules, Yield Benchmarks, Public Crop Catalogue.
- Removing or replacing `seasons`, `season_translations`, `crop_stage_timeline_seasons`, `crop_activity_template_seasons`.
- Strict season filtering in other modules (separate task after crop data is configured).

---

## 18. Acceptance criteria

- `crop_seasons` exists with a composite PK, reverse index, crop cascade and season restrict, and rolls back cleanly.
- A crop can be mapped to one or more seasons through Create and Update.
- Details and Listing return `season_ids` + `seasons` (with `is_active`), empty arrays when none.
- The admin listing supports an optional `season_id` filter without changing default behaviour.
- R1–R9 are enforced server-side; legacy crops stay editable.
- Removing a season used by crop-level configuration returns a clear 422; nothing is deleted.
- Farmer data, timelines, templates and other modules are unchanged.
- All new and existing relevant tests pass; the API contract is delivered.
