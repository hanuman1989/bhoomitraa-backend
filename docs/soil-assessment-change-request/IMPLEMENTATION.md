# Soil Assessment backend implementation

This implements the 3 December 2026 change request and the owner's later decisions: one shared active draft per crop cycle, a separate direct-farm draft, no activity foreign key, no duplicate answer columns, an option sort_order column, and translated short_description.

## Database and audit

The runtime uses exactly four new tables:

- soil_assessment_types: id, assessment_type, slug, image, sort_order, status, created_at, updated_at.
- soil_assessment_type_translations: id, soil_assessment_type_id, locale, title, short_description, description, created_at, updated_at.
- farmer_soil_assessments: id, user_id, farm_id, crop_id, farm_crop_cycle_id, area_scope, area_snapshot, notes, photos, source, setup_status, completed_step, assessed_at, created_at, updated_at.
- farmer_soil_assessment_results: id, farmer_soil_assessment_id, assessment_type, soil_assessment_type_id, other_type, created_at, updated_at.

There are no crop_performance, soil_moisture, or soil_problems columns on the new header. There are no activity, payload, active_slot, current_step, or revision columns.

Repository inspection confirmed the three supplied legacy tables. The deployed drafts table also includes nullable farm_id and nullable farm_crop_activity_id, added by the later Farm Manager migration. The connected database represents JSON columns as LONGTEXT with JSON validation. Before implementation, it contained two profiles, two completed assessments and three draft receipts, two finalized and one unfinished. Existing lab soil_tests / soil_test_results remain separate and unchanged. The older, unused farm_crop_soil_assessments wizard table is removed by the subsequent guarded cleanup described below.

New foreign keys restrict deletion of farms, owners and referenced normal options. Crop/cycle deletion preserves completed assessment headers and their snapshots. Translation deletion follows its authorized master; result deletion follows its assessment. Result checks enforce the six categories and exactly one normal/special value. Unique indexes prevent duplicate normal and special selections. API validation additionally enforces category membership, active options, cardinality and exclusive choices.

Initial seeding preserves the 64 current option slugs, sequence, English/Hindi labels and frontend asset references. Image-backed cards keep their verified /images/soil-assessment/... paths; icon cards retain their existing keys. No existing option descriptions were available, so description and short_description initially remain null. The seeder only creates missing catalog rows/translations and does not overwrite administrator edits, ordering, images or status. Historical retired codes with verified English/Hindi labels can be imported as inactive options; they are not new selectable options.

## Farmer endpoints and authentication

Existing URLs are retained under both authorized entry points:

- /api/account/crop-activities/{activity}/smart-actions/soil-assessment
- /api/account/farms/{farm}/soil-assessment

The current account API uses the user Sanctum guard, frontend token ability and user.active middleware. Admin identities cannot use it. Owner/context checks return 404 for another farmer. The launch activity still must offer soil_assessment.

| Method | Suffix | Purpose |
| --- | --- | --- |
| GET | / | Dialog, options, saved draft/results, previous answers and review eligibility |
| POST | /drafts | Resolve/create the shared draft; 201 when created, 200 when resumed |
| PUT | /drafts/{id}/steps/{step} | Save or skip question 1–6 |
| PATCH | /drafts/{id}/progress | Persist notes; echo local navigation/selection |
| POST | /drafts/{id}/photos | Upload a private photo |
| GET | /drafts/{id}/photos/{photo} | Stream an authorized open-draft photo |
| DELETE | /drafts/{id}/photos/{photo} | Remove a draft photo |
| POST | /drafts/{id}/finalize | Complete the same header, idempotently |
| DELETE | /drafts/{id} | Discard only an unfinished header/results |
| GET | /history?question=&page= | Completed farm history, existing page size 10 |
| GET | /history/{id} | Completed detail |
| GET | /history/{id}/photos/{photo} | Stream a historical photo |

GET /api/account/soil-assessment-types returns every active option in one request, including real database IDs, stable slugs, both translations, short_description, description, image, image_url, status and sort_order. Ordering is sort_order ascending, then ID. The dialog's existing questions array now derives its options from the same database catalog. There are no separate category APIs.

Locale precedence remains X-Locale, then Accept-Language, then languages.default. Unsupported languages fall back to the configured default. Translation rendering falls back to the default translation.

### Draft identity and concurrency

All activities of a crop cycle use one unfinished header, regardless of launch activity. Farm Manager drafts have both crop references null and remain separate. Opening another activity never regenerates activities, merges drafts or resets answers.

The original area_scope and area_snapshot stay on the draft. If the authorized current area changes, reads report context_changed and writes return 409; starting again resumes that same draft rather than silently overwriting its area. The farmer can explicitly discard and start again.

Every write locks the stable farm first, then the cycle/activity when applicable, then the assessment. Draft creation is serialized by that farm lock. All creation paths must use SoilAssessmentDraftService::start; direct SQL inserts do not have an additional generated-column/partial-index uniqueness mechanism.

The microsecond updated_at is the optimistic token. Responses provide:

- expected_updated_at: exact ISO timestamp with six fractional digits and Z.
- revision: a compatible numeric microsecond token derived from updated_at, not a database column.

Send either token from the latest response. Prefer expected_updated_at for new integrations. Tokens advance even for repeated writes within one clock tick. A stale write returns 409 without replacing results. A repeated finalization returns the existing completion without changing assessed_at or recording another usage event.

### Save payloads

The existing code-based body remains accepted: revision, status = answered or skipped, answer (one slug, or a list for Soil Problems), optional reused_previous, condition_confirmed and next_step.

New clients may send expected_updated_at plus selected_option_ids (an array of IDs from the catalog), optionally other_type = other or unknown, or skip = true. Do not send answer together with the ID representation. An optional assessment_type must match the route's step. Owner, farm/crop context, area and progress fields are server derived and rejected on step writes.

Normal answers store a master foreign key and null other_type. Other/Unknown store null master ID and their special type, while retaining the question category. A reserved option selected by its catalog ID is converted to the same representation. No Problem stores its normal master ID. Other may coexist with normal problems; Unknown and No Problem must stand alone.

Each successful Next replaces only that category's rows in a transaction. completed_step is the highest consecutively processed question, 0–6. Forward jumps over unfinished questions fail. Editing earlier answers preserves later results and progress. Skipped steps have no result rows; Unknown has an explicit special result. Step 7 stores no answer.

All six questions must be processed before finalization. At least one answer, note or photo is required, preserving the previous rule. Completed headers are read-only.

### Compatibility details for frontend integration

- Keep the existing seven screens. Fetch master data or use the dialog questions; render database titles, descriptions and IDs.
- Render image_url when present for database-managed images. The dialog's image field retains its legacy icon/image key for compatibility.
- Existing answer.value, label, other_label, question metadata and photo shapes remain. Answers also expose normalized selected_option_ids, other_type and option details.
- Headers expose setup_status, completed_step, owner/context IDs, the saved area snapshot and normalized results. Legacy profile_id remains present as null.
- revision is now a timestamp-derived integer rather than 1, 2, 3...; always echo the returned value.
- Saved progress resumes at completed_step + 1, or Review at 6. Exact back-navigation and an uncommitted selection are client state. The progress endpoint echoes them for the current request but does not persist them. Notes, photos and successful Next answers are persisted.
- Per-request reuse/confirmation flags are echoed on successful step saves. They are not permanent per-answer provenance. Reload reconstructs processed/skipped states from results and completed_step.
- Previous answers use the latest applicable known answer per category, bounded by the draft creation time/ID. Skipped/Unknown values are not offered as known observations. Responses include each category's source assessment/date/context. Newer completions do not replace a draft's prior reference.
- The backend still requires condition_confirmed = true when reused_previous is true on Soil Moisture or Soil Problems.
- Previous answers from inactive options remain readable but cannot be saved as new selections.
- Existing boundary applicability rules and read-only completed/cancelled crop and inactive-farm rules remain.
- Crop Timeline finalization preserves its existing usage/start behavior for the authorized launch activity only; it never completes an activity or changes other activities. Direct-farm finalization records no activity usage. Repeated finalization has no side effects.
- Reload after deployment so old draft IDs/tokens are replaced by the returned new IDs. Completed legacy assessment IDs are preserved; old draft-to-new mappings are printed by the import command.

All successes/non-validation failures have status, data, pagination and message in that order. Validation adds errors with field-to-message-list values. For Soil Assessment 409 responses, the reload hint is now under data.reload to respect that four-key contract; migrate clients reading errors.reload. Other Smart Actions retain their existing exception behavior.

Build a normal-answer request using values actually returned by the API:

```js
const payload = {
  expected_updated_at: draft.expected_updated_at,
  selected_option_ids: [option.id],
};
```

For Unknown, replace selected_option_ids with other_type: "unknown". For a skip, send skip: true with the same latest token. These payloads go to the existing numbered step route.

Example validation response (422):

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": { "selected_option_ids": ["Choose one of the listed options."] }
}
```

Example empty history response (200):

```json
{
  "status": true,
  "data": [],
  "pagination": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 10,
    "total": 0,
    "from": null,
    "to": null,
    "next_page_url": null,
    "prev_page_url": null
  },
  "message": "Soil assessment history retrieved successfully."
}
```

## Admin APIs

All routes use auth:admin, abilities:admin, admin.active and the manage-soil-assessment-types gate.

| Method | URL | Purpose |
| --- | --- | --- |
| GET | /api/admin/soil-assessment-types | Paginated list |
| POST | /api/admin/soil-assessment-types | Create master and translations atomically |
| GET | /api/admin/soil-assessment-types/{id} | Detail with translations |
| PUT/PATCH | /api/admin/soil-assessment-types/{id} | Partial update, including status and sort_order |
| POST | /api/admin/soil-assessment-types/{id}/image | Validated multipart image upload |
| DELETE | /api/admin/soil-assessment-types/{id} | Delete an unreferenced, non-reserved option |

List filters are keyword, assessment_type and status. Pagination defaults to 15, maximum 100. Keyword search escapes literal wildcard characters. Responses consistently order by sort_order then ID.

Writes accept assessment_type, slug, sort_order, status and translations keyed by configured locale. English and Hindi titles are required on create. Each translation accepts title, short_description and description. Updates preserve omitted locales and fields. Descriptions are optional and limited to 16,000 characters. Images use the existing public Laravel disk and generated paths; private farmer photos keep their existing private disk and limits.

Referenced option categories/slugs cannot change. Reserved Other, Unknown and No Problem cannot be renamed, deactivated or deleted, and can only belong to their valid categories. Normal referenced options may be deactivated, retaining their historical display data.

## Deployment, backfill and reconciliation

Do not run unrelated pending migrations as part of this rollout. Back up the database/private files and validate restore before a shared-environment cutover. Coordinate frontend reload and perform import during a maintenance window.

1. Run the two additive forward migrations:
   php artisan migrate --path=database/migrations/2026_12_03_162021_create_soil_assessment_types_tables.php --path=database/migrations/2026_12_03_162432_create_farmer_soil_assessment_tables.php --no-interaction
2. Seed the catalog:
   php artisan db:seed --class=SoilAssessmentTypeSeeder --no-interaction
3. Read-only preflight:
   php artisan soil-assessments:migrate --no-interaction
4. Review all conflicts and mappings. Multiple activity-specific drafts for one shared cycle are reported together; no answers are merged, overwritten or deleted. Resolve the business conflict explicitly before cutover.
5. Enter maintenance mode and import:
   php artisan down --no-interaction
   php artisan soil-assessments:migrate --apply --no-interaction
6. Verify every imported header and normalized answer set:
   php artisan soil-assessments:migrate --verify --no-interaction
7. Restore service with php artisan up --no-interaction after verification and smoke tests.

After owner approval, retire the legacy tables in a maintenance window:

```text
php artisan down --no-interaction
php artisan migrate --path=database/migrations/2026_12_03_183635_drop_legacy_soil_assessment_tables.php --no-interaction
php artisan up --no-interaction
```

Running the cleanup against populated tables without maintenance mode intentionally stops with an actionable error. The cleanup verifies completed history and imported draft identity, checks incoming foreign keys, then saves and reads back a private JSON backup containing the original CREATE TABLE statements and every legacy row. Backup files are under soil-assessment-retirement on the configured private disk; this project currently resolves that to storage/app/knowledge-source-documents/soil-assessment-retirement. Any failed verification or backup stops before the first table drop.

For retirement verification only, soil-assessments:migrate --verify --allow-updated-drafts accepts newer revisions of previously imported drafts, including drafts finalized after cutover. Owner, crop, area, creation identity and non-regressing processed progress must still match. A completed imported draft can have a subsequent active draft for the same cycle. The flag is rejected for imports and never overwrites current answers or completions. Ordinary import/verification remains strict.

The import requires maintenance mode outside automated tests. It is transactional; any conflict prevents every target write. Unmapped options, orphaned references, conflicting profile areas, non-contiguous old progress, invalid selections, inconsistent context and target-ID collisions are reported rather than guessed. Existing target records must exactly match their source before a repeat import can succeed; post-cutover farmer edits are never overwritten.

Mapping is deterministic: completed assessments retain their IDs; standalone profiles use max legacy assessment ID + profile ID; unfinished drafts use max legacy assessment ID + max legacy profile ID + draft ID. Finalized receipts map to the already imported completion. No mapping table is added. Preserve the source inventory and the command's JSON report until cleanup. Run the initial backfill before accepting new writes into the target tables.

Standalone valid profiles become historical completed headers containing only their actual answers. Missing answers are not fabricated. Profile answer dates and meaningful header dates, scope, source, notes and photo references are retained. Empty profile rows remain in the legacy inventory with a warning. Unsaved checkpoint selections remain in the retained legacy payload and are reported for client reselection; successfully saved answers are normalized.

The old profile/assessment/draft models and runtime persistence paths are removed. The approved cleanup migration retires the three physical legacy tables in draft → assessment → profile foreign-key order. Executed migration files remain as history, and the import command remains available for older installations. Backfill tests explicitly recreate the historical schema; normal installations finish with only the four normalized Soil Assessment tables. The cleanup migration's down method refuses automatic rollback because recreating empty tables would not recover the removed data; recovery requires the private backup and reconciliation of subsequent writes.

After new writes, code rollback alone cannot reconstruct the old profile/draft architecture. Export/reconcile new headers and results, notes and files before rollback; use a forward recovery or a tested restore/replay plan. Do not blindly roll back the new migrations or reset the database.

## Verification

Focused suites cover master CRUD/security/translation updates, all current option seeds, normalized saves and special choices, shared drafts, step order, stale writes, transaction rollback, previous-answer confirmations, area changes, private files, history, finalization and legacy reconciliation. Tests use disposable SQLite databases. The opt-in native test uses a new disposable MariaDB database and copies schema definitions only; it never copies or mutates source data.

Commands:
- php artisan test --compact tests/Feature/SoilAssessmentTypeControllerTest.php tests/Feature/SoilAssessmentSmartActionTest.php tests/Feature/SoilAssessmentRefactorMigrationTest.php tests/Feature/FarmerSoilAssessmentTest.php
- php artisan test --compact tests/Feature/SoilAssessmentLegacyCleanupTest.php
- Set SOIL_ASSESSMENT_MARIADB=1, then run php artisan test --compact tests/Feature/SoilAssessmentMariaDbTest.php.
- php artisan route:list --path=soil-assessment --except-vendor --no-interaction
- php vendor/bin/pint --dirty --format agent

An unrelated historical MariaDB fresh-migration issue was observed: dropping idx_activity_templates_crop_season_active fails because an old foreign key still needs that index. This refactor leaves that migration untouched. The native test verifies the requested forward upgrade from the current deployed schema, following the repository's existing MariaDB-test approach.

No frontend files, application dependencies, laboratory Soil Test schemas, fertilizer schemas or other crop workflow logic are changed.

## Local completion record — 3 December 2026

Both additive migrations were applied locally and the catalog was seeded. Preflight, transactional import and verification all completed without conflicts or warnings. The local target contains 64 options, 128 translations, two completed assessments, one unfinished shared draft and 23 result rows. Completed assessment IDs 12 and 13 were preserved; legacy draft 23 maps to new draft 45. Finalized receipts 21 and 22 map to completions 12 and 13. The three legacy table counts remain 2 profiles, 2 assessments and 3 receipts, unchanged. A JSON reconciliation report is stored on the private disk.

The final focused/regression run passed 126 tests with 1,922 assertions, including the isolated MariaDB upgrade check, Soil Test and Crop Timeline suites. Pint, PHP syntax checks, route inspection and git diff whitespace checks passed. Maintenance mode was exited after import. The complete application suite remains for the project owner to run with php artisan test --compact.

## Approved legacy cleanup — 4 December 2026

The owner explicitly approved removal. Migration 2026_12_03_183635_drop_legacy_soil_assessment_tables was applied locally in maintenance mode, and the application was restored afterward. The three legacy tables and their old columns are now absent. Only the four normalized Soil Assessment tables remain.

The previously imported draft 45 had been finalized, and a newer draft 46 had been started. Retirement verification preserved those newer records instead of comparing their mutable fields to an obsolete draft receipt. After cleanup the normalized storage contains 4 assessment headers, 30 result rows, 64 options and 128 translations. A private, read-verified archive retains all seven legacy rows (3 draft receipts, 2 assessments and 2 profiles), their original table definitions and the reconciliation report. No normalized rows or photo files were removed. Running php artisan migrate now reports Nothing to migrate.

The post-cleanup regression run passed 135 tests with 1,986 assertions, including the cleanup safety checks, legacy upgrade tests, isolated MariaDB upgrade/removal, Soil Test and Crop Timeline suites.

## Obsolete Add Crop soil table cleanup — 4 December 2026

The owner separately approved removal of farm_crop_soil_assessments. Local inspection found zero rows, no incoming foreign keys and no dependent views, triggers or stored routines. No application endpoints or services used it. Its unused model, FarmCropCycle relationship and farm_crops.soil_assessment configuration were removed; current Soil Assessment, laboratory Soil Test, fertilizer and timeline persistence paths remain in place.

Forward migration 2026_12_04_043211_drop_obsolete_farm_crop_soil_assessments_table removes only this table and refuses to proceed if any legacy observations exist. It does not map incompatible legacy values or discard saved observations. Its rollback restores the empty historical schema; the original creation migration remains unchanged. Crop-edit regression coverage now verifies preservation of normalized assessment headers and results alongside existing seed and fertilizer records.

The migration was applied locally. Verification confirmed the obsolete table is absent; all four normalized tables and laboratory soil_tests / soil_test_results remain present. Counts before and after removal stayed at 4 assessment headers, 30 result rows, 64 options and 128 translations. A subsequent php artisan migrate --no-interaction reported Nothing to migrate.

The related regression run passed 298 tests with 3,332 assertions, covering farm and crop management, current Soil Assessment, legacy migration safeguards, laboratory Soil Test, Crop Timeline, sowing-method and field-layout Smart Actions, and the isolated MariaDB upgrade/removal check. Pint, migration syntax and git diff whitespace checks passed. The project owner should also run the complete application suite with php artisan test --compact.

