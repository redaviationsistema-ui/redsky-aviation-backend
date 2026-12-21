# Empty Legs visual fixtures for PostgreSQL A1

This tool is restricted to `127.0.0.1:55433/skygroup_a1_charter_test_fresh` as `skygroup_a1_test`, with data directory `/tmp/skygroup_charter_a1_pgdata_fresh`. It checks the connected server identity, prepared schema fingerprint, migration ledger and SHA-256 row fingerprint. It does not run migrations. The test Stripe gateway is fake and is bound in process memory; the command does not call Stripe or DocuSign.

The historical reason for the prior row-fingerprint mismatch could not be determined. The newly authorized baseline is `d1fcccc7cd2f484ed721ad21c2ea65412308544f23ee9e15ccbbda9c806657c4`. It does not certify preservation of data before this baseline was established.

Run commands from the Laravel repository. The wrapper reads the exact password entry from `~/.pgpass` into process environment only and does not print or write it.

```sh
scripts/testing/run-empty-legs-a1-fixtures.sh dry-run
scripts/testing/run-empty-legs-a1-fixtures.sh create --execute
scripts/testing/run-empty-legs-a1-fixtures.sh status --batch=<uuid>
scripts/testing/run-empty-legs-a1-fixtures.sh clean --batch=<uuid> --execute
```

Creation requires both `--execute` and the wrapper's `EMPTY_LEG_A1_FIXTURES=1`. The manifest and temporary passwords are stored under `$TMPDIR/skygroup-empty-legs-a1-fixtures` (directory `0700`, manifest `0600`), outside Git. The manifest lists accounts, provider, aircraft, airport, Empty Leg, publication, booking, payment, refund, template, contract and PDF IDs/paths. It contains temporary passwords; do not copy or publish it.

The batch includes a partial deposit, paid booking recorded before activating a template, paid booking with a generated private PDF, partial and full refunds through the fake gateway and refund service, failed payment, payment-creation uncertainty/review, and cancellation. It creates draft, pending-approval, active and retired templates. The current registry has no rejection operation, so no rejected-template fixture is fabricated.

Cleaning requires the batch UUID and removes only listed rows and private PDF paths. It checks the fingerprint against the authorized baseline afterward and fails if it differs. Keep the second batch only until the visual phase ends, then clean it with the same UUID.
