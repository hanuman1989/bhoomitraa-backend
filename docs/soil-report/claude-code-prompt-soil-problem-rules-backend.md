# Claude Code task (Backend): Soil Problem Rules Manager — Laravel Admin API

**Repo:** `bhoomitraa-backend` (Laravel REST API, Sanctum, separate admin guard).
**Run this first.** The frontend prompt depends on the API contract you publish at the end.

## 0. Goal

Build the admin API for **Soil Management → Soil Problem Rules**.

A rule says: *if the farmer's Soil Assessment answers look like this, the soil may have this Soil Problem, with this evidence.* The admin builds rules visually; the API stores them in `soil_problem_rules` as grouped AND/OR JSON, validates them, manages verification, activation and revisions, and reports coverage gaps.

This task delivers:
- `soil_problem_rules` table, model, policy.
- Admin CRUD, verification, activation, bulk publication, builder options, coverage.
- A **rule evaluator service** (deterministic, three-valued) with unit tests. It is used later by the farmer soil report; **do not build the report in this task**.

Reference documents (optional; this prompt is complete without them). If present, read them from `docs/soil-problem-rules/`:
- `requirements.md` (Bhoomitraa – Soil Problem Rules Requirements v1.0)
- `Soil Problem & Treatment SRS v1.1` sections 5–8, 12, 14, 26
If a file is missing, continue with this prompt; do not ask for it.

## 1. Ground rules (read first)

1. **Read before coding:** `AGENTS.md`, `CLAUDE.md` / project guideline files, and **one finished admin module end to end** — preferably Soil Problems or Crop Activity Templates (controller, FormRequests, Resources, policy/permission checks, routes, tests).
2. **Follow existing admin conventions exactly:** folders for admin controllers/requests/resources, route prefix and naming, admin guard and permission checks, response envelope, pagination shape, validation error format, enum style, migration style, Pest test style.
3. **Keep the code clean and easy to read:**
   - Thin controllers; one FormRequest per operation; explicit Resources.
   - Business rules in small, clearly named services.
   - No repository layers, event buses, new packages or generic base abstractions.
   - Short methods, early returns, comments only where a rule is not obvious.
4. **The backend owns all rules:** validation, evidence restrictions, input type, duplicate detection, revisions, activation and display text (expression EN/HI). The frontend never decides these.
5. **Never invent classes, routes, columns or helpers.** Verify them. If a name below differs from the real one, use the real one and say so.
6. **Do not change unrelated behaviour.** Farmer Soil Assessment, Soil Test, Soil Problems and other admin modules must keep working.
7. **Do not commit.**

## 2. Step 0 — investigate and post a plan (no code yet)

Inspect and report findings with a plan. **Wait for my OK.**

1. **Soil Problems master:** do `soil_problems` and `soil_problem_translations` exist (migrations, model, admin API)? Fields for type, image, verification, active. **If they don't exist, stop and report** — rules depend on them.
2. **Assessment options:** `soil_assessment_types` (+ translations): columns, category column/key, stable option key/code, image, sort, active flag. List the six categories and their real keys.
   - Is there a column that marks special options (Other, Don't Know, Unknown, No Problem)? If not, propose a **config list of special option keys** (no migration).
   - Which categories are single-select and which multi-select (Soil Problems)? Where is this defined?
3. **Farmer answer storage:** saved assessments are in `farmer_soil_assessments` and their selected answers in `farmer_soil_assessment_results`. Report their columns and how answers are stored (one row per selected `soil_assessment_type_id`, or codes), including skipped / Don't Know / No Problem. Report only — the evaluator input must match it. **Do not change these tables.**
4. **Knowledge sources:** `knowledge_sources` columns (title, active/verification), existing admin lookup endpoint.
5. **Treatment mapping:** do `soil_problem_treatments` / `soil_treatments` exist yet? (Coverage "Findings with no action" depends on it.)
6. **Admin authorization:** how abilities/permissions are defined and checked; whether a reviewer role exists; whether an audit/activity log mechanism exists (for reject/outdated reasons).
7. **Engine:** database engine and version in use (MariaDB 10.4 vs MySQL 8.4); how existing migrations declare JSON, BOOLEAN and DATETIME(6).
8. **Existing lookups/endpoints** for soil problems search and knowledge sources search that the rule dialog can reuse.

**The plan must list:** files to add/change, migration name, final routes and route names, permission names, how special options are identified, how coverage handles a missing treatment mapping table, and open questions.

## 3. Decisions already made (do not re-open)

| Topic | Decision |
|---|---|
| Table | One table `soil_problem_rules`, 13 columns (section 4). No pivot, no rule-condition table, no rule code, no translations table. |
| Conditions | JSON with exactly two levels: root `match` joins groups; each group `match` joins its conditions. `all` = AND, `any` = OR. |
| Input type | **Derived by the backend** from the leaves: only assessment → `assessment`; only soil_test → `soil_test`; both → `combined`. Client value is ignored. |
| Soil Test leaves | Contract supported, but **rejected in this phase** with a clear 422 message (`Soil test conditions are not available yet.`) until the lab interpretation registry is approved. |
| Evidence | Restricted by rule shape (section 6.4). |
| Defaults | New rule: `verification_status = pending`, `is_active = false`. Only `verified` can be activated. |
| Editing | Pending/rejected: edit in place (rejected returns to pending). Verified: creates a **new revision row**. Outdated: read-only (409). |
| Activation | One active row per lineage. Activating a revision deactivates its predecessor and marks it `outdated` in the same transaction. |
| Delete | Only `pending` or `rejected` rules. Others: deactivate instead (409). |
| Try it (admin test) | Computed in the frontend from the same truth table. **No test endpoint** in this phase. The backend evaluator is covered by unit tests with the same cases. |
| Farmer report | Out of scope. Only the evaluator service is built and unit-tested. |
| Admin language | Admin UI is English-only; API returns EN labels plus HI names/preview for display. |

## 4. Database (incremental migration in the registered admin/master path)

### 4.1 `soil_problem_rules` (13 columns)

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | BIGINT UNSIGNED | No | AI | PK |
| soil_problem_id | BIGINT UNSIGNED | No | — | FK soil_problems.id, RESTRICT |
| input_type | VARCHAR(20) | No | — | assessment, soil_test, combined |
| conditions | JSON | No | — | section 5 |
| evidence_status | VARCHAR(30) | No | suspected | reported, suspected, lab_supported |
| source_id | BIGINT UNSIGNED | Yes | NULL | FK knowledge_sources.id, RESTRICT |
| source_reference | VARCHAR(500) | Yes | NULL | chapter / pages |
| version | SMALLINT UNSIGNED | No | 1 | revision number |
| previous_rule_id | BIGINT UNSIGNED | Yes | NULL | FK self, RESTRICT; UNIQUE |
| verification_status | VARCHAR(20) | No | pending | pending, verified, rejected, outdated |
| is_active | BOOLEAN | No | false | |
| created_at / updated_at | DATETIME(6) | No | — | application managed |

**Indexes:** `(soil_problem_id, is_active)`, `(input_type, verification_status, is_active)`, UNIQUE `previous_rule_id`.

Follow the engine in use: on MariaDB 10.4, declare JSON the way existing migrations do (LONGTEXT + JSON validity check). Engine InnoDB, utf8mb4, existing collation.

### 4.2 Config `config/soil_problem_rules.php`

```php
return [
    'limits' => ['max_groups' => 5, 'max_conditions_per_group' => 10, 'max_conditions' => 20],
    'special_option_keys' => [/* fill from Step 0: other, dont_know, unknown, no_problem … */],
    'multi_select_categories' => [/* e.g. 'soil_problems' — real key from Step 0 */],
];
```

Use real keys from Step 0. If the table already has a reliable flag/column for special options or selection mode, use it and drop the config entry.

## 5. Conditions JSON contract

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

- Root keys: `match`, `groups` only. Group keys: `match`, `conditions` only.
- Assessment leaf keys: `source` = `assessment`, `soil_assessment_type_id` (positive int).
- Soil test leaf (reserved): `source` = `soil_test`, `parameter_code`, `operator` = `equals`, `value` — **rejected in this phase**.
- Store the structure exactly as the admin arranged it (order preserved) so the dialog reloads identically.

## 6. Services (small, focused, in the existing services folder)

### 6.1 `RuleConditionValidator`
Returns field-level errors (keys like `conditions.groups.1.conditions.0`). Checks, in order:
1. Shape and allowed keys; `match` ∈ {all, any}; non-empty groups and conditions.
2. Limits from config.
3. Each `soil_assessment_type_id` exists, is active, and is **not** a special option. Category is **read from the database**, never from the request.
4. No option used twice anywhere in the rule.
5. **Satisfiability:** brute-force all consistent farmer answers over the referenced options — for each single-select category choose one of its referenced options or "none"; for multi-select options try true/false. Reject if no assignment makes the expression true (`This rule can never match: a farmer can choose only one answer in {Category}.`). Valid OR alternatives (Loam OR Sand) must pass; Hard Soil AND Subsoil Hardpan must pass.
6. Soil test leaves → 422 (decision table).

### 6.2 `RuleConditionNormalizer`
Builds a **signature** for duplicate detection (not stored):
- A one-condition group's `match` is irrelevant → treat as `all`.
- If root is `all`, merge all one-condition groups into one `all` group; if root is `any`, merge them into one `any` group.
- Sort IDs inside groups and sort groups; if one group remains, the root is irrelevant.
So `(Hard Soil) AND (Subsoil Hardpan)` equals one ALL group `[Hard Soil, Subsoil Hardpan]`.

Duplicate rule: another rule for the **same soil problem**, status `pending` or (`verified` and active), with the same signature → 422 `An identical rule already exists: #{id}.` (exclude the rule being edited and its own lineage predecessor when creating a revision).

### 6.3 `RuleExpressionFormatter`
From conditions + option translations returns:
```json
{ "en": "Hard Soil AND (Surface Runoff OR Subsoil Hardpan)",
  "hi": "कठोर मिट्टी और (पानी सतह पर बह जाता है या मिट्टी के नीचे कठोर परत)",
  "tokens": [ {"type":"option","id":6,"label":"Hard Soil"}, {"type":"operator","value":"AND"},
              {"type":"bracket","value":"("}, … ] }
```
Brackets only around groups with more than one condition, and only when there is more than one group.

### 6.4 Evidence rules (inside the validator or a tiny `RuleEvidencePolicy`)
- `reported`: only `assessment` rules **without any AND** (no `all` group with ≥2 conditions, and not root `all` with ≥2 groups).
- `suspected`: any valid assessment or combined rule.
- `lab_supported`: only `soil_test`/`combined` where every true path contains a true lab leaf (check by setting all lab leaves false → expression must not be able to be true). In this phase lab leaves are rejected, so `lab_supported` is always 422 with `Lab Supported needs a soil test condition.`

### 6.5 `SoilProblemRuleRevisionService`
- `update(rule, data)`: pending/rejected → update in place, status `pending`, `is_active=false`; verified → create new row `version+1`, `previous_rule_id=rule.id`, pending, inactive; reject a second open revision of the same rule (UNIQUE `previous_rule_id` + friendly 409 `A pending revision of this rule already exists: #{id}.`); outdated → 409.
- Stale-write check: request carries the `updated_at` it loaded; mismatch → 409 with reload hint.
- `activate(rule)`: in a transaction with row locks — rule must be `verified`; its soil problem verified + active; no referenced option inactive/missing → else 422 with reason. Activate it; if `previous_rule_id` points to an active row, deactivate it and set `outdated`.
- `deactivate(rule)`: any status.
- `verify / reject / markOutdated`: verify only from pending and requires `source_id`; reject requires `reason`; outdated only from verified (also deactivates). Store reasons through the existing audit mechanism found in Step 0; if none exists, propose one in the plan — **do not add columns** without approval.

### 6.6 `SoilProblemRuleCoverageService`
Returns five lists for the Coverage tab:
1. `problems_without_active_rule`: verified + active soil problems with no **eligible** rule (eligible = verified, active, no broken reference), each with `pending_rule_count`.
2. `findings_without_action`: problems that have an eligible rule but no verified + active treatment mapping. If the mapping table does not exist yet, return `{ "available": false }` for this section.
3. `waiting_verification`: pending rules, oldest first, with expression.
4. `broken_references`: non-outdated, non-rejected rules referencing an inactive or deleted option, inactive problem, or inactive source — with a readable reason.
5. `unused_options`: active, non-special assessment options used by no non-outdated rule, with category.
Plus `counts` and `total_gaps` (= 1 + 2 + 3 + 4).

### 6.7 `SoilProblemRuleEvaluator` (for the future report; unit-tested now)
Input: normalized answers `{ category_key: { state: "answered"|"unknown", option_ids: [] } }`.
- Single-select: answered real option → that option true, others false; Other / Don't Know / Unknown / skipped → all unknown.
- Multi-select (Soil Problems): real selections true, unselected false; No Problem → all false; Don't Know / skipped → all unknown; Other with or without real selections → real selections true, others false.
- ALL: false if any false; true if all true; else unknown. ANY: true if any true; false if all false; else unknown. Same at root.
- Loads eligible rules only; one finding per `soil_problem_id`; keeps every matched rule (id, version, evidence) and the true option IDs; display evidence precedence lab_supported > reported > suspected; returns `not_evaluated` rules with missing category keys.
No database writes.

## 7. Routes (adapt prefix/names to existing admin routes; publish the final list)

Prefix example: `/api/admin/soil-problem-rules`

| Method | Path | Purpose |
|---|---|---|
| GET | `/` | List. Filters: `search` (problem name EN/HI), `soil_problem_id`, `problem_type`, `input_type`, `evidence_status`, `verification_status`, `is_active`, `uses_option_id[]`, `needs_attention`, `page`, `per_page`. Sort: updated_at desc, id desc. |
| GET | `/builder-options` | Six categories with options (id, key, name, name_hi, image_url, is_special, is_active, rule_count), selection mode, limits, evidence choices with EN/HI labels. |
| GET | `/coverage` | Section 6.6. |
| GET | `/{rule}` | Detail: Resource + resolved groups + revisions list (id, version, status, is_active). |
| POST | `/` | Create. |
| PUT | `/{rule}` | Update / new revision. Response includes `"mode": "updated"|"revision_created"` and the resulting rule. |
| POST | `/{rule}/verification` | `{ "status": "verified"|"rejected"|"outdated", "reason": "…" }` |
| POST | `/{rule}/activation` | `{ "is_active": true|false }` |
| POST | `/bulk` | `{ "action": "verify"|"activate"|"deactivate"|"outdated", "ids": [..] }` → per-id result list `{ id, ok, message }`; never all-or-nothing. |
| DELETE | `/{rule}` | Guarded delete. |

If no reusable lookup exists from Step 0, add two small lookups under the same prefix: `GET /problem-options?search=` (id, name, name_hi, type, image_url, verification_status, is_active) and `GET /source-options?search=`.

### 7.1 Create / update request

```json
{
  "soil_problem_id": 12,
  "conditions": { "match": "all", "groups": [ … ] },
  "evidence_status": "suspected",
  "source_id": 3,
  "source_reference": "Soil chapter, pp. 21–36",
  "updated_at": "2026-12-05T10:15:02.123456Z"   // update only
}
```

### 7.2 Rule resource

```json
{
  "id": 501, "version": 1, "previous_rule_id": null,
  "soil_problem": { "id": 12, "name": "Soil Compaction", "name_hi": "मिट्टी का संघनन", "type": "physical", "type_label": "Physical", "image_url": "…", "verification_status": "verified", "is_active": true },
  "input_type": "assessment", "input_type_label": "Soil Assessment",
  "conditions": { … as stored … },
  "groups": [ { "match": "all", "conditions": [ { "soil_assessment_type_id": 6, "category_key": "soil_problems", "category_label": "Soil Problems", "name": "Hard Soil", "name_hi": "कठोर मिट्टी", "image_url": "…", "is_active": true } ] } ],
  "expression": { "en": "…", "hi": "…", "tokens": [ … ] },
  "evidence_status": "suspected", "evidence_label": "Suspected", "evidence_label_hi": "संभावित",
  "source": { "id": 3, "title": "RBSE Class 11 Krishi Vigyan" }, "source_reference": "…",
  "verification_status": "pending", "verification_label": "Pending", "is_active": false,
  "warnings": [ "Option “Dries Quickly” is inactive." ],
  "permissions": { "can_edit": true, "can_delete": true, "can_verify": true, "can_activate": false },
  "updated_at": "…"
}
```

Errors follow the existing envelope: 404 not found, 403 no permission, 422 validation (field keys as in 6.1), 409 conflict (stale write, open revision, outdated rule, delete not allowed) with a `reload` hint.

## 8. Authorization

- Use the existing admin permission mechanism. Proposed abilities: `soil-problem-rules.view`, `soil-problem-rules.manage` (create/edit/duplicate/delete), `soil-problem-rules.verify` (verify/reject/outdated/activate/deactivate/bulk). Use real naming style.
- `permissions` in the Resource reflect both ability and rule state.
- Report in the plan whether a verifier may verify their own rule (default: follow existing policy; if none, allow and flag as open decision).

## 9. Pest tests (follow existing admin tests)

1. **Validation:** empty groups/conditions; unknown keys; limits; special option rejected; inactive option rejected; option used twice; Loam AND Sand rejected (same group and across groups); Loam OR Sand accepted; Hard Soil AND Subsoil Hardpan accepted; soil_test leaf → 422.
2. **Evidence:** reported allowed for one condition and for an ANY group; rejected when any AND exists; lab_supported rejected.
3. **Input type** derived from leaves; client value ignored.
4. **Duplicates:** same logic in different arrangement (two single-card groups vs one ALL group; different order) → 422; different problem → allowed.
5. **Revisions:** edit pending in place; edit rejected → pending; edit verified → v2 pending while v1 stays active; second open revision → 409; outdated edit → 409; stale `updated_at` → 409.
6. **Publication:** activate unverified → 422; verify without source → 422; reject without reason → 422; activating v2 deactivates and outdates v1 atomically; activation blocked for inactive problem or inactive option.
7. **Delete:** pending/rejected deletable; verified/outdated → 409.
8. **Bulk:** mixed ids return per-id results; unverified not activated.
9. **List filters** incl. `uses_option_id[]` and `needs_attention`; pagination; no N+1 (eager-load problem + translations, source).
10. **Coverage:** each section; missing mapping table → `available: false`.
11. **Expression:** EN/HI text and brackets for single group, multi groups, one-card groups.
12. **Evaluator (unit):** the truth table — `Hard Soil AND (Surface Runoff OR Subsoil Hardpan)` with T/T/F → true, T/F/T → true, F/T/T → false, T/F/F → false, T/unknown/F → unknown; No Problem → all false; single-select Other → unknown; two matching rules → one finding with both rules; ineligible (pending/inactive/broken) rules ignored.
13. **Authorization:** farmer token denied; admin without verify ability cannot verify/activate.
14. **Regressions:** existing Soil Assessment, Soil Problems and admin tests still pass.

Run Pest, Pint/format and static analysis if configured. **Report real results only.**

## 10. Final report (needed by the frontend prompt — be complete)

- Files created/changed; migration name; config keys.
- Final routes, route names and permission names.
- JSON examples for: list (with filters), builder-options, coverage (incl. `available:false` case), detail, create 201, update in both modes, verification, activation, bulk, 409 body, 422 body with condition field keys.
- Real category keys, special option keys and multi-select category keys.
- Problem/source lookup endpoints used (existing or new).
- Test results; open decisions (audit storage, self-verification); deployment notes.
