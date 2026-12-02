# HR Backend (نظام إدارة القوى البشرية)

The backend of the personnel system that replaces the workbook «نظام إدارة القوى البشرية — ملف واحد».
A Laravel 12 REST API on PostgreSQL 16, built the same way as the recruitment system: a modular monolith
(`app/Modules/*`), constraints in the database, append-only history, Arabic messages, device-bound staff login.

- **Status:** Steps 1 to 7 complete; Step 8 (the frontend's feedback) under way, batches 8.1 to 8.4 done (Step 1: foundation, staff accounts and roles, device-bound login, audit log; Step 2: settings; Step 3: the employee's file; Step 4: the records; Step 5: the documents; Step 6: the forms, dashboards and exports; Step 7.1: the workbook import; Step 7.2: the Docker deployment; batch 8.1: the frontend's items 1 to 7; batch 8.2: items 8 to 14 and the Employees review's fixes; batch 8.3: the owner's answers of 2 Dec and the security guide where it fits; batch 8.4: central and branch data entry, the data each cannot see, the supervisor's additions, and the import's unrecognised columns).
- **Documentation:** [`docs/code-documentation.md`](docs/code-documentation.md) (what and how),
  [`docs/decisions.md`](docs/decisions.md) (why, and the open questions),
  [`docs/security.md`](docs/security.md) (the security guide, item by item).
- **CI:** [`.github/workflows/ci.yml`](.github/workflows/ci.yml): the tests on PostgreSQL 16, Pint, Scramble and
  `composer audit`.

## Quick start (development)

```bash
composer install
cp .env.example .env && php artisan key:generate
psql -U postgres -c "CREATE DATABASE hr;" -c "CREATE DATABASE hr_test;"
php artisan migrate --seed          # demo accounts: admin, supervisor, manager, entry — password: DevUsersSeeder::PASSWORD
php artisan serve
php artisan test                    # 220 tests on PostgreSQL
```

Log in like the desktop app will, with the reference client:

```bash
node tools/device-client.mjs register http://127.0.0.1:8000            # prints the device id and fingerprint
php artisan staff:approve-device <device-id> admin --fingerprint="…"
node tools/device-client.mjs login http://127.0.0.1:8000 <device-id> admin '<the demo password>'
```

API documentation (local only): <http://127.0.0.1:8000/docs/api>.

## Deployment

`docker compose up -d --build` with `APP_KEY`, `APP_URL`, `HR_IDENTITY_HASH_KEY`, `DB_PASSWORD` (the database's
owner, for the migrations), `DB_APP_PASSWORD` (the application's own role) and, behind a proxy, `TRUSTED_PROXIES`;
then `staff:create-admin` and `staff:approve-device`. Backups, the proxy's settings and upgrades:
[`docs/code-documentation.md`](docs/code-documentation.md), section 16.

## Plan

| Step | Builds |
| ---- | ------ |
| 1 ✓ | Foundation, staff identity and roles, device-bound login, access management, audit log |
| 2 ✓ | Settings: 27 managed lists (28 with the payment methods of 4.1), the organisational structure, holidays, branch settings |
| 3 ✓ | Employees: the 159 workbook columns, review and history, the identity guard, cycles, completeness |
| 4 ✓ | Records: movements, monthly attendance, conduct, debts and their payments; notifications and the sidebar counts (4.1) |
| 5 ✓ | Documents: the 13 attachments as uploaded files, reviewed, with their history; the conduct record's document |
| 6 ✓ | Views and reports: the per-person forms on screen and as PDF, the dashboards, Excel exports |
| 7 ✓ | Import of existing workbooks (7.1); the Docker deployment and its guide (7.2) |
| 8 | The frontend's feedback, in its order (8.1 ✓: items 1–7; 8.2 ✓: 8–14 and the Employees review's fixes), with the security guide's applicable parts (8.3 ✓) and the owner's data entry rules (8.4 ✓), then items 15 onward |
