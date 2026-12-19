# API response envelope

**Status:** decided (2026-12-19)
**Scope:** all JSON endpoints under `/api/v1` and `/api-test`

## Inventory of current shapes

| Shape | Endpoints |
|---|---|
| `{data, links, meta}` (Laravel resource collection) | `GET users`, `GET cashier-shifts`, `GET materials`, `GET categories` (paginated), `GET movements`, `GET shifts`, `GET shifts/active`, `GET pos/master-shifts` |
| `{data}` (resource collection, no pagination) | `GET categories?all=true`, `GET pos/active-cashiers` |
| `{message, data}` | login (BO + POS), `GET auth/me`, `POST users`, `GET users/{id}`, `PUT users/{id}`, `POST materials`, `PUT materials/{id}`, `POST categories`, `PUT categories/{id}`, `POST movements`, `POST shifts`, `PUT shifts/{id}`, POS start/close/handover/current, force-close |
| `{data}` | `GET materials/{id}`, `GET categories/{id}` |
| `{message}` | logout, `PATCH users/{id}/deactivate`, `PATCH users/{id}/activate`, `DELETE materials/{id}`, `DELETE categories/{id}` |
| `{success, message, error?}` | `POST pos/auth/verify-pin` |
| `204 No Content` | `DELETE users/{id}`, `DELETE shifts/{id}` |

## Decision

The envelope stays as it is for this branch. A single canonical
`{message, data, meta?, links?}` shape is **not** applied, for three reasons:

1. **Locked contract.** The frontend applications (Back Office and POS) already
   consume these exact shapes (`response.data.data.user`, `data` directly for
   show endpoints, 204 for deletes, `success` for PIN verification). Renaming,
   wrapping or adding keys would be a breaking change for both clients.
2. **Tested behaviour.** Existing feature tests assert each shape
   (`assertJsonPath`, `assertJsonStructure`, status codes). The hardening plan
   forbids changing the tested JSON contract, so the tests would have to be
   rewritten rather than deleted, which contradicts that constraint.
3. **OpenAPI fidelity.** Scramble infers response schemas from the
   `response()->json([...])` literals in the controllers. Routing them through a
   helper removes that information from the generated `openapi.json`
   (25 of 36 operations would lose their response schema), making the
   published contract worse.

## If the envelope is unified later

Do it as a versioned breaking change (`/api/v2`) together with the frontends:

- `{message?, data, meta?, links?}` everywhere.
- `data.user` flattened to `data` for login/me.
- `success` flag dropped in favour of HTTP status codes.
- `204` kept for deletes, or a `{message}` body with `200` - pick one.

Until then, new endpoints should follow the dominant convention:
`{message, data}` for single-resource actions, resource collections for lists,
and `{message}` when there is nothing to return.
