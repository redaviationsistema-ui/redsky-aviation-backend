# Empty Legs TEST access administration API

All routes require `auth.token`, role `admin`, and the caller ID in `EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS`. They fail with HTTP 503 `EMPTY_LEG_TEST_SCHEMA_UNAVAILABLE` until the reviewed isolation migration exists. No route accepts an `is_test` value from a client.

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

Authorization uses existing `EMPTY_LEG_FINANCIAL_ADMIN_USER_IDS` plus the existing admin role middleware. Authorization and revocation rows are retained (inactive rows are reactivated, never deleted); each change writes actor, target, before/after, reason, IP, and user agent to `audit_logs`.

Provider association rejects any provider that already owns an Empty Leg or a non-TEST aircraft. This conservative rule prevents converting productive inventory. No existing reservation, payment, or contract is changed.
