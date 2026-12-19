# Claude Code task (Backend): Soil Report v4 refactor — the farmer report from prototype v7

**Repo:** `bhoomitraa-backend`. **Run this first**; the frontend prompt needs your final report.

**Read first, in this order:**
1. `docs/soil-report/v4/soil-report-prototype-v7.html`: the approved farmer report. Open it in a browser and try "Soil assessment only", "Soil test only" and "Both" in Hindi and English. Its values are sample data; the structure and behaviour are approved.
2. `docs/soil-report/SOIL_REPORT_READ_FLOW.md`: how reports are read, selected (saved/live) and versioned today.
3. `docs/soil-report/SOIL_TEST_BACKEND_FLOW.md`: Soil Test, Tesseract OCR and confirmation. This task **does not change** it.
4. `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md`: history (v1–v3) and the current payloads.

## 0. Goal

Our farmers cannot read much. The current report works, but its payload does not match how a farmer reads, and some parts are locked or hidden behind "information only". Refactor the report section so the API returns exactly what prototype v7 shows. Keep the code clean and small.

The farmer must see, **without any locking**:
1. **What the report is made from:** "made from your soil assessment", "made from your soil test report", or both. This is chosen automatically and the farmer never picks it.
2. **Three counts:** how many problems, how many treatments, how many fertilizers.
3. **Your soil:** the assessment answers and/or the soil test levels (word + colour), or "ask expert" when a value can't be compared.
4. **Every problem, with its own treatments inside it.** Each treatment has full content, timing, its fertilizers ("use any one") and "how to do it". A treatment that needs a soil test or an expert is **still shown in full**, with an expert alert. Nothing is hidden or locked.
5. **Which fertilizer to use:**
   - an "ask an expert before using fertilizer" alert, always;
   - what the crop needs (nutrient totals for the crop area);
   - which fertilizers give those nutrients;
   - the fertilizers for soil treatments.

   Product amounts are never invented: each product says "amount: ask expert".
6. **What to do next**, in time order, plus Listen text.

The same `soil_report_summary` (counts + basis) must appear in `GET /api/account/farm-crops/{id}/timeline`.

## 1. Ground rules (strict)

1. Read `AGENTS.md`, `SMART_ACTIONS.md`, the four docs above and all code in `app/Services/SoilReport/*`, the report controllers, Resources, FormRequests, routes, `SoilTestClassifier`, `SoilFertilizerGuidance`, the timeline presenter, and `tests/Feature/SoilReport*`, `SoilHealthReport*`.
2. **Do not change other functionality:**
   - the Soil Assessment wizard and finalize transaction;
   - Soil Test (upload, Tesseract OCR, review, confirm, PATCH, files, history);
   - Soil Problems / Treatments / Rules / Fertilizer Recommendation admin modules;
   - `SoilContextService`;
   - other Smart Actions, the timeline generator, and timeline usage tracking.

   Their routes, payloads and tests stay as they are.
3. **Refactor, don't duplicate:**
   - Rework the existing report classes. Delete code that only served the old payload: `locked`/`information_only` gating, the v3 `summary`/`sections` builders and the `plan` (see section 3).
   - No parallel "v4" services next to old ones.
   - No new packages, repositories, DTO layers, events or generic engines.
4. **No new tables or columns.** Use the existing ones. If something truly cannot be done without a schema change, stop, explain why in Step 0, and wait.
5. **Clean and easy to read:**
   - thin controllers;
   - one class per real job;
   - short methods and early returns;
   - names that say what they do;
   - no magic strings repeated across files (constants or existing config/lang);
   - comments only where a rule is not obvious.
6. The backend decides everything: counts, order, colours, words, alerts, fertilizer choices and every `{en, hi}` text. The frontend only renders.
7. Never invent numbers. Show a missing value as "unavailable / ask expert", never as 0. Product quantities stay unavailable: no allocation formula exists.
8. Do not commit.

## 2. Step 0 — plan first (no code)

Report back on:
1. The current report classes, and what each one does. Map them to the target jobs below and say which ones you **keep, merge or delete**.
2. Every consumer of the current report payloads:
   - assessment history routes;
   - `soil-health-report` routes;
   - finalize `report`, the dialog `latest_report`, history row `report`, timeline `soil_report_summary`;
   - the PDF route;
   - Soil Test save responses.

   Say which fields are read where.
3. How `SoilFertilizerGuidance` builds product options today. What decides that a fertilizer "gives" a nutrient (`fertilizer_nutrients`, basis/units), and how many options it returns.
4. Where the crop's fertilizer timing comes from today (the crop's fertilizer timeline). Do any fertilizer precaution texts exist in `fertilizer_translations` or elsewhere?
5. Where `soil_report_summary` is attached in the timeline presenter. Which smart action keys it is attached to, and how many queries it costs per crop.
6. Snapshot `version` / `engine_version` handling and the legacy (v1/v2/v3) read path.

Post the files to change or delete, the final response shape, any open questions and the test plan. **Wait for my OK.**

## 3. Decisions (do not re-open)

| Topic | Decision |
|---|---|
| Evidence choice | Automatic, as today. Basis = `assessment` / `soil_test` / `combined` / `none`. The farmer never chooses. Keep the existing evidence selection, applicability and saved-vs-live rules unchanged. |
| No locking | Every problem, treatment, treatment fertilizer and fertilizer guidance item is returned **in full** in every basis. Remove `locked`, `information_only`, `advisory` gating and "details unavailable" behaviour from the new payload. |
| Expert alerts (replace locking) | A treatment carries `alert`: <ul><li>`needs_soil_test`: `requires_soil_test` is set and no finding using it has lab-supported evidence. Text: "Get a soil test or ask an expert before doing this." / "यह करने से पहले मिट्टी जांच कराएँ या विशेषज्ञ से पूछें।"</li><li>`needs_expert`: `requires_expert_review`. Text: "Ask an expert before doing this." / "यह करने से पहले विशेषज्ञ से पूछें।"</li><li>`null` otherwise.</li></ul>If both apply, use `needs_soil_test`. |
| Fertilizer alert | Always present at the top of the fertilizer section. Title: "Ask an expert before using fertilizer" / "खाद डालने से पहले विशेषज्ञ से पूछें". Text: "Before buying or using any fertilizer, ask your agriculture expert or KVK about the right amount for your field." / "कोई भी खाद खरीदने या डालने से पहले, अपने खेत के लिए सही मात्रा कृषि विशेषज्ञ या KVK से पूछें।" Plus a basis note: <ul><li>all general: "This advice is general for your crop — it is not from a soil test of your field.";</li><li>all soil test: "This advice is based on your soil test report.";</li><li>mixed: name the nutrients that use general advice.</li></ul> |
| Counts | <ul><li>`problems`: displayed findings (not the "not confirmed" list);</li><li>`treatments`: unique treatments across all findings;</li><li>`fertilizers`: unique fertilizer ids across crop-nutrient products and treatment products.</li></ul>The same numbers go in the report, the timeline summary and the Listen text. |
| Problems | Ordered by priority (critical → low), then evidence (lab_supported, reported, suspected), then name. Each one has: <ul><li>number, name, short meaning (`short_description`), colour (`red` for high/critical, `amber` otherwise);</li><li>evidence tag (`reported` / `suspected` / `lab_supported` / `requires_confirmation`);</li><li>`why` chips (assessment answer names; lab parameter + level);</li><li>its treatments **nested**, and the details (causes, crop impact, signs, how to confirm).</li></ul>A treatment that serves several problems is a full card under its first problem and `{reference: true}` under the others. |
| Not confirmed | Keep the existing contextual messages. Physical problems are never dismissed by a lab test. |
| Treatment card | Name, timing label, `short_description`, alert, fertilizers (from `soil_treatment_fertilizers`, "use any one", with name and image/colour), and `how_to`: `application_guidance` as written (line breaks kept), `precautions`, images. No amounts. |
| Crop nutrients | Keep the existing nutrient-level selection (one parent recommendation; per nutrient a soil-test row by its own standard code, else the General row, else unavailable). Return per nutrient: <ul><li>name, basis (`soil_test` / `general` / `unavailable`);</li><li>the soil level word + light when soil-test based;</li><li>the **crop-area total** (existing AreaHelper rule, the crop's cultivated area only) with a unit label such as "for your 1.36 acre";</li><li>`not_needed` for an explicit zero;</li><li>"ask expert" when unavailable.</li></ul>General and soil-test quantities are never added together. |
| Crop products | For each needed nutrient (total > 0), the eligible fertilizers from the existing product-option logic. Each has: <ul><li>name, image/colour;</li><li>`gives` (the nutrient);</li><li>`also_gives` (other nutrients in its composition);</li><li>`amount: null` with the label "Amount: ask expert".</li></ul>Several options for one nutrient are alternatives: `choice: "any_one"`. Keep the existing limit and order; if there is none, propose one in Step 0. Never compute product quantities. |
| Treatment products | Grouped by treatment: the treatment name, its fertilizers ("use any one"), and its alert when it has one. A fertilizer that also appears in crop products is counted once in `counts.fertilizers`. |
| Timing | Use the crop's own fertilizer timing where it exists. Otherwise return the note "Confirm the timing with your expert." Never invent splits or dates. |
| Fertilizer precautions | Use the existing fertilizer precaution content if Step 0 finds it. Otherwise use 3 product-owner lines in `lang/*/soil_report.php`: "Do not apply urea together with lime; keep a gap.", "Do not let fertilizer touch the seed directly.", "Apply urea when there is moisture in the soil." (+ Hindi). List them for review. |
| Next steps | All treatments in time order (plan column, then days, then finding order): timing label, name, `ask_expert` flag, treatment id. Plus actions: <ul><li>add or view soil test;</li><li>do or new assessment;</li><li>Update report (saved) or Refresh (live).</li></ul> |
| Soil section | <ul><li>Lab tiles: label, value label, light (`red` / `amber` / `green` / `grey`), level word, or "Ask expert" + reason for any non-classified state.</li><li>Assessment answers: the six categories.</li><li>The tip "A soil test is not required…" when there is no usable test.</li></ul> |
| Basis line | For example "Made from your soil assessment and soil test · test: 3 Dec 2026". `none` → "Not enough information yet", with the actions. |
| Snapshot | New engine `"4"`, snapshot `version: 4`, storing everything needed to rebuild the payload (as v3 does, including the standards used). v1–v3 snapshots stay readable through the legacy path, which returns the new shape with a "Update the report to see the full report" notice and the data it can map. Saved/live, revisions, `newer_evidence_available`, the hash and the throttle stay as they are. |
| Removed from the response | The v3 `summary` and `sections`, `plan`, `locked*`, `advisory*`, `details_unavailable`, and the information-only counts. Remove them only after Step 0 confirms that no backend consumer (the PDF route included) needs them; list every removed field in the final report. |

## 4. Report response (both report routes)

The assessment history routes and the crop/farm `soil-health-report` routes return the same `data` shape. Keep the envelope and the existing identity fields (`id`, `assessment_id`, `version_label`, `engine_version`, `revision`, `basis`, `is_latest`, `latest_report`, `newer_evidence_available`, `newer_evidence_notice`, `can_regenerate`, dates, area).

```jsonc
"data": {
  // identity / versioning fields as today …
  "basis": "combined",
  "basis_line": {"en": "Made from your soil assessment and soil test · test: 3 Dec 2026", "hi": "…"},
  "counts": {"problems": 7, "treatments": 8, "fertilizers": 14},
  "counts_labels": {"problems": {"en": "Problems found", "hi": "समस्याएँ मिलीं"}, "treatments": {…}, "fertilizers": {…}},
  "context": {"crop": {…}, "farm": {…}, "crop_area_label": {"en": "1.36 acre", "hi": "1.36 एकड़"}},
  "soil": {
    "lab": [ {"parameter_code": "nitrogen", "label": {…}, "value_label": "180 kg/ha", "state": "classified",
              "light": "red", "level": {"en": "Low", "hi": "कम"}, "reason": null} ],
    "answers": [ {"category": "soil_texture", "label": {…}, "value": {…}} ],
    "tip": {"en": "A soil test is not required…", "hi": "…"} // or null
  },
  "problems": [
    { "number": 1, "soil_problem_id": 3, "name": {…}, "meaning": {…}, "colour": "red",
      "evidence": "lab_supported", "evidence_label": {…},
      "why": [ {"source": "lab", "label": {…}}, {"source": "assessment", "label": {…}} ],
      "message": null,                 // e.g. requires_confirmation text
      "treatments": [ {"treatment_id": 12, "reference": false}, {"treatment_id": 5, "reference": true} ],
      "details": {"causes": {…}, "crop_impact": {…}, "signs": {…}, "how_to_confirm": {…}} }
  ],
  "not_confirmed": [ {"soil_problem_id": 8, "message": {…}} ],
  "treatments": {                      // keyed by id, always an object
    "12": { "treatment_id": 12, "name": {…}, "timing_label": {…}, "short_description": {…},
            "alert": "needs_soil_test", "alert_text": {…},
            "fertilizers": {"choice": "any_one", "items": [ {"fertilizer_id": 4, "name": {…}, "image_url": "…"} ]},
            "how_to": {"guidance": {…}, "precautions": {…}, "image_urls": [] } }
  },
  "fertilizer": {
    "available": true,                 // false: no crop context or conflicting recommendation, with "reason"
    "expert_alert": {"title": {…}, "text": {…}},
    "basis_note": {…},
    "nutrients": [ {"nutrient": "N", "name": {…}, "basis": "soil_test", "level": {…}, "light": "red",
                    "crop_total": 82.6, "crop_total_label": {"en": "82.6 kg for your 1.36 acre", "hi": "…"},
                    "not_needed": false, "unavailable_label": null} ],
    "crop_products": [ {"nutrient": "Zn", "label": {"en": "For Zinc (Zn)", "hi": "…"}, "choice": "any_one",
                        "items": [ {"fertilizer_id": 9, "name": {…}, "image_url": "…", "gives": "Zn", "also_gives": [],
                                    "amount": null, "amount_label": {"en": "Amount: ask expert", "hi": "मात्रा: विशेषज्ञ से"}} ]} ],
    "treatment_products": [ {"treatment_id": 12, "name": {…}, "choice": "any_one", "items": […], "alert_text": {…} } ],
    "timing": [ … ] ,                  // or []
    "timing_note": {…},                // when timing is missing
    "precautions": [ {…}, {…} ]
  },
  "next_steps": [ {"treatment_id": 12, "timing_label": {…}, "name": {…}, "ask_expert": true} ],
  "actions": {"soil_test": "add|view", "assessment": "do|new", "update": "update|refresh"},
  "listen_text": {"en": "…", "hi": "…"},
  "technical": { "measurements": […], "standards": […], "matched_rules": […], "recommendation": {…} }
}
```

Labels are `{en, hi}` as today. Field names may follow the existing conventions; keep the meaning, and document the final names.

## 5. Summary shape (timeline and the other summary places)

One summary shape is used everywhere. It is built from the same report data and code path, so its numbers equal the report's.

```jsonc
"soil_report_summary": {
  "status": "ready",                  // ready | none (no evidence) | missing (assessment without saved report, can_create)
  "basis": "combined",
  "basis_line": {…},
  "counts": {"problems": 7, "treatments": 8, "fertilizers": 14},
  "counts_labels": {…},
  "top_problems": [ {"soil_problem_id": 3, "name": {…}, "colour": "red", "evidence": "lab_supported"} ],  // up to 3
  "version_label": "saved",            // saved | live
  "newer_evidence_available": false,
  "report_route": {"crop_cycle_id": 5}, // what the frontend uses to open GET /farm-crops/{id}/soil-health-report
  "can_create": false
}
```

- **Timeline:** `GET /api/account/farm-crops/{id}/timeline` attaches it to the `soil_assessment` **and** `soil_test` smart action entries of an activity. It is the same object, computed **once per crop cycle**, with no N+1 queries. It is returned even for a lab-only or no-evidence crop (status `none` with counts 0).
- **Other summary places:** finalize `report.summary`, the dialog `latest_report` and history row `report` use the same shape. For an assessment-specific row, it describes that assessment's report.

## 6. Code structure (target, adapt to what exists)

| Job | Class (reuse / rename existing; no parallel copies) |
|---|---|
| Choose the evidence, saved vs live, versions, regenerate | `SoilReportService` (keep the logic, tidy) |
| Classify lab values | `SoilTestClassifier` (unchanged unless needed) |
| Rules → findings, not-confirmed | existing evaluator + builder |
| Treatments per finding, owner/reference, alerts | `SoilTreatmentRecommender` |
| Nutrients, crop products, treatment products, timing | `SoilFertilizerGuidance` |
| Snapshot v4 (pure data) | `SoilReportBuilder` |
| v4 payload: counts, problems, soil, fertilizer, next steps, listen text, summary | `SoilReportPresenter` (one place; replaces `SoilReportSummary` + `SoilReportSections` unless Step 0 shows a real reason to keep a class) |
| `{en, hi}` texts | `SoilReportText` + `lang/*/soil_report.php` |
| Legacy v1–v3 snapshots | one small legacy mapper inside the presenter path |

Remove dead methods, unused lang keys and unused Resources after the refactor, and list them.

## 7. Tests

Update and replace the report tests; keep the other suites untouched and green.
1. **Assessment only:**
   - all blocks are present;
   - counts are correct;
   - every treatment is complete, including `requires_soil_test` ones, with `alert: needs_soil_test`;
   - nutrients are general, with the fertilizer alert and the general basis note;
   - products have `amount: null`.
2. **Soil test only:** lab tiles with levels and "ask expert" for unusable values; lab-supported problems; soil-test nutrient rows; the soil-test basis note; live report (null id/revision).
3. **Both:**
   - combined basis line;
   - mixed nutrients name the general ones;
   - the not-confirmed message;
   - a physical problem is kept;
   - `requires_confirmation`.
4. **None:** the shell with basis line, counts 0, actions, general fertilizer guidance where it exists.
5. **No locking:** no `locked`/`information_only` keys anywhere, and every treatment has full content.
6. **Counts:** de-duplication across problems and between crop and treatment fertilizers. The report, the timeline summary and the Listen text agree.
7. **Fertilizer:**
   - explicit zero → not_needed;
   - unavailable → ask expert;
   - never adds general + soil-test values;
   - crop total uses the cultivated area;
   - conflicting recommendation → `available: false` with a reason;
   - no crop context → reason.
8. **Treatments:** nested order, owner/reference, the alert rules, fertilizers "any one", `how_to` keeps line breaks.
9. **Timeline:** `soil_report_summary` sits on both smart action keys, is identical, and the query count is constant for 1 vs 3 soil activities. It appears for a lab-only and a no-evidence crop.
10. **Versioning and legacy:**
    - v1–v3 snapshots return the new shape plus the update notice;
    - Update report creates engine 4 and keeps the old row;
    - unchanged → 200;
    - GET never writes;
    - the throttle stays.
11. **Regression:** Soil Assessment, Soil Test (manual, OCR review/confirm, PATCH, files), Rules, Fertilizer Recommendations, timeline, `SoilContextService`, and every report-related existing test that is still valid.

Run `php artisan test --compact` and the project's formatter (pint). **Report real results only**, and check whether any failure existed before this work.

## 8. Final report

Update `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md` (new "v4 refactor" section) and `docs/soil-report/SOIL_REPORT_READ_FLOW.md`. Paste the same into your final message:
1. classes kept, merged and deleted, with each class's single job;
2. the final response shape with full JSON examples for assessment-only, soil-test-only, both and none;
3. the final `soil_report_summary` example and the timeline query-count result;
4. removed fields and lang keys;
5. the new lang keys and every new Hindi string, for product-owner review;
6. test results;
7. open questions (product option limit, fertilizer timing coverage, precaution texts).
