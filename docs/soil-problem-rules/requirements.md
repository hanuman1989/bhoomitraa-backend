# Bhoomitraa – Soil Problem Rules Requirements v1.0

Dec 5, 2026 · @Hanuman

## Decision summary

The `soil_problem_rules` approach is correct and is kept: one table, one rule per row, group-based AND/OR conditions stored as JSON, built visually by the admin. This document finalises it with fixes to the supplied requirement (section 3), exact evaluation and evidence semantics (sections 4–5) and management tools for large catalogues (section 7).

| Topic | Decision |
| --- | --- |
| Table | `soil_problem_rules`, 13 columns, unchanged. No pivot table, no rule-condition table, no rule code. |
| Conditions | JSON, two levels: root `match` joins groups; each group `match` joins its conditions. `all` = AND, `any` = OR. |
| Who decides | Admin authors and verifies rules. The backend evaluates them deterministically when the farmer saves Step 7. No AI. |
| Report | Generated automatically from verified, active rules, problems, mappings and treatments. Admin never writes an individual farmer report. |
| Version 1 scope | Assessment rules fully built. Soil Test and Combined rules keep the same contract; their UI waits for the approved lab interpretation registry. |
| Admin ease | Rules list with strong filters, a Coverage view, duplicate/template, a Test panel and authorised bulk publication (section 7). |
| Status defaults | New rule = `pending` + inactive. Only `verified` can be activated. |

The source specification remains *Soil Problem & Treatment SRS v1.1* (4 Dec 2026). Where this document is more specific about rules, this document applies.

## How it works

A rule says: *if the farmer's answers look like this, the soil may have this problem, with this strength of evidence.* The farmer never sees rules; they only see the report the rules produce.

**Three masters, three questions**

| Master | Question it answers | Example |
| --- | --- | --- |
| `soil_assessment_types` (existing) | What did the farmer observe? | Hard Soil, Surface Runoff, Subsoil Hardpan |
| `soil_problems` | What scientific problem could it be? | Soil Compaction |
| `soil_problem_rules` | Which observations together point to that problem? | Hard Soil AND (Surface Runoff OR Subsoil Hardpan) → Soil Compaction, Suspected |

**Admin side (done once, maintained over time)**

1. Create the scientific Soil Problem (for example Soil Compaction).
2. Open Soil Problem Rules, tick the observation cards that matter (Hard Soil, Surface Runoff, Subsoil Hardpan).
3. Click Create Rule. In the dialog, place cards into groups: “ALL of these” or “ANY of these”, and join the groups with AND or OR.
4. Pick the target problem and the evidence level; add the scientific source.
5. Save. The rule is Pending and Inactive.
6. A reviewer verifies it, then activates it. From now on it runs for every new farmer assessment.

**Farmer side (automatic)**

1. Farmer completes the 7-step assessment and clicks Save.
2. The backend reads the saved answers and turns each option into True, False or Unknown (section 4).
3. Every verified, active rule is checked. A rule that comes out True produces a finding.
4. Findings for the same problem are merged into one, keeping every matching rule as proof.
5. Each finding looks up its verified treatments through `soil_problem_treatments`.
6. The report is assembled in English and Hindi and stored as a snapshot.

**Worked example** (answers from the Review & Save screenshot: Loam, Light Brown, Surface Runoff, Average, Dry; problems Hard Soil, White Surface Deposits, Waterlogging, Excessive Stickiness, Subsoil Hardpan)

| Rule (illustrative, unverified) | Result | Finding |
| --- | --- | --- |
| Hard Soil AND (Surface Runoff OR Subsoil Hardpan) | True | Soil Compaction — Suspected |
| Waterlogging AND Subsoil Hardpan | True | Poor Drainage — Suspected |
| White Surface Deposits | True | Soil Salinity — Suspected (recommend soil + water test) |
| Waterlogging (Soil Problems) OR Waterlogged (Moisture) | True | Waterlogging — Reported |
| (Sand OR Loamy Sand) AND Dries Very Quickly | False | none |

Nothing in this example creates a nutrient, pH or organic-carbon finding: those need a verified soil test.

## Review of the supplied requirement

The supplied *Soil Problem Rules Management* text is sound in structure and should be kept. These items must be corrected before implementation.

| # | Supplied text | Problem | Decision |
| --- | --- | --- | --- |
| 1 | Reuse `farmer_soil_assessments` and `farmer_soil_assessment_results` | Soil Assessment SRS v2 names `farm_soil_profiles` + `farm_soil_assessments`, storing texture/colour/water as `VARCHAR(30)` and problems as JSON codes; the old dump has `farm_crop_soil_assessments`. Rules store `soil_assessment_type_id`. | Inspect the live tables first. The evaluator reads answers through one adapter that returns option IDs per category. If answers are stored as codes, map code → ID through `soil_assessment_types` (a stable key column must exist there). |
| 2 | Examples “Poor Crop Growth”, “Dry Soil”, “Poor Crop Performance” | These options do not exist. | Use real options: Poor, Slow Growth, Dry. |
| 3 | Treatment eligibility uses “Treatment Setup Status” | No such column in the v1.1 schema. | Remove. Eligibility = verified + active treatment and mapping, allowed evidence, requirements. |
| 4 | Admin freely chooses evidence status | An assessment-only rule could be saved as Lab Supported; a long AND chain could be saved as Reported. | Evidence is restricted by input type and expression shape (section 5). |
| 5 | “Determine the strongest evidence” | Order not defined. | Precedence lab\_supported > reported > suspected; all matched evidence kept (section 5). |
| 6 | Special options must not be positive proof | Behaviour of Other, Don't Know, Unknown, No Problem and skipped questions per category not defined. | Exact True/False/Unknown table (section 4). |
| 7 | Unknown outcome mentioned | Not passed to the report. | Evaluator returns a “not evaluated” list so the report can say which skipped questions would improve it. |
| 8 | `previous_rule_id` “subject to approval” | Edit policy unclear. | Unverified rules are edited in place; any change to a verified rule creates a new revision (section 10). |
| 9 | No duplicate check | Two admins can save the same logic twice. | Backend blocks an equivalent active or pending rule for the same problem. |
| 10 | No bulk or coverage tools | With 41 problems and 54 treatments, gaps are invisible. | Coverage view, filters, duplicate, bulk publication (section 7). |
| 11 | Soil Test / Combined UI | Lab registry and standards are not approved. | Keep JSON contract and validation; ship the lab selector later. |

Everything else in the supplied text — separate sidebar link, expanded accordions, card selection, right panel, dialog-only builder, preview with brackets, multiple rules per problem, deterministic evaluation, no AI — is confirmed.

## Answer evaluation

Every condition is one option ID. Before rules run, the backend gives each option one of three values from the saved Step 7 answers: **True** (selected), **False** (a known answer excludes it) or **Unknown** (no usable answer). Only a rule that ends True creates a finding.

| Category | Farmer's saved answer | Listed options become |
| --- | --- | --- |
| Single-select (Soil Type, Colour, Water Behaviour, Crop Performance, Moisture) | A real option | That option True, all others False |
| Single-select | Other | All Unknown |
| Single-select | Don't Know / Unknown / skipped | All Unknown |
| Soil Problems (multi-select) | One or more real problems | Selected True, unselected False |
| Soil Problems | Other only, or Other with real problems | Real selections True, all other listed False |
| Soil Problems | No Problem | All False |
| Soil Problems | Don't Know / skipped | All Unknown |

**Combining values**

| Join | True when | False when | Otherwise |
| --- | --- | --- | --- |
| ALL (AND) | every condition True | any condition False | Unknown |
| ANY (OR) | any condition True | every condition False | Unknown |

The same rule applies at group level and root level. Examples for *Hard Soil AND (Surface Runoff OR Subsoil Hardpan)*: Hard Soil True + Runoff True + Hardpan False → True; Hard Soil True + Water Behaviour skipped + Hardpan False → Unknown, no finding.

**Rules about which answers count**

- Only the saved, completed assessment is used — never the wizard's in-progress state.
- “Use Previous Answer” and “Still the same” count as answers, because they are saved into the new assessment.
- Soil Moisture describes now. Waterlogging under Soil Problems can describe another time or patch; the two never cancel each other.
- Answers from another farm, another crop area or an old assessment are never merged in.
- Other, Don't Know, Unknown and No Problem cannot be placed in a rule (validation, section 9).

## Evidence status

Evidence tells the farmer how sure the finding is; the backend limits which evidence a rule may claim so that an admin cannot overstate it.

| Evidence | Farmer label (EN / HI) | Allowed input type | Allowed expression shape |
| --- | --- | --- | --- |
| `reported` | Reported by you / आपके द्वारा बताया गया | assessment | One condition, or one ANY group of direct observations of the same problem (Waterlogging OR Waterlogged). No AND. |
| `suspected` | Possible / संभावित | assessment, combined | Any valid expression. |
| `lab_supported` | Supported by soil test / मिट्टी जांच से पुष्टि | soil\_test, combined | Every way the expression can be True must include a True lab condition. |

**Lab-supported check for combined rules.** On save, the backend sets every lab condition to False and evaluates the expression. If it can still be True, the rule is rejected as Lab Supported and the admin is told to choose Suspected or restructure it. Example: *White Deposits AND EC = high* passes; *White Deposits OR EC = high* fails.

**Merging findings**

- One finding per `soil_problem_id`, however many rules match.
- The finding keeps every matched rule: ID, version, evidence and the True options that caused it.
- Display evidence = the highest present: lab\_supported, then reported, then suspected.
- Treatment eligibility checks `allowed_evidence` against all evidence present, not only the displayed one.

Rule verification (pending, verified…) is a different thing from evidence: a verified rule can still only produce a Suspected finding.

## Table and conditions contract

No schema change is proposed: `soil_problem_rules` stays at 13 columns exactly as in SRS v1.1 section 12.

| Column | Type | Null | Default | Rule |
| --- | --- | --- | --- | --- |
| id | BIGINT UNSIGNED | No | AUTO\_INCREMENT | PK |
| soil\_problem\_id | BIGINT UNSIGNED | No | — | FK soil\_problems.id, RESTRICT |
| input\_type | VARCHAR(20) | No | — | assessment, soil\_test, combined |
| conditions | JSON | No | — | Grouped expression below; server-generated and validated |
| evidence\_status | VARCHAR(30) | No | suspected | reported, suspected, lab\_supported (section 5) |
| source\_id | BIGINT UNSIGNED | Yes | NULL | FK knowledge\_sources.id, RESTRICT; required before verification |
| source\_reference | VARCHAR(500) | Yes | NULL | Chapter, page or guideline |
| version | SMALLINT UNSIGNED | No | 1 | Revision number in a lineage |
| previous\_rule\_id | BIGINT UNSIGNED | Yes | NULL | FK self, RESTRICT, UNIQUE when not null |
| verification\_status | VARCHAR(20) | No | pending | pending, verified, rejected, outdated |
| is\_active | BOOLEAN | No | false | Only verified may be true |
| created\_at / updated\_at | DATETIME(6) | No | — | Application managed |

Indexes: `(soil_problem_id, is_active)`, `(input_type, verification_status, is_active)`, UNIQUE `previous_rule_id`. The live snapshot is MariaDB 10.4, where JSON is LONGTEXT with a validity check; test there and on MySQL 8.4.

**Conditions JSON**

```json
{
  "match": "all",
  "groups": [
    { "match": "all", "conditions": [ { "source": "assessment", "soil_assessment_type_id": 6 } ] },
    { "match": "any", "conditions": [
        { "source": "assessment", "soil_assessment_type_id": 3 },
        { "source": "assessment", "soil_assessment_type_id": 10 } ] }
  ]
}
```

IDs are illustrative (6 = Hard Soil, 3 = Surface Runoff, 10 = Subsoil Hardpan).

| Key | Allowed |
| --- | --- |
| root `match` | `all` or `any` |
| `groups` | 1 to 5 groups (proposed limit) |
| group `match` | `all` or `any` |
| `conditions` | 1 to 10 per group, 20 per rule (proposed limits) |
| assessment leaf | `source: assessment`, `soil_assessment_type_id` (positive, existing, evidentiary option) |
| lab leaf (later) | `source: soil_test`, `parameter_code`, `operator: equals`, `value` from the approved interpretation registry |
| anything else | Rejected |

The backend stores what the admin arranged, in that order, so the dialog reloads exactly. For duplicate detection it also computes a normalised form in memory (sorted IDs inside each group, sorted groups); that form is not stored. Searching rules by option (“rules using Hard Soil”) runs over the JSON in the application or with `JSON_CONTAINS`; rule counts are in the hundreds, so no extra index table is needed.

## Admin Rules Manager

The Soil Problem Rules page has three tabs on one route, so an admin with 41 problems, 54 treatments and a growing rule set can find gaps and act on them without opening records one by one. Sidebar stays: Soil Management → Soil Assessment Types, Soil Problems, Soil Problem Rules, Soil Treatments.

| Tab | Purpose | Default for |
| --- | --- | --- |
| Rules | Search, filter, view, edit, verify, activate | Returning admins |
| Build | Card selector + Create Rule dialog (supplied layout) | Creating rules |
| Coverage | Shows what is missing and links straight to the fix | Content planning and review |

### Rules tab

Columns: Problem (thumbnail + EN/HI name), Condition (readable chips with AND/OR and brackets), Input type, Evidence, Version, Verification badge, Active toggle, Updated, Actions (view, edit, duplicate, verify, activate/deactivate, delete when allowed).

Filters, all server-side with pagination:

- Search by problem name (EN or HI).
- Problem, problem type, input type, evidence, verification status, active status.
- **Uses option**: pick one or more assessment options → rules containing them.
- **Needs attention**: rules whose problem, option or source has become inactive, rejected or outdated.
- Filters and page size are remembered per admin in browser storage (UI preference only).

The Soil Problems listing gets a kebab action **Rules (n)** that opens this tab filtered to that problem. No second rule manager is created.

### Build tab

As supplied: six default-expanded accordions of option cards, multi-select across and within categories, sticky right panel with grouped selections, Remove, Clear, Create Rule. Additions:

- A search box that filters cards by EN/HI title across all categories.
- A small badge on each card: number of active rules using that option.
- Other, Don't Know, Unknown and No Problem cards are shown dimmed and cannot be selected.

### Coverage tab

Five panels, each a short list with a one-click fix:

| Panel | Shows | Fix button |
| --- | --- | --- |
| Problems without an active rule | Active verified problems that no active rule can ever find | Create rule (dialog opens with the problem chosen) |
| Findings with no action | Problems with active rules but no active verified treatment mapping | Open treatment mapping |
| Unused options | Evidentiary assessment options used by no rule | Start rule with this option |
| Waiting for verification | Pending rules and revisions, oldest first | Review |
| Broken references | Rules pointing to inactive or deleted options, inactive problems, invalid sources | Edit rule |

### Speed tools

1. **Duplicate** — copies a rule into the dialog as a new Pending rule; the admin changes one option and saves.
2. **Create from problem** — from Coverage or the Soil Problems listing; the dialog opens with the problem pre-selected and an *Add options* drawer (the same cards) to pick conditions.
3. **Test panel** — a mock farmer form (single-select enforced, Soil Problems multi-select). Shows which rules end True, False or Unknown, for active and pending rules, and the findings the report would contain. Labelled “logic test, not scientific verification”.
4. **Bulk publication** — a *Select* mode on the Rules tab (off by default, so the list has no permanent checkbox column) for authorised reviewers: Verify, Activate, Deactivate, Mark outdated, with a confirmation listing every rule. Activation still rejects any unverified rule individually.
5. **Duplicate warning** — saving a rule whose normalised logic equals another pending or active rule for the same problem is blocked with a link to the existing rule.
6. **Starter import (phase 2)** — upload a CSV of candidate rules by problem slug and option key; dry run first, then rules are created Pending and Inactive. Useful for loading the SRS section 26 candidates once.

### Selecting from large masters

Wherever a problem, treatment, source or fertilizer is chosen (rule dialog, mappings), use one searchable server-side combobox: thumbnail, EN/HI name, type, verification badge, type filter, and the five most recently used items on top.

## Rule Builder dialog

One reusable dialog serves Create, Edit, Duplicate and Create-from-problem. The admin never sees JSON; the dialog speaks in “ALL of these” and “ANY of these”.

| Order | Section | Behaviour |
| --- | --- | --- |
| 1 | Soil Problem\* | Searchable combobox (section 7). Shows image, EN/HI name, type, status. Inactive or unverified problems can be chosen for drafting but block activation. |
| 2 | Conditions | Selected cards start in Group 1. Each group has a header switch **ALL of these / ANY of these**. Between groups a switch **AND / OR**. Cards move between groups by drag or a “Move to group” menu (keyboard accessible). *+ Add group*, remove card, remove empty group. *Add options* opens the card drawer. |
| 3 | Not used | A tray of selected cards not placed in any group. They are excluded from the saved rule and shown so nothing is silently dropped. |
| 4 | Evidence\* | Only values allowed for the current shape are enabled (section 5), with a one-line reason on disabled ones. |
| 5 | Source | Knowledge source combobox + source reference. Optional to save, required to verify. |
| 6 | Preview | Live sentence with brackets, e.g. *IF Hard Soil AND (Surface Runoff OR Subsoil Hardpan) THEN Soil Compaction — Suspected*, in English and Hindi. |
| 7 | Try it | Collapsible Test panel (section 7) bound to this unsaved rule. |
| 8 | Status | Read-only badges: Pending, Inactive, version. Reviewer-only controls appear for authorised admins after save. |

Footer: Cancel (asks to confirm if changed) and **Save Rule** (indigo). A failed save keeps every input and shows field-level errors. After a successful save the selection on the Build tab is cleared and the Rules tab refreshes.

Input type is inferred, not chosen: only assessment leaves → `assessment`; only lab leaves → `soil_test`; both → `combined`. This removes one field the admin could get wrong.

## Validation

All checks run in the Laravel FormRequest and rule service; the frontend repeats the simple ones only for faster feedback.

| Check | Rejected example | Message |
| --- | --- | --- |
| Problem exists | Deleted problem ID | Choose an existing soil problem. |
| Shape and keys | Unknown key, `match: "not"`, empty group | Rule structure is invalid. |
| Limits | 6 groups, 25 conditions | Too many groups or conditions. |
| Option exists and is evidentiary | Don't Know, No Problem, Other, Unknown | This option cannot be used as evidence. |
| Same option twice | Hard Soil in two places | Hard Soil is used more than once. |
| Impossible AND (single-select) | Loam AND Sand, in one ALL group or in two groups joined by AND | A farmer can choose only one Soil Type. |
| Whole expression satisfiable | (Loam) AND (Sand OR Clay) | This rule can never match. |
| Valid alternatives kept | Loam OR Sand; Hard Soil AND Subsoil Hardpan | Accepted |
| Evidence vs shape | AND rule saved as Reported; assessment rule as Lab Supported | Evidence not allowed for this rule (section 5). |
| Duplicate logic | Same normalised logic, same problem, pending or active | An identical rule already exists: #id. |
| Lab leaf (later) | Unregistered parameter, raw number, operator other than equals | Unsupported laboratory condition. |

Satisfiability is checked by brute force over the referenced options: with at most 20 conditions and single-select categories this is small and exact. Category is always read from `soil_assessment_types`, never trusted from the request.

## Verification, activation and revisions

A rule runs for farmers only when it, its problem and its source are all valid; any edit to a verified rule creates a new revision so past reports stay explainable.

**Runs in analysis only when:** rule verified + active; problem verified + active; every referenced option still exists and is evidentiary; source present and not outdated.

| Current state | Edit behaviour |
| --- | --- |
| Pending or rejected (never verified) | Edited in place; stays Pending; version unchanged |
| Verified (active or inactive) | Save creates a new row: version + 1, `previous_rule_id` = old ID, Pending, Inactive. The old row keeps running. |
| Outdated | Read-only; Duplicate to start again |

**Activating a revision** happens in one transaction with a row lock: activate the new row, deactivate its predecessor. Only one row per lineage may be active; a second revision of the same predecessor is blocked by the UNIQUE `previous_rule_id`.

| Action | Who (proposed ability) | Notes |
| --- | --- | --- |
| Create, edit, duplicate, test | `soil-rules.manage` |  |
| Verify, reject, mark outdated | `soil-rules.verify` | Reason required for reject and outdated; stored through the existing audit mechanism |
| Activate, deactivate | `soil-rules.verify` | Activation needs Verified |
| Delete | `soil-rules.manage` | Only never-verified rules not referenced by any report snapshot; otherwise deactivate |

Deactivating a problem or option does not edit rules; affected rules appear under *Needs attention* and stop running. Historical reports keep their stored snapshot.

## Evaluator and report hand-off

`SoilProblemRuleEvaluator` only identifies problems; treatments, fertilizers and report wording belong to `SoilTreatmentService` and `SoilReportService` (names proposed).

1. `SoilAssessmentAnswerAdapter` loads the saved assessment for the authorised farm and returns, per category, `answered | unknown` plus option IDs.
2. The evaluator converts answers to True/False/Unknown (section 4).
3. It loads eligible rules once per request, cached and cleared whenever a rule, problem or option changes publication state.
4. It evaluates each rule and merges True results per problem (section 5).
5. It returns the result below; the report service stores it inside the report snapshot.

```json
{
  "engine_version": "1",
  "basis": "assessment",
  "findings": [
    {
      "soil_problem_id": 1,
      "display_evidence": "suspected",
      "evidence": ["suspected"],
      "matched_rules": [{ "rule_id": 501, "version": 1, "evidence": "suspected" }],
      "supporting_option_ids": [6, 3, 10]
    }
  ],
  "not_evaluated": [
    { "rule_id": 512, "soil_problem_id": 11, "missing_categories": ["water_behavior"] }
  ]
}
```

The report turns `not_evaluated` into one short line per missing category (“Answer Water Behaviour for a fuller report”), never into a problem name. An empty `findings` list is shown as “No problems found from your answers” plus the limits, never “healthy soil”. Generation failure never rolls back the saved assessment; it retries idempotently.

## Proposed API

Routes are proposals; align names, envelopes and middleware with the actual `routes/api.php` before coding.

| Method | Route | Purpose |
| --- | --- | --- |
| GET | `/api/admin/soil-problem-rules` | List with filters: q, problem, problem\_type, input\_type, evidence, verification, active, uses\_option\[\], needs\_attention, page |
| GET | `/api/admin/soil-problem-rules/{id}` | Detail with readable expression, revisions and resolved option cards |
| POST | `/api/admin/soil-problem-rules` | Create (Pending, Inactive) |
| PUT | `/api/admin/soil-problem-rules/{id}` | Edit in place or create revision; response says which, with the new ID |
| POST | `/api/admin/soil-problem-rules/{id}/verification` | `{status, reason}` — verified, rejected, outdated |
| POST | `/api/admin/soil-problem-rules/{id}/activation` | `{active: true or false}`; replaces predecessor atomically |
| DELETE | `/api/admin/soil-problem-rules/{id}` | Guarded delete |
| POST | `/api/admin/soil-problem-rules/bulk` | `{action, ids[]}`; per-ID result list |
| POST | `/api/admin/soil-problem-rules/test` | `{conditions or rule_ids, answers}` → True/False/Unknown per rule and resulting findings |
| GET | `/api/admin/soil-problem-rules/builder-options` | Six categories, options, images, EN/HI titles, evidentiary flag, usage counts |
| GET | `/api/admin/soil-problem-rules/coverage` | The five Coverage panels |

All write routes use transactions, optimistic `updated_at` checks (409 on stale edit) and return field-level 422 errors.

## Acceptance criteria

The 30 criteria in the supplied requirement stay in force; these are added.

| ID | Scenario | Expected |
| --- | --- | --- |
| AC-R-01 | Water Behaviour skipped; rule Hard Soil AND (Surface Runoff OR Subsoil Hardpan); Hard Soil True, Hardpan False | Unknown; no finding; rule listed in `not_evaluated` |
| AC-R-02 | Soil Problems = No Problem | Every Soil Problems leaf False |
| AC-R-03 | Soil Type = Other | Every Soil Type leaf Unknown |
| AC-R-04 | Save Loam AND Sand, or (Loam) AND (Sand OR Clay) | Rejected as impossible |
| AC-R-05 | Save Loam OR Sand; Hard Soil AND Subsoil Hardpan | Accepted |
| AC-R-06 | Save AND rule as Reported; assessment rule as Lab Supported; combined OR rule as Lab Supported | All rejected with reason |
| AC-R-07 | Two active rules for Soil Compaction both match | One finding, two matched rules, display evidence by precedence |
| AC-R-08 | Save a rule logically equal to an existing pending rule (groups in different order) | Blocked with link to existing rule |
| AC-R-09 | Edit a verified active rule | New Pending row, version + 1, old row still runs until new one is activated |
| AC-R-10 | Activate revision | Old row inactive in the same transaction; second concurrent revision blocked |
| AC-R-11 | Deactivate an option used by a rule | Rule stops running and appears in Needs attention and Broken references |
| AC-R-12 | Coverage tab with a verified problem and no active rule | Problem listed; Create rule opens dialog with it pre-selected |
| AC-R-13 | Filter Uses option = Hard Soil | Only rules containing Hard Soil, paginated |
| AC-R-14 | Bulk Activate a mix of verified and pending rules | Verified activated; pending rejected per item with reason |
| AC-R-15 | Test panel with the Review & Save sample answers | Shows same results the farmer report would produce |
| AC-R-16 | Report generation fails after assessment save | Assessment kept; retry creates one report |

## Open decisions and checks before coding

- [ ] Confirm the live farmer assessment tables and how answers are stored (option IDs or codes), and that `soil_assessment_types` has a stable key per option.
- [ ] Confirm `soil_assessment_types` can mark evidentiary vs special options (Other, Don't Know, Unknown, No Problem); if no column exists, decide between a fixed key list in config or a minimal migration.
- [ ] Approve `previous_rule_id` and the revision policy in section 10.
- [ ] Approve the proposed limits: 5 groups, 10 conditions per group, 20 per rule.
- [ ] Name the admin abilities and who holds `soil-rules.verify`; decide whether a verifier may verify their own rule.
- [ ] Choose where reject/outdated reasons are stored (existing audit mechanism or deferred review design).
- [ ] Approve the starter rule set (SRS v1.1 section 26) after scientific review; nothing is activated before that.
- [ ] Define the `farmer_soil_reports` snapshot table and farmer report screen (separate specification).
- [ ] Defer the Soil Test and Combined selector until the lab interpretation registry and standards are approved.
- [ ] Check `composer.json` for the actual Laravel version before writing version-specific code.
