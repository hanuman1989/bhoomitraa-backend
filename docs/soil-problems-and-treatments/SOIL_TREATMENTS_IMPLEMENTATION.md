# Soil Treatments Manager — Backend implementation

Implemented on 4 December 2026 from the attached Soil Treatments prompt and [SRS v1.1](Bhoomitraa_Soil_Problem_Treatment_SRS_v1.1.docx). The latest prompt supersedes the SRS's final-only persistence/deferred drafts decision: each successful step now persists in the same treatment record.

## Delivered scope

- Persistent five-step creation/editing, resume, review and finalization.
- Timing/day validation, English/Hindi translations and controlled backend values.
- Eight ordered images with computed primary image and transactional cleanup.
- Soil Problem mappings with independent evidence, verification and publication.
- Optional eligible Fertilizer candidate links; unavailable existing references remain visible.
- Listing, search, filters, pagination, global statistics and form configuration.
- Reviewer gates, publication validation, conservative deletion and microsecond stale-write protection.

No frontend/theme assets, rule engine, farmer recommendation/report service, timeline scheduling, fertilizer doses, AI integration or scientific master-data seeder was added. The frontend retains its theme/colors; API values and labels remain semantic.

## Database and local migration

Migration: database/migrations/2026_12_04_135013_create_soil_treatment_manager_tables.php.

| Table | Columns | Purpose |
| --- | --- | --- |
| soil_treatments | 15 | Basic fields, timing, requirements, scientific/publication state and workflow |
| soil_treatment_translations | 12 | Locale and seven content fields |
| soil_treatment_images | 6 | Relative image paths and order |
| soil_problem_treatments | 11 | Problem/treatment pair and scientific mapping configuration |
| soil_treatment_fertilizers | 4 | Composite-key candidate links and timestamps |
| Total | 48 | Exactly the approved fields |

Master slug, translation master/locale and problem/treatment pair keys are unique. Fertilizer links use a composite primary key without another ID. Mapping FKs restrict deletion; translations/images cascade; fertilizer links cascade for treatment deletion and restrict fertilizer deletion. Sort positions allow duplicates. The tables follow InnoDB, utf8mb4_unicode_ci and DATETIME(6) conventions. Mapping index names are explicitly shortened for MariaDB/MySQL's identifier limit.

Applied locally:

~~~powershell
php artisan migrate --path=database/migrations/2026_12_04_135013_create_soil_treatment_manager_tables.php --no-interaction
~~~

The five new tables remained empty and their column counts were verified as 15/12/6/11/4. Existing before/after counts remained 1 Soil Problem, 2 problem translations, 4 farmer assessment headers, 30 assessment results and 1 fertilizer. No development reset or scientific seeding occurred. A subsequent ordinary migrate reported **Nothing to migrate**.

Other environments must apply this migration before serving the new endpoints. Rollback removes these module tables/data; populated installations need an intentional recovery plan.

## Created files

- app/Models/SoilTreatment.php
- app/Models/SoilTreatmentTranslation.php
- app/Models/SoilTreatmentImage.php
- app/Models/SoilProblemTreatment.php
- app/Services/SoilTreatmentManager.php
- app/Http/Controllers/Admin/SoilTreatmentController.php
- app/Http/Resources/Admin/SoilTreatmentResource.php
- app/Http/Resources/Admin/SoilTreatmentFertilizerResource.php
- app/Http/Requests/Admin/SoilTreatmentWriteRequest.php
- app/Http/Requests/Admin/SoilTreatmentBasicDetailsRequest.php
- app/Http/Requests/Admin/SoilTreatmentImagesRequest.php
- app/Http/Requests/Admin/SoilTreatmentTranslationsRequest.php
- app/Http/Requests/Admin/SoilTreatmentRelationsRequest.php
- app/Http/Requests/Admin/CompleteSoilTreatmentRequest.php
- app/Http/Requests/Admin/UpdateSoilTreatmentStatusRequest.php
- app/Http/Requests/Admin/UpdateSoilTreatmentVerificationRequest.php
- app/Http/Requests/Admin/ListSoilTreatmentRequest.php
- config/soil_treatments.php
- lang/en/soil_treatments.php
- lang/hi/soil_treatments.php
- database/factories/SoilTreatmentFactory.php
- database/migrations/2026_12_04_135013_create_soil_treatment_manager_tables.php
- tests/SoilTreatmentFixtures.php
- tests/Feature/SoilTreatmentControllerTest.php
- tests/Feature/SoilTreatmentMediaTest.php
- tests/Feature/SoilTreatmentMariaDbTest.php
- This report.

## Modified integration files

- routes/api.php: treatment routes.
- app/Providers/AppServiceProvider.php: manager binding, gates and transaction-event upload compensation.
- app/Models/SoilProblem.php: inverse mapping/treatment relationships.
- app/Models/Fertilizer.php: inverse treatment relationship.
- bootstrap/app.php: preserve safe localized 409 messages for this admin route family in the existing four-key envelope.

Previous unrelated workspace changes were retained. The one treatment factory serves test fixtures; no generic wizard engine, child factories, new permission framework or separate draft table was introduced.

## Authorization and routes

All routes require existing admin authentication, admin token ability, active-account middleware and manage-soil-treatments. Management currently allows active AdminUser identities. Scientific verification uses verify-soil-treatments, following the existing Soil Problem/Knowledge Source pattern of active super users. Both HTTP and transactional boundaries enforce verification permission.

Prefix: /api/admin/soil-treatments. Names start with admin.soil-treatments.

| Method | Suffix | Purpose |
| --- | --- | --- |
| GET | / | Paginated listing |
| GET | /statistics | Global authorized-dataset counts |
| GET | /configuration | Values, labels, languages, limits and capabilities |
| GET | /fertilizer-options | Minimal bilingual eligible fertilizer choices |
| POST | /step-1 | Create after valid Basic Details |
| GET | /{soilTreatment} | Full detail and resume |
| PUT or PATCH | /{soilTreatment}/step-1 | Save Basic Details |
| PUT or PATCH | /{soilTreatment}/step-2 | Save image manifest/uploads |
| PUT or PATCH | /{soilTreatment}/step-3 | Save translations |
| PUT or PATCH | /{soilTreatment}/step-4 | Save mappings and fertilizer links |
| GET | /{soilTreatment}/review | Saved review data and readiness |
| POST | /{soilTreatment}/finalize | Revalidate and complete |
| PATCH | /{soilTreatment}/status | Effective active/inactive state |
| PATCH | /{soilTreatment}/verification-status | Reviewer scientific decision |
| DELETE | /{soilTreatment} | Guarded abandoned-draft deletion |

The existing /api/admin/soil-problems listing already supplies bilingual selection data and is reused. The existing fertilizer list resolves one display locale, so the scoped fertilizer-options endpoint supplies both names and eligibility without changing that older API or duplicating its master.

## Concurrency and response contract

Every mutation of an existing treatment, including deletion, sends expected_updated_at copied exactly from the latest response: an ISO UTC timestamp with six fractional digits and Z. No revision column was added. The parent row is locked and its token compared inside the transaction. Stale edits return 409 before changing data; tokens advance even for same-clock-tick writes.

Ordinary responses contain exactly status, data, pagination and message. Validation adds field-to-message-list errors. Conflicts retain a meaningful localized message without adding a legacy errors.reload key. Creation returns 201; existing saves 200; validation 422; permission 403; missing records 404; protected/stale conflicts 409.

Abbreviated response:

~~~json
{
  "status": true,
  "data": {
    "id": 101,
    "setup_status": "draft",
    "completed_step": 1,
    "next_step": 2,
    "verification_status": "pending",
    "requested_is_active": false,
    "is_active": false,
    "expected_updated_at": "2026-12-04T14:00:00.123456Z"
  },
  "pagination": null,
  "message": "Soil treatment basic details created successfully."
}
~~~

All IDs, text and timestamps in examples are illustrative. Resolve actual IDs from selectors and always echo the latest returned token. No sample content is seeded or scientifically approved automatically.

## Create, edit, resume and cancel

Opening configuration/list/detail creates no empty record. Step 1 creates one ID at draft/1. Every later save updates that ID. New drafts must save the immediate next data step; skipping returns 409. Explicit valid empty optional image/relation selections count as processed steps. Re-saving earlier steps preserves later sections and does not lower progress.

A completed record may edit any data step and stays completed/5; a step save never reopens it as a draft. Routine ordering edits preserve verification, requested activation and the live state; material edits reset reviewed content to pending, clear the now-ineligible activation request and make it inactive. Switching the activation request on from step 1 activates a completed, verified record at once, after the same publication checks as finalization; switching it off deactivates it.

Only finalization sets completed/5 and may apply requested activation. Review is read-only. Cancel requires no backend mutation: successful previous saves remain. Save as Draft needs no extra endpoint because those sections are already persisted.

This is in-place editing. A completed record stays available for new recommendations while it is edited, unless a material edit returns it to pending review.

## Step 1 — Basic Details

~~~http
POST /api/admin/soil-treatments/step-1
Content-Type: application/json
Authorization: Bearer <admin token>
~~~

~~~json
{
  "slug": "example-treatment",
  "treatment_type": "organic",
  "application_timing": "condition_based",
  "application_days": null,
  "requires_soil_test": false,
  "requires_expert_review": false,
  "sort_order": 0,
  "verification_status": "pending",
  "requested_is_active": false
}
~~~

Updates accept partial fields and the latest token. Clients cannot assign setup_status, completed_step, actual is_active, timestamps or unknown fields. Existing canonical slugs are permanent, matching Soil Problems.

Accepted types: organic, biological, nutrient, soil_amendment, physical, irrigation, drainage, conservation, crop_management, testing. Screenshot examples Chemical/Water do not add new type values.

Timing: immediate, before_sowing, at_sowing, after_sowing, during_crop, before_harvest, at_harvest, after_harvest, between_seasons, condition_based. Before/after sowing/harvest require integer days 1–65535. All other timings clear days to null, including irrelevant old form values. Sort order permits 0–65535 and duplicates.

The backend returns localized relative labels, including singular/plural English and Hindi. No farming activity is scheduled.

## Step 2 — Images

Use multipart POST to /{id}/step-2 with _method=PATCH where native multipart PATCH is unavailable.

Fields:

- expected_updated_at
- images[key]: new files
- retain_image_ids[]: explicit retained IDs; omission retains current images
- remove_image_ids[]: explicit removals
- image_order[]: complete final order, with id:<existing ID> and new:<upload key>

Example:

~~~text
_method=PATCH
expected_updated_at=<latest token>
retain_image_ids[0]=201
images[fresh]=<binary file>
image_order[0]=new:fresh
image_order[1]=id:201
~~~

An explicit empty retain array requests removal, subject to retention/dependency checks. Mixed existing/new order is supported. Every final image must occur exactly once. Foreign IDs, duplicate/unknown order tokens and retain/remove overlap fail. Positions normalize to 0..n−1. The first is computed as primary; no primary column exists.

Central limits: eight total images, 5 MiB each, JPEG/JPG/PNG/WebP, 16-million-pixel decoded-image bound. MIME, extension and actual decoding are checked using the installed GD extension. Paths use soil-treatments/<treatment ID>/<generated UUID>.<detected extension>; responses expose URLs.

Old files are removed only after the step's outer commit. Persistence failure/outer rollback removes new files and preserves the old gallery/progress. Still-referenced paths remain. Failed synchronous cleanup is logged; a durable cleanup subsystem was not introduced.

## Step 3 — Translations

~~~http
PATCH /api/admin/soil-treatments/101/step-3
~~~

~~~json
{
  "expected_updated_at": "2026-12-04T14:00:00.123456Z",
  "translations": {
    "en": {
      "name": "Example Treatment",
      "short_description": null,
      "description": "Scientific guidance awaiting review.",
      "benefits": null,
      "application_guidance": null,
      "precautions": null,
      "expected_improvement": null
    },
    "hi": {
      "name": "उदाहरण उपचार",
      "short_description": null,
      "description": "समीक्षा के लिए वैज्ञानिक विवरण।",
      "benefits": null,
      "application_guidance": null,
      "precautions": null,
      "expected_improvement": null
    }
  }
}
~~~

Both configured locales require a saved nonempty name/description. Limits: name 255, short description 500, other TEXT 16,000 characters to fit Unicode TEXT storage. Optional empties become null. Unsupported locales/nested fields and HTML tags fail. Once complete translations exist, partial updates preserve omitted fields/locales. Failure preserves stored data/progress; scoped updateOrCreate and uniqueness prevent duplicates.

Locale resolution remains X-Locale, then Accept-Language, then configured default; missing display content falls back to the default-language translation.

## Step 4 — Relations and mappings

~~~http
PATCH /api/admin/soil-treatments/101/step-4
~~~

~~~json
{
  "expected_updated_at": "2026-12-04T14:00:00.123456Z",
  "problem_mappings": [
    {
      "soil_problem_id": 1,
      "recommendation_type": "supportive",
      "allowed_evidence": ["suspected", "lab_supported"],
      "applicability_conditions": null,
      "sort_order": 0,
      "verification_status": "pending",
      "is_active": false
    }
  ],
  "fertilizer_ids": [1]
}
~~~

If provided, problem_mappings is the complete desired manifest. Existing pairs update in place and retain IDs. Omission preserves the set; [] requests eligible removal. Reviewed/active mappings cannot be silently omitted/deleted. Pending inactive mappings may be removed transactionally. Foreign treatment/client mapping IDs are not accepted.

Evidence is a nonempty array of reported, suspected or lab_supported; repeated values are allowed, within a mapping and across mappings. Recommendation types: primary, supportive, alternative, preventive, confirmation. Defaults: supportive, order 0, pending/inactive. Applicability is currently null only, as explained below.

Scientific mapping edits reset its reviewed state and activation. Scientific relationship changes also invalidate a reviewed parent. Routine order changes preserve approval. Mapping verification requires reviewer permission, independent of parent review. An active map must be verified and reference a verified active problem. An active configured mapping under a draft parent returns publication_eligible=false.

publication_eligible is a static publication gate. It does not assert that an individual farm satisfies soil-test, expert-review, timing or future runtime conditions. No farmer recommendation engine is implemented.

Fertilizer IDs must be distinct existing records; new links must satisfy Fertilizer::published(). Inactive existing references remain retained and visible with is_eligible=false. Omission preserves that set; [] clears it. Ineligible references block requested publication until resolved, but may remain in an inactive authored record. Linked products are candidates, not instructions to use all of them together.

Both sets and progress save atomically; failure rolls back all changes.

## Step 5 — Review and finalization

GET /{id}/review returns saved basics and labels, ordered images/primary, all translated fields, mappings, fertilizer details, validation_issues and can_finalize. Previously saved content is not resubmitted.

~~~http
POST /api/admin/soil-treatments/101/finalize
~~~

~~~json
{"expected_updated_at":"2026-12-04T14:00:00.123456Z"}
~~~

Finalization checks processed steps, master values/timing/days, translations, image count/order/path/existence, mapping configuration/active eligibility and fertilizer publication eligibility when requested. Failure preserves state. Success sets completed/5 and applies only permitted requested activation.

Completed pending/inactive is valid; finalization never approves scientific content. Repeating finalization of an already completed record returns it unchanged without duplicate relationships. Stale finalization against an edited draft conflicts.

## Scientific review and active status

~~~http
PATCH /api/admin/soil-treatments/101/verification-status
~~~

~~~json
{"expected_updated_at":"2026-12-04T14:00:00.123456Z","verification_status":"verified"}
~~~

New approval requires all four data steps and valid stored content. Only reviewers may change scientific status, including through Basic Details. Review alone never activates.

~~~http
PATCH /api/admin/soil-treatments/101/status
~~~

~~~json
{"expected_updated_at":"2026-12-04T14:00:00.123456Z","is_active":true}
~~~

Activation requires completed/5, verified content and publication-valid relationships. Valid explicit status changes synchronize requested_is_active. Deactivation preserves completion/data. Withdrawing verification deactivates and clears the activation request without modifying setup progress.

Material type/timing/day/requirement/content/gallery-membership/relation changes require review again. Ordering changes need not invalidate review and leave a completed parent completed and live. Verification transitions log actor, treatment/mapping identity, before/after state and logger timestamp after commit.

Persistent review-history/reason/evidence storage remains the deferred audit design; no extra audit/source fields or tables were added. Verification is never unrestricted.

## Listing, statistics and configuration

Optional filters: search, treatment_type, application_timing, verification_status, is_active, setup_status, page, per_page. Search matches both names and slug, with literal wildcard escaping; untranslated drafts remain searchable. Values 0/false filter inactive records correctly.

Ordering is sort_order then ID; pagination defaults 15/max 100. Lists load names and one primary image, without descriptions/galleries/mappings. Detail returns all saved progress and context.

Statistics aggregate the complete authorized admin dataset independently of pagination/filter selection: total, verified, pending, rejected, outdated, draft, completed, active. Active includes completed/5, verified, active rows. Screenshot numbers are not copied.

Configuration supplies controlled values/labels, requires_days, supported languages, reviewer capability, image limits and selection URLs.

## Deletion and future historical references

Deletion requires a current token. Completed/reviewed/active treatments are protected. Eligible pending inactive drafts may be deleted only when mappings are pending/inactive. Eligible maps are removed explicitly in the same transaction before restricted parent deletion; owned translation/image/fertilizer children then cascade. Actual restrictive dependency failures return 409 and restore related data/media.

No historical farmer-report module exists in this scope. Future consumers must add retention guards/restrictive references for treatment/image identities before historical dependence is introduced. Current restrictions are conservative for known states; no publication-history marker or soft-delete field was invented.

## Remaining requirements and deliberate decisions

1. **Non-null applicability remains disabled.** The SRS marks farm_stage JSON as illustrative; the latest prompt permits null pending approved vocabulary. Current timeline phases/anchors do not establish an approved treatment-context contract. Configuration exposes empty fields/operators and a notice; non-null conditions return a clear 422. Approve the context mapping before enabling that editor/evaluator.
2. **Persistent workflow override applied.** The latest prompt authorizes setup_status, completed_step and requested_is_active, replacing older final-only saving. No edit-copy/current-step field was added.
3. **Canonical slugs follow Soil Problems.** Existing identifiers are permanent; translated names remain editable.
4. **Review/audit pattern reused.** Active super users approve content through gates and post-commit application logs. Durable review reasons/history/evidence remain a separate design.
5. **Reference retention is conservative.** Reviewed mappings and completed/reviewed treatments are protected; future report modules need explicit historical integration.
6. **Fertilizer selector adapted.** A small bilingual scoped endpoint supplements the older single-locale list and reuses its master, publication scope and images.

No additional architecture/dependency approval, frontend implementation or external deployment is pending for the completed local backend scope.

## Verification results

- Broad focused/regression run: **768 passed, 5,245 assertions**.
- Final treatment-only run after singular/plural label checks: **92 passed, 673 assertions**, including native MariaDB.
- Regression coverage includes treatments, Soil Problems, fertilizers/recommendations, authentication, Knowledge Sources/translations, Soil Assessment Types, farmer assessment, crop manager, Crop Timeline and laboratory Soil Test.
- The native test creates a strictly named disposable database and copies only schema definitions, never source records. It checks the 48-column inventory, Unicode, uniqueness/FKs, tokens/timestamps, competing-connection row locks, actual outer media rollback and cascaded cleanup.
- Pint, syntax/route inspection and whitespace checks were executed.
- The additive migration succeeded; new tables remained empty and recorded existing counts stayed unchanged.
- No full-application-suite result is claimed.

Focused command:

~~~powershell
php artisan test --compact tests/Feature/SoilTreatmentControllerTest.php tests/Feature/SoilTreatmentMediaTest.php
~~~

Optional native test:

~~~powershell
$env:SOIL_TREATMENT_MARIADB = '1'
php artisan test --compact tests/Feature/SoilTreatmentMariaDbTest.php
Remove-Item Env:SOIL_TREATMENT_MARIADB
~~~

The test account needs create/drop privileges for its disposable database. The source application database is read only. New feature/media tests use LazilyRefreshDatabase; the native test handles real outer commits/locks without rolling back unrelated historical migrations.

The project owner should also assess the complete suite:

~~~powershell
php artisan test --compact
~~~
