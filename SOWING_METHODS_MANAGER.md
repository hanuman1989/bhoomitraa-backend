# Sowing Methods Manager: Table Structure and Working

The Sowing Methods Manager maintains reusable sowing and planting methods, their English/Hindi explanations, applicable crops, images, and publication status.

This document describes the current implementation. For the detailed API contract, see [SOWING_METHODS.md](SOWING_METHODS.md).

## 1. Main Files

| File | Responsibility |
| --- | --- |
| [SowingMethod.php](app/Models/SowingMethod.php) | Master fields, allowed values, relationships, locale fallback, and publication queries |
| [SowingMethodManager.php](app/Services/SowingMethodManager.php) | Transactional saves, completion checks, publishing, images, and deletion protection |
| [SowingMethodController.php](app/Http/Controllers/Admin/SowingMethodController.php) | Admin API endpoints, listing, options, and responses |
| [SowingMethodResource.php](app/Http/Resources/Admin/SowingMethodResource.php) | Exposed API fields, translations, images, and readiness information |
| [languages.php](config/languages.php) | Supported content languages and default language |
| [api.php](routes/api.php) | API route registration |

## 2. Database Tables

| Table | Purpose |
| --- | --- |
| `sowing_methods` | Language-independent settings and publication status |
| `sowing_method_translations` | English/Hindi content |
| `sowing_method_images` | Ordered image gallery |
| `sowing_method_crops` | Links methods to specific crops |

There are 37 columns across the four tables: 15 master columns, 14 translation columns, six image columns, and two crop-link columns.

### 2.1. `sowing_methods`

| Column | Database type | Rules / default |
| --- | --- | --- |
| `id` | BIGINT UNSIGNED | Auto-increment primary key |
| `code` | VARCHAR(40) | Required and unique; example: `line_sowing` |
| `slug` | VARCHAR(180) | Required and unique; example: `line-sowing` |
| `establishment_type` | VARCHAR(30) | Required category |
| `crop_scope` | VARCHAR(20) | Database default: `specific`; explicitly required by the create API |
| `supports_row_spacing` | BOOLEAN | Nullable; default `null` |
| `supports_plant_spacing` | BOOLEAN | Nullable; default `null` |
| `supports_field_layout` | BOOLEAN | Nullable; default `null` |
| `machinery_requirement` | VARCHAR(20) | Default: `varies` |
| `labour_requirement` | VARCHAR(20) | Default: `varies` |
| `cost_level` | VARCHAR(20) | Default: `varies` |
| `sort_order` | SMALLINT UNSIGNED | Default: `0`; API range: 0 to 65535 |
| `is_active` | BOOLEAN | Default: `false` |
| `created_at` | DATETIME(6) | Required creation timestamp |
| `updated_at` | DATETIME(6) | Required last-update timestamp |

MySQL/MariaDB stores these boolean columns as `TINYINT(1)`. All columns are nonnullable except the three `supports_*` fields.

Indexes:

- Primary key on `id`.
- Unique indexes on `code` and `slug`.
- Composite index on `(is_active, sort_order)`.
- Composite index on `(establishment_type, is_active)`.

Allowed values are enforced by application validation; the database columns are strings rather than SQL ENUMs.

| Setting | Allowed values |
| --- | --- |
| Establishment type | `direct_sowing`, `transplanting`, `vegetative_planting`, `other` |
| Crop scope | `all`, `specific` |
| Machinery requirement | `required`, `optional`, `not_required`, `varies` |
| Labour requirement | `low`, `medium`, `high`, `varies` |
| Cost level | `low`, `medium`, `high`, `varies` |

Establishment types are broad categories. Individual methods, such as Line Sowing, are master records within those categories.

The three `supports_*` fields describe capabilities:

- `true`: supported.
- `false`: unsupported.
- `null`: unspecified.

They do not store actual row spacing, plant spacing, or field dimensions, and do not generate a field layout automatically.

### 2.2. `sowing_method_translations`

| Column | Database type | Rules |
| --- | --- | --- |
| `id` | BIGINT UNSIGNED | Auto-increment primary key |
| `sowing_method_id` | BIGINT UNSIGNED | Required foreign key to `sowing_methods.id` |
| `locale` | VARCHAR(10) | Required; currently `en` or `hi` |
| `title` | VARCHAR(200) | Required |
| `short_description` | VARCHAR(500) | Nullable in the database |
| `description` | TEXT | Nullable in the database |
| `advantages` | TEXT | Optional and nullable |
| `disadvantages` | TEXT | Optional and nullable |
| `suitable_conditions` | TEXT | Optional and nullable |
| `resource_requirements` | TEXT | Optional and nullable |
| `economic_considerations` | TEXT | Optional and nullable |
| `important_considerations` | TEXT | Optional and nullable |
| `created_at` | DATETIME(6) | Required creation timestamp |
| `updated_at` | DATETIME(6) | Required last-update timestamp |

Constraints and behavior:

- Unique constraint on `(sowing_method_id, locale)`.
- Index on `(locale, title)`.
- Translation rows cascade when their parent method is legitimately deleted.
- TEXT inputs have an application limit of 16,000 characters.
- Finalization and activation require `title`, `short_description`, and `description` in every configured supported language, currently English and Hindi.
- Partial updates preserve omitted languages and fields.
- Content is entered by administrators; no automatic translation service is used.

For a resolved title, the API uses the request language and falls back to English if that translation row is missing. Admin detail responses include all saved translations keyed by locale.

### 2.3. `sowing_method_images`

| Column | Database type | Rules |
| --- | --- | --- |
| `id` | BIGINT UNSIGNED | Auto-increment primary key |
| `sowing_method_id` | BIGINT UNSIGNED | Required foreign key to `sowing_methods.id` |
| `image` | VARCHAR(500) | Required stored file path |
| `sort_order` | SMALLINT UNSIGNED | Database default: `0`; saved gallery uses `1, 2, 3...` |
| `created_at` | DATETIME(6) | Required creation timestamp |
| `updated_at` | DATETIME(6) | Required last-update timestamp |

All columns are nonnullable. The table has an index on `(sowing_method_id, sort_order)`, and image rows cascade when their parent method is deleted.

Gallery rules:

- Images are optional.
- Maximum eight images per method, including retained images.
- Maximum 5,120 KiB per file.
- Supported formats: JPG, JPEG, PNG, and WebP.
- The first image by `sort_order`, then ID, is the cover image.
- Files use generated names under `sowing-methods/{method_id}/`.
- The configured storage disk is `filesystems.sowing_method_images_disk`, defaulting to `public`.
- The API exposes `image_url`; the database stores the path.

### 2.4. `sowing_method_crops`

| Column | Database type | Rules |
| --- | --- | --- |
| `sowing_method_id` | BIGINT UNSIGNED | Required foreign key; cascades when the method is deleted |
| `crop_id` | BIGINT UNSIGNED | Required foreign key to `crops.id`; restricts deletion of a linked crop |

The composite primary key is `(sowing_method_id, crop_id)`. A reverse index exists on `(crop_id, sowing_method_id)`. There is no separate ID or timestamp column.

Crop applicability works as follows:

- `crop_scope = all`: no selected crop links are stored; the method applies to all crops.
- `crop_scope = specific`: selected crops are stored in this table.
- A specific-crop draft may temporarily have no crop selections.
- Finalization and activation require at least one eligible crop for a specific-crop method.
- Submitted crops must be active, have active categories, and satisfy the required translation checks.
- Switching a method to `all` clears its crop links transactionally.

## 3. How the Manager Works

The admin flow has four steps. Every step updates the same method ID; separate records are not created for each step.

### Step 1: Save Basic Details

Endpoint:

```text
POST /api/admin/sowing-methods
```

Example payload:

```json
{
  "code": "line_sowing",
  "slug": "line-sowing",
  "title": "Line Sowing",
  "short_description": "Sowing seeds in organized rows.",
  "establishment_type": "direct_sowing",
  "crop_scope": "all",
  "supports_row_spacing": true,
  "supports_plant_spacing": false,
  "supports_field_layout": null,
  "machinery_requirement": "optional",
  "labour_requirement": "medium",
  "cost_level": "medium",
  "sort_order": 10,
  "is_active": false
}
```

The manager saves shared fields in `sowing_methods`, writes `title` and `short_description` to the English translation, and saves any crop links in one transaction. The record starts inactive unless explicitly activated after passing all completion checks.

Required create fields are `code`, `slug`, `title`, `establishment_type`, and `crop_scope`. Codes use lowercase letters/digits with underscore-separated segments; slugs use lowercase letters/digits with hyphen-separated segments.

Use `PUT` or `PATCH /api/admin/sowing-methods/{id}` to update basic details. Both support partial updates. Nested translations belong in step two.

### Step 2: Save Translations

Endpoint:

```text
PATCH /api/admin/sowing-methods/{id}/step-2
```

`PUT` is also supported.

Example payload:

```json
{
  "translations": {
    "en": {
      "title": "Line Sowing",
      "short_description": "Sowing seeds in organized rows.",
      "description": "Seeds are placed in rows using the selected sowing method."
    },
    "hi": {
      "title": "कतार बुवाई",
      "short_description": "बीजों को व्यवस्थित कतारों में बोना।",
      "description": "चुनी गई बुवाई विधि के अनुसार बीजों को कतारों में बोया जाता है।"
    }
  }
}
```

The payload is keyed by locale. A new translation needs a title. Existing translations can receive only changed fields. Omitted locales and fields are preserved, and all supplied translation writes succeed or roll back together.

### Step 3: Save Images

Endpoint:

```text
POST /api/admin/sowing-methods/{id}/step-3
```

`PUT` and `PATCH` are also registered. For file uploads, use multipart form data with `POST`.

Supported fields:

| Field | Purpose |
| --- | --- |
| `images[key]` | New uploaded image |
| `retain_image_ids[]` | Existing images to keep |
| `remove_image_ids[]` | Existing images to remove |
| `image_order[]` | Complete desired order using `id:31` or `new:front` tokens |

If `retain_image_ids` is omitted, existing images are retained unless explicitly removed. Image IDs must belong to this method. If supplied, `image_order` must contain every retained and new image exactly once.

Images are optional, so a method with no images can still be complete. Removed files are cleaned up after the database transaction commits; failed uploads and rolled-back writes have cleanup handling.

### Step 4: Review and Finalize

Read the method to review its current state:

```text
GET /api/admin/sowing-methods/{id}
```

Detail responses include all translations, images, the cover image, `is_complete`, and field-keyed `readiness_errors`.

Finalize using:

```text
POST /api/admin/sowing-methods/{id}/finalize
```

Example payload:

```json
{
  "is_active": true
}
```

Before finalization, the manager validates saved basic details, required translations, crop applicability, and any saved image files/order.

Finalization checks completeness even when `is_active` is `false`. The separate status endpoint allows deactivation without requiring completeness. Later edits to an active method must keep it complete; otherwise the edit rolls back.

Completeness is derived from saved content. There is no separate stored wizard-step or completion-status column.

## 4. API Endpoints

Base path: `/api/admin/sowing-methods`. The `{id}` placeholder below is the numeric method ID.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/admin/sowing-methods` | Paginated list |
| GET | `/api/admin/sowing-methods/options` | Allowed settings and supported languages |
| POST | `/api/admin/sowing-methods` | Create basic details |
| GET | `/api/admin/sowing-methods/{id}` | Full edit/review detail |
| PUT/PATCH | `/api/admin/sowing-methods/{id}` | Update basic details |
| PUT/PATCH | `/api/admin/sowing-methods/{id}/step-2` | Save translations |
| POST/PUT/PATCH | `/api/admin/sowing-methods/{id}/step-3` | Save images |
| POST | `/api/admin/sowing-methods/{id}/finalize` | Check completeness and apply status |
| PATCH | `/api/admin/sowing-methods/{id}/status` | Activate or deactivate |
| DELETE | `/api/admin/sowing-methods/{id}` | Delete an unreferenced method |

Listing supports keyword, active status, establishment type, crop scope, crop ID, machinery requirement, labour requirement, and cost-level filters. Keyword search covers code, slug, and English/Hindi titles.

Default ordering is `sort_order`, then ID. Pagination defaults to 15 records per page, with a maximum of 100. Supported sort fields are `id`, `code`, `slug`, `title`, `sort_order`, `is_active`, `created_at`, and `updated_at`.

## 5. Authentication, Locale, and Responses

All manager routes require:

- An admin bearer token.
- `auth:admin`, `abilities:admin`, and `admin.active` middleware.
- The `manage-sowing-methods` gate, currently allowing active `AdminUser` accounts with either super-user flag.

Locale selection uses `X-Locale` first, then `Accept-Language` negotiation. Unsupported values fall back to the configured default, English.

Successful responses and non-validation failures contain exactly these top-level keys:

```json
{
  "status": true,
  "data": null,
  "pagination": null,
  "message": "Sowing method saved successfully."
}
```

The example shows the envelope only. Resource responses place the method object under `data`; list responses use an array and pagination metadata. Validation failures use HTTP 422 and additionally contain an `errors` object mapping field paths to message lists.

## 6. Reference and Deletion Protection

The manager checks direct method-code references in `farm_crop_cycles` and `crop_seed_rates`, plus nested `sowing_method` keys in crop-cycle planning snapshots and crop-edit drafts.

- A code referenced by those records cannot be renamed.
- A method referenced by those records or by a crop field layout cannot be deleted.
- Referenced deletion returns HTTP 409; deactivate the method instead.
- Unreferenced deletion removes translations, image rows, and crop links through database cascades. Image files are cleaned up after commit.

Legacy method-code references are application relationships, not physical foreign keys to `sowing_methods.code`.

## 7. Connections to Other Features

| Area | Current behavior |
| --- | --- |
| Crop field layouts | Uses `sowing_method_id`; the method must be published and applicable to all selected crops |
| Seed rates | `crop_seed_rates.sowing_method` relates to the master's `code` |
| Historical crop cycles | `farm_crop_cycles.sowing_method` relates to the master's `code`; old values are preserved |
| Farmer catalogue queries | `SowingMethod::published()->applicableToCrop($cropId)` provides reusable eligibility filtering |
| Crop timeline | `sowing_planting_method` is a required smart action with sort order 3. The farmer reads and saves it through `/api/account/crop-activities/{activity}/smart-actions/sowing-planting-method` (see SMART_ACTIONS.md) |

Seed-rate validation still accepts only `broadcasting`, `line_sowing`, `drilling`, `transplanting`, and `dibbling`. Creating a new method record does not automatically extend that list.

The current three-step crop wizard does not collect a sowing-method selection; the farmer chooses it in the Sowing / Planting Method smart action. Legacy values remain available for history.
