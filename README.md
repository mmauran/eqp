# Equipment Inventory

Hospital medical equipment and spare parts system. Requirements: `docs/requirements.pdf`.
PHP 8.3, SQLite (WAL, `storage/app.sqlite`), Twig, htmx, Bootstrap 5.

## Run (local)

    cd ~/apps/php83 && docker compose up -d        # http://localhost:8090/equ-inventory/

Commands inside the container:

    run() { docker exec -u "$(id -u):$(id -g)" -e HOME=/tmp -w /var/www/apps/equ-inventory php83_web "$@"; }
    run composer install
    run php bin/create-admin.php username "Your Name"
    run php tests/run.php

First sign in, add wards under Settings, then users and equipment.

## Progress

- [x] Phase 1: login and roles, users, settings, equipment register, transfers, history, search, audit (FR-01-04, FR-16)
- [x] Phase 2: spare parts and low-stock warning (FR-05, FR-06); light/dark mode
- [x] Phase 3: maintenance and calibration schedules, calendar, in-app reminders, work records (FR-07-09)
- [x] Phase 4: warranties and service contracts with expiry alerts (FR-10, FR-11)
- [ ] Phase 5: fault reports and requests (FR-12, FR-13)
- [ ] Phase 6: reports, Excel/PDF export, daily backup (FR-14, FR-15)

## Assumptions to confirm with the hospital

- Statuses: In service, Under repair, Out of service, Retired. Equipment is retired, never deleted.
- Biomedical "update condition" means changing status; only Admin/Store keeper can retire or restore.
- Required equipment fields: name, asset number (unique), ward, status.
- Equipment has no category (dropped on request, although FR-02 and FR-04 list it).
- Each ward staff account belongs to one ward.
- Automatic logout after 30 minutes idle; 5 failed logins lock the account for 15 minutes.
- Spare part compatibility is by equipment make + model. Low stock means below the minimum.
- Issues go to a ward; "use" is recorded against one equipment item. Parts are discontinued, never deleted.
- Reminders are in-app only (Admin and Biomedical), 14 days ahead by default (Settings). Email/cron not built.
- Intervals are in whole months. The calendar shows each schedule's next due date, not later repeats.
- Work records cannot be edited or deleted.
- Contract alerts are in-app (Admin and Biomedical), 60 days ahead by default. Close a contract once renewed or ended.
- A contract can cover several items; its cost is for the whole contract, in an unstated currency.
- Time zone Asia/Colombo (`APP_TIMEZONE`); English only.
- The permissions table (`src/Auth.php`) follows the proposed one in section 2.

`public/` is the only web-served folder. Production needs HTTPS.
