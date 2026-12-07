# Soil Assessment frontend implementation

Implemented against the supplied change request, backend implementation notes, requirement document and nine UI reference images. Scope: the separate Next.js frontend only. No Laravel application code, database schema, records, dependencies, environment settings or authentication providers were changed. No commit was created. Existing unrelated working-tree changes were preserved.

## Audit and contract decisions

- Read `docs/soil-assessment-change-request/IMPLEMENTATION.md`, the supplied requirements DOCX and frontend refactoring prompt; inspected all nine step/confirmation/review PNGs.
- Inspected the existing seven-step dialog, reducer, hook, question/option/image/review/confirmation/history components, shared account types, timeline API client/actions, direct-farm and timeline entry points, private-photo integration, translations and Soil Assessment tests.
- Inspected existing admin routes, server loaders/actions, form controls, image upload, confirmation dialogs, URL filters/pagination and sidebar conventions before adding the master-data module.
- Verified Laravel routes with `php artisan route:list --path=soil-assessment` and inspected the actual requests, resources, controllers, catalog/presenter and draft services. This verifies the available source contract; authenticated browser writes were not exercised during this task.
- The older DOCX excludes `sort_order`. The later frontend prompt and implemented backend explicitly include it, translated `short_description`, normalized results and one shared crop-cycle draft. The frontend follows that later contract.
- Compatibility issues addressed: master records use database IDs; `revision` is timestamp-derived; `expected_updated_at` must retain microseconds; progress does not persist navigation/selection; resume derives from `completed_step`; previous answers have separate category sources; inactive historical choices remain readable; Soil Assessment 409 reload hints moved to `data.reload`.

Reused the existing farmer dialog and all seven screens, confirmation/history layouts, authenticated photo routes and timeline completion adapter. Admin pages reuse the protected locale layouts, `ComponentCard`, `ImageUpload`, `ProductConfirmDialog`, input/label/switch controls, `ImagePreview`, table primitives, `Badge` and `UrlPagination`. All API calls still pass through the existing `apiRequest()` client and server authentication guards.

## Farmer changes

- Load `/api/account/soil-assessment-types` once per dialog initialization, alongside the dialog context. Group active records by `assessment_type`, sort by `sort_order` then ID, and reuse the loaded catalog throughout the open wizard. React Strict Mode effect replay shares the pending initialization request. Explicit Retry/Reload may fetch again.
- Keep only the six fixed question categories in frontend constants. Labels, option IDs/slugs, order, translations, images and descriptions come from the backend. Failed/empty catalogs show an error or unavailable-category message instead of invented choices.
- Resolve English/Hindi option titles and translated descriptions with English fallback. Render nonempty short descriptions as captions and full descriptions through a separate expandable control outside the selection button. Description content is plain text.
- Render `image_url` with a stable frame and safe icon fallback after a load failure. Retain static assets and special-choice icon behavior. Saved/history answer option details take precedence over the current active catalog, preserving inactive historical images and labels.
- Save selected catalog IDs, including reserved choices; Laravel normalizes Other/Unknown. Keep the existing single/multiple selection and exclusive-choice behavior. Skip remains distinct from Unknown. Steps 5 and 6 still require condition confirmation when reusing previous answers.
- Echo the exact latest `expected_updated_at` on token-bearing writes, with numeric `revision` compatibility. Keep the returned draft ID and token after each successful write. Serialize writes; stale writes show the existing explicit Reload flow.
- Resolve the draft through the backend for each launch context. Activities in one crop cycle use the returned shared draft ID; direct-farm drafts remain separate. Opening the dialog does not create a persistent draft. If draft creation resolves an existing draft with progress that appeared since initial loading, preserve the local choice and require Reload before writing over it.
- Resume at `completed_step + 1`, or Review after all six questions. Previous and stepper navigation stay local. A successful Next/Skip navigates locally rather than treating the backend progress cursor as the requested screen.
- Save & Close persists pending category edits through the numbered step endpoints, then notes through progress. Successful partial writes retain their latest state/token if a later write fails. Notes and photos remain supported. Review finalizes the same draft; discard uses the existing unfinished-draft endpoint.
- Previous Answer uses each category's source assessment/date/scope. Inactive historical values remain visible with an explanation and cannot be reused as new active choices. History remains paginated and supports multiple completed assessments. Existing activity mutation handling applies only when returned by crop-context finalization.

## Admin master-data module

Navigation: **Soil Management → Soil Assessment Types**.

Routes: `/admin/soil-assessment-types`, `/create`, `/{id}` and `/{id}/edit`, within the existing locale/protected route groups. Added loading, error and not-found handling.

The list supports keyword, category and active/inactive filtering, URL pagination, backend order, bilingual titles, image preview, slug, sort order, status, View/Edit and confirmed deletion. Filtering preserves inactive value `0`, resets to page 1, and synchronizes after browser navigation.

Create/edit supports category, slug, sort order, status and configured-language title/short-description/description fields. English and Hindi titles are required. Client limits follow the verified backend contract; Laravel remains authoritative for uniqueness, references, reserved choices and validation. Reserved choices expose protected fields as read-only. Referenced-record rejection messages are displayed without assuming the API supplies reference counts.

Image upload/replacement uses the dedicated multipart endpoint and validates JPG/PNG/WebP up to 5 MiB. If record creation succeeds but image upload fails, the form retains the saved ID and selected file for retry, preventing duplicate creation. Selecting then discarding an unsaved image is supported. **Removing a saved master image is unavailable because the backend has no removal operation and rejects invented removal fields.** The form explains this limitation.

## API integration

Frontend integration locations:

- Farmer client: `src/lib/apis/account/farm-crop-timeline.ts`; actions: `src/actions/account/farm-crop-timeline.ts`; state/writes: `useSoilAssessment.ts`.
- Admin client: `src/lib/apis/admin/soilAssessmentTypes.ts`; mutations: `src/actions/admin/soilAssessmentTypes.ts`; reads/forms: the new route's `_components` directory.
- Shared catalog/token helpers: `src/lib/soilAssessment.ts`; common contract: `src/types/soilAssessment.ts`.

All JSON responses retain `{status, data, pagination, message}`; validation failures additionally expose field-to-message-list `errors`. Lists use backend pagination metadata. Photo reads return authenticated binary streams through the existing frontend proxy.

Farmer context base `B` is either `/api/account/crop-activities/{activity}/smart-actions/soil-assessment` or `/api/account/farms/{farm}/soil-assessment`:

| Operation             | Method and endpoint                                   | Request / relevant response                                                                                 |
| --------------------- | ----------------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| Active master catalog | GET `/api/account/soil-assessment-types`              | All active records with IDs, category, slug, translations, descriptions, image URL and sort order           |
| Open/reload           | GET `B`                                               | Questions/context, draft/results, previous answers, eligibility and history metadata                        |
| Resolve/start draft   | POST `B/drafts`                                       | No owner/context body; returned shared/separate draft header with ID, `completed_step` and tokens           |
| Save question         | PUT `B/drafts/{id}/steps/{1..6}`                      | `{expected_updated_at, selected_option_ids, reused_previous?, condition_confirmed?}`; updated draft/results |
| Skip question         | PUT same step route                                   | `{expected_updated_at, skip:true}`; updated contiguous progress                                             |
| Save notes            | PATCH `B/drafts/{id}/progress`                        | `{expected_updated_at, current_step, notes}`; only notes persist; navigation is a compatibility echo        |
| Add private photo     | POST `B/drafts/{id}/photos`                           | Multipart `photo` and `expected_updated_at`; updated draft/photos/token                                     |
| Read private photo    | GET `B/{drafts\|history}/{recordId}/photos/{photoId}` | Authorized binary stream                                                                                    |
| Remove draft photo    | DELETE `B/drafts/{id}/photos/{photoId}`               | No body/token in this API; updated draft/photos/token                                                       |
| Finalize same draft   | POST `B/drafts/{id}/finalize`                         | `{expected_updated_at}`; saved assessment and, for crop context, existing activity mutation data            |
| Discard               | DELETE `B/drafts/{id}`                                | No body/token in this API; refreshed dialog payload                                                         |
| History list          | GET `B/history?page=&question=`                       | Question optional; completed rows and existing pagination metadata                                          |
| History detail        | GET `B/history/{id}`                                  | Completed assessment with saved option details, context, notes and photos                                   |

The step action allowlists supported answer/token fields; it does not forward client-supplied ownership/context. Current UI writes use IDs. Legacy code-based `answer`, `status`, `next_step`, resolved answer labels and numeric revision remain accepted in types/actions for rollout compatibility; they are not database columns or independent frontend persistence.

Admin base `A` is `/api/admin/soil-assessment-types`:

| Operation            | Method and endpoint | Request / relevant response                                                                                     |
| -------------------- | ------------------- | --------------------------------------------------------------------------------------------------------------- |
| List/filter          | GET `A`             | `keyword`, `assessment_type`, `status`, `page`, `per_page:15`; rows and paginator                               |
| Detail/edit data     | GET `A/{id}`        | Master and all translations                                                                                     |
| Create               | POST `A`            | `{assessment_type, slug, sort_order, status, translations:{en:{title,short_description,description},hi:{...}}}` |
| Update               | PATCH `A/{id}`      | Same allowed fields; partial update supported by API; returned master/translations                              |
| Toggle status        | PATCH `A/{id}`      | `{status:boolean}`                                                                                              |
| Upload/replace image | POST `A/{id}/image` | Multipart `image`; returned master/image URL                                                                    |
| Delete               | DELETE `A/{id}`     | No body; confirmed UI operation; server enforces reserved/reference protection                                  |

Existing request/auth error handling is unchanged. Field errors remain attached to form paths, failed writes preserve input, unauthorized/not-found responses use existing guards/error handling, and API failures are shown without exposing internal details. Soil Assessment HTTP 409 is adapted locally to the dialog's internal reload marker: shared `apiRequest()` deliberately exposes status/validation rather than arbitrary error `data`. No global response-contract workaround was introduced. Admin mutations have no optimistic-token contract; they use the existing CRUD responses and revalidation.

## Obsolete code and retained compatibility

- Removed the hardcoded option-to-photo map from `soilAssessmentImages.ts`; selectable content and image URLs now use the catalog. Existing image assets remain available for seeded paths.
- Removed obsolete `profile_id` properties/comments from Soil Assessment frontend types. No profile ID, active-slot value or activity foreign key is needed for frontend persistence.
- Removed reliance on persisted selection checkpoints/current-step navigation. Unsaved choices remain local; explicit saves use normalized category endpoints.
- Avoided duplicate catalog loads during post-write refresh. No activity-keyed persistent cache or frontend-created shared-draft identity was added. Existing activity/farm route targets remain because they authorize launch context.
- Retained backend-derived answer values/labels, icon fallbacks, revision compatibility and existing photo/history helpers. They support presentation and rollout; they do not recreate removed database fields. No unrelated modules or test files were deleted.

## Verification

| Check                       | Command / scope                                                                                                                                | Result                                                |
| --------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------- |
| Focused tests               | `node --test tests/soilAssessment.test.cjs tests/soilAssessmentRefactor.test.cjs`                                                              | **40 passed, 0 failed, 0 skipped**                    |
| TypeScript                  | `node node_modules/typescript/bin/tsc --noEmit --incremental false`                                                                            | Passed                                                |
| Scoped ESLint               | `node node_modules/eslint/bin/eslint.js` on the Soil Assessment farmer/admin directories, related actions/clients/types/helpers and both tests | Passed; 0 errors/warnings                             |
| Production build            | `node node_modules/next/dist/bin/next build`                                                                                                   | Passed; new list/create/detail/edit routes included   |
| Complete frontend tests     | `node --test tests/*.test.cjs`                                                                                                                 | **758 passed, 14 failed, 0 skipped** across 772 tests |
| Global ESLint               | `node node_modules/eslint/bin/eslint.js .`                                                                                                     | 7 existing errors, 0 warnings                         |
| Formatting/diff             | Installed Prettier on task files; `git diff --check`                                                                                           | Passed                                                |
| Translation parity          | English/Hindi admin key and placeholder comparison                                                                                             | Matching 59 message leaves                            |
| Obsolete runtime references | Scoped search for profile ID, active slot, old profile table and activity foreign key                                                          | No matches in Soil Assessment runtime/type scope      |

The original 25-test Soil Assessment suite was retained and updated for the verified contract. It now contains 28 tests; the new refactor suite adds 12. Coverage includes catalog grouping/order/fallbacks, missing data, actual IDs, exact timestamp writes, allowlisting, skip/finalize, Strict Mode initialization, shared draft IDs across activity launches, separate direct-farm IDs, concurrent-start recovery, 409 reload handling, inactive previous answers, descriptions/images, admin filtering/CRUD/auth/validation and image retry after partial creation.

The complete suite's 14 failing test names exactly match the pre-task baseline (743 passes / 14 failures). They are in `accountAuth` (2), `activityCategories` (1), `adminFormState` (6), `cropStages` (1), `farmerIrrigation` (3) and `farmerSmartTimeline` (1). Global lint failures remain in `SidebarContext` (1), `ThemeContext` (2), the existing `AppSidebar` effect (1), and three unrelated test harness module assignments. The sidebar's new navigation entry does not change that existing effect. The scoped lint pass excludes `AppSidebar`; its limitation is reported here rather than suppressed.

All nine design reference images were inspected and component behavior was checked automatically. An authenticated browser walkthrough, responsive/dark-mode visual inspection, actual backend uploads/CRUD and cross-session live concurrency checks were **not completed**: this session could not obtain a verified usable browser surface. Automated component/action tests and a production build do not establish live end-to-end behavior.

## Remaining limits and checks

- Saved master-image removal needs a backend API; upload/replacement is implemented.
- Live catalog completeness, deployed records/translations and image accessibility were not exhaustively checked. Missing descriptions intentionally render no caption/details; missing/broken images use fallback; empty categories prevent new selection rather than substituting constants.
- Shared-draft recovery, inactive Previous Answer, historical rendering and activity result handling have automated coverage. Their authenticated end-to-end behavior still needs a browser walkthrough on the deployed backend.
- The unrelated full-suite/global-lint failures above remain. No known unresolved Soil Assessment typecheck, build, scoped-lint or focused-test failure remains.

## File inventory

37 source/test files: **19 added, 18 updated**. This report is the additional documentation file. Paths below are relative to the frontend repository; `S` abbreviates `src/app/[locale]/(account)/account/(protected)/_components/smart-actions/soil-assessment`, and `A` abbreviates `src/app/[locale]/(admin)/admin/(pages)/soil-assessment-types`.

| Change  | File                                          |
| ------- | --------------------------------------------- |
| Updated | `src/actions/account/farm-crop-timeline.ts`   |
| Added   | `src/actions/admin/soilAssessmentTypes.ts`    |
| Updated | `S/SoilAssessmentConditionConfirm.tsx`        |
| Updated | `S/SoilAssessmentContent.tsx`                 |
| Updated | `S/SoilAssessmentDialog.tsx`                  |
| Updated | `S/SoilAssessmentHistory.tsx`                 |
| Updated | `S/SoilAssessmentImage.tsx`                   |
| Updated | `S/SoilAssessmentOptionCard.tsx`              |
| Updated | `S/SoilAssessmentQuestion.tsx`                |
| Updated | `S/SoilAssessmentReview.tsx`                  |
| Updated | `S/soilAssessmentImages.ts`                   |
| Updated | `S/soilAssessmentWizard.ts`                   |
| Updated | `S/useSoilAssessment.ts`                      |
| Added   | `A/[id]/edit/page.tsx`                        |
| Added   | `A/[id]/not-found.tsx`                        |
| Added   | `A/[id]/page.tsx`                             |
| Added   | `A/_components/SoilAssessmentTypeActions.tsx` |
| Added   | `A/_components/SoilAssessmentTypeContent.tsx` |
| Added   | `A/_components/SoilAssessmentTypeDetails.tsx` |
| Added   | `A/_components/SoilAssessmentTypeEditor.tsx`  |
| Added   | `A/_components/SoilAssessmentTypeFilters.tsx` |
| Added   | `A/_components/SoilAssessmentTypeForm.tsx`    |
| Added   | `A/create/page.tsx`                           |
| Added   | `A/error.tsx`                                 |
| Added   | `A/loading.tsx`                               |
| Added   | `A/page.tsx`                                  |
| Updated | `src/layout/AppSidebar.tsx`                   |
| Updated | `src/lib/apis/account/farm-crop-timeline.ts`  |
| Added   | `src/lib/apis/admin/soilAssessmentTypes.ts`   |
| Added   | `src/lib/soilAssessment.ts`                   |
| Updated | `src/messages/en.json`                        |
| Updated | `src/messages/hi.json`                        |
| Updated | `src/types/account/cropTimeline.ts`           |
| Added   | `src/types/admin/soilAssessmentType.ts`       |
| Added   | `src/types/soilAssessment.ts`                 |
| Updated | `tests/soilAssessment.test.cjs`               |
| Added   | `tests/soilAssessmentRefactor.test.cjs`       |
