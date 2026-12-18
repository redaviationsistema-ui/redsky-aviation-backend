# Empty Legs Outbox Operations

## Event processing

`skygroup:process-empty-leg-notifications` claims due records in batches and invokes the handler synchronously. It does not enqueue financial jobs or require `QUEUE_CONNECTION=database` or a queue worker. A unique event idempotency key prevents duplicate outbox records; delivery keys and the in-app notification idempotency key prevent duplicate deliveries.

Events without resolvable recipients finish with `status=no_recipients` and `processed_at` set. The outbox row and payload remain as audit history. Events with recipients remain pending while in-app notifications are disabled; they are deferred five minutes without consuming an attempt. With notifications enabled and push/email disabled, eligible recipients receive the in-app notification and the outbox event completes. Push and email continue to follow their independent flags.

Delivery failures use bounded exponential retries up to `EMPTY_LEG_NOTIFICATION_MAX_ATTEMPTS` (default 6). Exhausted failures remain visible as failed and continue blocking permanent deletion when a delivery is still unresolved; an operator must review that failure before deleting historical context. No SQL cleanup or status rewriting is part of recovery.

## Local configuration

For in-app event delivery without external channels:

```env
EMPTY_LEG_NOTIFICATIONS_ENABLED=true
EMPTY_LEG_PUSH_ENABLED=false
EMPTY_LEG_EMAIL_ENABLED=false
EMPTY_LEG_NOTIFICATION_MAX_ATTEMPTS=6
```

The checked-in `.env.example` retains false defaults. Do not copy these values into the production `.env` without the operator's authorization.

The Laravel scheduler already includes the processor every minute. For local scheduler operation, `php artisan schedule:work` runs other due scheduled commands too; only use it with an isolated environment. The single command can also be invoked directly for diagnostics:

```sh
php artisan skygroup:process-empty-leg-notifications --limit=100
```

`--event-id=<id>` restricts a diagnostic run to one existing event. Normal automatic processing omits that option.

## Render

`render.yaml` defines a dedicated one-shot Cron Job that runs the outbox command each minute. It uses the API service's environment values by reference and does not run `schedule:run`, `queue:work`, refunds, booking expiry, or other scheduled work. It requires the cron service to have access to the same PostgreSQL database and the following runtime settings from `laravel-api`: `APP_ENV`, `APP_KEY`, `APP_URL`, `DB_CONNECTION`, database connection variables, `DB_SSLMODE`, `FILESYSTEM_DISK`, and the three `EMPTY_LEG_*NOTIFICATIONS/PUSH/EMAIL_ENABLED` flags. Render currently charges a minimum monthly amount for each Cron Job service, so enabling this Blueprint service has a small ongoing cost.

Before enabling the Render Cron Job, confirm on the API service that in-app notifications are intentionally enabled and email/push remain disabled unless separately approved. No Render configuration was changed or deployed by this implementation. Render Cron Jobs are one-shot scheduled services configured with a cron expression and command; see [Render Cron Jobs](https://render.com/docs/cronjobs) and the [Blueprint YAML reference](https://render.com/docs/blueprint-spec).
