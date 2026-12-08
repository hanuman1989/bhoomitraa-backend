# Claude Code task (Backend): Soil Health Report v3 — complete report with or without a soil test

**Repo:** `bhoomitraa-backend`. **Run this first**; the frontend prompt needs your final report.

**Authority, in this order:**
1. This prompt. It holds the product owner's decisions of 8 Dec 2026.
2. `docs/soil-report/v3/Bhoomitraa_Integrated_Soil_Management_SRS_v2.0.docx` (SRS v2.0).
3. `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md` (v1 + v2 sections), which describes what is already built.

**Attach for the look only:** `docs/soil-report/v3/soil-health-report-prototype-v5.html`. It shows the farmer style:
- plain words;
- one task per card;
- status lights with words;
- "See full details".

It covers the summary, all 8 sections and five farmer cases. Its standard ranges and fertilizer quantities are **sample values**: real ones come from `config/soil_test_standards.php` and the database. Where it differs from this prompt, **this prompt wins**.

## 0. Goal

Many of our farmers cannot read much. When a farmer opens the report, he must first see **"क्या करना है?"**: what is wrong with his soil and what he should do, and when. Below that come the 8 report sections from SRS §18.

**A soil lab test is optional.** A farmer with only a completed Soil Assessment gets the **complete report**:
- soil problems;
- soil treatments;
- treatment-related fertilizers;
- the available General fertilizer recommendation, with the fertilizer-use warning.

A farmer with only a confirmed soil test, or with both, gets the same report layout.

## 1. Ground rules (strict)

1. Read `AGENTS.md`, `SMART_ACTIONS.md`, the SRS and the implementation doc. Also read all existing code of:
   - Soil Report (`app/Services/SoilReport/*`);
   - Soil Problem Rules and the evaluator;
   - Soil Treatments;
   - Soil Test (results, `confirmed_at`, extraction confirm);
   - Fertilizer Recommendations Manager (5 tables);
   - `config/soil_test_standards.php`, `config/soil_test.php`, `config/soil_assessment.php`.
2. **Reuse first.** Extend the existing classes, Resources, routes, configuration and lang files.
3. **Do not add any new database table, column, service, helper function, registry or normalization script without approval.**
   - If you believe one is truly needed, explain why in Step 0 and wait.
   - This applies to the farmer-words fields too: **no new translation fields**. Use the existing ones (section 6).
4. The backend decides everything: evidence, classification, findings, treatments, fertilizer matching, status, order and all texts (`{en, hi}`). The frontend only renders.
5. Never invent quantities, products, prices, findings or classifications. If data is missing, the matching output is "unavailable" with a reason, and the rest of the report still renders (SRS AR-03).
6. Thin controllers, FormRequests, Resources, early returns. Comments only where a rule is not obvious. No new packages. Do not commit.

## 2. Step 0 — inspect and plan (no code)

Report back on:

1. **Report storage and routes:**
   - the current `farmer_soil_reports` columns and indexes after v2 (revision, current_slot, content_hash);
   - the existing report routes;
   - whether `GET /account/farm-crops/{id}/soil-report` exists (SRS §22), and how it relates to the `…/soil-assessment/history/{assessment}/report` routes;
   - which one the crop timeline and Crop Manager use.
2. **Lab-only reports:** how can a report be built and read when there is **no assessment** (lab only), using the existing tables and routes?
   - **No new table or column is planned.**
   - If storing a lab-only report is truly impossible without a schema change, report it with the reason and the options. Do not add anything.
3. **Soil Test data:**
   - how confirmed results are read: `soil_test_results.confirmed_at`, `qualifier`, `unit_code`, `reporting_basis`, `test_method`;
   - which crop/area context a test belongs to;
   - whether any freshness policy exists in config. **Do not invent one.**
4. **Standards:** the structure of `config/soil_test_standards.php` (all flags are now verified and active). List, per parameter:
   - which standard codes have ranges and which are empty;
   - whether both v1 and v2 are compatible with the same measurement (same unit, basis and method). If so, the general soil report faces ambiguity (SRS CL-05). Report the cases.
5. **Rules:** does the evaluator already support `soil_test` / `combined` conditions (`{source: soil_test, parameter_code, operator: equals, value: <status>}`)? If not, what is missing?
6. **Fertilizer Recommendations:**
   - the actual 5 tables and 26 columns now that `recommendation_type` is removed;
   - how `soil_status = general` rows and status rows (low/medium/high/very_high/deficient/sufficient) live under one parent;
   - every place in the code, Resources, tests or admin API that still reads `recommendation_type`;
   - the existing matching or "most specific" logic, if any;
   - the units and area-unit registries.
7. **Treatment products:** how `soil_treatment_fertilizers` and the fertilizer master (name, image, translations) are loaded today.

Post the files to change, any migration (with its reason), the routes and your open questions. **Wait for my OK.**

## 3. Decisions (do not re-open)

| Topic | Decision |
|---|---|
| Lab test | Optional. Never required to view the report. No section is hidden for lack of a test; it shows a plain "not tested / unavailable" state (SRS RP-01, API-01). |
| Evidence used | <ul><li>The latest **completed** assessment applicable to the crop/area.</li><li>The latest soil test of the same applicable context whose results are **confirmed** (`confirmed_at` not null). Unconfirmed results are excluded.</li><li>No cross-crop or unknown-area reuse (SRS EV-01).</li></ul> |
| Freshness | No invented validity period. Show the test date and its age. If Step 0 finds no approved policy, every eligible confirmed test is usable, and the open question goes in the final report. |
| Classification | Only through `config/soil_test_standards.php` (verified, active, with ranges): <ul><li>compatible parameter, unit, basis and method;</li><li>explicit operators;</li><li>qualified values classified only if the whole interval falls in one status.</li></ul>An empty range, incompatible data or an unknown method gives **unclassified** with a reason. Two different compatible standards for the general report also give **unclassified: ambiguous**, unless Step 0 shows a rule already exists. No conversion, no rounding. |
| Findings | Existing three-valued rules: assessment rules, plus soil_test/combined rules where supported. `lab_supported` only with actual matching lab evidence. A finding with no lab evidence whose every lab-based rule evaluated **False** is listed as "not confirmed by your soil test" and gets no treatments. |
| Treatments | Existing matching (verified/active mapping and treatment, `allowed_evidence` any match, recommendation groups, owner/reference). If `requires_soil_test` is set and there is no lab evidence, the treatment stays **visible as conditional**: "do this only after a soil test confirms it". It is not a task to do now. `requires_expert_review` shows "ask an expert first". |
| Treatment-related fertilizers | Products linked through `soil_treatment_fertilizers` are shown with their treatment: <ul><li>name, image, and why the product is linked;</li><li>marked **conditional** when the treatment is conditional;</li><li>de-duplicated across treatments;</li><li>never a dose.</li></ul> |
| Fertilizer recommendation — data model | The latest structure has 5 tables and 26 columns. `recommendation_type` has been **removed** from `fertilizer_recommendations`. One parent recommendation holds both kinds of nutrient rows in `fertilizer_recommendation_nutrients`: <ul><li>**General:** `soil_status = general`, `soil_test_standard_code = NULL`;</li><li>**Soil Test Based:** `soil_status` = low / medium / high / very_high / deficient / sufficient …, plus a compatible `soil_test_standard_code`.</li></ul>This **replaces** the SRS's older `recommendation_type`-based workflow (General plan vs Soil Test Based plan). |
| Fertilizer recommendation — choosing the parent | Find the applicable **verified + active** parent for the crop cycle by crop, variety, season, region (district) and irrigation. The unique most-specific record wins (SRS FR-06/07). An ambiguous overlap means "unavailable: conflicting recommendations". |
| Fertilizer recommendation — choosing nutrient rows | **No compatible soil lab test:** use the General rows and show the fertilizer-use warning.<br>**Compatible soil lab test:** for each nutrient with Soil Test Based rows: <ol><li>classify the nutrient's confirmed lab value with `config/soil_test_standards.php`, using **that row's own `soil_test_standard_code`**;</li><li>use the row whose `soil_status` matches;</li><li>basis is "soil test".</li></ol>A nutrient that is not tested, not confirmed, not compatible or unclassified, or that has no matching status row: <ul><li>show its General row **separately, labelled General, with the warning**;</li><li>if there is no General row either, show "not available" with the reason.</li></ul>**Never add, average or combine General and Soil Test Based quantities.** One nutrient shows one basis. Explicit zero means "none needed"; a missing row is not zero. |
| Quantities shown | Only the stored approved `recommended_quantity` + `unit_code` per `area_unit_code` for each nutrient, exactly as approved. <ul><li>A total for the farmer's crop area only if an existing approved area-unit conversion is found in Step 0, using `farm_crop_cycles.cultivated_area`/`area_unit` (never the whole farm area).</li><li>Product quantities, cost and plan saving are **not part of this task**; show "Product amount and cost: not available yet".</li></ul> |
| Fertilizer warning | Shown whenever any nutrient uses its General row, which includes the no-test case. The text comes from SRS §18: "No soil laboratory test is available…" / "मिट्टी की लैब जांच उपलब्ध नहीं है। खाद की सलाह सामान्य फसल अनुशंसा पर आधारित है…". When the test is present but some nutrients are general, use a variant that names those nutrients. |
| No crop context | Farm-only report: findings and treatments are shown. The fertilizer section says "Select a crop to see crop fertilizer guidance". |
| Top section "क्या करना है?" | Built by the backend from the **same report data**, with no new tables or calculations. It holds 4 plain questions and answers (section 5). |
| Revisions | Keep the v2 behaviour: immutable revisions, Update report, "already up to date". New evidence (a new completed assessment or a newly confirmed test) makes `newer_evidence_available: true`. The farmer's **Update report** (or the frontend right after a confirm) creates the new revision; the old one is kept (SRS RP-05). GET never writes. |

## 3a. Worked example (from the product owner)

Wheat recommendation **101**. Every row has its own approved `recommended_quantity`, `unit_code` and `area_unit_code`.

| recommendation | nutrient | soil_status | soil_test_standard_code |
|---|---|---|---|
| 101 | N | general | NULL |
| 101 | N | low | n_v1 |
| 101 | N | medium | n_v1 |
| 101 | N | high | n_v1 |
| 101 | P | general | NULL |
| 101 | P | low | p_v1 |
| 101 | P | medium | p_v1 |
| 101 | P | high | p_v1 |

Expected result:

| Farmer's evidence | N shown | P shown | Warning |
|---|---|---|---|
| No soil test | N general | P general | Yes |
| Test: N confirmed, classified **low** by `n_v1`; P not tested | N low (basis: soil test) | P general, in the separate General group | Yes (partial: names P) |
| Test: N **medium**, P **high**, both confirmed and compatible | N medium | P high | No (unless another nutrient falls back to General) |
| N measured but not confirmed, or unit/basis/method not compatible with `n_v1`, or a qualified value crossing a boundary | N general + reason "could not compare" | as per its own data | Yes |
| N classified as a status with no row (for example `very_high`) | N general + reason "no recommendation for this level" | as per its own data | Yes |

Each nutrient shows **one** row. A General quantity is never added to a soil-test quantity.

## 3b. Prototype v5 mapping

The prototype `soil-health-report-prototype-v5.html` shows five cases. The JSON examples in your final report must cover each one:

| Prototype case | What the API must produce |
|---|---|
| Assessment only | <ul><li>yellow status;</li><li>assessment answers, lab "not tested";</li><li>suspected/reported findings;</li><li>conditional treatments (liming, salt washing) in the treatments section and in Q4, not in Q3;</li><li>all nutrients from General rows + the full warning;</li><li>treatment products marked "only after a soil test".</li></ul> |
| Soil test only | <ul><li>red status;</li><li>assessment "not done";</li><li>lab tiles with words, including one "cannot be compared" (unit mismatch);</li><li>lab_supported findings;</li><li>soil-test rows per nutrient, no warning;</li><li>a nutrient with no rows → "not available".</li></ul> |
| Both | combined findings, the "not confirmed by your soil test" line (salinity reported, EC normal). |
| Both — test partly usable | <ul><li>one nutrient unconfirmed (`confirmed_at` NULL) and one with an unknown method → both shown in the separate **General** group with reasons + the partial warning;</li><li>the other nutrients stay soil-test based.</li></ul> |
| Neither | grey status, the report shell, General rows + warning, the invite to assess. |

Each treatment-related product carries `conditional: true` only when **every** treatment that links it is conditional.

## 4. Report response — order

The full report keeps all existing v2 fields and adds two blocks:

```
summary   — the "क्या करना है?" top section (4 questions)
sections  — the 8 SRS sections, in order:
  1 header           farm, crop, variety, season, district, crop area (+unit), generated date, evidence dates
  2 basis            assessment_only | lab_only | combined | limited; one plain sentence; add/review lab is optional
  3 soil_condition   six assessment categories (answers or "not answered/unknown")
                     + lab parameter cards: value_label, status word, light, or not_tested / pending / unclassified + reason
  4 problems         findings: name, evidence label, short explanation, priority; expandable details
                     + not_confirmed list
  5 treatments       grouped by problem: group label, name, short text, timing, conditional / expert flags,
                     guidance, precautions, images, linked products
  6 fertilizer       basis badge(s), warning, recommendation rows per nutrient, unavailable nutrients + reasons,
                     treatment-related products (dedup), product amount/cost "not available yet"
  7 next_actions     capability flags + labels: add_soil_test (optional), review_soil_test, new_assessment,
                     update_report, ask_expert
  8 technical        original measurements, units, basis, method, standard codes, matched rule ids/versions,
                     recommendation id, sources, generated time; collapsed by default (UI)
```

Each section always exists. An empty section has an `empty_state: {en, hi}` reason instead of being removed.

## 5. The 4 summary questions (from existing report data only)

`summary.questions[]`. Each entry has a `key`, a `question {en, hi}` and an `answer` built from the report's own sections:

| key | Question | Answer content |
|---|---|---|
| `soil_status` | "मेरी मिट्टी कैसी है?" / "How is my soil?" | `light` (red/yellow/green/grey) + `status_label` + the basis sentence. Rule: <ul><li>grey "अभी पता नहीं / Not known yet": no assessment and no usable test;</li><li>green "कोई समस्या नहीं मिली": no findings (with "not a guarantee of healthy soil");</li><li>red "जल्दी ध्यान दें": any `lab_supported` finding with high/critical priority;</li><li>yellow "थोड़ी देखभाल चाहिए": everything else.</li></ul> |
| `problems` | "मिट्टी में क्या समस्या मिली?" / "What problems were found?" | Up to 3 findings (name + evidence label + light) + `more_count`. With no evidence: "अभी पता नहीं चल सकता। मिट्टी का आकलन करें।" With evidence and no findings: "आपकी जानकारी से कोई समस्या नहीं मिली।" |
| `what_when` | "मुझे क्या करना है और कब?" / "What should I do, and when?" | Up to 4 **tasks**: non-conditional treatments, de-duplicated, ordered by plan column (now → before sowing → … → when needed), then days, then finding order. Each task has the treatment `name`, `timing_label`, "for: problem names" and `treatment_id` (to open its details) + `more_count`. Empty text: "पहले मिट्टी का आकलन करें।" (no evidence) or "अभी कोई काम ज़रूरी नहीं। नीचे खाद की सलाह देखें।" |
| `take_care` | "किस बात का ध्यान रखें?" / "What should I be careful about?" | Short lines, only those that apply: <ul><li>the fertilizer warning;</li><li>"Do these only after a soil test: …" (the conditional treatment names);</li><li>"Ask an expert first: …";</li><li>"Your soil test of {date} is {age} old" when relevant.</li></ul> |

Also: `summary.title {en, hi}` = "क्या करना है?" / "What to do?", and `summary.listen_text {en, hi}` (the 4 answers in short spoken form).

## 6. Existing fields → where the farmer sees them (no new fields)

| Existing field | Where it appears |
|---|---|
| problem `name` | summary Q2, problems section, "for:" lines |
| problem `short_description` | problems section (first line) |
| problem `description`, `possible_causes`, `crop_impact`, `identification_signs`, `confirmation_guidance` | problems section → expanded details |
| treatment `name` | summary Q3 task, treatments section card title |
| treatment `short_description` | task card one-liner, treatment card |
| treatment `application_guidance` | the "How to do it" view (keep the admin's line breaks; no parsing or splitting) |
| treatment `precautions` | "How to do it" → "Take care" box; treatment details |
| treatment `benefits`, `description`, `expected_improvement` | treatment details |
| fertilizer master name/image/translation | treatment-related products, fertilizer section |

If a farmer-facing need cannot be met with these fields, write it in the final report with the reason. **Do not add a field.**

## 7. Texts

Add the keys to the existing `lang/en|hi/soil_report.php`:
- `summary.*` (the title, the 4 questions, the status labels, the no-finding text, the take-care lines);
- `basis.*`;
- `sections.*.title` and `empty_state`;
- `soil_condition.not_tested|pending|unclassified.*` (reasons);
- `fertilizer.warning`, `fertilizer.warning_partial`, `fertilizer.basis.general|soil_test`, `fertilizer.unavailable.*`, `fertilizer.product_amount_unavailable`, `fertilizer.select_crop`;
- `treatments.conditional`, `treatments.expert`;
- `newer_evidence`.

Use the SRS wording for the warning. List every new Hindi string in the final report for the product owner to review.

## 8. Tests

1. **Assessment only:**
   - all 8 sections plus the summary are present;
   - the fertilizer section uses the general rows with the warning;
   - conditional treatments are visible and not in the tasks;
   - treatment products are shown and marked conditional;
   - no lab gate or error.
2. **Lab only:** assessment shown as "not completed"; lab_supported findings; status rows used per nutrient where classified; others general with the partial warning.
3. **Combined:** per-finding basis; not-confirmed moves a finding; an Unknown lab rule does not.
4. **Neither:** the report shell with general guidance and the invite.
5. **Classification:**
   - boundaries and operators;
   - qualified values;
   - an empty range;
   - wrong unit, basis or method;
   - an unconfirmed result is excluded;
   - ambiguity between v1 and v2;
   - missing ≠ zero.
6. **Fertilizer matching:**
   - the unique most-specific parent;
   - an ambiguous overlap → unavailable;
   - no test → General rows + warning;
   - with a test → status row by the row's standard code;
   - an untested or uncompatible nutrient → its General row shown separately + warning;
   - never summed with a soil-test row;
   - explicit zero;
   - no crop context;
   - an area total only when an approved conversion exists;
   - no code path uses `recommendation_type`.
7. **Summary:** the light rule; task order and de-duplication; the limits (3 problems, 4 tasks); the take-care lines; `listen_text`.
8. **Revisions:** `newer_evidence_available` after a new assessment or confirmed test; Update report creates a revision and keeps the old one; GET never writes.
9. **Regression:** ownership 404s; no quantities beyond approved nutrient rows; all existing Soil Report, Soil Test, Rules and Fertilizer Recommendation tests pass.

## 9. Final report

Add a **v3** section to `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md` and paste it into your final message. It contains:
- the Step 0 findings;
- any approved migration;
- the routes;
- full JSON examples for assessment-only, lab-only, combined and neither;
- the summary block;
- the lang keys and new Hindi strings;
- the test results;
- the open questions (freshness, v1/v2 ambiguity, area conversion, product allocation).
