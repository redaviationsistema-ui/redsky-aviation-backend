# Empty Legs contract API (Fase 5C)

## Client routes

- `GET /api/v1/client/empty-leg-bookings/{booking}/contract`
- `POST /api/v1/client/empty-leg-bookings/{booking}/contract/generate` (send `Idempotency-Key`)
- `GET /api/v1/client/empty-leg-bookings/{booking}/contract/pdf`
- `GET /api/v1/client/empty-leg-bookings/{booking}/contract/signed-pdf`

All routes require the authenticated owning client. PDF routes return private, no-store downloads only after path and SHA-256 checks.

## State payload

`GET` returns `success` and this `contract_state` object. Null dates and IDs are explicit; actions are server-authoritative.

```json
{
  "booking_id": 216,
  "contract": null,
  "status": "pending_settlement",
  "template": { "status": "not_configured", "version": null },
  "eligible": false,
  "generation_status": "not_started",
  "signature_status": "not_started",
  "actions": {
    "generate": false,
    "view_document": false,
    "download_signed_document": false,
    "sign": false
  },
  "reasons": ["booking_not_confirmed", "passengers_incomplete", "settlement_not_confirmed", "approved_template_unavailable"],
  "contract_id": null,
  "document_available": false,
  "signed_document_available": false,
  "snapshot_integrity": null,
  "generated_at": null,
  "signed_at": null
}
```

Possible blockers include `booking_not_confirmed`, `passengers_incomplete`, `settlement_not_confirmed`, `refund_or_financial_review`, `financial_review_open` and `approved_template_unavailable`. Template states are `not_configured`, `draft`, `pending_approval`, `approved`, `active`, `superseded`, `retired` or `integrity_invalid`.

## Template administration

Admin-only routes implement explicit transitions:

1. `POST /api/v1/admin/empty-leg-contract-templates` creates a draft with version, provider legal identity/contact, and reviewed legal sections.
2. `POST /api/v1/admin/empty-leg-contract-templates/{id}/submit` freezes its content hash and marks it pending review.
3. `POST /api/v1/admin/empty-leg-contract-templates/{id}/approve` requires a review reference and records approver/time.
4. `POST /api/v1/admin/empty-leg-contract-templates/{id}/activate` makes that approved version active and marks the previous active version superseded.
5. `POST /api/v1/admin/empty-leg-contract-templates/{id}/retire` withdraws an active or approved version.

Activation is a separate explicit action after approval. Current active resolution also checks the Blade view, legal-content and company-snapshot SHA-256 values. Generated documents keep their own immutable version and snapshot hashes.

### Read APIs for the Vue administration portal

All routes below require `auth.token` and the `admin` role. Read requests never create or regenerate a contract.

| Method and route | Purpose |
| --- | --- |
| `GET /api/v1/admin/empty-leg-contract-templates` (also `/admin/empty-legs/contract-templates`) | Paginated template list. Filters: `status`, `version`, `created_from`, `created_to`, `submitted_by_user_id`, `approved_by_user_id`; sort: `id`, `version`, `status`, `created_at`, `submitted_at`, `approved_at`, `activated_at`; `direction`, `per_page`. |
| `GET /api/v1/admin/empty-leg-contract-templates/{template}` (also `/admin/empty-legs/contract-templates/{template}`) | Template details, company snapshot, legal sections and up to 100 latest audit events. |
| `GET /api/v1/admin/empty-leg-contract-templates/{template}/events` (also nested alias) | Paginated template audit history (`per_page`). |
| `GET /api/v1/admin/empty-leg-contracts/summary` (also `/admin/empty-legs/contracts/summary`) | Aggregate contract, eligibility, settlement, signature and verified-document counters. |
| `GET /api/v1/admin/empty-leg-contracts` (also `/admin/empty-legs/contracts`) | Paginated contract list. Filters: `status`, `signature_status`, `financial_status`, `booking_id`, `client_id`, `provider_id`, `folio`, `template_version`, `generated_from`, `generated_to`, `signed_from`, `signed_to`, `flight_from`, `flight_to`; sort: `id`, `status`, `template_version`, `generated_at`, `signed_at`, `created_at`; `direction`, `per_page`. |
| `GET /api/v1/admin/empty-leg-contracts/{contract}` (also `/admin/empty-legs/contracts/{contract}`) | Contract and booking summary, current eligibility, reasons, actions, and document versions with integrity-gated download actions. |
| `GET /api/v1/admin/empty-leg-contracts/{contract}/events` (also nested alias) | Paginated contract lifecycle events (`per_page`). |
| `GET /api/v1/admin/empty-leg-contracts/{contract}/pdf` (also nested alias) | Downloads the current generated PDF after private-path and SHA-256 verification. |
| `GET /api/v1/admin/empty-leg-contracts/{contract}/signed-pdf` (also nested alias) | Downloads the signed PDF under the same checks. |

List and detail endpoints return the normal API `success` envelope. Paginated collections are named `templates`, `contracts` or `events`; summaries are returned as `summary`. Contract responses omit storage paths, raw snapshot data and hashes. Document action flags are computed from the same server-side integrity checks as the download endpoints. A missing, invalid or unavailable private file returns 404. Successful downloads use private `no-store` headers and create an audit record.

Example template list item:

```json
{
  "success": true,
  "templates": {
    "data": [{
      "id": 12,
      "name": "Contrato Empty Legs",
      "version": "2026-01",
      "status": "pending_approval",
      "created_at": "2026-12-21T18:00:00Z",
      "responsible": {"created_by": "Admin A", "submitted_by": "Admin A", "approved_by": null},
      "submitted_at": "2026-12-21T18:05:00Z",
      "approval_reference": null,
      "approved_at": null,
      "activated_at": null,
      "retired_at": null,
      "actions": {"view": true, "view_content": true, "view_history": true, "submit": false, "approve": true, "activate": false, "retire": false, "edit": false}
    }],
    "current_page": 1,
    "per_page": 20,
    "total": 1
  },
  "filters": {"status": "pending_approval"}
}
```

Example contract detail (document paths and file hashes are intentionally absent):

```json
{
  "success": true,
  "contract": {
    "id": 31,
    "folio": "EL-BOOKING-FOLIO-V1",
    "booking_id": 216,
    "booking": {"id": 216, "folio": "BOOKING-FOLIO", "status": "confirmed", "financial_status": "paid", "passenger_count": 1},
    "client": {"id": 44, "name": "Cliente"},
    "provider": {"id": 7, "name": "Prestador"},
    "route": {"origin": {"city": "Ciudad origen", "name": "Aeropuerto", "code": "AAA"}, "destination": {"city": "Ciudad destino", "name": "Aeropuerto", "code": "BBB"}},
    "flight": {"departure_at": "2026-12-22T18:00:00Z", "arrival_at": "2026-12-22T20:00:00Z"},
    "status": "document_available",
    "signature_status": "not_started",
    "template_version": "2026-01",
    "document_version": 1,
    "document_available": true,
    "signed_document_available": false,
    "actions": {"view": true, "view_history": true, "generate": false, "view_document": true, "download_signed_document": false, "sign": false},
    "documents": [{"version": 1, "template_version": "2026-01", "signature_status": "not_started", "document_available": true, "signed_document_available": false, "actions": {"download_document": true, "download_signed_document": false}}]
  }
}
```

The `summary` response exposes `eligible_reservations_without_contract`, `reservations_pending_settlement`, `contracts_pending_generation`, `documents_available`, `signed_documents_available`, `contracts_pending_signature`, `contracts_signed`, `contracts_cancelled`, `contracts_with_errors`, `templates_pending_approval`, `templates_by_status` and `contracts_total`. Counts are global query results, not values inferred from the current list page.

`GET /api/v1/admin/empty-leg-bookings/{booking}` now includes `contract_state` computed from current server-side eligibility. This is read-only and does not generate a document. The existing admin booking and contract routes remain admin-only.

### Provider contract visibility

`GET /api/v1/operator/empty-leg-bookings/{booking}/contract` requires an authenticated, verified provider. It returns contract state only when the booking belongs to one of that provider's Empty Leg publications; a booking outside the provider's scope returns 404. The response omits contract UUIDs, client identity and private document availability/download actions. Providers cannot generate, sign or download the client's contract through this endpoint.

### Read response shapes

Template list items expose identity/version/status, lifecycle dates, responsible user display names and server-computed available actions. Template detail adds the immutable legal content and company snapshot. The API does not expose edit actions because a submitted version is immutable; new legal content must be created as a new draft.

Contract list items expose booking folio/status/financial status, client and provider display names, route/flight, contract and signature status, eligibility reasons and safe document availability flags. `contract_state.status`, `reasons` and `actions` are calculated by the contract service, so the portal must render the returned values instead of deriving payment or generation permission locally.

## Generation response

`POST .../generate` returns `201` on a new PDF, `200` if the valid document already exists, `409` when eligibility/template is missing or another generation is in progress, and `503` if PDF generation fails. Replays with the same idempotency key return the original HTTP status/body.
