# Bhoomitraa — Complete Database Structure

Snapshot date: **4 December 2026 (Asia/Kolkata)**.

This document records every table in the connected local database after the Soil Assessment cleanup. It describes the deployed schema, including translation tables, rather than an unimplemented design.

| Item | Value |
| --- | --- |
| Database | `bhoomitraa` |
| Server | `10.4.32-MariaDB` |
| Database character set | `utf8mb4` |
| Database default collation | `utf8mb4_general_ci` |
| Tables | 80 |
| Columns | 770 |
| Translation tables | 14 |
| Indexes, including primary and unique indexes | 254 |
| Foreign-key constraints | 114 |
| Check constraints, including JSON validation | 51 |
| Views | 0 |
| Table triggers | 0 |

Schema metadata and exact table definitions were read using `information_schema` and `SHOW CREATE TABLE`. Application records, credentials and uploaded files are not included.

## How to read this document

- Each table has its complete ordered column list, indexes, declared foreign keys, check constraints and a copyable `CREATE TABLE` definition.
- SQL types retain their actual database representation and precision. In this MariaDB database, JSON is stored as `LONGTEXT` with `json_valid(...)` checks; those checks are included.
- In the Default column, `—` means no default expression was reported, `NULL` means a SQL null default, and quoted text is a SQL string literal. Auto-increment is shown under Extra.
- Column key hints are the database's `PRI`, `UNI` or `MUL` metadata. The index list gives the full definition, including composite keys and uniqueness.
- Text columns use the table collation unless an override is listed. The exact SQL preserves per-column character sets, collations, comments and generated expressions.
- Foreign-key lists describe database constraints. A column ending in `_id` is not presented as a foreign key unless a constraint actually exists.
- SQL definitions preserve the server's current `AUTO_INCREMENT` counters. They are individual schema references; Laravel migrations remain the installation and upgrade workflow. If reusing the SQL in an empty database, create referenced tables before dependent tables.

## Translation tables and localized fields

Configured languages are `en` (English) and `hi` (हिन्दी), with `en` as the default (`config/languages.php`). The shared `SetLocale` middleware reads `X-Locale` first, then negotiates `Accept-Language`; unsupported or missing values fall back to the configured default. Soil Assessment resolves a missing requested translation using the default-language translation.

Each translation table below has a foreign key to its master and a unique key covering its master reference and `locale`. Complete types, defaults and constraints appear in the individual table sections.

| Master table | Translation table | Master reference | Localized content columns | Unique locale key | On delete |
| --- | --- | --- | --- | --- | --- |
| [`activity_categories`](#table-activity-categories) | [`activity_category_translations`](#table-activity-category-translations) | `activity_category_id` → `activity_categories.id` | `name`, `description` | `activity_category_id`, `locale` | `CASCADE` |
| [`crop_activity_templates`](#table-crop-activity-templates) | [`crop_activity_template_translations`](#table-crop-activity-template-translations) | `crop_activity_template_id` → `crop_activity_templates.id` | `title`, `description`, `instructions` | `crop_activity_template_id`, `locale` | `CASCADE` |
| [`crop_categories`](#table-crop-categories) | [`crop_category_translations`](#table-crop-category-translations) | `crop_category_id` → `crop_categories.id` | `name`, `description` | `crop_category_id`, `locale` | `CASCADE` |
| [`crop_field_layouts`](#table-crop-field-layouts) | [`crop_field_layout_translations`](#table-crop-field-layout-translations) | `crop_field_layout_id` → `crop_field_layouts.id` | `title`, `description`, `important_considerations` | `crop_field_layout_id`, `locale` | `CASCADE` |
| [`crop_stages`](#table-crop-stages) | [`crop_stage_translations`](#table-crop-stage-translations) | `crop_stage_id` → `crop_stages.id` | `name`, `description` | `crop_stage_id`, `locale` | `CASCADE` |
| [`crops`](#table-crops) | [`crop_translations`](#table-crop-translations) | `crop_id` → `crops.id` | `name`, `description` | `crop_id`, `locale` | `CASCADE` |
| [`crop_varieties`](#table-crop-varieties) | [`crop_variety_translations`](#table-crop-variety-translations) | `crop_variety_id` → `crop_varieties.id` | `name`, `description`, `region_notes` | `crop_variety_id`, `locale` | `CASCADE` |
| [`fertilizers`](#table-fertilizers) | [`fertilizer_translations`](#table-fertilizer-translations) | `fertilizer_id` → `fertilizers.id` | `name`, `description`, `usage_instructions` | `fertilizer_id`, `locale` | `CASCADE` |
| [`knowledge_sources`](#table-knowledge-sources) | [`knowledge_source_translations`](#table-knowledge-source-translations) | `knowledge_source_id` → `knowledge_sources.id` | `title` | `knowledge_source_id`, `locale` | `CASCADE` |
| [`regions`](#table-regions) | [`region_translations`](#table-region-translations) | `region_id` → `regions.id` | `name` | `region_id`, `locale` | `CASCADE` |
| [`seasons`](#table-seasons) | [`season_translations`](#table-season-translations) | `season_id` → `seasons.id` | `name`, `description` | `season_id`, `locale` | `CASCADE` |
| [`seeds`](#table-seeds) | [`seed_translations`](#table-seed-translations) | `seed_id` → `seeds.id` | `name`, `description` | `seed_id`, `locale` | `CASCADE` |
| [`soil_assessment_types`](#table-soil-assessment-types) | [`soil_assessment_type_translations`](#table-soil-assessment-type-translations) | `soil_assessment_type_id` → `soil_assessment_types.id` | `title`, `short_description`, `description` | `soil_assessment_type_id`, `locale` | `CASCADE` |
| [`sowing_methods`](#table-sowing-methods) | [`sowing_method_translations`](#table-sowing-method-translations) | `sowing_method_id` → `sowing_methods.id` | `title`, `short_description`, `description`, `advantages`, `disadvantages`, `suitable_conditions`, `resource_requirements`, `economic_considerations`, `important_considerations` | `sowing_method_id`, `locale` | `CASCADE` |

## Current Soil Assessment tables

| Table | Columns | Purpose |
| --- | --- | --- |
| [`soil_assessment_types`](#table-soil-assessment-types) | 8 | Assessment options grouped by category; includes `sort_order`. |
| [`soil_assessment_type_translations`](#table-soil-assessment-type-translations) | 8 | Localized option content; includes `title`, `short_description` and `description`. |
| [`farmer_soil_assessments`](#table-farmer-soil-assessments) | 15 | Farmer assessment headers, context, area snapshot, draft progress and completion metadata. |
| [`farmer_soil_assessment_results`](#table-farmer-soil-assessment-results) | 7 | Saved category selections belonging to assessment headers. |

The six assessment categories are `soil_texture`, `soil_color`, `water_behavior`, `crop_performance`, `soil_moisture` and `soil_problems`. Answers are stored in `farmer_soil_assessment_results`; `crop_performance`, `soil_moisture` and `soil_problems` are not duplicate columns on the header.

Soil Assessment drafts are shared by the farm and crop cycle, not by an individual timeline activity. A direct-farm draft has both `crop_id` and `farm_crop_cycle_id` set to `NULL` and remains separate from crop-cycle drafts. The application coordinates one active draft per context using locking; multiple completed headers retain assessment history. These application rules do not imply an additional unique database key that is absent from the SQL below.

The retired tables `farm_soil_profiles`, `farm_soil_assessments`, `farm_soil_assessment_drafts` and `farm_crop_soil_assessments` are absent from this snapshot. Laboratory testing remains separate in [`soil_tests`](#table-soil-tests) and [`soil_test_results`](#table-soil-test-results).

## Complete table index

| # | Table | Columns | Translation relationship |
| --- | --- | --- | --- |
| 1 | [`activity_categories`](#table-activity-categories) | 7 | Localized by [`activity_category_translations`](#table-activity-category-translations) |
| 2 | [`activity_category_translations`](#table-activity-category-translations) | 7 | Translation of [`activity_categories`](#table-activity-categories) |
| 3 | [`admin_users`](#table-admin-users) | 12 | — |
| 4 | [`admin_user_password_reset_tokens`](#table-admin-user-password-reset-tokens) | 3 | — |
| 5 | [`cache`](#table-cache) | 3 | — |
| 6 | [`cache_locks`](#table-cache-locks) | 3 | — |
| 7 | [`categories`](#table-categories) | 11 | — |
| 8 | [`crops`](#table-crops) | 12 | Localized by [`crop_translations`](#table-crop-translations) |
| 9 | [`crop_activity_templates`](#table-crop-activity-templates) | 30 | Localized by [`crop_activity_template_translations`](#table-crop-activity-template-translations) |
| 10 | [`crop_activity_template_regions`](#table-crop-activity-template-regions) | 2 | — |
| 11 | [`crop_activity_template_seasons`](#table-crop-activity-template-seasons) | 2 | — |
| 12 | [`crop_activity_template_sources`](#table-crop-activity-template-sources) | 2 | — |
| 13 | [`crop_activity_template_translations`](#table-crop-activity-template-translations) | 8 | Translation of [`crop_activity_templates`](#table-crop-activity-templates) |
| 14 | [`crop_activity_template_varieties`](#table-crop-activity-template-varieties) | 2 | — |
| 15 | [`crop_categories`](#table-crop-categories) | 5 | Localized by [`crop_category_translations`](#table-crop-category-translations) |
| 16 | [`crop_category_translations`](#table-crop-category-translations) | 7 | Translation of [`crop_categories`](#table-crop-categories) |
| 17 | [`crop_field_layouts`](#table-crop-field-layouts) | 15 | Localized by [`crop_field_layout_translations`](#table-crop-field-layout-translations) |
| 18 | [`crop_field_layout_crops`](#table-crop-field-layout-crops) | 2 | — |
| 19 | [`crop_field_layout_translations`](#table-crop-field-layout-translations) | 8 | Translation of [`crop_field_layouts`](#table-crop-field-layouts) |
| 20 | [`crop_stages`](#table-crop-stages) | 7 | Localized by [`crop_stage_translations`](#table-crop-stage-translations) |
| 21 | [`crop_stage_timelines`](#table-crop-stage-timelines) | 10 | — |
| 22 | [`crop_stage_timeline_regions`](#table-crop-stage-timeline-regions) | 2 | — |
| 23 | [`crop_stage_timeline_seasons`](#table-crop-stage-timeline-seasons) | 2 | — |
| 24 | [`crop_stage_timeline_sources`](#table-crop-stage-timeline-sources) | 2 | — |
| 25 | [`crop_stage_timeline_varieties`](#table-crop-stage-timeline-varieties) | 2 | — |
| 26 | [`crop_stage_translations`](#table-crop-stage-translations) | 7 | Translation of [`crop_stages`](#table-crop-stages) |
| 27 | [`crop_translations`](#table-crop-translations) | 7 | Translation of [`crops`](#table-crops) |
| 28 | [`crop_varieties`](#table-crop-varieties) | 10 | Localized by [`crop_variety_translations`](#table-crop-variety-translations) |
| 29 | [`crop_variety_sources`](#table-crop-variety-sources) | 5 | — |
| 30 | [`crop_variety_translations`](#table-crop-variety-translations) | 8 | Translation of [`crop_varieties`](#table-crop-varieties) |
| 31 | [`crop_yield_benchmarks`](#table-crop-yield-benchmarks) | 15 | — |
| 32 | [`crop_yield_benchmark_regions`](#table-crop-yield-benchmark-regions) | 2 | — |
| 33 | [`failed_jobs`](#table-failed-jobs) | 7 | — |
| 34 | [`farmer_profiles`](#table-farmer-profiles) | 12 | — |
| 35 | [`farmer_soil_assessments`](#table-farmer-soil-assessments) | 15 | — |
| 36 | [`farmer_soil_assessment_results`](#table-farmer-soil-assessment-results) | 7 | — |
| 37 | [`farms`](#table-farms) | 36 | — |
| 38 | [`farm_crop_activities`](#table-farm-crop-activities) | 12 | — |
| 39 | [`farm_crop_activity_notes`](#table-farm-crop-activity-notes) | 7 | — |
| 40 | [`farm_crop_activity_smart_actions`](#table-farm-crop-activity-smart-actions) | 6 | — |
| 41 | [`farm_crop_cycles`](#table-farm-crop-cycles) | 41 | — |
| 42 | [`farm_crop_edit_drafts`](#table-farm-crop-edit-drafts) | 8 | — |
| 43 | [`farm_crop_fertilizer_plans`](#table-farm-crop-fertilizer-plans) | 20 | — |
| 44 | [`farm_crop_layouts`](#table-farm-crop-layouts) | 14 | — |
| 45 | [`farm_crop_yield_estimates`](#table-farm-crop-yield-estimates) | 15 | — |
| 46 | [`fertilizers`](#table-fertilizers) | 21 | Localized by [`fertilizer_translations`](#table-fertilizer-translations) |
| 47 | [`fertilizer_images`](#table-fertilizer-images) | 7 | — |
| 48 | [`fertilizer_nutrients`](#table-fertilizer-nutrients) | 7 | — |
| 49 | [`fertilizer_prices`](#table-fertilizer-prices) | 16 | — |
| 50 | [`fertilizer_price_regions`](#table-fertilizer-price-regions) | 2 | — |
| 51 | [`fertilizer_recommendations`](#table-fertilizer-recommendations) | 19 | — |
| 52 | [`fertilizer_recommendation_nutrients`](#table-fertilizer-recommendation-nutrients) | 8 | — |
| 53 | [`fertilizer_recommendation_regions`](#table-fertilizer-recommendation-regions) | 2 | — |
| 54 | [`fertilizer_translations`](#table-fertilizer-translations) | 8 | Translation of [`fertilizers`](#table-fertilizers) |
| 55 | [`irrigation_assets`](#table-irrigation-assets) | 17 | — |
| 56 | [`jobs`](#table-jobs) | 7 | — |
| 57 | [`job_batches`](#table-job-batches) | 10 | — |
| 58 | [`knowledge_sources`](#table-knowledge-sources) | 24 | Localized by [`knowledge_source_translations`](#table-knowledge-source-translations) |
| 59 | [`knowledge_source_attachments`](#table-knowledge-source-attachments) | 8 | — |
| 60 | [`knowledge_source_translations`](#table-knowledge-source-translations) | 6 | Translation of [`knowledge_sources`](#table-knowledge-sources) |
| 61 | [`migrations`](#table-migrations) | 3 | — |
| 62 | [`password_reset_tokens`](#table-password-reset-tokens) | 3 | — |
| 63 | [`personal_access_tokens`](#table-personal-access-tokens) | 10 | — |
| 64 | [`regions`](#table-regions) | 9 | Localized by [`region_translations`](#table-region-translations) |
| 65 | [`region_translations`](#table-region-translations) | 6 | Translation of [`regions`](#table-regions) |
| 66 | [`seasons`](#table-seasons) | 8 | Localized by [`season_translations`](#table-season-translations) |
| 67 | [`season_translations`](#table-season-translations) | 7 | Translation of [`seasons`](#table-seasons) |
| 68 | [`seeds`](#table-seeds) | 16 | Localized by [`seed_translations`](#table-seed-translations) |
| 69 | [`seed_images`](#table-seed-images) | 7 | — |
| 70 | [`seed_translations`](#table-seed-translations) | 7 | Translation of [`seeds`](#table-seeds) |
| 71 | [`sessions`](#table-sessions) | 6 | — |
| 72 | [`soil_assessment_types`](#table-soil-assessment-types) | 8 | Localized by [`soil_assessment_type_translations`](#table-soil-assessment-type-translations) |
| 73 | [`soil_assessment_type_translations`](#table-soil-assessment-type-translations) | 8 | Translation of [`soil_assessment_types`](#table-soil-assessment-types) |
| 74 | [`soil_tests`](#table-soil-tests) | 26 | — |
| 75 | [`soil_test_results`](#table-soil-test-results) | 14 | — |
| 76 | [`sowing_methods`](#table-sowing-methods) | 15 | Localized by [`sowing_method_translations`](#table-sowing-method-translations) |
| 77 | [`sowing_method_crops`](#table-sowing-method-crops) | 2 | — |
| 78 | [`sowing_method_images`](#table-sowing-method-images) | 6 | — |
| 79 | [`sowing_method_translations`](#table-sowing-method-translations) | 14 | Translation of [`sowing_methods`](#table-sowing-methods) |
| 80 | [`users`](#table-users) | 13 | — |

<a id="table-activity-categories"></a>

## Table: `activity_categories`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

**Translation table:** [`activity_category_translations`](#table-activity-category-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `slug` | `varchar(180)` | No | — | `UNI` | — |
| 3 | `icon` | `varchar(100)` | Yes | `NULL` | — | — |
| 4 | `is_system` | `tinyint(1)` | No | `0` | — | — |
| 5 | `is_active` | `tinyint(1)` | No | `0` | `MUL` | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_activity_categories_active_system` | INDEX | `is_active` ASC, `is_system` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_activity_categories_slug` | UNIQUE | `slug` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `activity_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(180) NOT NULL,
  `icon` varchar(100) DEFAULT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_activity_categories_slug` (`slug`),
  KEY `idx_activity_categories_active_system` (`is_active`,`is_system`)
) ENGINE=InnoDB AUTO_INCREMENT=31 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-activity-category-translations"></a>

## Table: `activity_category_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

**Translation master:** [`activity_categories`](#table-activity-categories) via `activity_category_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `activity_category_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(150)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_activity_category_translations_locale_name` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_activity_category_locale` | UNIQUE | `activity_category_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_activity_category_translations_category` | `activity_category_id` | [`activity_categories`](#table-activity-categories) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `activity_category_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `activity_category_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_activity_category_locale` (`activity_category_id`,`locale`),
  KEY `idx_activity_category_translations_locale_name` (`locale`,`name`),
  CONSTRAINT `fk_activity_category_translations_category` FOREIGN KEY (`activity_category_id`) REFERENCES `activity_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=61 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-admin-users"></a>

## Table: `admin_users`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 12.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `first_name` | `varchar(255)` | No | — | — | — |
| 3 | `last_name` | `varchar(255)` | No | — | — | — |
| 4 | `mobile` | `varchar(30)` | Yes | `NULL` | — | — |
| 5 | `email` | `varchar(255)` | No | — | `UNI` | — |
| 6 | `password` | `varchar(255)` | No | — | — | — |
| 7 | `email_verified_at` | `timestamp` | Yes | `NULL` | — | — |
| 8 | `status` | `tinyint(1)` | No | `1` | — | — |
| 9 | `is_super_user` | `tinyint(1)` | No | `0` | — | — |
| 10 | `remember_token` | `varchar(100)` | Yes | `NULL` | — | — |
| 11 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 12 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `admin_users_email_unique` | UNIQUE | `email` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `admin_users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `first_name` varchar(255) NOT NULL,
  `last_name` varchar(255) NOT NULL,
  `mobile` varchar(30) DEFAULT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `is_super_user` tinyint(1) NOT NULL DEFAULT 0,
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `admin_users_email_unique` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-admin-user-password-reset-tokens"></a>

## Table: `admin_user_password_reset_tokens`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 3.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `email` | `varchar(255)` | No | — | `PRI` | — |
| 2 | `token` | `varchar(255)` | No | — | — | — |
| 3 | `created_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `email` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `admin_user_password_reset_tokens` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-cache"></a>

## Table: `cache`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 3.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `key` | `varchar(255)` | No | — | `PRI` | — |
| 2 | `value` | `mediumtext` | No | — | — | — |
| 3 | `expiration` | `int(11)` | No | — | `MUL` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `cache_expiration_index` | INDEX | `expiration` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `key` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `cache` (
  `key` varchar(255) NOT NULL,
  `value` mediumtext NOT NULL,
  `expiration` int(11) NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-cache-locks"></a>

## Table: `cache_locks`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 3.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `key` | `varchar(255)` | No | — | `PRI` | — |
| 2 | `owner` | `varchar(255)` | No | — | — | — |
| 3 | `expiration` | `int(11)` | No | — | `MUL` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `cache_locks_expiration_index` | INDEX | `expiration` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `key` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `cache_locks` (
  `key` varchar(255) NOT NULL,
  `owner` varchar(255) NOT NULL,
  `expiration` int(11) NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-categories"></a>

## Table: `categories`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 11.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `title` | `varchar(255)` | No | — | — | — |
| 3 | `slug` | `varchar(255)` | No | — | `UNI` | — |
| 4 | `meta_title` | `varchar(255)` | Yes | `NULL` | — | — |
| 5 | `meta_keyword` | `text` | Yes | `NULL` | — | — |
| 6 | `meta_description` | `text` | Yes | `NULL` | — | — |
| 7 | `image` | `varchar(255)` | Yes | `NULL` | — | — |
| 8 | `description` | `longtext` | Yes | `NULL` | — | — |
| 9 | `status` | `tinyint(1)` | No | `1` | `MUL` | — |
| 10 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 11 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `categories_slug_unique` | UNIQUE | `slug` ASC | `BTREE` | — |
| `categories_status_id_index` | INDEX | `status` ASC, `id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_keyword` text DEFAULT NULL,
  `meta_description` text DEFAULT NULL,
  `image` varchar(255) DEFAULT NULL,
  `description` longtext DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `categories_slug_unique` (`slug`),
  KEY `categories_status_id_index` (`status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crops"></a>

## Table: `crops`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 12.

**Translation table:** [`crop_translations`](#table-crop-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `category_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `slug` | `varchar(255)` | No | — | `UNI` | — |
| 4 | `scientific_name` | `varchar(255)` | Yes | `NULL` | — | — |
| 5 | `crop_code` | `varchar(50)` | Yes | `NULL` | `UNI` | — |
| 6 | `image` | `varchar(500)` | Yes | `NULL` | — | — |
| 7 | `is_active` | `tinyint(1)` | No | `0` | — | — |
| 8 | `ai_diagnosis_enabled` | `tinyint(1)` | No | `0` | — | — |
| 9 | `created_at` | `datetime` | No | — | — | — |
| 10 | `updated_at` | `datetime` | No | — | — | — |
| 11 | `crop_color` | `varchar(7)` | Yes | `NULL` | — | — |
| 12 | `is_recommendate` | `tinyint(1)` | No | `0` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_crops_category_active` | INDEX | `category_id` ASC, `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crops_code` | UNIQUE | `crop_code` ASC | `BTREE` | — |
| `uq_crops_slug` | UNIQUE | `slug` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_crops_category` | `category_id` | [`crop_categories`](#table-crop-categories) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crops` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `category_id` bigint(20) unsigned NOT NULL,
  `slug` varchar(255) NOT NULL,
  `scientific_name` varchar(255) DEFAULT NULL,
  `crop_code` varchar(50) DEFAULT NULL,
  `image` varchar(500) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `ai_diagnosis_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `crop_color` varchar(7) DEFAULT NULL,
  `is_recommendate` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crops_slug` (`slug`),
  UNIQUE KEY `uq_crops_code` (`crop_code`),
  KEY `idx_crops_category_active` (`category_id`,`is_active`),
  CONSTRAINT `fk_crops_category` FOREIGN KEY (`category_id`) REFERENCES `crop_categories` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-activity-templates"></a>

## Table: `crop_activity_templates`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 30.

**Translation table:** [`crop_activity_template_translations`](#table-crop-activity-template-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `category_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 4 | `crop_stage_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 5 | `schedule_type` | `varchar(30)` | Yes | `NULL` | — | — |
| 6 | `start_offset_days` | `int(10) unsigned` | Yes | `NULL` | — | — |
| 7 | `end_offset_days` | `int(10) unsigned` | Yes | `NULL` | — | — |
| 8 | `timing_exception_reason` | `text` | Yes | `NULL` | — | — |
| 9 | `scheduling_reconfirmation_required` | `tinyint(1)` | No | `0` | — | — |
| 10 | `region_scope` | `varchar(20)` | No | — | — | — |
| 11 | `priority` | `varchar(20)` | No | `'medium'` | — | — |
| 12 | `display_order` | `int(10) unsigned` | No | `0` | — | — |
| 13 | `creation_request_id` | `varchar(100)` | Yes | `NULL` | `UNI` | — |
| 14 | `version` | `int(10) unsigned` | No | `1` | — | — |
| 15 | `is_active` | `tinyint(1)` | No | `0` | — | — |
| 16 | `created_at` | `datetime(6)` | No | — | — | — |
| 17 | `updated_at` | `datetime(6)` | No | — | — | — |
| 18 | `variety_scope` | `varchar(20)` | No | `'all'` | — | — |
| 19 | `season_scope` | `varchar(20)` | No | `'all'` | — | — |
| 20 | `schedule_basis` | `varchar(30)` | No | `'fixed_offsets'` | — | — |
| 21 | `activity_type` | `varchar(30)` | No | `'task'` | — | — |
| 22 | `allow_status_update` | `tinyint(1)` | No | `1` | — | — |
| 23 | `allow_expenses` | `tinyint(1)` | No | `0` | — | — |
| 24 | `allow_labour` | `tinyint(1)` | No | `0` | — | — |
| 25 | `allow_notes` | `tinyint(1)` | No | `1` | — | — |
| 26 | `allow_attachments` | `tinyint(1)` | No | `0` | — | — |
| 27 | `allow_rescheduling` | `tinyint(1)` | No | `0` | — | — |
| 28 | `smart_actions` | `longtext` | Yes | `NULL` | — | — |
| 29 | `trigger_type` | `varchar(30)` | No | `'scheduled'` | — | — |
| 30 | `trigger_config` | `longtext` | Yes | `NULL` | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `smart_actions` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `trigger_config` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_activity_templates_category_active` | INDEX | `category_id` ASC, `is_active` ASC | `BTREE` | — |
| `idx_cat_crop_active` | INDEX | `crop_id` ASC, `is_active` ASC | `BTREE` | — |
| `idx_cat_stage` | INDEX | `crop_stage_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_cat_creation_request` | UNIQUE | `creation_request_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_activity_templates_category_id_foreign` | `category_id` | [`activity_categories`](#table-activity-categories) (`id`) | `RESTRICT` | `RESTRICT` |
| `crop_activity_templates_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |
| `crop_activity_templates_crop_stage_id_foreign` | `crop_stage_id` | [`crop_stages`](#table-crop-stages) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `smart_actions` | ``json_valid(`smart_actions`)`` |
| `trigger_config` | ``json_valid(`trigger_config`)`` |

### Exact SQL definition

```sql
CREATE TABLE `crop_activity_templates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_id` bigint(20) unsigned NOT NULL,
  `category_id` bigint(20) unsigned NOT NULL,
  `crop_stage_id` bigint(20) unsigned DEFAULT NULL,
  `schedule_type` varchar(30) DEFAULT NULL,
  `start_offset_days` int(10) unsigned DEFAULT NULL,
  `end_offset_days` int(10) unsigned DEFAULT NULL,
  `timing_exception_reason` text DEFAULT NULL,
  `scheduling_reconfirmation_required` tinyint(1) NOT NULL DEFAULT 0,
  `region_scope` varchar(20) NOT NULL,
  `priority` varchar(20) NOT NULL DEFAULT 'medium',
  `display_order` int(10) unsigned NOT NULL DEFAULT 0,
  `creation_request_id` varchar(100) DEFAULT NULL,
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  `variety_scope` varchar(20) NOT NULL DEFAULT 'all',
  `season_scope` varchar(20) NOT NULL DEFAULT 'all',
  `schedule_basis` varchar(30) NOT NULL DEFAULT 'fixed_offsets',
  `activity_type` varchar(30) NOT NULL DEFAULT 'task',
  `allow_status_update` tinyint(1) NOT NULL DEFAULT 1,
  `allow_expenses` tinyint(1) NOT NULL DEFAULT 0,
  `allow_labour` tinyint(1) NOT NULL DEFAULT 0,
  `allow_notes` tinyint(1) NOT NULL DEFAULT 1,
  `allow_attachments` tinyint(1) NOT NULL DEFAULT 0,
  `allow_rescheduling` tinyint(1) NOT NULL DEFAULT 0,
  `smart_actions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`smart_actions`)),
  `trigger_type` varchar(30) NOT NULL DEFAULT 'scheduled',
  `trigger_config` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`trigger_config`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cat_creation_request` (`creation_request_id`),
  KEY `idx_activity_templates_category_active` (`category_id`,`is_active`),
  KEY `idx_cat_crop_active` (`crop_id`,`is_active`),
  KEY `idx_cat_stage` (`crop_stage_id`),
  CONSTRAINT `crop_activity_templates_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `activity_categories` (`id`),
  CONSTRAINT `crop_activity_templates_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`),
  CONSTRAINT `crop_activity_templates_crop_stage_id_foreign` FOREIGN KEY (`crop_stage_id`) REFERENCES `crop_stages` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=96 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-activity-template-regions"></a>

## Table: `crop_activity_template_regions`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_activity_template_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `region_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fk_activity_template_regions_region` | INDEX | `region_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_activity_template_id` ASC, `region_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_activity_template_regions_region` | `region_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `RESTRICT` |
| `fk_activity_template_regions_template` | `crop_activity_template_id` | [`crop_activity_templates`](#table-crop-activity-templates) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_activity_template_regions` (
  `crop_activity_template_id` bigint(20) unsigned NOT NULL,
  `region_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_activity_template_id`,`region_id`),
  KEY `fk_activity_template_regions_region` (`region_id`),
  CONSTRAINT `fk_activity_template_regions_region` FOREIGN KEY (`region_id`) REFERENCES `regions` (`id`),
  CONSTRAINT `fk_activity_template_regions_template` FOREIGN KEY (`crop_activity_template_id`) REFERENCES `crop_activity_templates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-activity-template-seasons"></a>

## Table: `crop_activity_template_seasons`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_activity_template_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `season_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_activity_template_seasons_reverse` | INDEX | `season_id` ASC, `crop_activity_template_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_activity_template_id` ASC, `season_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_activity_template_seasons_season` | `season_id` | [`seasons`](#table-seasons) (`id`) | `RESTRICT` | `RESTRICT` |
| `fk_activity_template_seasons_template` | `crop_activity_template_id` | [`crop_activity_templates`](#table-crop-activity-templates) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_activity_template_seasons` (
  `crop_activity_template_id` bigint(20) unsigned NOT NULL,
  `season_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_activity_template_id`,`season_id`),
  KEY `idx_activity_template_seasons_reverse` (`season_id`,`crop_activity_template_id`),
  CONSTRAINT `fk_activity_template_seasons_season` FOREIGN KEY (`season_id`) REFERENCES `seasons` (`id`),
  CONSTRAINT `fk_activity_template_seasons_template` FOREIGN KEY (`crop_activity_template_id`) REFERENCES `crop_activity_templates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-activity-template-sources"></a>

## Table: `crop_activity_template_sources`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_activity_template_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `source_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_activity_template_sources_reverse` | INDEX | `source_id` ASC, `crop_activity_template_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_activity_template_id` ASC, `source_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_activity_template_sources_source` | `source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `RESTRICT` |
| `fk_activity_template_sources_template` | `crop_activity_template_id` | [`crop_activity_templates`](#table-crop-activity-templates) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_activity_template_sources` (
  `crop_activity_template_id` bigint(20) unsigned NOT NULL,
  `source_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_activity_template_id`,`source_id`),
  KEY `idx_activity_template_sources_reverse` (`source_id`,`crop_activity_template_id`),
  CONSTRAINT `fk_activity_template_sources_source` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`),
  CONSTRAINT `fk_activity_template_sources_template` FOREIGN KEY (`crop_activity_template_id`) REFERENCES `crop_activity_templates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-activity-template-translations"></a>

## Table: `crop_activity_template_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

**Translation master:** [`crop_activity_templates`](#table-crop-activity-templates) via `crop_activity_template_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_activity_template_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `title` | `varchar(200)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `instructions` | `text` | Yes | `NULL` | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_activity_template_translations_locale_title` | INDEX | `locale` ASC, `title` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_activity_template_locale` | UNIQUE | `crop_activity_template_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_activity_template_translations_template` | `crop_activity_template_id` | [`crop_activity_templates`](#table-crop-activity-templates) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_activity_template_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_activity_template_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `instructions` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_activity_template_locale` (`crop_activity_template_id`,`locale`),
  KEY `idx_activity_template_translations_locale_title` (`locale`,`title`),
  CONSTRAINT `fk_activity_template_translations_template` FOREIGN KEY (`crop_activity_template_id`) REFERENCES `crop_activity_templates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=191 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-activity-template-varieties"></a>

## Table: `crop_activity_template_varieties`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_activity_template_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `crop_variety_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_activity_template_varieties_reverse` | INDEX | `crop_variety_id` ASC, `crop_activity_template_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_activity_template_id` ASC, `crop_variety_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_activity_template_varieties_template` | `crop_activity_template_id` | [`crop_activity_templates`](#table-crop-activity-templates) (`id`) | `RESTRICT` | `CASCADE` |
| `fk_activity_template_varieties_variety` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_activity_template_varieties` (
  `crop_activity_template_id` bigint(20) unsigned NOT NULL,
  `crop_variety_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_activity_template_id`,`crop_variety_id`),
  KEY `idx_activity_template_varieties_reverse` (`crop_variety_id`,`crop_activity_template_id`),
  CONSTRAINT `fk_activity_template_varieties_template` FOREIGN KEY (`crop_activity_template_id`) REFERENCES `crop_activity_templates` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_activity_template_varieties_variety` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-categories"></a>

## Table: `crop_categories`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 5.

**Translation table:** [`crop_category_translations`](#table-crop-category-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `slug` | `varchar(255)` | No | — | `UNI` | — |
| 3 | `is_active` | `tinyint(1)` | No | `0` | `MUL` | — |
| 4 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 5 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_crop_categories_active` | INDEX | `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crop_categories_slug` | UNIQUE | `slug` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(255) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crop_categories_slug` (`slug`),
  KEY `idx_crop_categories_active` (`is_active`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-category-translations"></a>

## Table: `crop_category_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

**Translation master:** [`crop_categories`](#table-crop-categories) via `crop_category_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_category_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(255)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 7 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_crop_category_translations_locale_name` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crop_category_translations_locale` | UNIQUE | `crop_category_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_crop_category_translations_category` | `crop_category_id` | [`crop_categories`](#table-crop-categories) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_category_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_category_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crop_category_translations_locale` (`crop_category_id`,`locale`),
  KEY `idx_crop_category_translations_locale_name` (`locale`,`name`),
  CONSTRAINT `fk_crop_category_translations_category` FOREIGN KEY (`crop_category_id`) REFERENCES `crop_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=21 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-field-layouts"></a>

## Table: `crop_field_layouts`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 15.

**Translation table:** [`crop_field_layout_translations`](#table-crop-field-layout-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `layout_type` | `varchar(50)` | No | — | `MUL` | — |
| 3 | `crop_scope` | `varchar(20)` | No | `'specific'` | — | — |
| 4 | `crop_variety_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 5 | `sowing_method_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 6 | `farming_type` | `varchar(40)` | Yes | `NULL` | `MUL` | — |
| 7 | `growing_system` | `varchar(40)` | Yes | `NULL` | — | — |
| 8 | `configuration_version` | `smallint(5) unsigned` | No | `1` | — | — |
| 9 | `configuration` | `longtext` | No | — | — | — |
| 10 | `reference_note` | `text` | Yes | `NULL` | — | — |
| 11 | `sort_order` | `smallint(5) unsigned` | No | `0` | — | — |
| 12 | `is_active` | `tinyint(1)` | No | `0` | `MUL` | — |
| 13 | `created_at` | `datetime(6)` | No | — | — | — |
| 14 | `updated_at` | `datetime(6)` | No | — | — | — |
| 15 | `wizard_draft` | `longtext` | Yes | `NULL` | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `configuration` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `wizard_draft` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `crop_field_layouts_crop_variety_id_index` | INDEX | `crop_variety_id` ASC | `BTREE` | — |
| `crop_field_layouts_farming_type_is_active_index` | INDEX | `farming_type` ASC, `is_active` ASC | `BTREE` | — |
| `crop_field_layouts_is_active_sort_order_index` | INDEX | `is_active` ASC, `sort_order` ASC | `BTREE` | — |
| `crop_field_layouts_layout_type_is_active_index` | INDEX | `layout_type` ASC, `is_active` ASC | `BTREE` | — |
| `crop_field_layouts_sowing_method_id_index` | INDEX | `sowing_method_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_field_layouts_crop_variety_id_foreign` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `RESTRICT` |
| `crop_field_layouts_sowing_method_id_foreign` | `sowing_method_id` | [`sowing_methods`](#table-sowing-methods) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `configuration` | ``json_valid(`configuration`)`` |
| `wizard_draft` | ``json_valid(`wizard_draft`)`` |

### Exact SQL definition

```sql
CREATE TABLE `crop_field_layouts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `layout_type` varchar(50) NOT NULL,
  `crop_scope` varchar(20) NOT NULL DEFAULT 'specific',
  `crop_variety_id` bigint(20) unsigned DEFAULT NULL,
  `sowing_method_id` bigint(20) unsigned DEFAULT NULL,
  `farming_type` varchar(40) DEFAULT NULL,
  `growing_system` varchar(40) DEFAULT NULL,
  `configuration_version` smallint(5) unsigned NOT NULL DEFAULT 1,
  `configuration` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`configuration`)),
  `reference_note` text DEFAULT NULL,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  `wizard_draft` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`wizard_draft`)),
  PRIMARY KEY (`id`),
  KEY `crop_field_layouts_is_active_sort_order_index` (`is_active`,`sort_order`),
  KEY `crop_field_layouts_layout_type_is_active_index` (`layout_type`,`is_active`),
  KEY `crop_field_layouts_farming_type_is_active_index` (`farming_type`,`is_active`),
  KEY `crop_field_layouts_crop_variety_id_index` (`crop_variety_id`),
  KEY `crop_field_layouts_sowing_method_id_index` (`sowing_method_id`),
  CONSTRAINT `crop_field_layouts_crop_variety_id_foreign` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`),
  CONSTRAINT `crop_field_layouts_sowing_method_id_foreign` FOREIGN KEY (`sowing_method_id`) REFERENCES `sowing_methods` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-field-layout-crops"></a>

## Table: `crop_field_layout_crops`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_field_layout_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `crop_field_layout_crops_crop_id_crop_field_layout_id_index` | INDEX | `crop_id` ASC, `crop_field_layout_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_field_layout_id` ASC, `crop_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_field_layout_crops_crop_field_layout_id_foreign` | `crop_field_layout_id` | [`crop_field_layouts`](#table-crop-field-layouts) (`id`) | `RESTRICT` | `CASCADE` |
| `crop_field_layout_crops_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_field_layout_crops` (
  `crop_field_layout_id` bigint(20) unsigned NOT NULL,
  `crop_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_field_layout_id`,`crop_id`),
  KEY `crop_field_layout_crops_crop_id_crop_field_layout_id_index` (`crop_id`,`crop_field_layout_id`),
  CONSTRAINT `crop_field_layout_crops_crop_field_layout_id_foreign` FOREIGN KEY (`crop_field_layout_id`) REFERENCES `crop_field_layouts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crop_field_layout_crops_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-field-layout-translations"></a>

## Table: `crop_field_layout_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

**Translation master:** [`crop_field_layouts`](#table-crop-field-layouts) via `crop_field_layout_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_field_layout_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `title` | `varchar(200)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `important_considerations` | `text` | Yes | `NULL` | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `crop_field_layout_translations_locale_title_index` | INDEX | `locale` ASC, `title` ASC | `BTREE` | — |
| `field_layout_translation_locale_unique` | UNIQUE | `crop_field_layout_id` ASC, `locale` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_field_layout_translations_crop_field_layout_id_foreign` | `crop_field_layout_id` | [`crop_field_layouts`](#table-crop-field-layouts) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_field_layout_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_field_layout_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `important_considerations` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `field_layout_translation_locale_unique` (`crop_field_layout_id`,`locale`),
  KEY `crop_field_layout_translations_locale_title_index` (`locale`,`title`),
  CONSTRAINT `crop_field_layout_translations_crop_field_layout_id_foreign` FOREIGN KEY (`crop_field_layout_id`) REFERENCES `crop_field_layouts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-stages"></a>

## Table: `crop_stages`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

**Translation table:** [`crop_stage_translations`](#table-crop-stage-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `code` | `varchar(50)` | No | — | — | — |
| 4 | `sequence` | `smallint(5) unsigned` | No | — | — | — |
| 5 | `is_active` | `tinyint(1)` | No | `0` | — | — |
| 6 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 7 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_crop_stages_crop_active` | INDEX | `crop_id` ASC, `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crop_stages_crop_code` | UNIQUE | `crop_id` ASC, `code` ASC | `BTREE` | — |
| `uq_crop_stages_crop_sequence` | UNIQUE | `crop_id` ASC, `sequence` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_stages_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_stages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_id` bigint(20) unsigned NOT NULL,
  `code` varchar(50) NOT NULL,
  `sequence` smallint(5) unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crop_stages_crop_code` (`crop_id`,`code`),
  UNIQUE KEY `uq_crop_stages_crop_sequence` (`crop_id`,`sequence`),
  KEY `idx_crop_stages_crop_active` (`crop_id`,`is_active`),
  CONSTRAINT `crop_stages_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=35 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-stage-timelines"></a>

## Table: `crop_stage_timelines`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 10.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_stage_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `region_scope` | `varchar(20)` | No | — | — | — |
| 4 | `days_after_sowing_min` | `int(10) unsigned` | No | — | — | — |
| 5 | `days_after_sowing_max` | `int(10) unsigned` | No | — | — | — |
| 6 | `is_active` | `tinyint(1)` | No | `0` | — | — |
| 7 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 8 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |
| 9 | `variety_scope` | `varchar(20)` | No | `'all'` | — | — |
| 10 | `season_scope` | `varchar(20)` | No | `'all'` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_stage_timelines_stage_active` | INDEX | `crop_stage_id` ASC, `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_stage_timelines_crop_stage_id_foreign` | `crop_stage_id` | [`crop_stages`](#table-crop-stages) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_stage_timelines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_stage_id` bigint(20) unsigned NOT NULL,
  `region_scope` varchar(20) NOT NULL,
  `days_after_sowing_min` int(10) unsigned NOT NULL,
  `days_after_sowing_max` int(10) unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `variety_scope` varchar(20) NOT NULL DEFAULT 'all',
  `season_scope` varchar(20) NOT NULL DEFAULT 'all',
  PRIMARY KEY (`id`),
  KEY `idx_stage_timelines_stage_active` (`crop_stage_id`,`is_active`),
  CONSTRAINT `crop_stage_timelines_crop_stage_id_foreign` FOREIGN KEY (`crop_stage_id`) REFERENCES `crop_stages` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=37 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-stage-timeline-regions"></a>

## Table: `crop_stage_timeline_regions`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_stage_timeline_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `region_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `crop_stage_timeline_regions_region_id_foreign` | INDEX | `region_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_stage_timeline_id` ASC, `region_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_stage_timeline_regions_crop_stage_timeline_id_foreign` | `crop_stage_timeline_id` | [`crop_stage_timelines`](#table-crop-stage-timelines) (`id`) | `RESTRICT` | `CASCADE` |
| `crop_stage_timeline_regions_region_id_foreign` | `region_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_stage_timeline_regions` (
  `crop_stage_timeline_id` bigint(20) unsigned NOT NULL,
  `region_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_stage_timeline_id`,`region_id`),
  KEY `crop_stage_timeline_regions_region_id_foreign` (`region_id`),
  CONSTRAINT `crop_stage_timeline_regions_crop_stage_timeline_id_foreign` FOREIGN KEY (`crop_stage_timeline_id`) REFERENCES `crop_stage_timelines` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crop_stage_timeline_regions_region_id_foreign` FOREIGN KEY (`region_id`) REFERENCES `regions` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-stage-timeline-seasons"></a>

## Table: `crop_stage_timeline_seasons`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_stage_timeline_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `season_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_stage_timeline_seasons_reverse` | INDEX | `season_id` ASC, `crop_stage_timeline_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_stage_timeline_id` ASC, `season_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_stage_timeline_seasons_season` | `season_id` | [`seasons`](#table-seasons) (`id`) | `RESTRICT` | `RESTRICT` |
| `fk_stage_timeline_seasons_timeline` | `crop_stage_timeline_id` | [`crop_stage_timelines`](#table-crop-stage-timelines) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_stage_timeline_seasons` (
  `crop_stage_timeline_id` bigint(20) unsigned NOT NULL,
  `season_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_stage_timeline_id`,`season_id`),
  KEY `idx_stage_timeline_seasons_reverse` (`season_id`,`crop_stage_timeline_id`),
  CONSTRAINT `fk_stage_timeline_seasons_season` FOREIGN KEY (`season_id`) REFERENCES `seasons` (`id`),
  CONSTRAINT `fk_stage_timeline_seasons_timeline` FOREIGN KEY (`crop_stage_timeline_id`) REFERENCES `crop_stage_timelines` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-stage-timeline-sources"></a>

## Table: `crop_stage_timeline_sources`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_stage_timeline_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `source_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_stage_timeline_sources_reverse` | INDEX | `source_id` ASC, `crop_stage_timeline_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_stage_timeline_id` ASC, `source_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_stage_timeline_sources_source` | `source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `RESTRICT` |
| `fk_stage_timeline_sources_timeline` | `crop_stage_timeline_id` | [`crop_stage_timelines`](#table-crop-stage-timelines) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_stage_timeline_sources` (
  `crop_stage_timeline_id` bigint(20) unsigned NOT NULL,
  `source_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_stage_timeline_id`,`source_id`),
  KEY `idx_stage_timeline_sources_reverse` (`source_id`,`crop_stage_timeline_id`),
  CONSTRAINT `fk_stage_timeline_sources_source` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`),
  CONSTRAINT `fk_stage_timeline_sources_timeline` FOREIGN KEY (`crop_stage_timeline_id`) REFERENCES `crop_stage_timelines` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-stage-timeline-varieties"></a>

## Table: `crop_stage_timeline_varieties`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_stage_timeline_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `crop_variety_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_stage_timeline_varieties_reverse` | INDEX | `crop_variety_id` ASC, `crop_stage_timeline_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_stage_timeline_id` ASC, `crop_variety_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_stage_timeline_varieties_timeline` | `crop_stage_timeline_id` | [`crop_stage_timelines`](#table-crop-stage-timelines) (`id`) | `RESTRICT` | `CASCADE` |
| `fk_stage_timeline_varieties_variety` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_stage_timeline_varieties` (
  `crop_stage_timeline_id` bigint(20) unsigned NOT NULL,
  `crop_variety_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_stage_timeline_id`,`crop_variety_id`),
  KEY `idx_stage_timeline_varieties_reverse` (`crop_variety_id`,`crop_stage_timeline_id`),
  CONSTRAINT `fk_stage_timeline_varieties_timeline` FOREIGN KEY (`crop_stage_timeline_id`) REFERENCES `crop_stage_timelines` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_stage_timeline_varieties_variety` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-stage-translations"></a>

## Table: `crop_stage_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

**Translation master:** [`crop_stages`](#table-crop-stages) via `crop_stage_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_stage_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(255)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 7 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_crop_stage_translations_locale_name` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crop_stage_translations_locale` | UNIQUE | `crop_stage_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_stage_translations_crop_stage_id_foreign` | `crop_stage_id` | [`crop_stages`](#table-crop-stages) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_stage_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_stage_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crop_stage_translations_locale` (`crop_stage_id`,`locale`),
  KEY `idx_crop_stage_translations_locale_name` (`locale`,`name`),
  CONSTRAINT `crop_stage_translations_crop_stage_id_foreign` FOREIGN KEY (`crop_stage_id`) REFERENCES `crop_stages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=69 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-translations"></a>

## Table: `crop_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

**Translation master:** [`crops`](#table-crops) via `crop_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(255)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `created_at` | `datetime` | No | — | — | — |
| 7 | `updated_at` | `datetime` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_crop_translations_locale_name` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crop_translations_locale` | UNIQUE | `crop_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_crop_translations_crop` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crop_translations_locale` (`crop_id`,`locale`),
  KEY `idx_crop_translations_locale_name` (`locale`,`name`),
  CONSTRAINT `fk_crop_translations_crop` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=19 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-varieties"></a>

## Table: `crop_varieties`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 10.

**Translation table:** [`crop_variety_translations`](#table-crop-variety-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `slug` | `varchar(255)` | No | — | — | — |
| 4 | `variety_code` | `varchar(50)` | Yes | `NULL` | — | — |
| 5 | `maturity_days_min` | `int(10) unsigned` | Yes | `NULL` | — | — |
| 6 | `maturity_days_max` | `int(10) unsigned` | Yes | `NULL` | — | — |
| 7 | `source_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 8 | `is_active` | `tinyint(1)` | No | `0` | — | — |
| 9 | `created_at` | `datetime(6)` | No | — | — | — |
| 10 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_crop_varieties_crop_active` | INDEX | `crop_id` ASC, `is_active` ASC | `BTREE` | — |
| `idx_crop_varieties_source` | INDEX | `source_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crop_varieties_crop_code` | UNIQUE | `crop_id` ASC, `variety_code` ASC | `BTREE` | — |
| `uq_crop_varieties_crop_slug` | UNIQUE | `crop_id` ASC, `slug` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_crop_varieties_crop` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |
| `fk_crop_varieties_source` | `source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_crop_varieties_maturity` | `` `maturity_days_min` is null or `maturity_days_max` is null or `maturity_days_min` <= `maturity_days_max` `` |

### Exact SQL definition

```sql
CREATE TABLE `crop_varieties` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_id` bigint(20) unsigned NOT NULL,
  `slug` varchar(255) NOT NULL,
  `variety_code` varchar(50) DEFAULT NULL,
  `maturity_days_min` int(10) unsigned DEFAULT NULL,
  `maturity_days_max` int(10) unsigned DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crop_varieties_crop_slug` (`crop_id`,`slug`),
  UNIQUE KEY `uq_crop_varieties_crop_code` (`crop_id`,`variety_code`),
  KEY `idx_crop_varieties_crop_active` (`crop_id`,`is_active`),
  KEY `idx_crop_varieties_source` (`source_id`),
  CONSTRAINT `fk_crop_varieties_crop` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`),
  CONSTRAINT `fk_crop_varieties_source` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`),
  CONSTRAINT `chk_crop_varieties_maturity` CHECK (`maturity_days_min` is null or `maturity_days_max` is null or `maturity_days_min` <= `maturity_days_max`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-variety-sources"></a>

## Table: `crop_variety_sources`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 5.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_variety_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `source_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 4 | `created_at` | `timestamp(6)` | Yes | `NULL` | — | — |
| 5 | `updated_at` | `timestamp(6)` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fk_crop_variety_sources_source` | INDEX | `source_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crop_variety_sources_crop_variety_source` | UNIQUE | `crop_variety_id` ASC, `source_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_crop_variety_sources_crop_variety` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `CASCADE` |
| `fk_crop_variety_sources_source` | `source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_variety_sources` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_variety_id` bigint(20) unsigned NOT NULL,
  `source_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp(6) NULL DEFAULT NULL,
  `updated_at` timestamp(6) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crop_variety_sources_crop_variety_source` (`crop_variety_id`,`source_id`),
  KEY `fk_crop_variety_sources_source` (`source_id`),
  CONSTRAINT `fk_crop_variety_sources_crop_variety` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crop_variety_sources_source` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-variety-translations"></a>

## Table: `crop_variety_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

**Translation master:** [`crop_varieties`](#table-crop-varieties) via `crop_variety_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_variety_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(255)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `region_notes` | `varchar(255)` | Yes | `NULL` | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_crop_variety_translations_locale_name` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_crop_variety_translations_locale` | UNIQUE | `crop_variety_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_crop_variety_translations_variety` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_variety_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_variety_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `region_notes` varchar(255) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_crop_variety_translations_locale` (`crop_variety_id`,`locale`),
  KEY `idx_crop_variety_translations_locale_name` (`locale`,`name`),
  CONSTRAINT `fk_crop_variety_translations_variety` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=25 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-yield-benchmarks"></a>

## Table: `crop_yield_benchmarks`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 15.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `crop_variety_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 4 | `season_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 5 | `region_scope` | `varchar(20)` | No | — | `MUL` | — |
| 6 | `yield_min_kg_ha` | `decimal(12,3)` | Yes | `NULL` | — | — |
| 7 | `yield_avg_kg_ha` | `decimal(12,3)` | Yes | `NULL` | — | — |
| 8 | `yield_max_kg_ha` | `decimal(12,3)` | Yes | `NULL` | — | — |
| 9 | `benchmark_type` | `varchar(30)` | No | — | `MUL` | — |
| 10 | `source_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 11 | `reference_year` | `smallint(5) unsigned` | Yes | `NULL` | — | — |
| 12 | `notes` | `text` | Yes | `NULL` | — | — |
| 13 | `is_active` | `tinyint(1)` | No | `1` | — | — |
| 14 | `created_at` | `datetime(6)` | No | — | — | — |
| 15 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `crop_yield_benchmarks_crop_variety_id_foreign` | INDEX | `crop_variety_id` ASC | `BTREE` | — |
| `crop_yield_benchmarks_region_scope_index` | INDEX | `region_scope` ASC | `BTREE` | — |
| `crop_yield_benchmarks_season_id_foreign` | INDEX | `season_id` ASC | `BTREE` | — |
| `crop_yield_benchmarks_source_id_foreign` | INDEX | `source_id` ASC | `BTREE` | — |
| `idx_crop_yield_benchmarks_evidence` | INDEX | `benchmark_type` ASC, `reference_year` ASC, `is_active` ASC | `BTREE` | — |
| `idx_crop_yield_benchmarks_lookup` | INDEX | `crop_id` ASC, `crop_variety_id` ASC, `season_id` ASC, `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_yield_benchmarks_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |
| `crop_yield_benchmarks_crop_variety_id_foreign` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `RESTRICT` |
| `crop_yield_benchmarks_season_id_foreign` | `season_id` | [`seasons`](#table-seasons) (`id`) | `RESTRICT` | `RESTRICT` |
| `crop_yield_benchmarks_source_id_foreign` | `source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_crop_yield_benchmarks_average` | `` `yield_avg_kg_ha` is null or `yield_avg_kg_ha` > 0 `` |
| `chk_crop_yield_benchmarks_maximum` | `` `yield_max_kg_ha` is null or `yield_max_kg_ha` >= 0 and (`yield_avg_kg_ha` is null or `yield_max_kg_ha` >= `yield_avg_kg_ha`) `` |
| `chk_crop_yield_benchmarks_minimum` | `` `yield_min_kg_ha` is null or `yield_min_kg_ha` >= 0 and (`yield_avg_kg_ha` is null or `yield_min_kg_ha` <= `yield_avg_kg_ha`) `` |
| `chk_crop_yield_benchmarks_reference_year` | `` `reference_year` is null or `reference_year` between 1000 and 9999 `` |

### Exact SQL definition

```sql
CREATE TABLE `crop_yield_benchmarks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_id` bigint(20) unsigned NOT NULL,
  `crop_variety_id` bigint(20) unsigned DEFAULT NULL,
  `season_id` bigint(20) unsigned DEFAULT NULL,
  `region_scope` varchar(20) NOT NULL,
  `yield_min_kg_ha` decimal(12,3) DEFAULT NULL,
  `yield_avg_kg_ha` decimal(12,3) DEFAULT NULL,
  `yield_max_kg_ha` decimal(12,3) DEFAULT NULL,
  `benchmark_type` varchar(30) NOT NULL,
  `source_id` bigint(20) unsigned NOT NULL,
  `reference_year` smallint(5) unsigned DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `crop_yield_benchmarks_crop_variety_id_foreign` (`crop_variety_id`),
  KEY `crop_yield_benchmarks_season_id_foreign` (`season_id`),
  KEY `crop_yield_benchmarks_source_id_foreign` (`source_id`),
  KEY `idx_crop_yield_benchmarks_lookup` (`crop_id`,`crop_variety_id`,`season_id`,`is_active`),
  KEY `idx_crop_yield_benchmarks_evidence` (`benchmark_type`,`reference_year`,`is_active`),
  KEY `crop_yield_benchmarks_region_scope_index` (`region_scope`),
  CONSTRAINT `crop_yield_benchmarks_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`),
  CONSTRAINT `crop_yield_benchmarks_crop_variety_id_foreign` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`),
  CONSTRAINT `crop_yield_benchmarks_season_id_foreign` FOREIGN KEY (`season_id`) REFERENCES `seasons` (`id`),
  CONSTRAINT `crop_yield_benchmarks_source_id_foreign` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`),
  CONSTRAINT `chk_crop_yield_benchmarks_average` CHECK (`yield_avg_kg_ha` is null or `yield_avg_kg_ha` > 0),
  CONSTRAINT `chk_crop_yield_benchmarks_minimum` CHECK (`yield_min_kg_ha` is null or `yield_min_kg_ha` >= 0 and (`yield_avg_kg_ha` is null or `yield_min_kg_ha` <= `yield_avg_kg_ha`)),
  CONSTRAINT `chk_crop_yield_benchmarks_maximum` CHECK (`yield_max_kg_ha` is null or `yield_max_kg_ha` >= 0 and (`yield_avg_kg_ha` is null or `yield_max_kg_ha` >= `yield_avg_kg_ha`)),
  CONSTRAINT `chk_crop_yield_benchmarks_reference_year` CHECK (`reference_year` is null or `reference_year` between 1000 and 9999)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-crop-yield-benchmark-regions"></a>

## Table: `crop_yield_benchmark_regions`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `crop_yield_benchmark_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `region_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `crop_yield_benchmark_regions_region_id_foreign` | INDEX | `region_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `crop_yield_benchmark_id` ASC, `region_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `crop_yield_benchmark_regions_crop_yield_benchmark_id_foreign` | `crop_yield_benchmark_id` | [`crop_yield_benchmarks`](#table-crop-yield-benchmarks) (`id`) | `RESTRICT` | `CASCADE` |
| `crop_yield_benchmark_regions_region_id_foreign` | `region_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `crop_yield_benchmark_regions` (
  `crop_yield_benchmark_id` bigint(20) unsigned NOT NULL,
  `region_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`crop_yield_benchmark_id`,`region_id`),
  KEY `crop_yield_benchmark_regions_region_id_foreign` (`region_id`),
  CONSTRAINT `crop_yield_benchmark_regions_crop_yield_benchmark_id_foreign` FOREIGN KEY (`crop_yield_benchmark_id`) REFERENCES `crop_yield_benchmarks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crop_yield_benchmark_regions_region_id_foreign` FOREIGN KEY (`region_id`) REFERENCES `regions` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-failed-jobs"></a>

## Table: `failed_jobs`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `uuid` | `varchar(255)` | No | — | `UNI` | — |
| 3 | `connection` | `text` | No | — | — | — |
| 4 | `queue` | `text` | No | — | — | — |
| 5 | `payload` | `longtext` | No | — | — | — |
| 6 | `exception` | `longtext` | No | — | — | — |
| 7 | `failed_at` | `timestamp` | No | `current_timestamp()` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `failed_jobs_uuid_unique` | UNIQUE | `uuid` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `failed_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) NOT NULL,
  `connection` text NOT NULL,
  `queue` text NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farmer-profiles"></a>

## Table: `farmer_profiles`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 12.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `user_id` | `bigint(20) unsigned` | No | — | `UNI` | — |
| 3 | `profile_image` | `varchar(255)` | Yes | `NULL` | — | — |
| 4 | `state_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 5 | `district_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 6 | `village` | `varchar(150)` | Yes | `NULL` | — | — |
| 7 | `address` | `text` | Yes | `NULL` | — | — |
| 8 | `pincode` | `varchar(20)` | Yes | `NULL` | — | — |
| 9 | `preferred_language` | `varchar(12)` | No | `'hi'` | — | — |
| 10 | `preferred_units` | `varchar(20)` | No | `'hectare'` | — | — |
| 11 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 12 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farmer_profiles_district_id_foreign` | INDEX | `district_id` ASC | `BTREE` | — |
| `farmer_profiles_state_id_foreign` | INDEX | `state_id` ASC | `BTREE` | — |
| `farmer_profiles_user_id_unique` | UNIQUE | `user_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farmer_profiles_district_id_foreign` | `district_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `RESTRICT` |
| `farmer_profiles_state_id_foreign` | `state_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `RESTRICT` |
| `farmer_profiles_user_id_foreign` | `user_id` | [`users`](#table-users) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `farmer_profiles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `profile_image` varchar(255) DEFAULT NULL,
  `state_id` bigint(20) unsigned DEFAULT NULL,
  `district_id` bigint(20) unsigned DEFAULT NULL,
  `village` varchar(150) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `pincode` varchar(20) DEFAULT NULL,
  `preferred_language` varchar(12) NOT NULL DEFAULT 'hi',
  `preferred_units` varchar(20) NOT NULL DEFAULT 'hectare',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `farmer_profiles_user_id_unique` (`user_id`),
  KEY `farmer_profiles_state_id_foreign` (`state_id`),
  KEY `farmer_profiles_district_id_foreign` (`district_id`),
  CONSTRAINT `farmer_profiles_district_id_foreign` FOREIGN KEY (`district_id`) REFERENCES `regions` (`id`),
  CONSTRAINT `farmer_profiles_state_id_foreign` FOREIGN KEY (`state_id`) REFERENCES `regions` (`id`),
  CONSTRAINT `farmer_profiles_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farmer-soil-assessments"></a>

## Table: `farmer_soil_assessments`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 15.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `user_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `farm_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 4 | `crop_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 5 | `farm_crop_cycle_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 6 | `area_scope` | `varchar(30)` | No | — | — | — |
| 7 | `area_snapshot` | `longtext` | Yes | `NULL` | — | — |
| 8 | `notes` | `text` | Yes | `NULL` | — | — |
| 9 | `photos` | `longtext` | Yes | `NULL` | — | — |
| 10 | `source` | `varchar(30)` | No | `'farmer'` | — | — |
| 11 | `setup_status` | `varchar(20)` | No | `'draft'` | — | — |
| 12 | `completed_step` | `tinyint(3) unsigned` | No | `0` | — | — |
| 13 | `assessed_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 14 | `created_at` | `datetime(6)` | No | — | — | — |
| 15 | `updated_at` | `datetime(6)` | No | — | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `area_snapshot` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `photos` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farmer_soil_assessments_crop_id_foreign` | INDEX | `crop_id` ASC | `BTREE` | — |
| `farmer_soil_assessments_farm_id_foreign` | INDEX | `farm_id` ASC | `BTREE` | — |
| `idx_farmer_soil_assessments_cycle` | INDEX | `farm_crop_cycle_id` ASC, `setup_status` ASC, `assessed_at` ASC | `BTREE` | — |
| `idx_farmer_soil_assessments_farm` | INDEX | `user_id` ASC, `farm_id` ASC, `setup_status` ASC, `assessed_at` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farmer_soil_assessments_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `SET NULL` |
| `farmer_soil_assessments_farm_crop_cycle_id_foreign` | `farm_crop_cycle_id` | [`farm_crop_cycles`](#table-farm-crop-cycles) (`id`) | `RESTRICT` | `SET NULL` |
| `farmer_soil_assessments_farm_id_foreign` | `farm_id` | [`farms`](#table-farms) (`id`) | `RESTRICT` | `RESTRICT` |
| `farmer_soil_assessments_user_id_foreign` | `user_id` | [`users`](#table-users) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `area_snapshot` | ``json_valid(`area_snapshot`)`` |
| `chk_farmer_soil_assessment_state` | `` `setup_status` in ('draft','completed') and `completed_step` between 0 and 6 and (`setup_status` = 'draft' and `assessed_at` is null or `setup_status` = 'completed' and `assessed_at` is not null and `completed_step` = 6) `` |
| `photos` | ``json_valid(`photos`)`` |

### Exact SQL definition

```sql
CREATE TABLE `farmer_soil_assessments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `farm_id` bigint(20) unsigned NOT NULL,
  `crop_id` bigint(20) unsigned DEFAULT NULL,
  `farm_crop_cycle_id` bigint(20) unsigned DEFAULT NULL,
  `area_scope` varchar(30) NOT NULL,
  `area_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`area_snapshot`)),
  `notes` text DEFAULT NULL,
  `photos` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`photos`)),
  `source` varchar(30) NOT NULL DEFAULT 'farmer',
  `setup_status` varchar(20) NOT NULL DEFAULT 'draft',
  `completed_step` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `assessed_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `farmer_soil_assessments_farm_id_foreign` (`farm_id`),
  KEY `farmer_soil_assessments_crop_id_foreign` (`crop_id`),
  KEY `idx_farmer_soil_assessments_farm` (`user_id`,`farm_id`,`setup_status`,`assessed_at`),
  KEY `idx_farmer_soil_assessments_cycle` (`farm_crop_cycle_id`,`setup_status`,`assessed_at`),
  CONSTRAINT `farmer_soil_assessments_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`) ON DELETE SET NULL,
  CONSTRAINT `farmer_soil_assessments_farm_crop_cycle_id_foreign` FOREIGN KEY (`farm_crop_cycle_id`) REFERENCES `farm_crop_cycles` (`id`) ON DELETE SET NULL,
  CONSTRAINT `farmer_soil_assessments_farm_id_foreign` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`),
  CONSTRAINT `farmer_soil_assessments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_farmer_soil_assessment_state` CHECK (`setup_status` in ('draft','completed') and `completed_step` between 0 and 6 and (`setup_status` = 'draft' and `assessed_at` is null or `setup_status` = 'completed' and `assessed_at` is not null and `completed_step` = 6))
) ENGINE=InnoDB AUTO_INCREMENT=47 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farmer-soil-assessment-results"></a>

## Table: `farmer_soil_assessment_results`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farmer_soil_assessment_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `assessment_type` | `varchar(40)` | No | — | — | — |
| 4 | `soil_assessment_type_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 5 | `other_type` | `varchar(20)` | Yes | `NULL` | — | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fk_farmer_soil_result_option` | INDEX | `soil_assessment_type_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_farmer_soil_result_option` | UNIQUE | `farmer_soil_assessment_id` ASC, `assessment_type` ASC, `soil_assessment_type_id` ASC | `BTREE` | — |
| `uq_farmer_soil_result_special` | UNIQUE | `farmer_soil_assessment_id` ASC, `assessment_type` ASC, `other_type` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_farmer_soil_result_assessment` | `farmer_soil_assessment_id` | [`farmer_soil_assessments`](#table-farmer-soil-assessments) (`id`) | `RESTRICT` | `CASCADE` |
| `fk_farmer_soil_result_option` | `soil_assessment_type_id` | [`soil_assessment_types`](#table-soil-assessment-types) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_farmer_soil_result_category` | `` `assessment_type` in ('soil_texture','soil_color','water_behavior','crop_performance','soil_moisture','soil_problems') `` |
| `chk_farmer_soil_result_value` | `` `soil_assessment_type_id` is not null and `other_type` is null or `soil_assessment_type_id` is null and `other_type` is not null and `other_type` in ('other','unknown') `` |

### Exact SQL definition

```sql
CREATE TABLE `farmer_soil_assessment_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farmer_soil_assessment_id` bigint(20) unsigned NOT NULL,
  `assessment_type` varchar(40) NOT NULL,
  `soil_assessment_type_id` bigint(20) unsigned DEFAULT NULL,
  `other_type` varchar(20) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_farmer_soil_result_option` (`farmer_soil_assessment_id`,`assessment_type`,`soil_assessment_type_id`),
  UNIQUE KEY `uq_farmer_soil_result_special` (`farmer_soil_assessment_id`,`assessment_type`,`other_type`),
  KEY `fk_farmer_soil_result_option` (`soil_assessment_type_id`),
  CONSTRAINT `fk_farmer_soil_result_assessment` FOREIGN KEY (`farmer_soil_assessment_id`) REFERENCES `farmer_soil_assessments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_farmer_soil_result_option` FOREIGN KEY (`soil_assessment_type_id`) REFERENCES `soil_assessment_types` (`id`),
  CONSTRAINT `chk_farmer_soil_result_category` CHECK (`assessment_type` in ('soil_texture','soil_color','water_behavior','crop_performance','soil_moisture','soil_problems')),
  CONSTRAINT `chk_farmer_soil_result_value` CHECK (`soil_assessment_type_id` is not null and `other_type` is null or `soil_assessment_type_id` is null and `other_type` is not null and `other_type` in ('other','unknown'))
) ENGINE=InnoDB AUTO_INCREMENT=31 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farms"></a>

## Table: `farms`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 36.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `user_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `name` | `varchar(150)` | No | — | — | — |
| 4 | `description` | `text` | Yes | `NULL` | — | — |
| 5 | `ownership_type` | `varchar(30)` | Yes | `NULL` | — | — |
| 6 | `area` | `decimal(12,3)` | No | — | — | — |
| 7 | `area_unit` | `varchar(20)` | No | — | — | — |
| 8 | `area_source` | `varchar(30)` | No | `'government_record'` | — | — |
| 9 | `actual_area` | `decimal(18,8)` | Yes | `NULL` | — | — |
| 10 | `actual_area_unit` | `varchar(20)` | Yes | `NULL` | — | — |
| 11 | `region_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 12 | `state_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 13 | `district_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 14 | `tehsil_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 15 | `village` | `varchar(150)` | Yes | `NULL` | — | — |
| 16 | `address` | `varchar(500)` | Yes | `NULL` | — | — |
| 17 | `latitude` | `decimal(10,7)` | Yes | `NULL` | — | — |
| 18 | `longitude` | `decimal(10,7)` | Yes | `NULL` | — | — |
| 19 | `boundary` | `multipolygon` | Yes | `NULL` | — | — |
| 20 | `boundary_source` | `varchar(20)` | Yes | `NULL` | — | — |
| 21 | `gps_accuracy_m` | `decimal(8,2)` | Yes | `NULL` | — | — |
| 22 | `khasra_number` | `varchar(100)` | Yes | `NULL` | — | — |
| 23 | `khata_number` | `varchar(100)` | Yes | `NULL` | — | — |
| 24 | `patwari_halka_number` | `varchar(100)` | Yes | `NULL` | — | — |
| 25 | `soil_type` | `varchar(30)` | Yes | `NULL` | — | — |
| 26 | `land_type` | `varchar(30)` | Yes | `NULL` | — | — |
| 27 | `farmland_type` | `varchar(30)` | Yes | `NULL` | — | — |
| 28 | `irrigation_source` | `varchar(30)` | Yes | `NULL` | — | — |
| 29 | `water_availability` | `varchar(20)` | Yes | `NULL` | — | — |
| 30 | `notes` | `text` | Yes | `NULL` | — | — |
| 31 | `is_active` | `tinyint(1)` | No | `1` | — | — |
| 32 | `creation_key` | `varchar(64)` | Yes | `NULL` | — | — |
| 33 | `creation_payload_hash` | `varchar(64)` | Yes | `NULL` | — | — |
| 34 | `creation_expires_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 35 | `created_at` | `datetime(6)` | No | — | — | — |
| 36 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farms_district_id_foreign` | INDEX | `district_id` ASC | `BTREE` | — |
| `farms_region_id_foreign` | INDEX | `region_id` ASC | `BTREE` | — |
| `farms_state_id_foreign` | INDEX | `state_id` ASC | `BTREE` | — |
| `farms_tehsil_id_foreign` | INDEX | `tehsil_id` ASC | `BTREE` | — |
| `farms_user_id_creation_key_unique` | UNIQUE | `user_id` ASC, `creation_key` ASC | `BTREE` | — |
| `farms_user_id_is_active_index` | INDEX | `user_id` ASC, `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farms_district_id_foreign` | `district_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `SET NULL` |
| `farms_region_id_foreign` | `region_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `SET NULL` |
| `farms_state_id_foreign` | `state_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `SET NULL` |
| `farms_tehsil_id_foreign` | `tehsil_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `SET NULL` |
| `farms_user_id_foreign` | `user_id` | [`users`](#table-users) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_farms_actual_area` | `` `actual_area` is null or `actual_area` > 0 `` |
| `chk_farms_area` | `` `area` > 0 `` |
| `chk_farms_area_source` | `` `area_source` = 'government_record' `` |
| `chk_farms_boundary` | `` `boundary` is null and `boundary_source` is null and `actual_area` is null and `actual_area_unit` is null and `gps_accuracy_m` is null or `boundary` is not null and `boundary_source` is not null and `boundary_source` in ('manual','gps') and `actual_area` is not null and `actual_area_unit` is not null `` |
| `chk_farms_coordinates` | `` `latitude` is null and `longitude` is null or `latitude` is not null and `longitude` is not null `` |
| `chk_farms_gps_accuracy` | `` `gps_accuracy_m` is null or `boundary_source` = 'gps' and `gps_accuracy_m` >= 0 `` |
| `chk_farms_latitude` | `` `latitude` is null or `latitude` between -90 and 90 `` |
| `chk_farms_longitude` | `` `longitude` is null or `longitude` between -180 and 180 `` |
| `chk_farms_srid` | `` `boundary` is null or srid(`boundary`) = 4326 `` |

### Exact SQL definition

```sql
CREATE TABLE `farms` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `ownership_type` varchar(30) DEFAULT NULL,
  `area` decimal(12,3) NOT NULL,
  `area_unit` varchar(20) NOT NULL,
  `area_source` varchar(30) NOT NULL DEFAULT 'government_record',
  `actual_area` decimal(18,8) DEFAULT NULL,
  `actual_area_unit` varchar(20) DEFAULT NULL,
  `region_id` bigint(20) unsigned DEFAULT NULL,
  `state_id` bigint(20) unsigned DEFAULT NULL,
  `district_id` bigint(20) unsigned DEFAULT NULL,
  `tehsil_id` bigint(20) unsigned DEFAULT NULL,
  `village` varchar(150) DEFAULT NULL,
  `address` varchar(500) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `boundary` multipolygon DEFAULT NULL,
  `boundary_source` varchar(20) DEFAULT NULL,
  `gps_accuracy_m` decimal(8,2) DEFAULT NULL,
  `khasra_number` varchar(100) DEFAULT NULL,
  `khata_number` varchar(100) DEFAULT NULL,
  `patwari_halka_number` varchar(100) DEFAULT NULL,
  `soil_type` varchar(30) DEFAULT NULL,
  `land_type` varchar(30) DEFAULT NULL,
  `farmland_type` varchar(30) DEFAULT NULL,
  `irrigation_source` varchar(30) DEFAULT NULL,
  `water_availability` varchar(20) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `creation_key` varchar(64) DEFAULT NULL,
  `creation_payload_hash` varchar(64) DEFAULT NULL,
  `creation_expires_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `farms_user_id_creation_key_unique` (`user_id`,`creation_key`),
  KEY `farms_region_id_foreign` (`region_id`),
  KEY `farms_state_id_foreign` (`state_id`),
  KEY `farms_district_id_foreign` (`district_id`),
  KEY `farms_tehsil_id_foreign` (`tehsil_id`),
  KEY `farms_user_id_is_active_index` (`user_id`,`is_active`),
  CONSTRAINT `farms_district_id_foreign` FOREIGN KEY (`district_id`) REFERENCES `regions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `farms_region_id_foreign` FOREIGN KEY (`region_id`) REFERENCES `regions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `farms_state_id_foreign` FOREIGN KEY (`state_id`) REFERENCES `regions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `farms_tehsil_id_foreign` FOREIGN KEY (`tehsil_id`) REFERENCES `regions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `farms_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_farms_area` CHECK (`area` > 0),
  CONSTRAINT `chk_farms_area_source` CHECK (`area_source` = 'government_record'),
  CONSTRAINT `chk_farms_actual_area` CHECK (`actual_area` is null or `actual_area` > 0),
  CONSTRAINT `chk_farms_latitude` CHECK (`latitude` is null or `latitude` between -90 and 90),
  CONSTRAINT `chk_farms_longitude` CHECK (`longitude` is null or `longitude` between -180 and 180),
  CONSTRAINT `chk_farms_coordinates` CHECK (`latitude` is null and `longitude` is null or `latitude` is not null and `longitude` is not null),
  CONSTRAINT `chk_farms_gps_accuracy` CHECK (`gps_accuracy_m` is null or `boundary_source` = 'gps' and `gps_accuracy_m` >= 0),
  CONSTRAINT `chk_farms_srid` CHECK (`boundary` is null or srid(`boundary`) = 4326),
  CONSTRAINT `chk_farms_boundary` CHECK (`boundary` is null and `boundary_source` is null and `actual_area` is null and `actual_area_unit` is null and `gps_accuracy_m` is null or `boundary` is not null and `boundary_source` is not null and `boundary_source` in ('manual','gps') and `actual_area` is not null and `actual_area_unit` is not null)
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farm-crop-activities"></a>

## Table: `farm_crop_activities`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 12.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_crop_cycle_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `crop_activity_template_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 4 | `planned_start_date` | `date` | No | — | — | — |
| 5 | `planned_end_date` | `date` | No | — | — | — |
| 6 | `start_date` | `date` | No | — | — | — |
| 7 | `end_date` | `date` | No | — | — | — |
| 8 | `status` | `varchar(20)` | No | `'pending'` | — | — |
| 9 | `started_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 10 | `completed_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 11 | `created_at` | `datetime(6)` | No | — | — | — |
| 12 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farm_crop_activities_crop_activity_template_id_foreign` | INDEX | `crop_activity_template_id` ASC | `BTREE` | — |
| `idx_farm_crop_activities_cycle_start` | INDEX | `farm_crop_cycle_id` ASC, `start_date` ASC | `BTREE` | — |
| `idx_farm_crop_activities_cycle_status` | INDEX | `farm_crop_cycle_id` ASC, `status` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_farm_crop_activities_cycle_template` | UNIQUE | `farm_crop_cycle_id` ASC, `crop_activity_template_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farm_crop_activities_crop_activity_template_id_foreign` | `crop_activity_template_id` | [`crop_activity_templates`](#table-crop-activity-templates) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_activities_farm_crop_cycle_id_foreign` | `farm_crop_cycle_id` | [`farm_crop_cycles`](#table-farm-crop-cycles) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `farm_crop_activities` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_crop_cycle_id` bigint(20) unsigned NOT NULL,
  `crop_activity_template_id` bigint(20) unsigned NOT NULL,
  `planned_start_date` date NOT NULL,
  `planned_end_date` date NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `started_at` datetime(6) DEFAULT NULL,
  `completed_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_farm_crop_activities_cycle_template` (`farm_crop_cycle_id`,`crop_activity_template_id`),
  KEY `farm_crop_activities_crop_activity_template_id_foreign` (`crop_activity_template_id`),
  KEY `idx_farm_crop_activities_cycle_start` (`farm_crop_cycle_id`,`start_date`),
  KEY `idx_farm_crop_activities_cycle_status` (`farm_crop_cycle_id`,`status`),
  CONSTRAINT `farm_crop_activities_crop_activity_template_id_foreign` FOREIGN KEY (`crop_activity_template_id`) REFERENCES `crop_activity_templates` (`id`),
  CONSTRAINT `farm_crop_activities_farm_crop_cycle_id_foreign` FOREIGN KEY (`farm_crop_cycle_id`) REFERENCES `farm_crop_cycles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=211 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farm-crop-activity-notes"></a>

## Table: `farm_crop_activity_notes`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_crop_activity_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `user_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 4 | `note` | `text` | No | — | — | — |
| 5 | `note_date` | `date` | No | — | — | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farm_crop_activity_notes_user_id_foreign` | INDEX | `user_id` ASC | `BTREE` | — |
| `idx_farm_crop_activity_notes_activity_date` | INDEX | `farm_crop_activity_id` ASC, `note_date` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farm_crop_activity_notes_farm_crop_activity_id_foreign` | `farm_crop_activity_id` | [`farm_crop_activities`](#table-farm-crop-activities) (`id`) | `RESTRICT` | `CASCADE` |
| `farm_crop_activity_notes_user_id_foreign` | `user_id` | [`users`](#table-users) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `farm_crop_activity_notes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_crop_activity_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `note` text NOT NULL,
  `note_date` date NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `farm_crop_activity_notes_user_id_foreign` (`user_id`),
  KEY `idx_farm_crop_activity_notes_activity_date` (`farm_crop_activity_id`,`note_date`),
  CONSTRAINT `farm_crop_activity_notes_farm_crop_activity_id_foreign` FOREIGN KEY (`farm_crop_activity_id`) REFERENCES `farm_crop_activities` (`id`) ON DELETE CASCADE,
  CONSTRAINT `farm_crop_activity_notes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farm-crop-activity-smart-actions"></a>

## Table: `farm_crop_activity_smart_actions`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 6.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_crop_activity_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `action` | `varchar(50)` | No | — | — | — |
| 4 | `used_at` | `datetime(6)` | No | — | — | — |
| 5 | `created_at` | `datetime(6)` | No | — | — | — |
| 6 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_farm_crop_activity_smart_actions_action` | UNIQUE | `farm_crop_activity_id` ASC, `action` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farm_crop_activity_smart_actions_farm_crop_activity_id_foreign` | `farm_crop_activity_id` | [`farm_crop_activities`](#table-farm-crop-activities) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `farm_crop_activity_smart_actions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_crop_activity_id` bigint(20) unsigned NOT NULL,
  `action` varchar(50) NOT NULL,
  `used_at` datetime(6) NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_farm_crop_activity_smart_actions_action` (`farm_crop_activity_id`,`action`),
  CONSTRAINT `farm_crop_activity_smart_actions_farm_crop_activity_id_foreign` FOREIGN KEY (`farm_crop_activity_id`) REFERENCES `farm_crop_activities` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farm-crop-cycles"></a>

## Table: `farm_crop_cycles`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 41.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `crop_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 4 | `crop_variety_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 5 | `season_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 6 | `seed_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 7 | `seed_source` | `varchar(30)` | Yes | `NULL` | — | — |
| 8 | `seed_quantity` | `decimal(14,4)` | Yes | `NULL` | — | — |
| 9 | `seed_quantity_unit` | `varchar(20)` | Yes | `NULL` | — | — |
| 10 | `seed_notes` | `text` | Yes | `NULL` | — | — |
| 11 | `sowing_date` | `date` | Yes | `NULL` | — | — |
| 12 | `sowing_method` | `varchar(40)` | Yes | `NULL` | — | — |
| 13 | `cultivated_area` | `decimal(18,8)` | Yes | `NULL` | — | — |
| 14 | `area_unit` | `varchar(20)` | Yes | `NULL` | — | — |
| 15 | `boundary` | `multipolygon` | Yes | `NULL` | — | — |
| 16 | `boundary_source` | `varchar(20)` | Yes | `NULL` | — | — |
| 17 | `latitude` | `decimal(10,7)` | Yes | `NULL` | — | — |
| 18 | `longitude` | `decimal(10,7)` | Yes | `NULL` | — | — |
| 19 | `gps_accuracy_m` | `decimal(8,2)` | Yes | `NULL` | — | — |
| 20 | `expected_harvest_date` | `date` | Yes | `NULL` | — | — |
| 21 | `expected_harvest_date_min` | `date` | Yes | `NULL` | — | — |
| 22 | `expected_harvest_date_max` | `date` | Yes | `NULL` | — | — |
| 23 | `actual_harvest_date` | `date` | Yes | `NULL` | — | — |
| 24 | `actual_yield` | `decimal(14,4)` | Yes | `NULL` | — | — |
| 25 | `yield_unit` | `varchar(20)` | Yes | `NULL` | — | — |
| 26 | `status` | `varchar(20)` | No | `'draft'` | — | — |
| 27 | `completion_reason` | `varchar(50)` | Yes | `NULL` | — | — |
| 28 | `completed_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 29 | `completion_notes` | `text` | Yes | `NULL` | — | — |
| 30 | `completed_step` | `tinyint(3) unsigned` | No | `1` | — | — |
| 31 | `wizard_progress` | `longtext` | No | — | — | — |
| 32 | `revision` | `int(10) unsigned` | No | `1` | — | — |
| 33 | `finalized_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 34 | `timeline_generated_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 35 | `timeline_alert_seen_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 36 | `planning_snapshot` | `longtext` | Yes | `NULL` | — | — |
| 37 | `created_by` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 38 | `creation_key` | `varchar(64)` | No | — | — | — |
| 39 | `creation_payload_hash` | `varchar(64)` | No | — | — | — |
| 40 | `created_at` | `datetime(6)` | No | — | — | — |
| 41 | `updated_at` | `datetime(6)` | No | — | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `wizard_progress` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `planning_snapshot` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farm_crop_cycles_created_by_creation_key_unique` | UNIQUE | `created_by` ASC, `creation_key` ASC | `BTREE` | — |
| `farm_crop_cycles_crop_id_foreign` | INDEX | `crop_id` ASC | `BTREE` | — |
| `farm_crop_cycles_crop_variety_id_foreign` | INDEX | `crop_variety_id` ASC | `BTREE` | — |
| `farm_crop_cycles_farm_id_status_index` | INDEX | `farm_id` ASC, `status` ASC | `BTREE` | — |
| `farm_crop_cycles_season_id_foreign` | INDEX | `season_id` ASC | `BTREE` | — |
| `farm_crop_cycles_seed_id_foreign` | INDEX | `seed_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farm_crop_cycles_created_by_foreign` | `created_by` | [`users`](#table-users) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_cycles_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_cycles_crop_variety_id_foreign` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_cycles_farm_id_foreign` | `farm_id` | [`farms`](#table-farms) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_cycles_season_id_foreign` | `season_id` | [`seasons`](#table-seasons) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_cycles_seed_id_foreign` | `seed_id` | [`seeds`](#table-seeds) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_crop_cycle_area` | `` `cultivated_area` is null or `cultivated_area` > 0 `` |
| `chk_crop_cycle_srid` | `` `boundary` is null or srid(`boundary`) = 4326 `` |
| `chk_crop_cycle_status` | `` `status` in ('draft','active','completed','cancelled') `` |
| `planning_snapshot` | ``json_valid(`planning_snapshot`)`` |
| `wizard_progress` | ``json_valid(`wizard_progress`)`` |

### Exact SQL definition

```sql
CREATE TABLE `farm_crop_cycles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_id` bigint(20) unsigned NOT NULL,
  `crop_id` bigint(20) unsigned NOT NULL,
  `crop_variety_id` bigint(20) unsigned DEFAULT NULL,
  `season_id` bigint(20) unsigned NOT NULL,
  `seed_id` bigint(20) unsigned DEFAULT NULL,
  `seed_source` varchar(30) DEFAULT NULL,
  `seed_quantity` decimal(14,4) DEFAULT NULL,
  `seed_quantity_unit` varchar(20) DEFAULT NULL,
  `seed_notes` text DEFAULT NULL,
  `sowing_date` date DEFAULT NULL,
  `sowing_method` varchar(40) DEFAULT NULL,
  `cultivated_area` decimal(18,8) DEFAULT NULL,
  `area_unit` varchar(20) DEFAULT NULL,
  `boundary` multipolygon DEFAULT NULL,
  `boundary_source` varchar(20) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `gps_accuracy_m` decimal(8,2) DEFAULT NULL,
  `expected_harvest_date` date DEFAULT NULL,
  `expected_harvest_date_min` date DEFAULT NULL,
  `expected_harvest_date_max` date DEFAULT NULL,
  `actual_harvest_date` date DEFAULT NULL,
  `actual_yield` decimal(14,4) DEFAULT NULL,
  `yield_unit` varchar(20) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `completion_reason` varchar(50) DEFAULT NULL,
  `completed_at` datetime(6) DEFAULT NULL,
  `completion_notes` text DEFAULT NULL,
  `completed_step` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `wizard_progress` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`wizard_progress`)),
  `revision` int(10) unsigned NOT NULL DEFAULT 1,
  `finalized_at` datetime(6) DEFAULT NULL,
  `timeline_generated_at` datetime(6) DEFAULT NULL,
  `timeline_alert_seen_at` datetime(6) DEFAULT NULL,
  `planning_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`planning_snapshot`)),
  `created_by` bigint(20) unsigned NOT NULL,
  `creation_key` varchar(64) NOT NULL,
  `creation_payload_hash` varchar(64) NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `farm_crop_cycles_created_by_creation_key_unique` (`created_by`,`creation_key`),
  KEY `farm_crop_cycles_crop_id_foreign` (`crop_id`),
  KEY `farm_crop_cycles_crop_variety_id_foreign` (`crop_variety_id`),
  KEY `farm_crop_cycles_season_id_foreign` (`season_id`),
  KEY `farm_crop_cycles_seed_id_foreign` (`seed_id`),
  KEY `farm_crop_cycles_farm_id_status_index` (`farm_id`,`status`),
  CONSTRAINT `farm_crop_cycles_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `farm_crop_cycles_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`),
  CONSTRAINT `farm_crop_cycles_crop_variety_id_foreign` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`),
  CONSTRAINT `farm_crop_cycles_farm_id_foreign` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`),
  CONSTRAINT `farm_crop_cycles_season_id_foreign` FOREIGN KEY (`season_id`) REFERENCES `seasons` (`id`),
  CONSTRAINT `farm_crop_cycles_seed_id_foreign` FOREIGN KEY (`seed_id`) REFERENCES `seeds` (`id`),
  CONSTRAINT `chk_crop_cycle_status` CHECK (`status` in ('draft','active','completed','cancelled')),
  CONSTRAINT `chk_crop_cycle_area` CHECK (`cultivated_area` is null or `cultivated_area` > 0),
  CONSTRAINT `chk_crop_cycle_srid` CHECK (`boundary` is null or srid(`boundary`) = 4326)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farm-crop-edit-drafts"></a>

## Table: `farm_crop_edit_drafts`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_crop_cycle_id` | `bigint(20) unsigned` | No | — | `UNI` | — |
| 3 | `draft_data` | `longtext` | No | — | — | — |
| 4 | `wizard_progress` | `longtext` | No | — | — | — |
| 5 | `base_revision` | `int(10) unsigned` | No | — | — | — |
| 6 | `revision` | `int(10) unsigned` | No | — | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `draft_data` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `wizard_progress` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farm_crop_edit_drafts_farm_crop_cycle_id_unique` | UNIQUE | `farm_crop_cycle_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farm_crop_edit_drafts_farm_crop_cycle_id_foreign` | `farm_crop_cycle_id` | [`farm_crop_cycles`](#table-farm-crop-cycles) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `draft_data` | ``json_valid(`draft_data`)`` |
| `wizard_progress` | ``json_valid(`wizard_progress`)`` |

### Exact SQL definition

```sql
CREATE TABLE `farm_crop_edit_drafts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_crop_cycle_id` bigint(20) unsigned NOT NULL,
  `draft_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`draft_data`)),
  `wizard_progress` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`wizard_progress`)),
  `base_revision` int(10) unsigned NOT NULL,
  `revision` int(10) unsigned NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `farm_crop_edit_drafts_farm_crop_cycle_id_unique` (`farm_crop_cycle_id`),
  CONSTRAINT `farm_crop_edit_drafts_farm_crop_cycle_id_foreign` FOREIGN KEY (`farm_crop_cycle_id`) REFERENCES `farm_crop_cycles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farm-crop-fertilizer-plans"></a>

## Table: `farm_crop_fertilizer_plans`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 20.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_crop_cycle_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `fertilizer_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 4 | `custom_name` | `varchar(200)` | Yes | `NULL` | — | — |
| 5 | `fertilizer_recommendation_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 6 | `quantity_mode` | `varchar(20)` | No | `'custom'` | — | — |
| 7 | `recommended_quantity` | `decimal(14,4)` | Yes | `NULL` | — | — |
| 8 | `planned_quantity` | `decimal(14,4)` | Yes | `NULL` | — | — |
| 9 | `quantity_unit_code` | `varchar(20)` | No | — | — | — |
| 10 | `fertilizer_price_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 11 | `package_quantity` | `decimal(14,4)` | Yes | `NULL` | — | — |
| 12 | `package_unit_code` | `varchar(20)` | Yes | `NULL` | — | — |
| 13 | `package_count` | `int(10) unsigned` | Yes | `NULL` | — | — |
| 14 | `package_price` | `decimal(16,4)` | Yes | `NULL` | — | — |
| 15 | `estimated_cost` | `decimal(16,4)` | Yes | `NULL` | — | — |
| 16 | `currency_code` | `char(3)` | No | `'INR'` | — | — |
| 17 | `calculation_snapshot` | `longtext` | Yes | `NULL` | — | — |
| 18 | `notes` | `text` | Yes | `NULL` | — | — |
| 19 | `created_at` | `datetime(6)` | No | — | — | — |
| 20 | `updated_at` | `datetime(6)` | No | — | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `calculation_snapshot` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farm_crop_fertilizer_plans_fertilizer_id_foreign` | INDEX | `fertilizer_id` ASC | `BTREE` | — |
| `farm_crop_fertilizer_plans_fertilizer_price_id_foreign` | INDEX | `fertilizer_price_id` ASC | `BTREE` | — |
| `farm_crop_fertilizer_plans_fertilizer_recommendation_id_foreign` | INDEX | `fertilizer_recommendation_id` ASC | `BTREE` | — |
| `farm_crop_fertilizer_product_unique` | UNIQUE | `farm_crop_cycle_id` ASC, `fertilizer_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farm_crop_fertilizer_plans_farm_crop_cycle_id_foreign` | `farm_crop_cycle_id` | [`farm_crop_cycles`](#table-farm-crop-cycles) (`id`) | `RESTRICT` | `CASCADE` |
| `farm_crop_fertilizer_plans_fertilizer_id_foreign` | `fertilizer_id` | [`fertilizers`](#table-fertilizers) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_fertilizer_plans_fertilizer_price_id_foreign` | `fertilizer_price_id` | [`fertilizer_prices`](#table-fertilizer-prices) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_fertilizer_plans_fertilizer_recommendation_id_foreign` | `fertilizer_recommendation_id` | [`fertilizer_recommendations`](#table-fertilizer-recommendations) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `calculation_snapshot` | ``json_valid(`calculation_snapshot`)`` |

### Exact SQL definition

```sql
CREATE TABLE `farm_crop_fertilizer_plans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_crop_cycle_id` bigint(20) unsigned NOT NULL,
  `fertilizer_id` bigint(20) unsigned DEFAULT NULL,
  `custom_name` varchar(200) DEFAULT NULL,
  `fertilizer_recommendation_id` bigint(20) unsigned DEFAULT NULL,
  `quantity_mode` varchar(20) NOT NULL DEFAULT 'custom',
  `recommended_quantity` decimal(14,4) DEFAULT NULL,
  `planned_quantity` decimal(14,4) DEFAULT NULL,
  `quantity_unit_code` varchar(20) NOT NULL,
  `fertilizer_price_id` bigint(20) unsigned DEFAULT NULL,
  `package_quantity` decimal(14,4) DEFAULT NULL,
  `package_unit_code` varchar(20) DEFAULT NULL,
  `package_count` int(10) unsigned DEFAULT NULL,
  `package_price` decimal(16,4) DEFAULT NULL,
  `estimated_cost` decimal(16,4) DEFAULT NULL,
  `currency_code` char(3) NOT NULL DEFAULT 'INR',
  `calculation_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`calculation_snapshot`)),
  `notes` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `farm_crop_fertilizer_product_unique` (`farm_crop_cycle_id`,`fertilizer_id`),
  KEY `farm_crop_fertilizer_plans_fertilizer_id_foreign` (`fertilizer_id`),
  KEY `farm_crop_fertilizer_plans_fertilizer_recommendation_id_foreign` (`fertilizer_recommendation_id`),
  KEY `farm_crop_fertilizer_plans_fertilizer_price_id_foreign` (`fertilizer_price_id`),
  CONSTRAINT `farm_crop_fertilizer_plans_farm_crop_cycle_id_foreign` FOREIGN KEY (`farm_crop_cycle_id`) REFERENCES `farm_crop_cycles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `farm_crop_fertilizer_plans_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`),
  CONSTRAINT `farm_crop_fertilizer_plans_fertilizer_price_id_foreign` FOREIGN KEY (`fertilizer_price_id`) REFERENCES `fertilizer_prices` (`id`),
  CONSTRAINT `farm_crop_fertilizer_plans_fertilizer_recommendation_id_foreign` FOREIGN KEY (`fertilizer_recommendation_id`) REFERENCES `fertilizer_recommendations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farm-crop-layouts"></a>

## Table: `farm_crop_layouts`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 14.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_crop_cycle_id` | `bigint(20) unsigned` | No | — | `UNI` | — |
| 3 | `crop_field_layout_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 4 | `layout_type` | `varchar(50)` | No | — | — | — |
| 5 | `farming_type` | `varchar(40)` | Yes | `NULL` | — | — |
| 6 | `growing_system` | `varchar(40)` | Yes | `NULL` | — | — |
| 7 | `configuration_version` | `smallint(5) unsigned` | No | `1` | — | — |
| 8 | `configuration` | `longtext` | No | — | — | — |
| 9 | `calculation_result` | `longtext` | No | — | — | — |
| 10 | `context_snapshot` | `longtext` | No | — | — | — |
| 11 | `notes` | `text` | Yes | `NULL` | — | — |
| 12 | `revision` | `int(10) unsigned` | No | `1` | — | — |
| 13 | `created_at` | `datetime(6)` | No | — | — | — |
| 14 | `updated_at` | `datetime(6)` | No | — | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `configuration` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `calculation_result` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `context_snapshot` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farm_crop_layouts_crop_field_layout_id_index` | INDEX | `crop_field_layout_id` ASC | `BTREE` | — |
| `farm_crop_layouts_farm_crop_cycle_id_unique` | UNIQUE | `farm_crop_cycle_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farm_crop_layouts_crop_field_layout_id_foreign` | `crop_field_layout_id` | [`crop_field_layouts`](#table-crop-field-layouts) (`id`) | `RESTRICT` | `RESTRICT` |
| `farm_crop_layouts_farm_crop_cycle_id_foreign` | `farm_crop_cycle_id` | [`farm_crop_cycles`](#table-farm-crop-cycles) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `calculation_result` | ``json_valid(`calculation_result`)`` |
| `configuration` | ``json_valid(`configuration`)`` |
| `context_snapshot` | ``json_valid(`context_snapshot`)`` |

### Exact SQL definition

```sql
CREATE TABLE `farm_crop_layouts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_crop_cycle_id` bigint(20) unsigned NOT NULL,
  `crop_field_layout_id` bigint(20) unsigned DEFAULT NULL,
  `layout_type` varchar(50) NOT NULL,
  `farming_type` varchar(40) DEFAULT NULL,
  `growing_system` varchar(40) DEFAULT NULL,
  `configuration_version` smallint(5) unsigned NOT NULL DEFAULT 1,
  `configuration` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`configuration`)),
  `calculation_result` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`calculation_result`)),
  `context_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`context_snapshot`)),
  `notes` text DEFAULT NULL,
  `revision` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `farm_crop_layouts_farm_crop_cycle_id_unique` (`farm_crop_cycle_id`),
  KEY `farm_crop_layouts_crop_field_layout_id_index` (`crop_field_layout_id`),
  CONSTRAINT `farm_crop_layouts_crop_field_layout_id_foreign` FOREIGN KEY (`crop_field_layout_id`) REFERENCES `crop_field_layouts` (`id`),
  CONSTRAINT `farm_crop_layouts_farm_crop_cycle_id_foreign` FOREIGN KEY (`farm_crop_cycle_id`) REFERENCES `farm_crop_cycles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-farm-crop-yield-estimates"></a>

## Table: `farm_crop_yield_estimates`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 15.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_crop_cycle_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `yield_benchmark_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 4 | `estimate_type` | `varchar(30)` | No | `'benchmark'` | — | — |
| 5 | `estimated_min_yield` | `decimal(18,4)` | Yes | `NULL` | — | — |
| 6 | `estimated_avg_yield` | `decimal(18,4)` | Yes | `NULL` | — | — |
| 7 | `estimated_max_yield` | `decimal(18,4)` | Yes | `NULL` | — | — |
| 8 | `yield_unit` | `varchar(20)` | No | — | — | — |
| 9 | `cultivated_area` | `decimal(18,8)` | No | — | — | — |
| 10 | `area_unit` | `varchar(20)` | No | — | — | — |
| 11 | `estimated_at` | `datetime(6)` | No | — | — | — |
| 12 | `model_version` | `varchar(50)` | Yes | `NULL` | — | — |
| 13 | `input_snapshot` | `longtext` | No | — | — | — |
| 14 | `notes` | `text` | Yes | `NULL` | — | — |
| 15 | `created_at` | `datetime(6)` | No | — | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `input_snapshot` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `farm_crop_yield_estimates_farm_crop_cycle_id_foreign` | INDEX | `farm_crop_cycle_id` ASC | `BTREE` | — |
| `farm_crop_yield_estimates_yield_benchmark_id_foreign` | INDEX | `yield_benchmark_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `farm_crop_yield_estimates_farm_crop_cycle_id_foreign` | `farm_crop_cycle_id` | [`farm_crop_cycles`](#table-farm-crop-cycles) (`id`) | `RESTRICT` | `CASCADE` |
| `farm_crop_yield_estimates_yield_benchmark_id_foreign` | `yield_benchmark_id` | [`crop_yield_benchmarks`](#table-crop-yield-benchmarks) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `input_snapshot` | ``json_valid(`input_snapshot`)`` |

### Exact SQL definition

```sql
CREATE TABLE `farm_crop_yield_estimates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_crop_cycle_id` bigint(20) unsigned NOT NULL,
  `yield_benchmark_id` bigint(20) unsigned NOT NULL,
  `estimate_type` varchar(30) NOT NULL DEFAULT 'benchmark',
  `estimated_min_yield` decimal(18,4) DEFAULT NULL,
  `estimated_avg_yield` decimal(18,4) DEFAULT NULL,
  `estimated_max_yield` decimal(18,4) DEFAULT NULL,
  `yield_unit` varchar(20) NOT NULL,
  `cultivated_area` decimal(18,8) NOT NULL,
  `area_unit` varchar(20) NOT NULL,
  `estimated_at` datetime(6) NOT NULL,
  `model_version` varchar(50) DEFAULT NULL,
  `input_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`input_snapshot`)),
  `notes` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `farm_crop_yield_estimates_farm_crop_cycle_id_foreign` (`farm_crop_cycle_id`),
  KEY `farm_crop_yield_estimates_yield_benchmark_id_foreign` (`yield_benchmark_id`),
  CONSTRAINT `farm_crop_yield_estimates_farm_crop_cycle_id_foreign` FOREIGN KEY (`farm_crop_cycle_id`) REFERENCES `farm_crop_cycles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `farm_crop_yield_estimates_yield_benchmark_id_foreign` FOREIGN KEY (`yield_benchmark_id`) REFERENCES `crop_yield_benchmarks` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizers"></a>

## Table: `fertilizers`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 21.

**Translation table:** [`fertilizer_translations`](#table-fertilizer-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `slug` | `varchar(220)` | No | — | `UNI` | — |
| 3 | `fertilizer_code` | `varchar(100)` | Yes | `NULL` | `UNI` | — |
| 4 | `fertilizer_type` | `varchar(40)` | No | — | `MUL` | — |
| 5 | `form` | `varchar(30)` | No | — | — | — |
| 6 | `brand_name` | `varchar(150)` | Yes | `NULL` | — | — |
| 7 | `manufacturer_name` | `varchar(200)` | Yes | `NULL` | — | — |
| 8 | `grade` | `varchar(50)` | Yes | `NULL` | — | — |
| 9 | `default_unit_code` | `varchar(20)` | No | — | — | — |
| 10 | `reference_pack_quantity` | `decimal(14,4)` | Yes | `NULL` | — | — |
| 11 | `reference_pack_unit_code` | `varchar(20)` | Yes | `NULL` | — | — |
| 12 | `application_method` | `varchar(40)` | Yes | `NULL` | — | — |
| 13 | `composition_notes` | `text` | Yes | `NULL` | — | — |
| 14 | `source_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 15 | `verification_status` | `varchar(20)` | No | `'pending'` | `MUL` | — |
| 16 | `is_active` | `tinyint(1)` | No | `0` | — | — |
| 17 | `requested_is_active` | `tinyint(1)` | No | `0` | — | — |
| 18 | `setup_status` | `varchar(20)` | No | `'draft'` | `MUL` | — |
| 19 | `completed_step` | `tinyint(3) unsigned` | No | `1` | — | — |
| 20 | `created_at` | `datetime(6)` | No | — | — | — |
| 21 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fertilizers_fertilizer_code_unique` | UNIQUE | `fertilizer_code` ASC | `BTREE` | — |
| `fertilizers_fertilizer_type_form_index` | INDEX | `fertilizer_type` ASC, `form` ASC | `BTREE` | — |
| `fertilizers_setup_status_is_active_index` | INDEX | `setup_status` ASC, `is_active` ASC | `BTREE` | — |
| `fertilizers_slug_unique` | UNIQUE | `slug` ASC | `BTREE` | — |
| `fertilizers_source_id_foreign` | INDEX | `source_id` ASC | `BTREE` | — |
| `fertilizers_verification_status_index` | INDEX | `verification_status` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fertilizers_source_id_foreign` | `source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `SET NULL` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_fertilizer_pack` | `` `reference_pack_quantity` is null or `reference_pack_quantity` > 0 `` |

### Exact SQL definition

```sql
CREATE TABLE `fertilizers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(220) NOT NULL,
  `fertilizer_code` varchar(100) DEFAULT NULL,
  `fertilizer_type` varchar(40) NOT NULL,
  `form` varchar(30) NOT NULL,
  `brand_name` varchar(150) DEFAULT NULL,
  `manufacturer_name` varchar(200) DEFAULT NULL,
  `grade` varchar(50) DEFAULT NULL,
  `default_unit_code` varchar(20) NOT NULL,
  `reference_pack_quantity` decimal(14,4) DEFAULT NULL,
  `reference_pack_unit_code` varchar(20) DEFAULT NULL,
  `application_method` varchar(40) DEFAULT NULL,
  `composition_notes` text DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `verification_status` varchar(20) NOT NULL DEFAULT 'pending',
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `requested_is_active` tinyint(1) NOT NULL DEFAULT 0,
  `setup_status` varchar(20) NOT NULL DEFAULT 'draft',
  `completed_step` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `fertilizers_slug_unique` (`slug`),
  UNIQUE KEY `fertilizers_fertilizer_code_unique` (`fertilizer_code`),
  KEY `fertilizers_source_id_foreign` (`source_id`),
  KEY `fertilizers_setup_status_is_active_index` (`setup_status`,`is_active`),
  KEY `fertilizers_fertilizer_type_form_index` (`fertilizer_type`,`form`),
  KEY `fertilizers_verification_status_index` (`verification_status`),
  CONSTRAINT `fertilizers_source_id_foreign` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_fertilizer_pack` CHECK (`reference_pack_quantity` is null or `reference_pack_quantity` > 0)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizer-images"></a>

## Table: `fertilizer_images`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `fertilizer_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `image_path` | `varchar(500)` | No | — | — | — |
| 4 | `alt_text` | `varchar(255)` | Yes | `NULL` | — | — |
| 5 | `sort_order` | `int(10) unsigned` | No | — | — | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fertilizer_images_fertilizer_id_sort_order_index` | INDEX | `fertilizer_id` ASC, `sort_order` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fertilizer_images_fertilizer_id_foreign` | `fertilizer_id` | [`fertilizers`](#table-fertilizers) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `fertilizer_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fertilizer_id` bigint(20) unsigned NOT NULL,
  `image_path` varchar(500) NOT NULL,
  `alt_text` varchar(255) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `fertilizer_images_fertilizer_id_sort_order_index` (`fertilizer_id`,`sort_order`),
  CONSTRAINT `fertilizer_images_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizer-nutrients"></a>

## Table: `fertilizer_nutrients`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `fertilizer_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `nutrient_code` | `varchar(20)` | No | — | — | — |
| 4 | `content_value` | `decimal(12,4)` | No | — | — | — |
| 5 | `content_unit_code` | `varchar(20)` | No | — | — | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_fertilizer_nutrient_unit` | UNIQUE | `fertilizer_id` ASC, `nutrient_code` ASC, `content_unit_code` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fertilizer_nutrients_fertilizer_id_foreign` | `fertilizer_id` | [`fertilizers`](#table-fertilizers) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_fertilizer_nutrient_value` | `` `content_value` >= 0 and (`content_unit_code` not in ('percent_ww','percent_wv') or `content_value` <= 100) `` |

### Exact SQL definition

```sql
CREATE TABLE `fertilizer_nutrients` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fertilizer_id` bigint(20) unsigned NOT NULL,
  `nutrient_code` varchar(20) NOT NULL,
  `content_value` decimal(12,4) NOT NULL,
  `content_unit_code` varchar(20) NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fertilizer_nutrient_unit` (`fertilizer_id`,`nutrient_code`,`content_unit_code`),
  CONSTRAINT `fertilizer_nutrients_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_fertilizer_nutrient_value` CHECK (`content_value` >= 0 and (`content_unit_code` not in ('percent_ww','percent_wv') or `content_value` <= 100))
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizer-prices"></a>

## Table: `fertilizer_prices`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 16.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `fertilizer_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `seller_name` | `varchar(200)` | Yes | `NULL` | — | — |
| 4 | `price_type` | `varchar(30)` | No | — | — | — |
| 5 | `package_quantity` | `decimal(14,4)` | No | — | — | — |
| 6 | `package_unit_code` | `varchar(20)` | No | — | — | — |
| 7 | `currency_code` | `char(3)` | No | `'INR'` | — | — |
| 8 | `package_price` | `decimal(16,4)` | No | — | — | — |
| 9 | `region_scope` | `varchar(20)` | No | — | — | — |
| 10 | `effective_from` | `date` | No | — | — | — |
| 11 | `effective_to` | `date` | Yes | `NULL` | — | — |
| 12 | `source_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 13 | `last_verified_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 14 | `is_active` | `tinyint(1)` | No | `0` | — | — |
| 15 | `created_at` | `datetime(6)` | No | — | — | — |
| 16 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fertilizer_prices_fertilizer_id_is_active_effective_from_index` | INDEX | `fertilizer_id` ASC, `is_active` ASC, `effective_from` ASC | `BTREE` | — |
| `fertilizer_prices_source_id_foreign` | INDEX | `source_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fertilizer_prices_fertilizer_id_foreign` | `fertilizer_id` | [`fertilizers`](#table-fertilizers) (`id`) | `RESTRICT` | `RESTRICT` |
| `fertilizer_prices_source_id_foreign` | `source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_fertilizer_prices_values` | `` `package_quantity` > 0 and `package_price` >= 0 and (`effective_to` is null or `effective_to` >= `effective_from`) and `region_scope` in ('all','specific') `` |

### Exact SQL definition

```sql
CREATE TABLE `fertilizer_prices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fertilizer_id` bigint(20) unsigned NOT NULL,
  `seller_name` varchar(200) DEFAULT NULL,
  `price_type` varchar(30) NOT NULL,
  `package_quantity` decimal(14,4) NOT NULL,
  `package_unit_code` varchar(20) NOT NULL,
  `currency_code` char(3) NOT NULL DEFAULT 'INR',
  `package_price` decimal(16,4) NOT NULL,
  `region_scope` varchar(20) NOT NULL,
  `effective_from` date NOT NULL,
  `effective_to` date DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `last_verified_at` datetime(6) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `fertilizer_prices_source_id_foreign` (`source_id`),
  KEY `fertilizer_prices_fertilizer_id_is_active_effective_from_index` (`fertilizer_id`,`is_active`,`effective_from`),
  CONSTRAINT `fertilizer_prices_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`),
  CONSTRAINT `fertilizer_prices_source_id_foreign` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`),
  CONSTRAINT `chk_fertilizer_prices_values` CHECK (`package_quantity` > 0 and `package_price` >= 0 and (`effective_to` is null or `effective_to` >= `effective_from`) and `region_scope` in ('all','specific'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizer-price-regions"></a>

## Table: `fertilizer_price_regions`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `fertilizer_price_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `region_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fertilizer_price_regions_region_id_foreign` | INDEX | `region_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `fertilizer_price_id` ASC, `region_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fertilizer_price_regions_fertilizer_price_id_foreign` | `fertilizer_price_id` | [`fertilizer_prices`](#table-fertilizer-prices) (`id`) | `RESTRICT` | `CASCADE` |
| `fertilizer_price_regions_region_id_foreign` | `region_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `fertilizer_price_regions` (
  `fertilizer_price_id` bigint(20) unsigned NOT NULL,
  `region_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`fertilizer_price_id`,`region_id`),
  KEY `fertilizer_price_regions_region_id_foreign` (`region_id`),
  CONSTRAINT `fertilizer_price_regions_fertilizer_price_id_foreign` FOREIGN KEY (`fertilizer_price_id`) REFERENCES `fertilizer_prices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fertilizer_price_regions_region_id_foreign` FOREIGN KEY (`region_id`) REFERENCES `regions` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizer-recommendations"></a>

## Table: `fertilizer_recommendations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 19.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `crop_variety_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 4 | `season_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 5 | `recommendation_type` | `varchar(40)` | No | — | — | — |
| 6 | `irrigation_condition` | `varchar(30)` | Yes | `NULL` | — | — |
| 7 | `soil_condition` | `varchar(40)` | Yes | `NULL` | — | — |
| 8 | `application_method` | `varchar(40)` | Yes | `NULL` | — | — |
| 9 | `reference_code` | `varchar(100)` | Yes | `NULL` | `UNI` | — |
| 10 | `region_scope` | `varchar(20)` | No | — | `MUL` | — |
| 11 | `source_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 12 | `reference_year` | `smallint(5) unsigned` | Yes | `NULL` | — | — |
| 13 | `basal_dose_notes` | `text` | Yes | `NULL` | — | — |
| 14 | `top_dressing_notes` | `text` | Yes | `NULL` | — | — |
| 15 | `general_advisory` | `text` | Yes | `NULL` | — | — |
| 16 | `notes` | `text` | Yes | `NULL` | — | — |
| 17 | `is_active` | `tinyint(1)` | No | `1` | — | — |
| 18 | `created_at` | `datetime(6)` | No | — | — | — |
| 19 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fertilizer_recommendations_crop_variety_id_foreign` | INDEX | `crop_variety_id` ASC | `BTREE` | — |
| `fertilizer_recommendations_region_scope_index` | INDEX | `region_scope` ASC | `BTREE` | — |
| `fertilizer_recommendations_season_id_foreign` | INDEX | `season_id` ASC | `BTREE` | — |
| `fertilizer_recommendations_source_id_foreign` | INDEX | `source_id` ASC | `BTREE` | — |
| `idx_fert_recommendations_lookup` | INDEX | `crop_id` ASC, `crop_variety_id` ASC, `season_id` ASC, `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_fert_recommendations_reference` | UNIQUE | `reference_code` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fertilizer_recommendations_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |
| `fertilizer_recommendations_crop_variety_id_foreign` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `RESTRICT` |
| `fertilizer_recommendations_season_id_foreign` | `season_id` | [`seasons`](#table-seasons) (`id`) | `RESTRICT` | `RESTRICT` |
| `fertilizer_recommendations_source_id_foreign` | `source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_fert_rec_year` | `` `reference_year` is null or `reference_year` between 1000 and 9999 `` |

### Exact SQL definition

```sql
CREATE TABLE `fertilizer_recommendations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_id` bigint(20) unsigned NOT NULL,
  `crop_variety_id` bigint(20) unsigned DEFAULT NULL,
  `season_id` bigint(20) unsigned DEFAULT NULL,
  `recommendation_type` varchar(40) NOT NULL,
  `irrigation_condition` varchar(30) DEFAULT NULL,
  `soil_condition` varchar(40) DEFAULT NULL,
  `application_method` varchar(40) DEFAULT NULL,
  `reference_code` varchar(100) DEFAULT NULL,
  `region_scope` varchar(20) NOT NULL,
  `source_id` bigint(20) unsigned NOT NULL,
  `reference_year` smallint(5) unsigned DEFAULT NULL,
  `basal_dose_notes` text DEFAULT NULL,
  `top_dressing_notes` text DEFAULT NULL,
  `general_advisory` text DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fert_recommendations_reference` (`reference_code`),
  KEY `fertilizer_recommendations_crop_variety_id_foreign` (`crop_variety_id`),
  KEY `fertilizer_recommendations_season_id_foreign` (`season_id`),
  KEY `fertilizer_recommendations_source_id_foreign` (`source_id`),
  KEY `idx_fert_recommendations_lookup` (`crop_id`,`crop_variety_id`,`season_id`,`is_active`),
  KEY `fertilizer_recommendations_region_scope_index` (`region_scope`),
  CONSTRAINT `fertilizer_recommendations_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`),
  CONSTRAINT `fertilizer_recommendations_crop_variety_id_foreign` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`),
  CONSTRAINT `fertilizer_recommendations_season_id_foreign` FOREIGN KEY (`season_id`) REFERENCES `seasons` (`id`),
  CONSTRAINT `fertilizer_recommendations_source_id_foreign` FOREIGN KEY (`source_id`) REFERENCES `knowledge_sources` (`id`),
  CONSTRAINT `chk_fert_rec_year` CHECK (`reference_year` is null or `reference_year` between 1000 and 9999)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizer-recommendation-nutrients"></a>

## Table: `fertilizer_recommendation_nutrients`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `fertilizer_recommendation_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `nutrient_code` | `varchar(20)` | No | — | — | — |
| 4 | `recommended_quantity` | `decimal(14,4)` | No | — | — | — |
| 5 | `unit_code` | `varchar(20)` | No | — | — | — |
| 6 | `area_unit_code` | `varchar(20)` | No | — | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_fert_rec_nutrient` | UNIQUE | `fertilizer_recommendation_id` ASC, `nutrient_code` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_fert_rec_nutrients_parent` | `fertilizer_recommendation_id` | [`fertilizer_recommendations`](#table-fertilizer-recommendations) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_fert_rec_quantity` | `` `recommended_quantity` > 0 `` |

### Exact SQL definition

```sql
CREATE TABLE `fertilizer_recommendation_nutrients` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fertilizer_recommendation_id` bigint(20) unsigned NOT NULL,
  `nutrient_code` varchar(20) NOT NULL,
  `recommended_quantity` decimal(14,4) NOT NULL,
  `unit_code` varchar(20) NOT NULL,
  `area_unit_code` varchar(20) NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fert_rec_nutrient` (`fertilizer_recommendation_id`,`nutrient_code`),
  CONSTRAINT `fk_fert_rec_nutrients_parent` FOREIGN KEY (`fertilizer_recommendation_id`) REFERENCES `fertilizer_recommendations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_fert_rec_quantity` CHECK (`recommended_quantity` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizer-recommendation-regions"></a>

## Table: `fertilizer_recommendation_regions`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `fertilizer_recommendation_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `region_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fertilizer_recommendation_regions_region_id_foreign` | INDEX | `region_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `fertilizer_recommendation_id` ASC, `region_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fertilizer_recommendation_regions_region_id_foreign` | `region_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `RESTRICT` |
| `fk_fert_rec_regions_parent` | `fertilizer_recommendation_id` | [`fertilizer_recommendations`](#table-fertilizer-recommendations) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `fertilizer_recommendation_regions` (
  `fertilizer_recommendation_id` bigint(20) unsigned NOT NULL,
  `region_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`fertilizer_recommendation_id`,`region_id`),
  KEY `fertilizer_recommendation_regions_region_id_foreign` (`region_id`),
  CONSTRAINT `fertilizer_recommendation_regions_region_id_foreign` FOREIGN KEY (`region_id`) REFERENCES `regions` (`id`),
  CONSTRAINT `fk_fert_rec_regions_parent` FOREIGN KEY (`fertilizer_recommendation_id`) REFERENCES `fertilizer_recommendations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-fertilizer-translations"></a>

## Table: `fertilizer_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

**Translation master:** [`fertilizers`](#table-fertilizers) via `fertilizer_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `fertilizer_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(12)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(200)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `usage_instructions` | `text` | Yes | `NULL` | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fertilizer_translations_fertilizer_id_locale_unique` | UNIQUE | `fertilizer_id` ASC, `locale` ASC | `BTREE` | — |
| `fertilizer_translations_locale_name_index` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fertilizer_translations_fertilizer_id_foreign` | `fertilizer_id` | [`fertilizers`](#table-fertilizers) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `fertilizer_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fertilizer_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(12) NOT NULL,
  `name` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `usage_instructions` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `fertilizer_translations_fertilizer_id_locale_unique` (`fertilizer_id`,`locale`),
  KEY `fertilizer_translations_locale_name_index` (`locale`,`name`),
  CONSTRAINT `fertilizer_translations_fertilizer_id_foreign` FOREIGN KEY (`fertilizer_id`) REFERENCES `fertilizers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-irrigation-assets"></a>

## Table: `irrigation_assets`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 17.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `user_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `name` | `varchar(150)` | No | — | — | — |
| 4 | `asset_type` | `varchar(20)` | No | — | — | — |
| 5 | `source_type` | `varchar(30)` | Yes | `NULL` | — | — |
| 6 | `pipeline_type` | `varchar(30)` | Yes | `NULL` | — | — |
| 7 | `geometry` | `geometry` | Yes | `NULL` | — | — |
| 8 | `length_meters` | `decimal(12,2)` | Yes | `NULL` | — | — |
| 9 | `diameter_mm` | `decimal(8,2)` | Yes | `NULL` | — | — |
| 10 | `depth_meters` | `decimal(10,2)` | Yes | `NULL` | — | — |
| 11 | `water_availability` | `varchar(20)` | Yes | `NULL` | — | — |
| 12 | `ownership_type` | `varchar(20)` | Yes | `NULL` | — | — |
| 13 | `status` | `varchar(30)` | No | `'operational'` | — | — |
| 14 | `notes` | `text` | Yes | `NULL` | — | — |
| 15 | `created_at` | `datetime(6)` | No | — | — | — |
| 16 | `updated_at` | `datetime(6)` | No | — | — | — |
| 17 | `deleted_at` | `datetime(6)` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_irrigation_user_assets` | INDEX | `user_id` ASC, `deleted_at` ASC, `asset_type` ASC | `BTREE` | — |
| `idx_irrigation_user_status` | INDEX | `user_id` ASC, `deleted_at` ASC, `status` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `irrigation_assets_user_id_foreign` | `user_id` | [`users`](#table-users) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_irrigation_assets_asset_type` | `` `asset_type` in ('source','pipeline') `` |
| `chk_irrigation_assets_category` | `` `asset_type` = 'source' and `source_type` is not null and `pipeline_type` is null and `length_meters` is null and `diameter_mm` is null or `asset_type` = 'pipeline' and `pipeline_type` is not null and `source_type` is null and `depth_meters` is null and `water_availability` is null `` |
| `chk_irrigation_assets_dimensions` | ``(`length_meters` is null or `length_meters` > 0) and (`diameter_mm` is null or `diameter_mm` > 0) and (`depth_meters` is null or `depth_meters` > 0)`` |
| `chk_irrigation_assets_srid` | `` `geometry` is null or srid(`geometry`) = 4326 `` |
| `chk_irrigation_assets_status` | `` `status` in ('operational','needs_maintenance','out_of_service','inactive') `` |

### Exact SQL definition

```sql
CREATE TABLE `irrigation_assets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `asset_type` varchar(20) NOT NULL,
  `source_type` varchar(30) DEFAULT NULL,
  `pipeline_type` varchar(30) DEFAULT NULL,
  `geometry` geometry DEFAULT NULL,
  `length_meters` decimal(12,2) DEFAULT NULL,
  `diameter_mm` decimal(8,2) DEFAULT NULL,
  `depth_meters` decimal(10,2) DEFAULT NULL,
  `water_availability` varchar(20) DEFAULT NULL,
  `ownership_type` varchar(20) DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'operational',
  `notes` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  `deleted_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_irrigation_user_assets` (`user_id`,`deleted_at`,`asset_type`),
  KEY `idx_irrigation_user_status` (`user_id`,`deleted_at`,`status`),
  CONSTRAINT `irrigation_assets_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_irrigation_assets_asset_type` CHECK (`asset_type` in ('source','pipeline')),
  CONSTRAINT `chk_irrigation_assets_status` CHECK (`status` in ('operational','needs_maintenance','out_of_service','inactive')),
  CONSTRAINT `chk_irrigation_assets_dimensions` CHECK ((`length_meters` is null or `length_meters` > 0) and (`diameter_mm` is null or `diameter_mm` > 0) and (`depth_meters` is null or `depth_meters` > 0)),
  CONSTRAINT `chk_irrigation_assets_category` CHECK (`asset_type` = 'source' and `source_type` is not null and `pipeline_type` is null and `length_meters` is null and `diameter_mm` is null or `asset_type` = 'pipeline' and `pipeline_type` is not null and `source_type` is null and `depth_meters` is null and `water_availability` is null),
  CONSTRAINT `chk_irrigation_assets_srid` CHECK (`geometry` is null or srid(`geometry`) = 4326)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-jobs"></a>

## Table: `jobs`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `queue` | `varchar(255)` | No | — | `MUL` | — |
| 3 | `payload` | `longtext` | No | — | — | — |
| 4 | `attempts` | `tinyint(3) unsigned` | No | — | — | — |
| 5 | `reserved_at` | `int(10) unsigned` | Yes | `NULL` | — | — |
| 6 | `available_at` | `int(10) unsigned` | No | — | — | — |
| 7 | `created_at` | `int(10) unsigned` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `jobs_queue_index` | INDEX | `queue` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `attempts` tinyint(3) unsigned NOT NULL,
  `reserved_at` int(10) unsigned DEFAULT NULL,
  `available_at` int(10) unsigned NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-job-batches"></a>

## Table: `job_batches`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 10.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `varchar(255)` | No | — | `PRI` | — |
| 2 | `name` | `varchar(255)` | No | — | — | — |
| 3 | `total_jobs` | `int(11)` | No | — | — | — |
| 4 | `pending_jobs` | `int(11)` | No | — | — | — |
| 5 | `failed_jobs` | `int(11)` | No | — | — | — |
| 6 | `failed_job_ids` | `longtext` | No | — | — | — |
| 7 | `options` | `mediumtext` | Yes | `NULL` | — | — |
| 8 | `cancelled_at` | `int(11)` | Yes | `NULL` | — | — |
| 9 | `created_at` | `int(11)` | No | — | — | — |
| 10 | `finished_at` | `int(11)` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `job_batches` (
  `id` varchar(255) NOT NULL,
  `name` varchar(255) NOT NULL,
  `total_jobs` int(11) NOT NULL,
  `pending_jobs` int(11) NOT NULL,
  `failed_jobs` int(11) NOT NULL,
  `failed_job_ids` longtext NOT NULL,
  `options` mediumtext DEFAULT NULL,
  `cancelled_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `finished_at` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-knowledge-sources"></a>

## Table: `knowledge_sources`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 24.

**Translation table:** [`knowledge_source_translations`](#table-knowledge-source-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `title` | `varchar(500)` | No | — | — | — |
| 3 | `publisher` | `varchar(255)` | No | — | `MUL` | — |
| 4 | `source_type` | `varchar(40)` | No | — | `MUL` | — |
| 5 | `source_url` | `varchar(2048)` | Yes | `NULL` | — | — |
| 6 | `language` | `varchar(20)` | Yes | `NULL` | — | — |
| 7 | `published_at` | `date` | Yes | `NULL` | — | — |
| 8 | `publication_year` | `smallint(5) unsigned` | Yes | `NULL` | — | — |
| 9 | `reference_identifier` | `varchar(255)` | Yes | `NULL` | — | — |
| 10 | `identifier_type` | `varchar(30)` | Yes | `NULL` | — | — |
| 11 | `description` | `text` | Yes | `NULL` | — | — |
| 12 | `license_notes` | `text` | Yes | `NULL` | — | — |
| 13 | `verification_status` | `varchar(20)` | No | `'pending'` | `MUL` | — |
| 14 | `verified_by` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 15 | `verified_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 16 | `last_checked_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 17 | `next_review_at` | `datetime(6)` | Yes | `NULL` | `MUL` | — |
| 18 | `review_notes` | `text` | Yes | `NULL` | — | — |
| 19 | `rejection_reason` | `text` | Yes | `NULL` | — | — |
| 20 | `is_active` | `tinyint(1)` | No | `0` | `MUL` | — |
| 21 | `created_by` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 22 | `updated_by` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 23 | `created_at` | `datetime` | No | — | — | — |
| 24 | `updated_at` | `datetime` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `fk_ks_created_by` | INDEX | `created_by` ASC | `BTREE` | — |
| `fk_ks_updated_by` | INDEX | `updated_by` ASC | `BTREE` | — |
| `fk_ks_verified_by` | INDEX | `verified_by` ASC | `BTREE` | — |
| `idx_ks_active_status` | INDEX | `is_active` ASC, `verification_status` ASC | `BTREE` | — |
| `idx_ks_publisher` | INDEX | `publisher` ASC | `BTREE` | — |
| `idx_ks_review_due` | INDEX | `next_review_at` ASC | `BTREE` | — |
| `idx_ks_source_type` | INDEX | `source_type` ASC | `BTREE` | — |
| `idx_ks_verification_status` | INDEX | `verification_status` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_ks_created_by` | `created_by` | [`admin_users`](#table-admin-users) (`id`) | `RESTRICT` | `SET NULL` |
| `fk_ks_updated_by` | `updated_by` | [`admin_users`](#table-admin-users) (`id`) | `RESTRICT` | `SET NULL` |
| `fk_ks_verified_by` | `verified_by` | [`admin_users`](#table-admin-users) (`id`) | `RESTRICT` | `SET NULL` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `knowledge_sources` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(500) NOT NULL,
  `publisher` varchar(255) NOT NULL,
  `source_type` varchar(40) NOT NULL,
  `source_url` varchar(2048) DEFAULT NULL,
  `language` varchar(20) DEFAULT NULL,
  `published_at` date DEFAULT NULL,
  `publication_year` smallint(5) unsigned DEFAULT NULL,
  `reference_identifier` varchar(255) DEFAULT NULL,
  `identifier_type` varchar(30) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `license_notes` text DEFAULT NULL,
  `verification_status` varchar(20) NOT NULL DEFAULT 'pending',
  `verified_by` bigint(20) unsigned DEFAULT NULL,
  `verified_at` datetime(6) DEFAULT NULL,
  `last_checked_at` datetime(6) DEFAULT NULL,
  `next_review_at` datetime(6) DEFAULT NULL,
  `review_notes` text DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `updated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_ks_verified_by` (`verified_by`),
  KEY `fk_ks_created_by` (`created_by`),
  KEY `fk_ks_updated_by` (`updated_by`),
  KEY `idx_ks_verification_status` (`verification_status`),
  KEY `idx_ks_source_type` (`source_type`),
  KEY `idx_ks_active_status` (`is_active`,`verification_status`),
  KEY `idx_ks_publisher` (`publisher`),
  KEY `idx_ks_review_due` (`next_review_at`),
  CONSTRAINT `fk_ks_created_by` FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ks_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ks_verified_by` FOREIGN KEY (`verified_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-knowledge-source-attachments"></a>

## Table: `knowledge_source_attachments`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `knowledge_source_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `file_name` | `varchar(255)` | No | — | — | — |
| 4 | `file_path` | `varchar(500)` | No | — | — | — |
| 5 | `file_type` | `varchar(100)` | No | — | — | — |
| 6 | `file_size` | `bigint(20) unsigned` | No | — | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_ks_attachments_source` | INDEX | `knowledge_source_id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_ks_attachments_source` | `knowledge_source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `knowledge_source_attachments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `knowledge_source_id` bigint(20) unsigned NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_type` varchar(100) NOT NULL,
  `file_size` bigint(20) unsigned NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ks_attachments_source` (`knowledge_source_id`),
  CONSTRAINT `fk_ks_attachments_source` FOREIGN KEY (`knowledge_source_id`) REFERENCES `knowledge_sources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-knowledge-source-translations"></a>

## Table: `knowledge_source_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 6.

**Translation master:** [`knowledge_sources`](#table-knowledge-sources) via `knowledge_source_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `knowledge_source_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | — | — |
| 4 | `title` | `varchar(500)` | No | — | — | — |
| 5 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 6 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `knowledge_source_translations_knowledge_source_id_locale_unique` | UNIQUE | `knowledge_source_id` ASC, `locale` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `knowledge_source_translations_knowledge_source_id_foreign` | `knowledge_source_id` | [`knowledge_sources`](#table-knowledge-sources) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `knowledge_source_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `knowledge_source_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `title` varchar(500) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `knowledge_source_translations_knowledge_source_id_locale_unique` (`knowledge_source_id`,`locale`),
  CONSTRAINT `knowledge_source_translations_knowledge_source_id_foreign` FOREIGN KEY (`knowledge_source_id`) REFERENCES `knowledge_sources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-migrations"></a>

## Table: `migrations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 3.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `int(10) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `migration` | `varchar(255)` | No | — | — | — |
| 3 | `batch` | `int(11)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `migrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=94 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-password-reset-tokens"></a>

## Table: `password_reset_tokens`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 3.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `email` | `varchar(255)` | No | — | `PRI` | — |
| 2 | `token` | `varchar(255)` | No | — | — | — |
| 3 | `created_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `email` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `password_reset_tokens` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-personal-access-tokens"></a>

## Table: `personal_access_tokens`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 10.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `tokenable_type` | `varchar(255)` | No | — | `MUL` | — |
| 3 | `tokenable_id` | `bigint(20) unsigned` | No | — | — | — |
| 4 | `name` | `text` | No | — | — | — |
| 5 | `token` | `varchar(64)` | No | — | `UNI` | — |
| 6 | `abilities` | `text` | Yes | `NULL` | — | — |
| 7 | `last_used_at` | `timestamp` | Yes | `NULL` | — | — |
| 8 | `expires_at` | `timestamp` | Yes | `NULL` | `MUL` | — |
| 9 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 10 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `personal_access_tokens_expires_at_index` | INDEX | `expires_at` ASC | `BTREE` | — |
| `personal_access_tokens_tokenable_type_tokenable_id_index` | INDEX | `tokenable_type` ASC, `tokenable_id` ASC | `BTREE` | — |
| `personal_access_tokens_token_unique` | UNIQUE | `token` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `personal_access_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tokenable_type` varchar(255) NOT NULL,
  `tokenable_id` bigint(20) unsigned NOT NULL,
  `name` text NOT NULL,
  `token` varchar(64) NOT NULL,
  `abilities` text DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`),
  KEY `personal_access_tokens_expires_at_index` (`expires_at`)
) ENGINE=InnoDB AUTO_INCREMENT=67 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-regions"></a>

## Table: `regions`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 9.

**Translation table:** [`region_translations`](#table-region-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `parent_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 3 | `code` | `varchar(50)` | Yes | `NULL` | — | — |
| 4 | `region_type` | `varchar(30)` | No | — | `MUL` | — |
| 5 | `latitude` | `decimal(10,7)` | Yes | `NULL` | — | — |
| 6 | `longitude` | `decimal(10,7)` | Yes | `NULL` | — | — |
| 7 | `is_active` | `tinyint(1)` | No | `1` | — | — |
| 8 | `created_at` | `datetime(6)` | No | — | — | — |
| 9 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_regions_parent_type` | INDEX | `parent_id` ASC, `region_type` ASC | `BTREE` | — |
| `idx_regions_type_active` | INDEX | `region_type` ASC, `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_regions_parent` | `parent_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `regions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `code` varchar(50) DEFAULT NULL,
  `region_type` varchar(30) NOT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_regions_parent_type` (`parent_id`,`region_type`),
  KEY `idx_regions_type_active` (`region_type`,`is_active`),
  CONSTRAINT `fk_regions_parent` FOREIGN KEY (`parent_id`) REFERENCES `regions` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=57 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-region-translations"></a>

## Table: `region_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 6.

**Translation master:** [`regions`](#table-regions) via `region_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `region_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(150)` | No | — | — | — |
| 5 | `created_at` | `datetime(6)` | No | — | — | — |
| 6 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_region_translations_locale_name` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_region_translations_locale` | UNIQUE | `region_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_region_translations_region` | `region_id` | [`regions`](#table-regions) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `region_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `region_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(150) NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_region_translations_locale` (`region_id`,`locale`),
  KEY `idx_region_translations_locale_name` (`locale`,`name`),
  CONSTRAINT `fk_region_translations_region` FOREIGN KEY (`region_id`) REFERENCES `regions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=113 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-seasons"></a>

## Table: `seasons`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

**Translation table:** [`season_translations`](#table-season-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `slug` | `varchar(255)` | No | — | `UNI` | — |
| 3 | `is_active` | `tinyint(1)` | No | `0` | `MUL` | — |
| 4 | `created_at` | `datetime(6)` | No | — | — | — |
| 5 | `updated_at` | `datetime(6)` | No | — | — | — |
| 6 | `start_month` | `tinyint(3) unsigned` | Yes | `NULL` | — | — |
| 7 | `end_month` | `tinyint(3) unsigned` | Yes | `NULL` | — | — |
| 8 | `icon` | `varchar(30)` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_seasons_active` | INDEX | `is_active` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_seasons_slug` | UNIQUE | `slug` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `seasons` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(255) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  `start_month` tinyint(3) unsigned DEFAULT NULL,
  `end_month` tinyint(3) unsigned DEFAULT NULL,
  `icon` varchar(30) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_seasons_slug` (`slug`),
  KEY `idx_seasons_active` (`is_active`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-season-translations"></a>

## Table: `season_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

**Translation master:** [`seasons`](#table-seasons) via `season_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `season_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(255)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_season_translations_locale_name` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_season_translations_locale` | UNIQUE | `season_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_season_translations_season` | `season_id` | [`seasons`](#table-seasons) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `season_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `season_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_season_translations_locale` (`season_id`,`locale`),
  KEY `idx_season_translations_locale_name` (`locale`,`name`),
  CONSTRAINT `fk_season_translations_season` FOREIGN KEY (`season_id`) REFERENCES `seasons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-seeds"></a>

## Table: `seeds`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 16.

**Translation table:** [`seed_translations`](#table-seed-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `crop_variety_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 4 | `slug` | `varchar(220)` | No | — | `UNI` | — |
| 5 | `producer_name` | `varchar(200)` | Yes | `NULL` | — | — |
| 6 | `brand_name` | `varchar(150)` | Yes | `NULL` | — | — |
| 7 | `material_type` | `varchar(40)` | No | — | `MUL` | — |
| 8 | `treatment_status` | `varchar(30)` | Yes | `NULL` | — | — |
| 9 | `default_unit_code` | `varchar(20)` | No | — | — | — |
| 10 | `germination_reference_pct` | `decimal(5,2)` | Yes | `NULL` | — | — |
| 11 | `is_active` | `tinyint(1)` | No | `0` | — | — |
| 12 | `created_at` | `datetime(6)` | No | — | — | — |
| 13 | `updated_at` | `datetime(6)` | No | — | — | — |
| 14 | `deleted_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 15 | `thousand_unit_weight_g` | `decimal(14,3)` | Yes | `NULL` | — | — |
| 16 | `sort_order` | `int(10) unsigned` | No | `0` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `seeds_crop_id_crop_variety_id_is_active_index` | INDEX | `crop_id` ASC, `crop_variety_id` ASC, `is_active` ASC | `BTREE` | — |
| `seeds_crop_variety_id_foreign` | INDEX | `crop_variety_id` ASC | `BTREE` | — |
| `seeds_material_type_index` | INDEX | `material_type` ASC | `BTREE` | — |
| `seeds_slug_unique` | UNIQUE | `slug` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `seeds_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |
| `seeds_crop_variety_id_foreign` | `crop_variety_id` | [`crop_varieties`](#table-crop-varieties) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `chk_seeds_germination_pct` | `` `germination_reference_pct` is null or `germination_reference_pct` > 0 and `germination_reference_pct` <= 100 `` |
| `chk_seeds_thousand_unit_weight` | `` `thousand_unit_weight_g` is null or `thousand_unit_weight_g` > 0 `` |

### Exact SQL definition

```sql
CREATE TABLE `seeds` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `crop_id` bigint(20) unsigned NOT NULL,
  `crop_variety_id` bigint(20) unsigned DEFAULT NULL,
  `slug` varchar(220) NOT NULL,
  `producer_name` varchar(200) DEFAULT NULL,
  `brand_name` varchar(150) DEFAULT NULL,
  `material_type` varchar(40) NOT NULL,
  `treatment_status` varchar(30) DEFAULT NULL,
  `default_unit_code` varchar(20) NOT NULL,
  `germination_reference_pct` decimal(5,2) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  `deleted_at` datetime(6) DEFAULT NULL,
  `thousand_unit_weight_g` decimal(14,3) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `seeds_slug_unique` (`slug`),
  KEY `seeds_crop_variety_id_foreign` (`crop_variety_id`),
  KEY `seeds_material_type_index` (`material_type`),
  KEY `seeds_crop_id_crop_variety_id_is_active_index` (`crop_id`,`crop_variety_id`,`is_active`),
  CONSTRAINT `seeds_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`),
  CONSTRAINT `seeds_crop_variety_id_foreign` FOREIGN KEY (`crop_variety_id`) REFERENCES `crop_varieties` (`id`),
  CONSTRAINT `chk_seeds_thousand_unit_weight` CHECK (`thousand_unit_weight_g` is null or `thousand_unit_weight_g` > 0),
  CONSTRAINT `chk_seeds_germination_pct` CHECK (`germination_reference_pct` is null or `germination_reference_pct` > 0 and `germination_reference_pct` <= 100)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-seed-images"></a>

## Table: `seed_images`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `seed_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `image_path` | `varchar(500)` | No | — | — | — |
| 4 | `alt_text` | `varchar(255)` | Yes | `NULL` | — | — |
| 5 | `sort_order` | `int(10) unsigned` | No | `0` | — | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `seed_images_seed_id_sort_order_id_index` | INDEX | `seed_id` ASC, `sort_order` ASC, `id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `seed_images_seed_id_foreign` | `seed_id` | [`seeds`](#table-seeds) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `seed_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `seed_id` bigint(20) unsigned NOT NULL,
  `image_path` varchar(500) NOT NULL,
  `alt_text` varchar(255) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `seed_images_seed_id_sort_order_id_index` (`seed_id`,`sort_order`,`id`),
  CONSTRAINT `seed_images_seed_id_foreign` FOREIGN KEY (`seed_id`) REFERENCES `seeds` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-seed-translations"></a>

## Table: `seed_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 7.

**Translation master:** [`seeds`](#table-seeds) via `seed_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `seed_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `name` | `varchar(200)` | No | — | — | — |
| 5 | `description` | `text` | Yes | `NULL` | — | — |
| 6 | `created_at` | `datetime(6)` | No | — | — | — |
| 7 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `seed_translations_locale_name_index` | INDEX | `locale` ASC, `name` ASC | `BTREE` | — |
| `seed_translations_seed_id_locale_unique` | UNIQUE | `seed_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `seed_translations_seed_id_foreign` | `seed_id` | [`seeds`](#table-seeds) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `seed_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `seed_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `name` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `seed_translations_seed_id_locale_unique` (`seed_id`,`locale`),
  KEY `seed_translations_locale_name_index` (`locale`,`name`),
  CONSTRAINT `seed_translations_seed_id_foreign` FOREIGN KEY (`seed_id`) REFERENCES `seeds` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-sessions"></a>

## Table: `sessions`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 6.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `varchar(255)` | No | — | `PRI` | — |
| 2 | `user_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 3 | `ip_address` | `varchar(45)` | Yes | `NULL` | — | — |
| 4 | `user_agent` | `text` | Yes | `NULL` | — | — |
| 5 | `payload` | `longtext` | No | — | — | — |
| 6 | `last_activity` | `int(11)` | No | — | `MUL` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `sessions_last_activity_index` | INDEX | `last_activity` ASC | `BTREE` | — |
| `sessions_user_id_index` | INDEX | `user_id` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `sessions` (
  `id` varchar(255) NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `payload` longtext NOT NULL,
  `last_activity` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-soil-assessment-types"></a>

## Table: `soil_assessment_types`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

**Translation table:** [`soil_assessment_type_translations`](#table-soil-assessment-type-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `assessment_type` | `varchar(40)` | No | — | `MUL` | — |
| 3 | `slug` | `varchar(100)` | No | — | — | — |
| 4 | `image` | `varchar(500)` | Yes | `NULL` | — | — |
| 5 | `sort_order` | `int(10) unsigned` | No | `0` | — | — |
| 6 | `status` | `tinyint(1)` | No | `1` | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `idx_soil_assessment_types_options` | INDEX | `assessment_type` ASC, `status` ASC, `sort_order` ASC, `id` ASC | `BTREE` | — |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_soil_assessment_types_slug` | UNIQUE | `assessment_type` ASC, `slug` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `soil_assessment_types` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `assessment_type` varchar(40) NOT NULL,
  `slug` varchar(100) NOT NULL,
  `image` varchar(500) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_soil_assessment_types_slug` (`assessment_type`,`slug`),
  KEY `idx_soil_assessment_types_options` (`assessment_type`,`status`,`sort_order`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=65 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-soil-assessment-type-translations"></a>

## Table: `soil_assessment_type_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 8.

**Translation master:** [`soil_assessment_types`](#table-soil-assessment-types) via `soil_assessment_type_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `soil_assessment_type_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | — | — |
| 4 | `title` | `varchar(150)` | No | — | — | — |
| 5 | `short_description` | `text` | Yes | `NULL` | — | — |
| 6 | `description` | `text` | Yes | `NULL` | — | — |
| 7 | `created_at` | `datetime(6)` | No | — | — | — |
| 8 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `uq_soil_assessment_type_locale` | UNIQUE | `soil_assessment_type_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `fk_soil_type_translation` | `soil_assessment_type_id` | [`soil_assessment_types`](#table-soil-assessment-types) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `soil_assessment_type_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `soil_assessment_type_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `title` varchar(150) NOT NULL,
  `short_description` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_soil_assessment_type_locale` (`soil_assessment_type_id`,`locale`),
  CONSTRAINT `fk_soil_type_translation` FOREIGN KEY (`soil_assessment_type_id`) REFERENCES `soil_assessment_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=129 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-soil-tests"></a>

## Table: `soil_tests`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 26.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `farm_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `farm_crop_cycle_id` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 4 | `area_scope` | `varchar(20)` | No | `'unknown'` | — | — |
| 5 | `area_snapshot` | `longtext` | Yes | `NULL` | — | — |
| 6 | `test_date` | `date` | Yes | `NULL` | — | — |
| 7 | `sample_collected_at` | `date` | Yes | `NULL` | — | — |
| 8 | `laboratory_name` | `varchar(200)` | Yes | `NULL` | — | — |
| 9 | `report_number` | `varchar(100)` | Yes | `NULL` | — | — |
| 10 | `sample_reference` | `varchar(100)` | Yes | `NULL` | — | — |
| 11 | `sample_depth_from_cm` | `decimal(8,2) unsigned` | Yes | `NULL` | — | — |
| 12 | `sample_depth_to_cm` | `decimal(8,2) unsigned` | Yes | `NULL` | — | — |
| 13 | `report_files` | `longtext` | Yes | `NULL` | — | — |
| 14 | `extraction_status` | `varchar(30)` | No | `'not_requested'` | `MUL` | — |
| 15 | `extraction_result` | `longtext` | Yes | `NULL` | — | — |
| 16 | `extraction_model` | `varchar(100)` | Yes | `NULL` | — | — |
| 17 | `extraction_error` | `varchar(100)` | Yes | `NULL` | — | — |
| 18 | `extracted_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 19 | `extraction_attempts` | `smallint(5) unsigned` | No | `0` | — | — |
| 20 | `verification_status` | `varchar(20)` | No | `'pending'` | `MUL` | — |
| 21 | `reviewed_by` | `bigint(20) unsigned` | Yes | `NULL` | `MUL` | — |
| 22 | `reviewed_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 23 | `review_note` | `text` | Yes | `NULL` | — | — |
| 24 | `notes` | `text` | Yes | `NULL` | — | — |
| 25 | `created_at` | `datetime(6)` | No | — | — | — |
| 26 | `updated_at` | `datetime(6)` | No | — | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `area_snapshot` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `report_files` | `utf8mb4` / `utf8mb4_bin` | — | — |
| `extraction_result` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `soil_tests_extraction_status_updated_at_index` | INDEX | `extraction_status` ASC, `updated_at` ASC | `BTREE` | — |
| `soil_tests_farm_crop_cycle_id_foreign` | INDEX | `farm_crop_cycle_id` ASC | `BTREE` | — |
| `soil_tests_farm_id_test_date_index` | INDEX | `farm_id` ASC, `test_date` ASC | `BTREE` | — |
| `soil_tests_reviewed_by_foreign` | INDEX | `reviewed_by` ASC | `BTREE` | — |
| `soil_tests_verification_status_created_at_index` | INDEX | `verification_status` ASC, `created_at` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `soil_tests_farm_crop_cycle_id_foreign` | `farm_crop_cycle_id` | [`farm_crop_cycles`](#table-farm-crop-cycles) (`id`) | `RESTRICT` | `SET NULL` |
| `soil_tests_farm_id_foreign` | `farm_id` | [`farms`](#table-farms) (`id`) | `RESTRICT` | `RESTRICT` |
| `soil_tests_reviewed_by_foreign` | `reviewed_by` | [`admin_users`](#table-admin-users) (`id`) | `RESTRICT` | `RESTRICT` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `area_snapshot` | ``json_valid(`area_snapshot`)`` |
| `extraction_result` | ``json_valid(`extraction_result`)`` |
| `report_files` | ``json_valid(`report_files`)`` |

### Exact SQL definition

```sql
CREATE TABLE `soil_tests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `farm_id` bigint(20) unsigned NOT NULL,
  `farm_crop_cycle_id` bigint(20) unsigned DEFAULT NULL,
  `area_scope` varchar(20) NOT NULL DEFAULT 'unknown',
  `area_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`area_snapshot`)),
  `test_date` date DEFAULT NULL,
  `sample_collected_at` date DEFAULT NULL,
  `laboratory_name` varchar(200) DEFAULT NULL,
  `report_number` varchar(100) DEFAULT NULL,
  `sample_reference` varchar(100) DEFAULT NULL,
  `sample_depth_from_cm` decimal(8,2) unsigned DEFAULT NULL,
  `sample_depth_to_cm` decimal(8,2) unsigned DEFAULT NULL,
  `report_files` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`report_files`)),
  `extraction_status` varchar(30) NOT NULL DEFAULT 'not_requested',
  `extraction_result` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`extraction_result`)),
  `extraction_model` varchar(100) DEFAULT NULL,
  `extraction_error` varchar(100) DEFAULT NULL,
  `extracted_at` datetime(6) DEFAULT NULL,
  `extraction_attempts` smallint(5) unsigned NOT NULL DEFAULT 0,
  `verification_status` varchar(20) NOT NULL DEFAULT 'pending',
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` datetime(6) DEFAULT NULL,
  `review_note` text DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `soil_tests_reviewed_by_foreign` (`reviewed_by`),
  KEY `soil_tests_farm_crop_cycle_id_foreign` (`farm_crop_cycle_id`),
  KEY `soil_tests_farm_id_test_date_index` (`farm_id`,`test_date`),
  KEY `soil_tests_verification_status_created_at_index` (`verification_status`,`created_at`),
  KEY `soil_tests_extraction_status_updated_at_index` (`extraction_status`,`updated_at`),
  CONSTRAINT `soil_tests_farm_crop_cycle_id_foreign` FOREIGN KEY (`farm_crop_cycle_id`) REFERENCES `farm_crop_cycles` (`id`) ON DELETE SET NULL,
  CONSTRAINT `soil_tests_farm_id_foreign` FOREIGN KEY (`farm_id`) REFERENCES `farms` (`id`),
  CONSTRAINT `soil_tests_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `admin_users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-soil-test-results"></a>

## Table: `soil_test_results`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 14.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `soil_test_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `parameter_code` | `varchar(50)` | No | — | `MUL` | — |
| 4 | `reported_value` | `varchar(100)` | No | — | — | — |
| 5 | `numeric_value` | `decimal(16,6)` | Yes | `NULL` | — | — |
| 6 | `qualifier` | `varchar(10)` | Yes | `NULL` | — | — |
| 7 | `unit_code` | `varchar(30)` | Yes | `NULL` | — | — |
| 8 | `reporting_basis` | `varchar(80)` | Yes | `NULL` | — | — |
| 9 | `test_method` | `varchar(150)` | Yes | `NULL` | — | — |
| 10 | `entry_source` | `varchar(30)` | No | `'legacy_unknown'` | — | — |
| 11 | `source_reference` | `longtext` | Yes | `NULL` | — | — |
| 12 | `confirmed_at` | `datetime(6)` | Yes | `NULL` | — | — |
| 13 | `created_at` | `datetime(6)` | No | — | — | — |
| 14 | `updated_at` | `datetime(6)` | No | — | — | — |

### Additional column attributes

| Column | Character set / collation override | Generated expression | Comment |
| --- | --- | --- | --- |
| `source_reference` | `utf8mb4` / `utf8mb4_bin` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `soil_test_results_parameter_code_index` | INDEX | `parameter_code` ASC | `BTREE` | — |
| `soil_test_results_soil_test_id_parameter_code_unique` | UNIQUE | `soil_test_id` ASC, `parameter_code` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `soil_test_results_soil_test_id_foreign` | `soil_test_id` | [`soil_tests`](#table-soil-tests) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

| Constraint | SQL expression |
| --- | --- |
| `source_reference` | ``json_valid(`source_reference`)`` |

### Exact SQL definition

```sql
CREATE TABLE `soil_test_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `soil_test_id` bigint(20) unsigned NOT NULL,
  `parameter_code` varchar(50) NOT NULL,
  `reported_value` varchar(100) NOT NULL,
  `numeric_value` decimal(16,6) DEFAULT NULL,
  `qualifier` varchar(10) DEFAULT NULL,
  `unit_code` varchar(30) DEFAULT NULL,
  `reporting_basis` varchar(80) DEFAULT NULL,
  `test_method` varchar(150) DEFAULT NULL,
  `entry_source` varchar(30) NOT NULL DEFAULT 'legacy_unknown',
  `source_reference` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_reference`)),
  `confirmed_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `soil_test_results_soil_test_id_parameter_code_unique` (`soil_test_id`,`parameter_code`),
  KEY `soil_test_results_parameter_code_index` (`parameter_code`),
  CONSTRAINT `soil_test_results_soil_test_id_foreign` FOREIGN KEY (`soil_test_id`) REFERENCES `soil_tests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=43 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-sowing-methods"></a>

## Table: `sowing_methods`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 15.

**Translation table:** [`sowing_method_translations`](#table-sowing-method-translations).

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `code` | `varchar(40)` | No | — | `UNI` | — |
| 3 | `slug` | `varchar(180)` | No | — | `UNI` | — |
| 4 | `establishment_type` | `varchar(30)` | No | — | `MUL` | — |
| 5 | `crop_scope` | `varchar(20)` | No | `'specific'` | — | — |
| 6 | `supports_row_spacing` | `tinyint(1)` | Yes | `NULL` | — | — |
| 7 | `supports_plant_spacing` | `tinyint(1)` | Yes | `NULL` | — | — |
| 8 | `supports_field_layout` | `tinyint(1)` | Yes | `NULL` | — | — |
| 9 | `machinery_requirement` | `varchar(20)` | No | `'varies'` | — | — |
| 10 | `labour_requirement` | `varchar(20)` | No | `'varies'` | — | — |
| 11 | `cost_level` | `varchar(20)` | No | `'varies'` | — | — |
| 12 | `sort_order` | `smallint(5) unsigned` | No | `0` | — | — |
| 13 | `is_active` | `tinyint(1)` | No | `0` | `MUL` | — |
| 14 | `created_at` | `datetime(6)` | No | — | — | — |
| 15 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `sowing_methods_code_unique` | UNIQUE | `code` ASC | `BTREE` | — |
| `sowing_methods_establishment_type_is_active_index` | INDEX | `establishment_type` ASC, `is_active` ASC | `BTREE` | — |
| `sowing_methods_is_active_sort_order_index` | INDEX | `is_active` ASC, `sort_order` ASC | `BTREE` | — |
| `sowing_methods_slug_unique` | UNIQUE | `slug` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `sowing_methods` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `slug` varchar(180) NOT NULL,
  `establishment_type` varchar(30) NOT NULL,
  `crop_scope` varchar(20) NOT NULL DEFAULT 'specific',
  `supports_row_spacing` tinyint(1) DEFAULT NULL,
  `supports_plant_spacing` tinyint(1) DEFAULT NULL,
  `supports_field_layout` tinyint(1) DEFAULT NULL,
  `machinery_requirement` varchar(20) NOT NULL DEFAULT 'varies',
  `labour_requirement` varchar(20) NOT NULL DEFAULT 'varies',
  `cost_level` varchar(20) NOT NULL DEFAULT 'varies',
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sowing_methods_code_unique` (`code`),
  UNIQUE KEY `sowing_methods_slug_unique` (`slug`),
  KEY `sowing_methods_is_active_sort_order_index` (`is_active`,`sort_order`),
  KEY `sowing_methods_establishment_type_is_active_index` (`establishment_type`,`is_active`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-sowing-method-crops"></a>

## Table: `sowing_method_crops`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 2.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `sowing_method_id` | `bigint(20) unsigned` | No | — | `PRI` | — |
| 2 | `crop_id` | `bigint(20) unsigned` | No | — | `PRI` | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `sowing_method_id` ASC, `crop_id` ASC | `BTREE` | — |
| `sowing_method_crops_crop_id_sowing_method_id_index` | INDEX | `crop_id` ASC, `sowing_method_id` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `sowing_method_crops_crop_id_foreign` | `crop_id` | [`crops`](#table-crops) (`id`) | `RESTRICT` | `RESTRICT` |
| `sowing_method_crops_sowing_method_id_foreign` | `sowing_method_id` | [`sowing_methods`](#table-sowing-methods) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `sowing_method_crops` (
  `sowing_method_id` bigint(20) unsigned NOT NULL,
  `crop_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`sowing_method_id`,`crop_id`),
  KEY `sowing_method_crops_crop_id_sowing_method_id_index` (`crop_id`,`sowing_method_id`),
  CONSTRAINT `sowing_method_crops_crop_id_foreign` FOREIGN KEY (`crop_id`) REFERENCES `crops` (`id`),
  CONSTRAINT `sowing_method_crops_sowing_method_id_foreign` FOREIGN KEY (`sowing_method_id`) REFERENCES `sowing_methods` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-sowing-method-images"></a>

## Table: `sowing_method_images`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 6.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `sowing_method_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `image` | `varchar(500)` | No | — | — | — |
| 4 | `sort_order` | `smallint(5) unsigned` | No | `0` | — | — |
| 5 | `created_at` | `datetime(6)` | No | — | — | — |
| 6 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `sowing_method_images_sowing_method_id_sort_order_index` | INDEX | `sowing_method_id` ASC, `sort_order` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `sowing_method_images_sowing_method_id_foreign` | `sowing_method_id` | [`sowing_methods`](#table-sowing-methods) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `sowing_method_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sowing_method_id` bigint(20) unsigned NOT NULL,
  `image` varchar(500) NOT NULL,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sowing_method_images_sowing_method_id_sort_order_index` (`sowing_method_id`,`sort_order`),
  CONSTRAINT `sowing_method_images_sowing_method_id_foreign` FOREIGN KEY (`sowing_method_id`) REFERENCES `sowing_methods` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=19 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-sowing-method-translations"></a>

## Table: `sowing_method_translations`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 14.

**Translation master:** [`sowing_methods`](#table-sowing-methods) via `sowing_method_id`; content varies by `locale`.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `sowing_method_id` | `bigint(20) unsigned` | No | — | `MUL` | — |
| 3 | `locale` | `varchar(10)` | No | — | `MUL` | — |
| 4 | `title` | `varchar(200)` | No | — | — | — |
| 5 | `short_description` | `varchar(500)` | Yes | `NULL` | — | — |
| 6 | `description` | `text` | Yes | `NULL` | — | — |
| 7 | `advantages` | `text` | Yes | `NULL` | — | — |
| 8 | `disadvantages` | `text` | Yes | `NULL` | — | — |
| 9 | `suitable_conditions` | `text` | Yes | `NULL` | — | — |
| 10 | `resource_requirements` | `text` | Yes | `NULL` | — | — |
| 11 | `economic_considerations` | `text` | Yes | `NULL` | — | — |
| 12 | `important_considerations` | `text` | Yes | `NULL` | — | — |
| 13 | `created_at` | `datetime(6)` | No | — | — | — |
| 14 | `updated_at` | `datetime(6)` | No | — | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `sowing_method_translations_locale_title_index` | INDEX | `locale` ASC, `title` ASC | `BTREE` | — |
| `sowing_method_translations_sowing_method_id_locale_unique` | UNIQUE | `sowing_method_id` ASC, `locale` ASC | `BTREE` | — |

### Foreign keys

| Constraint | Columns | References | On update | On delete |
| --- | --- | --- | --- | --- |
| `sowing_method_translations_sowing_method_id_foreign` | `sowing_method_id` | [`sowing_methods`](#table-sowing-methods) (`id`) | `RESTRICT` | `CASCADE` |

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `sowing_method_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sowing_method_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(10) NOT NULL,
  `title` varchar(200) NOT NULL,
  `short_description` varchar(500) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `advantages` text DEFAULT NULL,
  `disadvantages` text DEFAULT NULL,
  `suitable_conditions` text DEFAULT NULL,
  `resource_requirements` text DEFAULT NULL,
  `economic_considerations` text DEFAULT NULL,
  `important_considerations` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  `updated_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sowing_method_translations_sowing_method_id_locale_unique` (`sowing_method_id`,`locale`),
  KEY `sowing_method_translations_locale_title_index` (`locale`,`title`),
  CONSTRAINT `sowing_method_translations_sowing_method_id_foreign` FOREIGN KEY (`sowing_method_id`) REFERENCES `sowing_methods` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

<a id="table-users"></a>

## Table: `users`

**Engine:** `InnoDB` · **Collation:** `utf8mb4_unicode_ci` · **Columns:** 13.

### Columns

| # | Column | SQL type | Nullable | Default | Key hint | Extra |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | `id` | `bigint(20) unsigned` | No | — | `PRI` | `auto_increment` |
| 2 | `first_name` | `varchar(255)` | No | — | — | — |
| 3 | `email` | `varchar(255)` | Yes | `NULL` | `UNI` | — |
| 4 | `email_verified_at` | `timestamp` | Yes | `NULL` | — | — |
| 5 | `password` | `varchar(255)` | No | — | — | — |
| 6 | `remember_token` | `varchar(100)` | Yes | `NULL` | — | — |
| 7 | `created_at` | `timestamp` | Yes | `NULL` | — | — |
| 8 | `updated_at` | `timestamp` | Yes | `NULL` | — | — |
| 9 | `mobile` | `varchar(30)` | Yes | `NULL` | `UNI` | — |
| 10 | `status` | `tinyint(1)` | No | `1` | — | — |
| 11 | `last_login_at` | `timestamp` | Yes | `NULL` | — | — |
| 12 | `last_name` | `varchar(255)` | Yes | `NULL` | — | — |
| 13 | `deleted_at` | `timestamp` | Yes | `NULL` | — | — |

### Indexes

| Name | Kind | Columns in index order | Index type | Comment |
| --- | --- | --- | --- | --- |
| `PRIMARY` | PRIMARY KEY | `id` ASC | `BTREE` | — |
| `users_email_unique` | UNIQUE | `email` ASC | `BTREE` | — |
| `users_mobile_unique` | UNIQUE | `mobile` ASC | `BTREE` | — |

### Foreign keys

No declared foreign-key constraints.

### Check constraints

No declared check constraints.

### Exact SQL definition

```sql
CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `first_name` varchar(255) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `mobile` varchar(30) DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `last_login_at` timestamp NULL DEFAULT NULL,
  `last_name` varchar(255) DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  UNIQUE KEY `users_mobile_unique` (`mobile`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

## Snapshot validation

- All 80 live base tables and 770 ordered columns are included.
- All 14 translation tables are linked to their actual master tables and locale uniqueness constraints.
- All 254 indexes, 114 foreign-key constraints and 51 check constraints are documented.
- Every table has its exact server-provided `CREATE TABLE` definition.
- The four retired legacy soil tables are absent; the four normalized Soil Assessment tables are present.
- This file is documentation only; generating it did not change database schema or records.

