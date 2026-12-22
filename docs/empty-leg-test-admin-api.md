# Empty Legs TEST access administration API

All routes require `auth.token`, an active admin account and the persisted permission shown below. The old `EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS` value is not an authorization fallback. Endpoints fail closed with HTTP 503 if the required financial permission schema is unavailable. No route accepts an `is_test` value from a client.

| Method | Route | Request | Response |
|---|---|---|---|
| GET | `/api/v1/admin/empty-legs/test-access/accounts` | none | `{success, accounts: {data, ...pagination}}` |
| GET | `/api/v1/admin/empty-legs/test-access/accounts/{account}` | row ID | `{success, account}` |
| POST | `/api/v1/admin/empty-legs/test-access/accounts` | `{user_id, reason}` | `{success, account}`; 201 |
| POST | `/api/v1/admin/empty-legs/test-access/accounts/{account}/revoke` | `{reason}` | `{success, account}` |
| GET | `/api/v1/admin/empty-legs/test-access/providers` | none | `{success, providers: {data, ...pagination}}` |
| POST | `/api/v1/admin/empty-legs/test-access/providers` | `{provider_id, reason}` | `{success, provider}`; 201 |
| POST | `/api/v1/admin/empty-legs/test-access/providers/{provider}/revoke` | `{reason}` | `{success, provider}` |
| GET | `/api/v1/admin/empty-legs/test-access/audit` | none | `{success, audit: {data, ...pagination}}` |

Authorization of administrators is persisted separately from authorization of TEST clients/providers. Assignment and revocation each require their own permission. Account/provider authorization records are retained; changes write actor, target, before/after, reason, IP, and user agent to `audit_logs`.

The A1 schema includes `financial_permissions` and `user_financial_permissions`. See `financial-permissions-phase-5c-5-2d-3b.md` for the API contract, permission catalog and deployment prerequisites. This document does not claim that production has been migrated or bootstrapped.

Provider association rejects any provider that already owns an Empty Leg or a non-TEST aircraft. This conservative rule prevents converting productive inventory. No existing reservation, payment, or contract is changed.
