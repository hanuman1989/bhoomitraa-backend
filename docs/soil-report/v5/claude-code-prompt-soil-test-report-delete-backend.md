# Claude Code Prompt — Delete a Soil Test Report (Backend)

**Repo:** `bhoomitraa-backend` · **Date:** 19 December 2026
**Follow:** `AGENTS.md`, `AI_GUIDELINES.md`, `SMART_ACTIONS.md` and the repo's existing conventions.
**Run first.** The frontend prompt depends on your final report.

## 1. Goal

A farmer can upload the same report twice, or the wrong one. They need to **delete a soil test report** from the Soil Test History dialog. A delete removes the report **completely**:
- the `soil_tests` row, including its extraction data, which lives in the same row;
- all its `soil_test_results` rows;
- its stored private files, from storage, but only files no other record uses;
- anything else that belongs only to this report (Step 0 finds it).

After the delete, the soil report and the timeline summary are built from the reports that remain, because they are built live.

## 2. Rules (strict)

- **Clean, readable code.** One endpoint, one service method, one FormRequest if the repo's pattern needs it. No soft delete, no new table or column.
- **Owner only:** through activity → crop cycle → farm → user. Another farmer's report → 404.
- **Who may delete what:**
  - **Allowed:** a report whose own crop cycle is the current, non-read-only crop; and a farm-level report of that farm.
  - **Refused with 409** and a translated reason (`historical_crop`): a report that belongs to a completed or cancelled crop. Historical crops stay intact.
- **Refused with 409** (`report_in_use`): when Step 0 finds a table that references the report and must not lose it (for example a saved fertilizer plan). Never cascade-delete such records.
- **Order of work:**
  - one DB transaction for the rows;
  - files are deleted **after commit**, and only when no other row references them;
  - a file that cannot be deleted is logged (file id and report id only) and does not fail the request.
- **Idempotent:** deleting an already deleted report → 404, never a 500.
- Do not change uploading, reading (extraction), results saving, the Soil Test Standards or the soil report logic.
- Tests use the in-memory SQLite guard. **Never run** `migrate`, `migrate:fresh`, seeders, `config:cache` or `optimize` without asking. **Do not commit.**

## 3. API

Base `B` = the existing Soil Test smart-action prefix.

- **Route:** `DELETE B/reports/{soilTest}`. Name it like the other routes (`…soil-test.reports.destroy`).
- **Body:** `expected_updated_at`, the same stale check as the results save (stale → 409 `reload`).
- **200 response:**
  - the updated Soil Test context, so the dialog can redraw without a second request: displayed report, history counts and lists;
  - the updated activity (`ActivityMutationData`), so the timeline card and `soil_report_summary` refresh;
  - a translated `message`: "Soil test report deleted. / मिट्टी जांच रिपोर्ट हटा दी गई।"
- **Each history item gains:**
  - `can_delete` (bool);
  - `delete_blocker`: null, `historical_crop` or `report_in_use`, with its translated label;
  - `delete_warning` for a farm-level report that other crops of the farm also use: "This report is also used by other crops on this farm." (en/hi), or null.

  The frontend shows the button only when `can_delete` is true.
- **Usage and timeline status:** do not undo smart-action usage or the activity status on delete. They record what the farmer did. Report how usage is stored in Step 0. If a "Used" chip would point at a report that no longer exists, propose the smallest fix there.

## 4. Step 0 — investigate and plan (no code)

Report with file:line, then **wait for my OK**:
1. Every table and column that references `soil_tests` or `soil_test_results`: foreign keys, plain id columns, JSON references (for example `source_reference`, plans, snapshots, usage records). For each, say whether it is deleted with the report, blocks the delete, or is left alone.
2. How report files are stored (the `report_files` refs, disk, keys) and whether two reports can share a file.
3. How the history list and "Shown now" are built, and what the dialog shows when the last report is deleted.
4. How a farm-level report is shared across crops, and how to tell that other crops use it.
5. Smart-action usage records and `ActivityMutationData` after a delete.
6. Any existing audit or log pattern for farmer deletes.
7. The plan: files, route, request, the response example, the en/hi keys and the test list.

## 5. Tests (Pest)

- **Delete:**
  - the report, its results and its extraction data are gone;
  - its files are removed from storage after commit;
  - a file used by another row stays;
  - the response has the updated context and activity.
- **Refusals:**
  - another farmer's report → 404;
  - a deleted report → 404;
  - a historical crop → 409 `historical_crop`;
  - in use → 409 `report_in_use` (if Step 0 finds such a reference);
  - stale `expected_updated_at` → 409.
- **History flags:**
  - `can_delete`, `delete_blocker` and `delete_warning` for a current-crop report, a farm report used by another crop, and a historical-crop report.
- **After delete:**
  - the next report becomes "Shown now";
  - the soil report and `soil_report_summary` no longer use the deleted report;
  - deleting the last report leaves a clean empty state.
- **File delete fails:** the request still succeeds, and the failure is logged without personal data.
- **Regressions:** upload, extraction, results save, the soil report and timeline tests still pass.
- Run the new tests, Pint, then the full suite (0 failed).

## 6. Final report

- Files changed, route and name, and en/hi keys.
- JSON examples:
  - a history item in each `can_delete` case;
  - the 200 delete response;
  - the 404 and 409 responses.
- Every reference found in Step 0 and how it is handled.
- Test results, and anything not done.
