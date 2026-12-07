# Soil Problem Rules — Backend implementation

Implemented on 5 December 2026 from `claude-code-prompt-soil-problem-rules-backend.md`. The optional `docs/soil-problem-rules/` reference documents were not present, so the prompt was the full specification. This document is the API contract for the frontend task.

A rule says: *if the farmer's Soil Assessment answers look like this, the soil may have this Soil Problem, with this evidence.* The backend stores rules as grouped AND/OR JSON. It validates them, manages verification, activation and revisions, and reports coverage gaps. The farmer soil report is out of scope; only its evaluator service is built and tested.

## Files

New:

| Area | Files |
| --- | --- |
| Database | `database/migrations/2026_12_05_064249_create_soil_problem_rules_table.php`, `database/factories/SoilProblemRuleFactory.php` |
| Model | `app/Models/SoilProblemRule.php` |
| Config / lang | `config/soil_problem_rules.php`, `lang/en/soil_problem_rules.php`, `lang/hi/soil_problem_rules.php` |
| Services (`app/Services/SoilProblemRules/`) | `RuleConditionValidator`, `RuleConditionNormalizer`, `RuleExpressionFormatter`, `RuleReferenceChecker`, `SoilProblemRuleRevisionService`, `SoilProblemRuleCoverageService`, `SoilProblemRuleEvaluator` |
| HTTP | `Admin/SoilProblemRuleController`, `Admin/SoilProblemRulePublicationController`, Form Requests `ListSoilProblemRuleRequest`, `StoreSoilProblemRuleRequest`, `UpdateSoilProblemRuleRequest`, `UpdateSoilProblemRuleVerificationRequest`, `UpdateSoilProblemRuleActivationRequest`, `BulkSoilProblemRuleRequest`, Resource `Admin/SoilProblemRuleResource` |
| Tests | `tests/SoilProblemRuleFixtures.php`, `tests/Feature/SoilProblemRuleControllerTest.php`, `tests/Feature/SoilProblemRuleCoverageTest.php`, `tests/Feature/SoilProblemRuleEvaluatorTest.php`, `tests/Feature/SoilProblemRuleMariaDbTest.php` (opt-in), `tests/Unit/SoilProblemRuleLogicTest.php` |

Changed:

- `routes/api.php`: ten route entries.
- `app/Providers/AppServiceProvider.php`: two gates.

`bootstrap/app.php` was not changed. Conflicts reuse the existing `SmartActionConflictException`, which already renders a 409 with `errors.reload`.

`RuleReferenceChecker` is the one class not named in the prompt. It holds the single definition of a broken reference. Resource warnings, activation, coverage, the `needs_attention` filter and evaluator eligibility all use it, so they cannot disagree.

## Database

The `soil_problem_rules` table has the 13 columns from the prompt:

`id`, `soil_problem_id`, `input_type`, `conditions` (JSON), `evidence_status`, `source_id`, `source_reference`, `version`, `previous_rule_id`, `verification_status`, `is_active`, `created_at`, `updated_at`.

Constraints:
- All three foreign keys are `RESTRICT`: `soil_problems`, `knowledge_sources` and the table itself through `previous_rule_id`.
- `previous_rule_id` is unique.
- Indexes: `idx_soil_problem_rules_problem (soil_problem_id, is_active)` and `idx_soil_problem_rules_publication (input_type, verification_status, is_active)`.

The explicit index names are required: Laravel's default name for the three-column index is longer than MariaDB's 64-character limit. The native test caught this.

On MariaDB 10.4, `$table->json()` becomes LONGTEXT with a `json_valid` check, as in the existing migrations. Timestamps are `DATETIME(6)`.

Because of the RESTRICT foreign keys:
- A soil problem that has rules cannot be deleted. The existing Soil Problem delete returns 409.
- A knowledge source used by a rule cannot be deleted. The existing source delete returns 409.

## Configuration and assessment keys

`config/soil_problem_rules.php` contains only `limits`: `max_groups` 5, `max_conditions_per_group` 10, `max_conditions` 20.

The special options and the selection mode already exist in code, so they are not repeated in the config:

| Concept | Source of truth | Value |
| --- | --- | --- |
| Category keys (`soil_assessment_types.assessment_type`) | `SoilAssessmentType::CATEGORIES` | `soil_texture`, `soil_color`, `water_behavior`, `crop_performance`, `soil_moisture`, `soil_problems` |
| Option key | `soil_assessment_types.slug`, unique per category | e.g. `loamy`, `surface_runoff`, `subsoil_hardpan` |
| Special options (never allowed in a rule) | `SoilAssessmentType::RESERVED` | `other`, `unknown` (shown as "Don't Know"), `no_problem` |
| Multi-select category | `SoilAssessmentOptions::isMultiple()` | `soil_problems` only. The other five are single-select. |

Farmer answers are stored in `farmer_soil_assessment_results`, one row per selected option:
- Real options and `no_problem` are saved by `soil_assessment_type_id`.
- `other` and `unknown` are saved in `other_type`, with a null option id.

The future report adapter must turn these rows into the evaluator input described below.

## Authorization

| Gate | Who | Covers |
| --- | --- | --- |
| `manage-soil-problem-rules` | Any active `AdminUser` | List, detail, builder options, coverage, create, edit, delete |
| `verify-soil-problem-rules` | Active super-user `AdminUser` (the reviewer, as for Soil Problems and Treatments) | Verify, reject, outdated, activate, deactivate, bulk |

- Every route is inside `auth:admin`, `abilities:admin`, `admin.active` and `can:manage-soil-problem-rules`.
- Reviewer routes also have `can:verify-soil-problem-rules`.
- Farmer tokens get 401.
- The project has no separate "view" permission, so `manage` covers reading.

## Routes

The prefix is `/api/admin/soil-problem-rules` and every route name starts with `admin.soil-problem-rules.`.

| Method | Path | Name | Gate |
| --- | --- | --- | --- |
| GET | `/` | `index` | manage |
| GET | `/builder-options` | `builder-options` | manage |
| GET | `/coverage` | `coverage` | manage |
| POST | `/bulk` | `bulk` | verify |
| POST | `/` | `store` | manage |
| GET | `/{soilProblemRule}` | `show` | manage |
| PUT/PATCH | `/{soilProblemRule}` | `update` | manage |
| DELETE | `/{soilProblemRule}` | `destroy` | manage |
| POST | `/{soilProblemRule}/verification` | `verification` | verify |
| POST | `/{soilProblemRule}/activation` | `activation` | verify |

The rule dialog reuses existing lookups; no new lookup routes were added:
- Soil problems: `GET /api/admin/soil-problems?search=&per_page=`. It returns `name_en`, `name_hi`, `problem_type`, `image_url`, `verification_status` and `is_active`.
- Sources: `GET /api/admin/knowledge-sources?keyword=&is_active=1&verification_status=verified`.

Both lookup paths are also returned in `builder-options.lookups`.

## Conditions contract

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

- The root `match` joins the groups. Each group's `match` joins its conditions. `all` means AND; `any` means OR.
- Root keys are only `match` and `groups`. Group keys are only `match` and `conditions`.
- An assessment condition has only `source` and `soil_assessment_type_id`.
- A soil test condition is reserved: `source: soil_test`, `parameter_code`, `operator`, `value`. It is **always rejected** with `Soil test conditions are not available yet.`
- The structure is stored exactly as the admin arranged it, so the dialog reloads it identically. Ids are stored as integers and extra keys are dropped.
- `input_type` is derived from the conditions: only assessment → `assessment`, only soil test → `soil_test`, both → `combined`. A value sent by the client is accepted and ignored.

### Validation order and error keys

Errors use the standard 422 envelope. Keys point at the exact group or card, so the dialog can highlight it.

1. **Shape** (Laravel rules): `conditions`, `conditions.match`, `conditions.groups`, `conditions.groups.{g}`, `conditions.groups.{g}.match`, `conditions.groups.{g}.conditions`, `conditions.groups.{g}.conditions.{c}.source`, and so on.
2. **Limits**: at most 5 groups (`conditions.groups`) and 10 conditions per group (`conditions.groups.{g}.conditions`). The 20-condition total is reported on `conditions`.
3. **Options** (`conditions.groups.{g}.conditions.{c}`): the option must exist, be active, not be special, and not be used twice in the rule. A soil test condition is rejected here too. The option's category is always read from the database.
4. **Can it ever match?** A group that contradicts itself is reported on `conditions.groups.{g}`; a contradiction across groups on `conditions`. The message is `This rule can never match: a farmer can choose only one answer in {Category}.`
   - Loam OR Sand passes.
   - Hard Soil AND Subsoil Hardpan passes, because Soil Problems is multi-select.
   - Conditions only use AND/OR, so choosing more options can never stop a match. The check therefore treats every multi-select option as chosen and only tries combinations of the single-select choices: at most 4⁵ cases.
5. **Evidence**, reported on `evidence_status`:
   - `reported` is allowed only for an assessment rule with no AND: no `all` group with two or more conditions, and not a root `all` with two or more groups.
   - `suspected` is allowed for any assessment or combined rule.
   - `lab_supported` would need a soil test condition on every way the rule can match. While soil test conditions are rejected, it always fails with `Lab Supported needs a soil test condition.`
6. **Duplicates**, reported on `conditions`, checked in the service under a lock on the soil problem: `An identical rule already exists: #{id}.`
   - Compared against rules for the same soil problem that are `pending`, or `verified` and active.
   - The rule being edited and its predecessor are excluded.
   - Rules are compared by a logical signature:
     - A one-condition group's `match` doesn't matter.
     - Groups joined the same way as the root are merged: `(A AND B) AND C` equals `A AND B AND C`.
     - Order doesn't matter.
     - If only one group remains, the root doesn't matter.

Example 422 with condition keys:

```json
{
  "status": false, "data": null, "pagination": null, "message": "Validation failed.",
  "errors": {
    "conditions.groups.0.conditions.1": ["Option “Other” is a special answer and cannot be used in a rule."],
    "conditions.groups.1.conditions.0": ["Option “Hard Soil” is already used in this rule."]
  }
}
```

Other 422 bodies have the same envelope:

```json
{ "errors": { "conditions": ["This rule can never match: a farmer can choose only one answer in Soil Type."] } }
{ "errors": { "conditions": ["An identical rule already exists: #1."] } }
{ "errors": { "evidence_status": ["Reported is allowed only for a Soil Assessment rule without AND."] } }
{ "errors": { "reason": ["Give a reason for rejecting this rule."] } }
```

## Lifecycle

| Status | Edit (`PUT`) | Delete | Verification | Activation |
| --- | --- | --- | --- | --- |
| `pending` | In place; stays pending | Allowed | `verified` or `rejected` (needs `reason`) | 422 |
| `rejected` | In place; returns to pending | Allowed | 422 | 422 |
| `verified` | Creates a new pending revision (`version + 1`, `previous_rule_id`); the original keeps serving | 409 | `outdated` (deactivates; reason optional) | Allowed if every reference is usable |
| `outdated` | 409, read-only | 409 | 422 | 422 |

Rules about status and activation:
- A new rule is always `pending` and inactive. Only `verified` rules can be activated.
- A knowledge source is optional for saving, verifying and activating. When a source is set, activation needs it to be active.
- Activation also needs the soil problem verified and active and every referenced option to exist and be active. Otherwise it returns 422 on `is_active`, with readable reasons.
- **One active row per lineage.** Activating a revision deactivates every verified earlier version and marks it `outdated`, in the same transaction.
- Deactivation is allowed in any status.
- Only one open revision is allowed per rule. A second edit of the verified original returns 409 `A pending revision of this rule already exists: #{id}.`

Rules about editing:
- **Stale writes.** `PUT` must send back the `updated_at` the client loaded. If it doesn't match, the response is 409 with reload reason `stale_revision`.
- The soil problem cannot change on a verified rule or on any revision. It can change only when editing a first version in place.

Rejection and outdated reasons are written to the application log after commit, with the rule id, admin id, from/to status and reason. They are not stored in the database and are not returned by the API.

### 409 body

The four-key envelope plus `errors.reload`, using the existing conflict exception:

```json
{
  "status": false, "data": null, "pagination": null,
  "message": "A pending revision of this rule already exists: #2.",
  "errors": { "reload": ["open_revision"] }
}
```

| Reload reason | Message |
| --- | --- |
| `stale_revision` | This rule was changed by someone else. Reload it and try again. |
| `open_revision` | A pending revision of this rule already exists: #{id}. |
| `read_only` | An outdated rule is read-only. |
| `delete_not_allowed` | Only a pending or rejected rule can be deleted. Deactivate it instead. |

The remaining error codes use the existing envelope: 401 unauthenticated, 403 forbidden, 404 `Resource not found.`

## Requests

Create, `POST /` (201):

```json
{
  "soil_problem_id": 1,
  "conditions": { "match": "all", "groups": [ … ] },
  "evidence_status": "suspected",
  "source_id": 1,
  "source_reference": "Soil chapter, pp. 21–36"
}
```

Field rules:
- Required: `soil_problem_id` and `conditions`.
- `evidence_status` defaults to `suspected`.
- `source_id` and `source_reference` (max 500) are optional and nullable.
- Unknown fields return a 422, except `input_type`, which is accepted and ignored.

Update, `PUT /{id}`: the same fields plus a required `updated_at`.
- `conditions` is required.
- Omitted `evidence_status`, `source_id`, `source_reference` and `soil_problem_id` keep their current values.
- A new revision copies omitted values from the original.

```json
{ "conditions": { … }, "evidence_status": "suspected", "updated_at": "2026-12-05T07:04:19.466850Z" }
```

Other requests:
- Verification: `POST /{id}/verification` with `{ "status": "verified" | "rejected" | "outdated", "reason": "…" }`. `reason` is required for `rejected`, max 1000 characters.
- Activation: `POST /{id}/activation` with `{ "is_active": true | false }`.
- Bulk: `POST /bulk` with `{ "action": "verify" | "activate" | "deactivate" | "outdated", "ids": [1, 2], "reason": "optional, used by outdated" }`. Up to 100 distinct ids.

## Responses

These were captured from a test run. Ids, slugs (`key`) and timestamps are illustrative.

### Rule resource (create 201 / detail)

```json
{
  "status": true,
  "data": {
    "id": 2, "version": 2, "previous_rule_id": 1, "next_revision_id": null,
    "soil_problem": { "id": 1, "name": "Soil Compaction", "name_hi": "मिट्टी का संघनन", "type": "physical", "type_label": "Physical",
      "image_url": null, "verification_status": "verified", "is_active": true },
    "input_type": "assessment", "input_type_label": "Soil Assessment",
    "conditions": { "match": "all", "groups": [
      { "match": "all", "conditions": [ { "source": "assessment", "soil_assessment_type_id": 1 } ] },
      { "match": "any", "conditions": [ { "source": "assessment", "soil_assessment_type_id": 3 }, { "source": "assessment", "soil_assessment_type_id": 2 } ] } ] },
    "groups": [
      { "match": "all", "conditions": [
        { "source": "assessment", "soil_assessment_type_id": 1, "key": "hard_soil", "category_key": "soil_problems", "category_label": "Soil Problems",
          "name": "Hard Soil", "name_hi": "कठोर मिट्टी", "image_url": null, "is_special": false, "is_active": true, "is_missing": false } ] },
      { "match": "any", "conditions": [
        { "source": "assessment", "soil_assessment_type_id": 3, "key": "surface_runoff", "category_key": "water_behavior", "category_label": "Water Behaviour",
          "name": "Surface Runoff", "name_hi": "पानी सतह पर बह जाता है", "image_url": null, "is_special": false, "is_active": true, "is_missing": false },
        { "source": "assessment", "soil_assessment_type_id": 2, "key": "subsoil_hardpan", "category_key": "soil_problems", "category_label": "Soil Problems",
          "name": "Subsoil Hardpan", "name_hi": "मिट्टी के नीचे कठोर परत", "image_url": null, "is_special": false, "is_active": true, "is_missing": false } ] } ],
    "expression": {
      "en": "Hard Soil AND (Surface Runoff OR Subsoil Hardpan)",
      "hi": "कठोर मिट्टी और (पानी सतह पर बह जाता है या मिट्टी के नीचे कठोर परत)",
      "tokens": [
        { "type": "option", "id": 1, "label": "Hard Soil", "label_hi": "कठोर मिट्टी" },
        { "type": "operator", "value": "AND" },
        { "type": "bracket", "value": "(" },
        { "type": "option", "id": 3, "label": "Surface Runoff", "label_hi": "पानी सतह पर बह जाता है" },
        { "type": "operator", "value": "OR" },
        { "type": "option", "id": 2, "label": "Subsoil Hardpan", "label_hi": "मिट्टी के नीचे कठोर परत" },
        { "type": "bracket", "value": ")" } ] },
    "evidence_status": "suspected", "evidence_label": "Suspected", "evidence_label_hi": "संदिग्ध",
    "source": { "id": 1, "title": "RBSE Class 11 Krishi Vigyan", "verification_status": "verified", "is_active": true },
    "source_reference": "Soil chapter, pp. 21–36",
    "verification_status": "pending", "verification_label": "Pending", "is_active": false,
    "warnings": [],
    "permissions": { "can_edit": true, "can_delete": true, "can_verify": false, "can_activate": false, "can_deactivate": false, "can_mark_outdated": false },
    "revisions": [
      { "id": 1, "version": 1, "verification_status": "verified", "verification_label": "Verified", "is_active": true, "is_current": false,
        "created_at": "2026-12-05T07:04:19.362848Z", "updated_at": "2026-12-05T07:04:19.466850Z" },
      { "id": 2, "version": 2, "verification_status": "pending", "verification_label": "Pending", "is_active": false, "is_current": true,
        "created_at": "2026-12-05T07:04:19.490225Z", "updated_at": "2026-12-05T07:04:19.490225Z" } ],
    "created_at": "2026-12-05T07:04:19.490225Z",
    "updated_at": "2026-12-05T07:04:19.490225Z"
  },
  "pagination": null,
  "message": "Soil problem rule retrieved successfully."
}
```

Resource notes:
- `revisions` appears only in the detail (`GET /{id}`) and lists every version, oldest first.
- `next_revision_id` is set when a verified rule already has an open revision. In that case `can_edit` is false; offer to open the revision instead.
- `groups` resolves each card for display. Deleted options have `is_missing: true` and null names.
- Brackets appear only around groups with more than one condition, and only when there is more than one group.
- `warnings` lists the broken references, for example `Option “Dries Quickly” is inactive.`, `Option #9 no longer exists.`, `Soil problem “…” is not verified and active.` or `Source “…” is inactive.`
- `permissions` combine the admin's gates with the rule's status:
  - `can_verify` covers both verify and reject.
  - `can_mark_outdated` is true for verified rules.
  - `can_deactivate` is true for active rules.
- Create (201), verification and activation responses return this same resource without `revisions`. The messages are `Soil problem rule created successfully.`, `Soil problem rule verified.` / `rejected.` / `marked outdated.`, and `Soil problem rule activated.` / `deactivated.`

### Update

```json
{ "status": true, "data": { "mode": "updated", "rule": { …rule resource… } }, "pagination": null,
  "message": "Soil problem rule updated successfully." }
```

```json
{ "status": true, "data": { "mode": "revision_created", "rule": { "id": 2, "version": 2, "previous_rule_id": 1, "verification_status": "pending", "is_active": false, … } },
  "pagination": null,
  "message": "A new revision was created and is waiting for verification. The current rule stays in use until it is activated." }
```

### List

`GET /?search=&soil_problem_id=&problem_type=&input_type=&evidence_status=&verification_status=&is_active=&uses_option_id[]=&needs_attention=&page=&per_page=`

Filter notes:
- `search` matches the soil problem name in English or Hindi.
- `is_active` and `needs_attention` accept `1`/`0`/`true`/`false`.
- `uses_option_id[]` matches rules that use any of the given options (up to 20 ids).
- `needs_attention=1` returns rules that are pending, or that are neither outdated nor rejected and have a broken reference.
- Results are sorted by `updated_at` desc, then `id` desc. `per_page` is 1–100, default 15.

```json
{
  "status": true,
  "data": [ { …rule resource… }, { … } ],
  "pagination": { "current_page": 1, "last_page": 1, "per_page": 15, "total": 2, "from": 1, "to": 2, "next_page_url": null, "prev_page_url": null },
  "message": "Soil problem rules retrieved successfully."
}
```

### Builder options

```json
{
  "status": true,
  "data": {
    "categories": [
      { "key": "soil_texture", "label": "Soil Type", "label_hi": "मिट्टी का प्रकार", "selection_mode": "single",
        "options": [ { "id": 5, "key": "loamy", "category_key": "soil_texture", "category_label": "Soil Type", "name": "Loam", "name_hi": "दोमट",
          "image_url": null, "is_special": false, "is_active": true, "sort_order": 0, "rule_count": 0 }, … ] },
      … "soil_color", "water_behavior", "crop_performance", "soil_moisture" (single) …,
      { "key": "soil_problems", "label": "Soil Problems", "label_hi": "मिट्टी की समस्याएँ", "selection_mode": "multiple", "options": [ … ] }
    ],
    "limits": { "max_groups": 5, "max_conditions_per_group": 10, "max_conditions": 20 },
    "matches": [ { "value": "all", "label": "All (AND)", "operator": "AND" }, { "value": "any", "label": "Any (OR)", "operator": "OR" } ],
    "condition_sources": [
      { "value": "assessment", "label": "Soil Assessment", "available": true, "message": null },
      { "value": "soil_test", "label": "Soil Test", "available": false, "message": "Soil test conditions are not available yet." } ],
    "evidence_statuses": [
      { "value": "reported", "label": "Reported", "label_hi": "बताई गई", "help": "The farmer reported it directly. Only for Soil Assessment rules without AND." },
      { "value": "suspected", "label": "Suspected", "label_hi": "संदिग्ध", "help": "The answers together point to the problem." },
      { "value": "lab_supported", "label": "Lab Supported", "label_hi": "प्रयोगशाला समर्थित", "help": "Confirmed by a soil test condition on every way the rule can match." } ],
    "input_types": [ { "value": "assessment", "label": "Soil Assessment", "label_hi": "मिट्टी आकलन" }, … ],
    "verification_statuses": [ { "value": "pending", "label": "Pending", "label_hi": "लंबित" }, … ],
    "lookups": { "soil_problems": "/api/admin/soil-problems", "knowledge_sources": "/api/admin/knowledge-sources" },
    "can_verify": false
  },
  "pagination": null,
  "message": "Soil problem rule builder options retrieved successfully."
}
```

- The categories always come in step order.
- Options include inactive and special ones, so the frontend can show them disabled. Special options (`is_special: true`) can never be picked.
- `rule_count` counts the rules in any status except outdated that use the option.
- The Hindi evidence labels match the existing Soil Treatment labels. "Suspected" is `संदिग्ध`, not the `संभावित` shown in the prompt's example, so both modules use the same wording.

### Coverage

```json
{
  "status": true,
  "data": {
    "problems_without_active_rule": [
      { "id": 2, "name": "Waterlogging", "name_hi": "जलभराव", "type": "physical", "type_label": "Physical", "image_url": null,
        "verification_status": "verified", "is_active": true, "pending_rule_count": 0 } ],
    "findings_without_action": { "available": true, "items": [
      { "id": 1, "name": "Soil Compaction", "name_hi": "मिट्टी का संघनन", "type": "physical", "type_label": "Physical", "image_url": null,
        "verification_status": "verified", "is_active": true } ] },
    "waiting_verification": [ { …rule resource… } ],
    "broken_references": [ { …rule resource; reasons are in "warnings"… } ],
    "unused_options": [ { "id": 5, "key": "loamy", "category_key": "soil_texture", "category_label": "Soil Type", "name": "Loam", "name_hi": "दोमट",
      "image_url": null, "is_special": false, "is_active": true } ],
    "counts": { "problems_without_active_rule": 1, "findings_without_action": 1, "waiting_verification": 1, "broken_references": 0, "unused_options": 2 },
    "total_gaps": 3
  },
  "pagination": null,
  "message": "Soil problem rule coverage retrieved successfully."
}
```

The five sections:

1. **`problems_without_active_rule`**: verified, active problems with no eligible rule. An eligible rule is verified, active and has no broken reference.
2. **`findings_without_action`**: problems with an eligible rule but no usable treatment mapping. A usable mapping is verified and active, and points to a completed, verified, active treatment. If the `soil_problem_treatments` table doesn't exist, this section is `{ "available": false, "items": [] }` and counts as 0.
3. **`waiting_verification`**: pending rules, oldest first.
4. **`broken_references`**: rules that are neither outdated nor rejected and reference an inactive or deleted option, an inactive problem, or an inactive source.
5. **`unused_options`**: active, non-special options used by no rule except outdated ones.

`total_gaps` is the sum of sections 1–4.

### Bulk

```json
{
  "status": true,
  "data": {
    "action": "verify",
    "results": [
      { "id": 2, "ok": true, "message": "Verified." },
      { "id": 1, "ok": false, "message": "Only a pending rule can be verified." },
      { "id": 999999, "ok": false, "message": "Rule not found." } ],
    "totals": { "requested": 3, "succeeded": 1, "failed": 2 }
  },
  "pagination": null,
  "message": "Bulk action finished: 1 succeeded, 2 failed."
}
```

Each id runs in its own transaction; one failure never undoes the others. Results come back in the order of the request ids.

### Delete

`DELETE /{id}` returns 200 `{ "status": true, "data": null, "pagination": null, "message": "Soil problem rule deleted successfully." }` for pending or rejected rules. Any other status returns 409 `delete_not_allowed`.

## Evaluator (used by the farmer Soil Report)

`SoilProblemRuleEvaluator::evaluate(array $answers)` reads the database and never writes to it. The farmer Soil Report calls it through `SoilAssessmentAnswerAdapter`, which turns a saved assessment into this input; see `docs/soil-report/SOIL_REPORT_IMPLEMENTATION.md`.

Input, keyed by category:

```php
['soil_problems' => ['state' => 'answered', 'option_ids' => [49, 59]], 'water_behavior' => ['state' => 'unknown', 'option_ids' => []]]
```

How answers become true / false / unknown:

- **Single-select:** the chosen real option is true and the other options false. Other, Don't Know or skipped makes the category unknown.
- **Soil Problems (multi-select):**
  - Real selections are true and everything else false, also when Other is selected.
  - No Problem makes every option false.
  - Don't Know or skipped makes the category unknown.
- **Combining:**
  - ALL: false if any value is false, true if all are true, otherwise unknown.
  - ANY: true if any value is true, false if all are false, otherwise unknown.
  - The root combines its groups the same way.

Output:

```php
[
  'findings' => [['soil_problem_id' => 1, 'evidence' => 'reported', 'evidence_all' => ['reported', 'suspected'],
    'matched_rules' => [['id' => 7, 'version' => 1, 'evidence' => 'suspected'], ['id' => 9, 'version' => 1, 'evidence' => 'reported']],
    'supporting_option_ids' => [49, 31, 59]]],
  'not_evaluated' => [['rule_id' => 15, 'soil_problem_id' => 5, 'missing_categories' => ['soil_texture']]],
]
```

- Only eligible rules are loaded.
- There is one finding per problem, and it keeps every matched rule (in rule id order).
- `evidence_all` lists every evidence of the matched rules in the precedence lab_supported > reported > suspected; `evidence`, the displayed one, is its first entry. The Soil Report matches treatment links against `evidence_all`.
- `supporting_option_ids` are the options that were true in the matched rules.
- A rule whose result stays unknown is listed in `not_evaluated` with `missing_categories`: the categories of its options that had no known value (skipped, Don't Know, Other in a single-select, or not supplied), in question order. A category that is not supplied at all counts as unknown, so a rule can still be true or false without it (for example ANY with another true option).
- The earlier `inconclusive` list was removed; those rules are now in `not_evaluated`.

## Verification results

- New suites: **96 passed, 359 assertions**: controller, coverage, evaluator (Feature) and logic (Unit).
- Opt-in native MariaDB 10.4 test (`SOIL_PROBLEM_RULES_MARIADB=1`): **1 passed, 10 assertions**. It checks the 13 columns, that invalid JSON is rejected, the unique `previous_rule_id`, the RESTRICT foreign keys on problem, source and predecessor, and microsecond timestamps. It uses a disposable, randomly named database and drops it afterwards.
- Regression run, together with the new suites: Soil Problems, Soil Treatments, Soil Assessment Types, Soil Assessment smart action, farmer Soil Assessment, Soil Test, Knowledge Sources, admin authentication and admin users. **611 passed, 1 skipped** (the opt-in native test), and **29 failed in `KnowledgeSourceAttachmentTest` only.**
  - Those 29 also fail with the new migration removed.
  - The cause is that suite's `DatabaseMigrations` teardown rolling back the irreversible legacy migration `2026_12_03_183635_drop_legacy_soil_assessment_tables`.
  - This is the existing issue already noted in the Soil Problems implementation document.
- `vendor/bin/pint --dirty --format agent`: passed. No static analysis tool is installed.
- `php artisan route:list --path=api/admin/soil-problem-rules`: the ten routes above.
- The full application suite was not run here. Run `php artisan test --compact`.

Commands:

```powershell
php artisan test --compact tests/Unit/SoilProblemRuleLogicTest.php tests/Feature/SoilProblemRuleControllerTest.php tests/Feature/SoilProblemRuleCoverageTest.php tests/Feature/SoilProblemRuleEvaluatorTest.php
$env:SOIL_PROBLEM_RULES_MARIADB = '1'; php artisan test --compact tests/Feature/SoilProblemRuleMariaDbTest.php; Remove-Item Env:SOIL_PROBLEM_RULES_MARIADB
```

## Open decisions

1. **Audit storage.** Reject and outdated reasons exist only in the application log. Showing reasons or review history in the admin would need an approved column or audit table.
2. **Self-verification** is allowed, as in Soil Problems and Treatments. Rules have no `created_by` column, so enforcing it would need a schema change.
3. **Deleting an option used by a rule** is still allowed by the Soil Assessment Types module, which only checks farmer answers. Coverage and warnings report the deleted option. Adding a rule check to `SoilAssessmentType::hasReferences()` would block such deletes.
4. **`needs_attention`** is defined here as: pending, or a broken reference while neither outdated nor rejected.
5. **Soil test conditions and `lab_supported`** stay closed until the lab interpretation registry is approved. The contract, the derived `combined` input type and the every-path check are already in place.

## Deployment notes

- Run `php artisan migrate` after the Soil Problem and Soil Treatment migrations. The new migration was **not** applied to the local development database.
- No new packages, environment variables, queues or scheduled jobs.
- Rolling back the migration drops `soil_problem_rules` and every rule in it. A populated environment needs a recovery plan first.
- The Soil Problem, Soil Treatment and Soil Problem Rule work is all uncommitted on `backend/soil-problems-and-soil-treatments`. Nothing was committed.
