# Entity lifecycle: soft delete master data, status-only history, deactivate users

**Status:** Accepted (2026-12-19)
**Scope:** all domain models in `app/Models`

## Inventory

| Table | Kind | `deleted_at` (SoftDeletes) | Deactivate / status column | Delete or state path in code | Inbound foreign keys |
|---|---|---|---|---|---|
| `users` | identity | no | `is_active` boolean default `true`; `role` enum | `PATCH users/{id}/deactivate` and `/activate`; `DELETE users/{id}` hard deletes and returns 204 | `cashier_shifts.user_id` restrict; `cashier_shifts.closed_by_user_id` null on delete; `cashier_shift_handovers.from_user_id` / `to_user_id` restrict; `stock_movements.user_id` restrict |
| `shifts` | master | yes | `is_active` boolean default `true` | `DELETE shifts/{id}` returns 204; `ShiftRepository::delete()` calls `$shift->delete()` (soft) | `cashier_shifts.shift_id` restrict |
| `cashier_shifts` | transactional | no | `status` string(20), `open` / `closed` | No delete endpoint. Closing sets `status = 'closed'` and `ended_at` | `cashier_shift_handovers.cashier_shift_id` cascade |
| `cashier_shift_handovers` | history | no | none | No delete endpoint; rows are only created | `from_user_id` / `to_user_id` restrict |
| `raw_material_categories` | master | yes | none | `DELETE categories/{id}` soft deletes | `raw_materials.category_id` restrict |
| `raw_materials` | master | yes | `is_active` boolean default `true` | `DELETE materials/{id}` soft deletes | `stock_movements.raw_material_id` restrict |
| `stock_movements` | history / audit | no | none | None: `update()` and `delete()` throw `RuntimeException`; `UPDATED_AT = null` | - |

Two schema details matter: `cashier_shifts` has a partial unique index
`unique_open_shift_per_user` on `(user_id) WHERE status = 'open'`, and
`stock_movements` has only `created_at`, no `updated_at`.

## Decision

Lifecycle is chosen by the nature of the entity, in three tiers:

1. **Identity (`users`): deactivate, hard delete only when unreferenced.**
   `is_active` is the normal lifecycle control and is enforced at
   authentication (`AuthService`) and by the `active` middleware
   (`EnsureUserIsActive`) on authenticated route groups. `DELETE users/{id}` is
   an explicit administrative action. `restrictOnDelete` foreign keys block it once the
   user has shift sessions, handovers or stock movements, and the service
   translates PostgreSQL `23503` into HTTP 409 ("Consider deactivating
   instead"). No soft deletes.
2. **Master/reference data (`shifts`, `raw_material_categories`,
   `raw_materials`): soft delete.** Retirement is `deleted_at`. `is_active` on
   `shifts` and `raw_materials` is a separate operational flag (for example
   `scopeActive`), not a substitute for deletion. Categories have no
   `is_active`; their only retirement mechanism is the soft delete.
3. **Transactional/history data (`cashier_shifts`, `cashier_shift_handovers`,
   `stock_movements`): no deletes.** `cashier_shifts` moves from `open` to
   `closed`; handovers are append-only; stock movements are immutable audit
   records, corrected with a new `ADJUSTMENT` movement rather than an update or
   delete.

### Where the inventory contradicts the recommended defaults

- The plan default says "soft delete for transactional/history data". The code
  does the opposite: `cashier_shifts`, `cashier_shift_handovers` and
  `stock_movements` have no `deleted_at`, and `StockMovement` explicitly throws
  on `delete()` and `update()` to protect the audit trail. Adding soft deletes
  there would make audit rows hideable and restorable. Recommendation: keep
  status plus append-only/immutable history for transactional data.
- The plan default says "deactivate for master data". In practice master data
  is retired with soft delete (`shifts`, `raw_material_categories`,
  `raw_materials`), while `is_active` exists only on `shifts` and
  `raw_materials`. Recommendation: treat soft delete as retirement and
  `is_active` as availability, and do not use them interchangeably.
- "Hard delete only when there are no relations" matches `users`: the foreign
  keys enforce it and the API returns 409 when it is violated.

## Consequences

- Eloquent's soft-delete scope hides retired master rows. History views that
  need the name of a deleted material, shift or category must use
  `withTrashed()`, otherwise the `belongsTo` relation resolves to `null`.
- Unique constraints still cover soft-deleted rows: `raw_material_categories.name`
  is unique and `raw_materials.sku` is unique. Recreating a retired row with the
  same name or SKU fails; restoring it is the correct path. There is currently
  no restore endpoint in the API.
- Hard deleting a user is blocked while `cashier_shifts.user_id`,
  `stock_movements.user_id` or handover `from_user_id`/`to_user_id` rows exist.
  A user referenced only through `closed_by_user_id` can be deleted, and that
  column becomes `null`.
- `cashier_shift_handovers.cashier_shift_id` cascades on delete, but no
  application path deletes a cashier shift. If one is ever added, handover
  history would be lost; it should be restricted instead.
- Deactivated users keep their unique `username` reserved; a hard delete frees
  it.
- The partial unique index means a user can have at most one open shift, and
  closed shifts stay in the table forever.

## Alternatives considered

- **Hard delete everywhere.** Rejected. `restrictOnDelete` foreign keys block
  it as soon as history exists, and it destroys audit and reporting data.
- **Soft delete everywhere.** Rejected. Users would keep their unique username
  and tokens, audit rows could be hidden or restored, and history tables have
  no need for `deleted_at`.
- **Status/deactivate everywhere.** Rejected. Categories and materials have no
  status column, and stock movements must never change state.
- **Adding `deleted_at` to transactional tables.** Rejected for the same audit
  reasons: history must be immutable and always visible.
