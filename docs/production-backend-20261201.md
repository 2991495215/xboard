# Production backend snapshot — 2026-12-01

This branch captures the running backend and payment plugin source. Production used an image based on XBoard commit 6d7df56 and applied file overrides at runtime. The backend source was compared against the container; production environment settings and data are not in this snapshot. The EZ_THEME frontend has its own repository and release branch.

## Admin assets

The admin patch expects the base bundle assets/index-CEIYH7i8.js. Stage these files beside one another in an isolated runtime:

| Repository path | Runtime path |
| --- | --- |
| .docker/admin-currency/admin-patch.php | /www/admin-currency-patch.php |
| .docker/admin-currency/disposable-email-patch.php | /www/disposable-email-patch.php |
| .docker/admin-currency/disposable-email-test-patch.php | /www/test-patch.php |

Run php /www/admin-currency-patch.php apply /www/public/assets/admin inside the isolated runtime to generate the admin asset and update its manifest.

## Migrations

The order migration requires a USD ledger, the usd_pricing_legacy_order_id setting, and no pending orders. It does not support rollback. Validate database prerequisites in an isolated environment before any deployment. The machine quota migration adds traffic settings and counters to the server machine table.

