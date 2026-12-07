# Soil Problems Management — Backend implementation

Implemented on 4 December 2026 against the attached backend prompt and `Bhoomitraa_Soil_Problem_Treatment_SRS_v1.1.docx`, especially FR-SKM-005–008, the two problem-table definitions, and publication requirements. The Word requirements take precedence over illustrative screenshots: both languages require a name and description, and an unverified problem cannot be active.

## Implemented scope

- Admin listing, English/Hindi/slug search, combined filters, stable pagination and details.
- Transactional creation and partial updates with locale-keyed translations.
- Single-image upload, inline multipart saves, replacement and explicit removal.
- Separate scientific verification and active-status operations.
- Guarded deletion, localized form options, semantic labels and English/Hindi messages.
- Existing authentication, resource gates, API Resources, storage and JSON response conventions.

No frontend, rules, treatments, mappings, fertilizer links, farmer reports, analysis engine, AI integration or scientific master-data seeder was added. The existing farmer assessment and laboratory workflows were retained.

## Files

New application files:

- `app/Models/SoilProblem.php`
- `app/Models/SoilProblemTranslation.php`
- `app/Services/SoilProblemManager.php`
- `app/Http/Controllers/Admin/SoilProblemController.php`
- `app/Http/Resources/Admin/SoilProblemResource.php`
- `app/Http/Requests/Admin/ListSoilProblemRequest.php`
- `app/Http/Requests/Admin/StoreSoilProblemRequest.php`
- `app/Http/Requests/Admin/UpdateSoilProblemRequest.php`
- `app/Http/Requests/Admin/UpdateSoilProblemStatusRequest.php`
- `app/Http/Requests/Admin/UpdateSoilProblemVerificationRequest.php`
- `app/Http/Requests/Admin/SaveSoilProblemImageRequest.php`
- `config/soil_problems.php`
- `lang/en/soil_problems.php`
- `lang/hi/soil_problems.php`

New database/test files:

- `database/migrations/2026_12_04_130439_create_soil_problems_tables.php`
- `database/factories/SoilProblemFactory.php`
- `database/factories/SoilProblemTranslationFactory.php`
- `tests/Feature/SoilProblemControllerTest.php`
- `tests/Feature/SoilProblemImageTest.php`
- `tests/Feature/SoilProblemMariaDbTest.php`

Modified application files:

- `routes/api.php`: ten admin route entries.
- `app/Providers/AppServiceProvider.php`: management/reviewer gates, manager binding and transaction-event listeners for upload compensation.

The factories provide synthetic test fixtures; they are not production scientific seeders.

## Database and local migration

The forward migration creates exactly two tables and 22 columns:

| Table | Ordered columns |
| --- | --- |
| `soil_problems` | `id`, `slug`, `problem_type`, `image`, `default_priority`, `sort_order`, `verification_status`, `is_active`, `created_at`, `updated_at` |
| `soil_problem_translations` | `id`, `soil_problem_id`, `locale`, `name`, `short_description`, `description`, `possible_causes`, `crop_impact`, `identification_signs`, `confirmation_guidance`, `created_at`, `updated_at` |

Master constraints: primary ID, unique slug, and `(problem_type, is_active, sort_order)` index. Translation constraints: primary ID, unique `(soil_problem_id, locale)`, and cascading master foreign key. Types, nullability, defaults and microsecond timestamps match the approved schema. Duplicate sort positions are allowed. No audit, source, metadata, soft-delete or extra publication-history column was added.

Applied locally using:

```powershell
php artisan migrate --path=database/migrations/2026_12_04_130439_create_soil_problems_tables.php --no-interaction
```

Both new tables were verified empty afterward. Existing normalized assessment storage remained at 4 assessment headers, 30 result rows, 64 options and 128 translations. A subsequent `php artisan migrate --no-interaction` reported **Nothing to migrate**. No existing-development database reset or scientific seeding was performed.

For another environment, apply the new migration before serving these endpoints. The migration's rollback removes these two tables and their data; populated environments require an intentional recovery plan. Older schema/SRS snapshots remain historical references; this document records the new module.

## Authorization

All endpoints require the existing `auth:admin`, `abilities:admin`, `admin.active` middleware plus `manage-soil-problems`.

| Gate | Current eligibility |
| --- | --- |
| `manage-soil-problems` | Active `AdminUser`, with either super-user flag |
| `verify-soil-problems` | Active super-user `AdminUser`, matching the existing Knowledge Source reviewer pattern |

Farmer tokens cannot administer this module. Verification changes are checked in Form Requests and the transactional manager; using a general CRUD endpoint cannot bypass the reviewer gate. The form-options response includes `can_verify` for the UI. Ordinary authorized admins can activate an already verified, complete record.

## Registered routes

Prefix: `/api/admin/soil-problems`. Route names use `admin.soil-problems.*`.

| Method | Suffix | Purpose |
| --- | --- | --- |
| GET | `/` | Paginated listing |
| POST | `/` | Create master, translations and optional image atomically |
| GET | `/options` | Dropdown/filter values, labels, languages, image limits, reviewer capability |
| GET | `/{soilProblem}` | Full editing detail |
| PUT or PATCH | `/{soilProblem}` | Partial update; omitted fields/locales remain unchanged |
| PATCH | `/{soilProblem}/status` | Explicit boolean `is_active` |
| PATCH | `/{soilProblem}/verification-status` | Reviewer-controlled `verification_status` |
| POST | `/{soilProblem}/image` | Upload or replace one image |
| DELETE | `/{soilProblem}/image` | Remove the current image |
| DELETE | `/{soilProblem}` | Guarded hard deletion |

The static `/options` route precedes model-bound routes. No HTML `create`/`edit` actions or duplicate API prefixes were introduced.

## Listing and form integration

Optional filters: `search`, `problem_type`, `verification_status`, `is_active`, `page`, `per_page`. Search matches both configured-language names and slug, with literal escaping for `%`, `_` and `!`. Filters compose. Listing accepts `is_active=0`, `1`, `false`, or `true`; mutation requests should send JSON booleans.

Default ordering is `sort_order ASC, id ASC`. Pagination defaults to 15 and permits 1–100 per page. Allowed filters are preserved in links. List responses load only translation identifiers/locales/names, without scientific text fields or per-record translation queries.

Records expose `name`, `name_en`, `name_hi`, `image` (relative managed path), `image_url`, controlled values and corresponding `*_label` fields, `is_active_label`, `sort_order` and timestamps. Listing translations contain names only; detail/create/update/status responses contain all seven translation fields keyed by locale. Detail also exposes the effective localized scientific fields.

Locale selection follows existing `X-Locale`, then negotiated `Accept-Language`, then configured default. Missing requested content falls back to the default translation. Configured languages currently are English and Hindi. `/options` returns backend values and labels rather than UI colors/icons, with `default_locale`, required languages, `can_verify` and image limits.

## Validation and editable content

- Slug: lowercase letters/numbers with single hyphens, max 150, unique. The current record is excluded from the uniqueness query on update.
- Problem type: `physical`, `chemical`, `biological`, `nutrient`, `water`, `erosion`, `contamination`.
- Priority: `low`, `medium`, `high`, `critical`; default `medium`.
- Sort order: 0–65535; default 0; duplicates allowed.
- Verification: `pending`, `verified`, `rejected`, `outdated`; default `pending`.
- Activation: boolean; default false; verified and complete required.
- Each configured language requires name (max 255) and description. Optional `short_description` is max 500. TEXT content is bounded to 16,000 characters to fit the database TEXT byte capacity for Unicode content.
- Optional empty translation values normalize to null; supplied null/empty required content fails. Updates preserve omitted fields and locales. Unsupported root/nested keys and locale structures are rejected. Database uniqueness prevents duplicate master/locale rows.
- Content is plain text. HTML tags are rejected rather than introducing an unapproved rich-text sanitizer or package.

**Canonical-slug decision:** existing slugs are immutable from creation. This is deliberately stricter than freezing only currently published records: the approved schema has no marker that reliably records past publication after a problem is reset to pending. The stronger rule preserves canonical published identifiers without inventing a column or audit table. Names remain editable in translations.

## Verification and publication behavior

Only reviewers can change scientific verification, including through a create/update payload. A valid explicit reviewer decision may be submitted during CRUD, or through the dedicated verification endpoint. Verifying never automatically activates a record. Activating an incomplete/unverified record returns 422. Deactivation remains available even if legacy/incomplete translations prevent activation.

For a previously reviewed record, changing `problem_type`, `default_priority`, any translated scientific content or its image resets verification to pending and makes it inactive. This also applies when an old editing form echoes `verification_status: verified` and `is_active: true`. Sorting changes and genuinely identical scientific content preserve verification. A reviewed record edited materially must be verified again after that edit; the same update cannot silently retain its earlier approval.

Moving a verified record to pending/rejected/outdated deactivates it, including when the request echoes the previous active flag. Verification transitions are logged after commit with actor ID and before/after states through the existing application logger. Persistent review-history/reason/evidence storage remains the SRS's deferred audit design; no such fields were invented.

## Image lifecycle

One optional public image is stored under `soil-problems/<generated UUID>.<detected extension>`; the database stores its relative path. JPG/JPEG/PNG/WebP are accepted, up to 5 MiB. Content MIME/extension validation and actual image decoding reject disguised/corrupt content. A configurable 16-million-pixel limit bounds decoded-image memory usage. The existing PHP GD extension is used; the checked local runtime has GD available.

Use a multipart create request to save all content and the image atomically, or create metadata first and upload through `/{id}/image`. A failed later image upload preserves the already-created record ID for retry. Multipart updates can use POST to `/{id}` with `_method=PATCH`, matching existing Laravel transport conventions.

`remove_image: true` is supported in metadata updates as an explicit atomic removal request. Uploading and removing an image in the same request is invalid. Omitting an image preserves the stored file/path.

Replacement/removal/deletion cleanup waits for the outer transaction commit. Upload compensation removes newly written files on persistence failure and outer rollback. A saved image is not deleted while another record references its path. Cleanup is limited to the managed namespace; filesystem cleanup failures are logged safely. As with the existing synchronous media architecture, a process/storage outage can leave an orphan requiring operational cleanup; no new durable cleanup subsystem was introduced.

## Deletion and future references

Active or verified records return 409 on deletion. Eligible inactive records can be deleted; their translations cascade and image cleanup runs after commit. Actual restrictive foreign-key dependencies return a safe 409 and preserve the record, translations and image. The automated tests exercise a real restricting reference in an isolated test database.

Future rules, treatment mappings and report modules must add their actual reference checks when implemented, including any non-FK/snapshot references. This task creates no placeholder relationships or tables for those future modules.

## Request and response examples

Examples use illustrative content/IDs, not automatically published scientific master data. Protected calls use `Authorization: Bearer <admin token>`. Request Hindi labels with `X-Locale: hi`.

Create:

```http
POST /api/admin/soil-problems
Content-Type: application/json
```

```json
{
  "slug": "example-soil-condition",
  "problem_type": "physical",
  "default_priority": "medium",
  "sort_order": 0,
  "verification_status": "pending",
  "is_active": false,
  "translations": {
    "en": {
      "name": "Example Soil Condition",
      "short_description": null,
      "description": "Scientific content to be reviewed.",
      "possible_causes": null,
      "crop_impact": null,
      "identification_signs": null,
      "confirmation_guidance": null
    },
    "hi": {
      "name": "उदाहरण मिट्टी की समस्या",
      "short_description": null,
      "description": "समीक्षा के लिए वैज्ञानिक विवरण।",
      "possible_causes": null,
      "crop_impact": null,
      "identification_signs": null,
      "confirmation_guidance": null
    }
  }
}
```

Success shape, with the resource abbreviated:

```json
{
  "status": true,
  "data": {
    "id": 1,
    "slug": "example-soil-condition",
    "name": "Example Soil Condition",
    "problem_type": "physical",
    "problem_type_label": "Physical",
    "default_priority": "medium",
    "default_priority_label": "Medium",
    "verification_status": "pending",
    "verification_status_label": "Pending",
    "is_active": false,
    "is_active_label": "Inactive",
    "sort_order": 0,
    "image": null,
    "image_url": null
  },
  "pagination": null,
  "message": "Soil problem created successfully."
}
```

HTTP status is 201 for a new resource. The real create/detail resource additionally includes full translations, effective scientific text and timestamps.

Partial update, preserving other text/locales and explicitly clearing one optional field:

```http
PATCH /api/admin/soil-problems/1
```

```json
{"sort_order": 5, "translations": {"en": {"possible_causes": null}}}
```

Explicit reviewer decision, followed by an independent authorized activation:

```http
PATCH /api/admin/soil-problems/1/verification-status
```

```json
{"verification_status": "verified"}
```

```http
PATCH /api/admin/soil-problems/1/status
```

```json
{"is_active": true}
```

Listing example:

```http
GET /api/admin/soil-problems?search=soil&problem_type=physical&verification_status=pending&is_active=0&page=1&per_page=15
```

Validation failure uses 422 and preserves full nested field paths:

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": {
    "translations.hi.description": ["A nonempty problem description is required."]
  }
}
```

Scientific verification permission failures use 403. Guarded deletion uses 409. Missing records and owner/identity boundaries follow the existing exception middleware. All ordinary successes/non-validation failures retain exactly `status`, `data`, `pagination`, `message`; validation adds `errors`.

## Verification results

- New module suites: **89 passed, 391 assertions**, including the opt-in isolated MariaDB test.
- Combined focused/regression run: **441 passed, 3,435 assertions**.
- Regression scope: new module, administrator/farmer authentication, Knowledge Sources and translations, Soil Assessment Types, farmer Soil Assessment, crop manager, Crop Timeline and laboratory Soil Test.
- Native verification uses a randomly named disposable MariaDB database with only the new tables. It checks schema, Unicode lookup, uniqueness, microsecond timestamps, foreign-key cascade and real outer-transaction media rollback/commit behavior. It never copies or changes source records.
- `php vendor/bin/pint --dirty --format agent`: passed.
- PHP syntax checks, route registration and `git diff --check`: passed.
- Local migration succeeded; new tables are empty; existing assessment counts stayed unchanged.

Focused tests:

```powershell
php artisan test --compact tests/Feature/SoilProblemControllerTest.php tests/Feature/SoilProblemImageTest.php
```

Optional native test (the flag is off by default):

```powershell
$env:SOIL_PROBLEM_MARIADB = '1'
php artisan test --compact tests/Feature/SoilProblemMariaDbTest.php
Remove-Item Env:SOIL_PROBLEM_MARIADB
```

The native test needs the configured MySQL/MariaDB test account to create/drop its own disposable database. No destructive commands target the application's development database.

The existing irreversible legacy-soil retirement migration makes `DatabaseMigrations` teardown unsuitable for affected suites. New media tests use the project's `LazilyRefreshDatabase` convention, and real outermost behavior is also verified in the disposable native database. The historical migration and unrelated existing test files were left unchanged.

The complete application suite remains for the project owner to assess with `php artisan test --compact`; this report does not claim a full-suite run. No permission prompt or external deployment is pending for the completed local implementation. Persistent audit history and future reference integrations remain the explicitly deferred designs described above.
