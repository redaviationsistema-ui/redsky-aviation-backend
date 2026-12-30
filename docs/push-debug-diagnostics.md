# Push diagnostics (Debug only)

Three actions are intentionally separate:

- **Local simulation** displays a local notification from Flutter. It does not call FCM.
- **Payload validation** calls the debug API, builds the HTTP v1 message locally, and returns its platform, field names, and byte count. It does not request OAuth or contact FCM.
- **Remote test** sends one fixed notification to the authenticated user's own registered device. It does not create an outbox row, reservation, or Charter event.

The two API routes are available only when all server-side gates pass: `APP_ENV` is `local`, `development`, or `testing`; `APP_DEBUG=true`; `FIREBASE_DEBUG_PUSH_ENABLED=true`; and the authenticated user ID is listed in `FIREBASE_DEBUG_PUSH_USER_IDS`. The device UUID must belong to that same user and have a registered FCM token. These gates default closed. Keep them closed on production.

Example local development configuration (replace the ID only with an authorized test account):

```dotenv
APP_ENV=local
APP_DEBUG=true
FIREBASE_DEBUG_PUSH_ENABLED=true
FIREBASE_DEBUG_PUSH_USER_IDS=123
```

The Flutter buttons are compiled into Debug builds only. A successful remote response means FCM accepted the request; it does not prove APNs delivery or iOS display. Disable `FIREBASE_DEBUG_PUSH_ENABLED` after the controlled test and run `php artisan config:cache`.
