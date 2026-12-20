# Crop Season Mapping — Admin API Contract

Admin → Crop Manager → Crops (Create / Edit / Details / Listing / status toggle).

A crop can now be mapped to one or more **applicable seasons** (for example maize in Kharif and Zaid). This is general crop-level applicability. It does not replace the season scopes of growth stage timelines, crop activity templates, yield benchmarks or fertilizer recommendations, and it does not change any farmer API yet.

All endpoints below sit behind the existing admin authentication: `Authorization: Bearer <admin token>` (`auth:admin`, `abilities:admin`, `admin.active`) and the `manage-crops` gate. The season options call uses the `manage-seasons` gate, which every active admin also passes. Responses use the standard envelope `status`, `data`, `pagination`, `message` (+ `errors` on 422).

What changed for the frontend:

- One new request field: `season_ids` on crop create and update.
- Two new response fields on every admin crop response: `season_ids` and `seasons`.
- One new optional listing filter: `season_id`.
- Activating a crop (create, update or status toggle) now requires at least one active season.

No URIs, verbs or existing fields changed.

---

## 1. Endpoints

| Action | Method and URI | Body |
| --- | --- | --- |
| Listing | `GET /api/admin/crops` | query string |
| Details / Edit form | `GET /api/admin/crops/{crop}` | — |
| Create | `POST /api/admin/crops` | JSON or `multipart/form-data` |
| Update (JSON) | `PUT` or `PATCH /api/admin/crops/{crop}` | JSON |
| Update (form-data, e.g. with an image) | `POST /api/admin/crops/{crop}` with `_method=PATCH` (or `PUT`) | `multipart/form-data` |
| Status toggle | `PATCH /api/admin/crops/{crop}/status` | `{ "is_active": true }` |
| Season options | `GET /api/admin/seasons?status=1&per_page=100` | — |

Form-data updates must use `POST` + `_method`. A real `PUT`/`PATCH` with a multipart body is rejected with a 422 on `_method` (unchanged behaviour).

---

## 2. The `season_ids` field

An array of season IDs. Order does not matter; the response always returns seasons in Season Master order.

| What you send | Meaning |
| --- | --- |
| `season_ids` **not sent** | Keep the crop's current seasons (update). On create: no seasons. |
| `season_ids` = list of IDs | Replace the crop's seasons with exactly this list. |
| `season_ids` = empty | Clear all seasons. |

### JSON

```json
{ "season_ids": [6, 8] }
```

Empty selection in JSON: `"season_ids": []` (`null` is treated the same way).

### multipart/form-data

Send one `season_ids[]` part per selected season:

```
season_ids[]=6
season_ids[]=8
```

**Empty selection in multipart:** send the key `season_ids` **once with an empty value** (no brackets):

```
season_ids=
```

Multipart cannot carry an empty array, so the server turns an empty `season_ids` value into "clear the selection". Do not send `season_ids[]=` (an empty item): it is rejected as a non-integer ID.

To keep the current seasons, leave `season_ids` out of the form entirely.

### Field validation

- `season_ids` must be a list; each item an integer, unique, and an existing season ID.
- A season **newly added** to the crop must be active. A season that is already mapped may stay mapped after it becomes inactive.

---

## 3. Business rules (as implemented)

"Existing" = the crop's seasons before the request. "Final" = the submitted list if sent, otherwise the existing seasons. "Activation" = the crop was inactive (or is new) and is active after the request.

| # | Rule | Error key | Message |
| --- | --- | --- | --- |
| R1 | Every newly added season must be active. Already-mapped inactive seasons may be kept. Applies to active and inactive crops. | `season_ids.{index}` | `Season "Zaid" is inactive and cannot be newly assigned.` |
| R2 | Create with `is_active: true`: at least one active season is required (missing or empty `season_ids` fails). | `season_ids` | `Assign at least one active season before activating this crop.` |
| R3 | Create with `is_active` false or omitted: seasons optional, empty allowed. | — | — |
| R4 | Activation through update **or the status toggle**: the final seasons must include at least one active season. | `season_ids` | `Assign at least one active season before activating this crop.` |
| R5 | Already active crop that has seasons, with `season_ids` sent: the final list must include at least one active season. An empty list is rejected. | `season_ids` | `An active crop must have at least one active applicable season.` |
| R6 | Already active crop with **no** seasons (legacy crops): omitting `season_ids` or sending empty is allowed. A non-empty list must satisfy R1 and include at least one active season. | `season_ids` | as R5 |
| R7 | `season_ids` omitted and no activation: no season checks at all, even if every mapped season has become inactive. Unrelated edits are never blocked. | — | — |
| R8 | Inactive crop: any final selection is allowed, including empty (R1 still applies to newly added seasons). | — | — |
| R9 | Removing a season that crop-level configuration for this crop still uses is blocked (section 8). | `season_ids` | `Cannot remove Kharif: it is used by …` |

New crops are always created inactive unless `is_active: true` is sent (unchanged behaviour). Seasons becoming inactive never deactivate a crop, and no season is ever assigned automatically.

---

## 4. Create

### JSON

```http
POST /api/admin/crops
Content-Type: application/json
```

```json
{
  "category_id": 3,
  "slug": "maize",
  "crop_code": "MAIZE",
  "is_active": true,
  "translations": {
    "en": { "name": "Maize", "description": "A cereal crop." },
    "hi": { "name": "मक्का" }
  },
  "season_ids": [6, 8]
}
```

### multipart/form-data

```
category_id=3
slug=maize
is_active=1
translations[en][name]=Maize
translations[hi][name]=मक्का
season_ids[]=6
season_ids[]=8
image=<file>
```

Response: `201` with the crop (section 6).

---

## 5. Update

### Replace seasons

```http
PATCH /api/admin/crops/12
Content-Type: application/json

{ "season_ids": [7] }
```

Multipart equivalent:

```
POST /api/admin/crops/12
_method=PATCH
season_ids[]=7
```

### Clear seasons (only allowed for inactive crops and legacy active crops; see R5/R6)

```json
{ "season_ids": [] }
```

Multipart equivalent:

```
POST /api/admin/crops/12
_method=PATCH
season_ids=
```

### Keep seasons unchanged

Leave `season_ids` out:

```json
{ "scientific_name": "Zea mays" }
```

Response: `200` with the crop (section 6).

**Edit form tip:** pre-fill the selection from `data.season_ids` of the details response. That list includes mapped **inactive** seasons, which the options call (section 9) does not return. Show them as selected with an "inactive" badge. The admin may keep them, but cannot add other inactive seasons.

---

## 6. Details / create / update / status response

`GET /api/admin/crops/12` (create, update and the status toggle return the same shape):

```json
{
  "status": true,
  "data": {
    "id": 12,
    "category_id": 3,
    "category_name": "Cereals",
    "slug": "maize",
    "scientific_name": "Zea mays",
    "crop_code": "MAIZE",
    "crop_color": null,
    "image_url": null,
    "is_active": true,
    "ai_diagnosis_enabled": false,
    "is_recommendate": false,
    "season_ids": [6, 8],
    "seasons": [
      { "id": 6, "slug": "kharif", "name": "Kharif", "is_active": true, "icon": "sun" },
      { "id": 8, "slug": "zaid", "name": "Zaid", "is_active": false, "icon": "leaf" }
    ],
    "name": "Maize",
    "translations": {
      "en": { "locale": "en", "name": "Maize", "description": "A cereal crop." },
      "hi": { "locale": "hi", "name": "मक्का", "description": null }
    },
    "created_at": "2026-12-20T10:00:00.000000Z",
    "updated_at": "2026-12-20T10:00:00.000000Z",
    "added_at": "20 Dec 2026 10:00 AM"
  },
  "pagination": null,
  "message": "Crop retrieved successfully."
}
```

- `seasons` contains active **and** inactive mapped seasons; `is_active` is a boolean.
- `name` follows the request locale (`X-Locale`, then `Accept-Language`) with English fallback, like the Season Master.
- `icon` is the Season Master icon (`sprout`, `sun`, `leaf` or `null`).
- Order: Season Master order, which is season name, then ID (the same order as `GET /api/admin/seasons`). `season_ids` is always in the same order as `seasons`.
- A crop without seasons returns `"season_ids": []` and `"seasons": []`, never `null`.

---

## 7. Listing and the `season_id` filter

Every row of `GET /api/admin/crops` now includes `season_ids` and `seasons`, in the same shape as section 6 (the listing has no `translations`, as before).

New optional query parameter:

```
GET /api/admin/crops?season_id=6
GET /api/admin/crops?season_id=6&keyword=maize&category_id=3&is_active=1&page=1&per_page=15
```

- Returns only crops mapped to that season. It combines (AND) with `keyword`, `category_id`, `is_active`, `ai_diagnosis_enabled`, `is_recommendate`, the existing name order and pagination.
- Inactive seasons are allowed, so admins can find crops still mapped to them.
- `season_id` must be an existing season ID, otherwise `422` with `errors.season_id`.
- `season_id` is kept in `next_page_url` / `prev_page_url`.
- Without `season_id` the listing is unchanged, and crops without seasons are still listed.

Example row:

```json
{
  "id": 12,
  "category_id": 3,
  "category_name": "Cereals",
  "slug": "maize",
  "scientific_name": "Zea mays",
  "crop_code": "MAIZE",
  "crop_color": null,
  "image_url": null,
  "is_active": true,
  "ai_diagnosis_enabled": false,
  "is_recommendate": false,
  "season_ids": [6],
  "seasons": [
    { "id": 6, "slug": "kharif", "name": "Kharif", "is_active": true, "icon": "sun" }
  ],
  "name": "Maize",
  "created_at": "2026-12-20T10:00:00.000000Z",
  "updated_at": "2026-12-20T10:00:00.000000Z",
  "added_at": "20 Dec 2026 10:00 AM"
}
```

---

## 8. Removing a season that is still in use

When an update drops a season that this crop's own configuration still names explicitly, the whole update is rejected and nothing is changed. Checked for the same crop:

- crop activity templates with that season selected (templates set to "all seasons" do not count);
- growth stage timelines with that season selected (timelines set to "all seasons" do not count);
- yield benchmarks for that season;
- fertilizer recommendations with that season selected (recommendations set to "all seasons" do not count).

Active and inactive configuration rows both count. Farmer crop cycles never block a removal and are never changed.

The admin must update or remove that configuration first, then remove the season. One message per blocked season, under `season_ids`.

---

## 9. Season options for the multi-select

Use the existing Season Master list:

```
GET /api/admin/seasons?status=1&per_page=100
```

- `status=1` returns active seasons only. Ordered by name, then ID (same order as the crop's `seasons`).
- Use `id`, `slug`, `name`, `is_active` and `icon`. Other fields (`start_month`, `end_month`, `description`, timestamps) can be ignored.

```json
{
  "status": true,
  "data": [
    { "id": 6, "slug": "kharif", "start_month": 6, "end_month": 10, "icon": "sun", "name": "Kharif", "description": "Monsoon season.", "is_active": true, "created_at": "…", "updated_at": "…", "added_at": "…" },
    { "id": 7, "slug": "rabi", "start_month": 10, "end_month": 3, "icon": "sprout", "name": "Rabi", "description": "Winter season.", "is_active": true, "created_at": "…", "updated_at": "…", "added_at": "…" }
  ],
  "pagination": { "current_page": 1, "last_page": 1, "per_page": 100, "total": 2, "from": 1, "to": 2, "next_page_url": null, "prev_page_url": null },
  "message": "Seasons retrieved successfully."
}
```

Merge the crop's mapped inactive seasons (from `data.seasons` of the details response) into the displayed options so they stay visible and selected.

---

## 10. Validation error examples (HTTP 422)

### Inactive season newly assigned

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": {
    "season_ids.1": ["Season \"Zaid\" is inactive and cannot be newly assigned."]
  }
}
```

The key carries the index of the item in the submitted `season_ids` list.

### Active crop without seasons (create or activation through update)

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": {
    "season_ids": ["Assign at least one active season before activating this crop."]
  }
}
```

### Already active crop left without an active season

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": {
    "season_ids": ["An active crop must have at least one active applicable season."]
  }
}
```

### Dependency conflict

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": {
    "season_ids": [
      "Cannot remove Kharif: it is used by 2 crop activity templates and 1 growth stage timeline for this crop. Update those first."
    ]
  }
}
```

### Status toggle: activation without an active season

`PATCH /api/admin/crops/12/status` with `{ "is_active": true }`, when the crop has no active season:

```json
{
  "status": false,
  "data": null,
  "pagination": null,
  "message": "Validation failed.",
  "errors": {
    "season_ids": ["Assign at least one active season before activating this crop."]
  }
}
```

The status endpoint already reports activation problems under the field that causes them (`category_id` for an inactive category, `translations.en.name` / `translations.hi.name` for missing names). The season problem follows the same pattern under `season_ids`. On the listing toggle, show the message and revert the switch; the admin should open the Edit form, assign an active season and activate again.

Deactivating through the toggle always works. Setting an already active crop active again is not an activation and is not blocked.
