# PowerBank API (PHP 8.2 + MySQL 8) — Hostinger setup

1. hPanel → Databases → create a NEW MySQL database and user.
2. phpMyAdmin → import `database/migrations/001_schema.sql`, `002_settings.sql`, `003_first_invite.sql`, `004_seed_plans.sql`, `005_money_mxpay.sql`, `006_seed_tasks.sql`, and `007_referral_commissions.sql` in order.
3. Create a folder `powerbank_private` **outside** `public_html` (e.g. `domains/YOURSITE/powerbank_private/` or `/home/YOURUSER/powerbank_private/`). Copy `private/config.example.php` there as `config.php` and fill in DB details, a 64-char `jwt_secret`, your app origin, `cookie_domain` (`''` when using the `/api/public/v1` proxy), BlackSMS keys, and MxPay keys (`api_key`, `chid`, `webhook_token`, `public_base_url`, `app_url`).
4. Upload ONLY `api/v1/` to `public_html/api/v1/` (never upload `config.php`, `database/`, or `.zip` archives into `public_html/`). Make `storage/logs` writable.
5. Check `https://yourdomain.com/api/v1/health` returns `{"success":true,"data":{"status":"ok","db":"connected",...}}`.
6. Create the first admin via SSH/CLI on the server: `php bin/create-admin.php admin "Super Admin" "StrongPass123!" super_admin`.
7. (Optional) Add a daily Hostinger cron calling `php /path/to/bin/accrue-earnings.php` (earnings also accrue automatically on user wallet/dashboard reads).
7. In the app, set `VITE_API_BASE_URL=/api/public/v1` (with `API_UPSTREAM_URL=https://yourdomain.com/api/v1` in server env) or `VITE_API_BASE_URL=https://yourdomain.com/api/v1`.

Cookies use `SameSite=Lax`, so the app must be served from the same main domain (e.g. `app.yourdomain.com`).
Responses: `{ success: true, data, meta? }` or `{ success: false, error: { code, message, fields? } }`.

SMS codes: sent through BlackSMS (blacksms.in). In `config.php` set `sms.provider` to `blacksms` and fill in your BlackSMS API key and sender ID. Leave it as `log` to test without sending real SMS.

## Maintenance mode
Upload the updated `api/v1/index.php` and `api/v1/middleware/maintenance.php` to Hostinger. No migration is required: the admin switch saves `maintenance_mode` in `platform_settings`. `/status` exposes only the maintenance boolean. User endpoints return HTTP 503 while enabled; admin access, CSRF, logout, health and authenticated gateway callbacks remain available. User screens check status every 15 seconds and on focus. Run the standalone rules check with `php tests/maintenance_test.php`.

## Three-level daily referral commissions
### Downline activity and reminders
Upload `api/v1/services/downline.php`, `controllers/UserController.php`, `controllers/AdminUsersController.php`, `controllers/AdminContentController.php`, and `controllers/admin.routes.php` together. No new migration is needed; existing investment tables and migration 007 must already be installed. `/me/referrals` includes level B/C/D members and activity/performance totals; admin-only `/admin/users/{publicId}/downline` provides the same scoped data for a selected user. An active referral has at least one purchased investment with active status and an unexpired duration; account status is not changed. Expired plans count as inactive even before the next accrual job. Deleted users are excluded without shifting their descendants' levels; cycles and duplicates are excluded.

The Team Levels screen shows commissions, member filters and manual WhatsApp reminders for inactive members. Clicking a reminder opens WhatsApp with a prefilled message; the user must send it themselves. No messages are sent automatically and no WhatsApp Business account is needed. Run `php tests/downline_test.php` for activity and traversal rules.

For an earning user, their direct inviter (B) receives 8%, that inviter's inviter (C) receives 4%, and the next inviter (D) receives 2% of daily investment earnings. ₹100 daily earnings credits ₹8 / ₹4 / ₹2 to the three uplines' withdrawable wallets, in addition to (not deducted from) the earning user's ₹100. No commission is generated on deposits, tasks, referral commissions, or the existing first-deposit bonus; that separate bonus is unchanged.

**Existing installations:** import only `database/migrations/007_referral_commissions.sql` in phpMyAdmin first, then upload the updated `api/v1/services/ledger.php`. Do not reimport older migrations. Existing investments participate from their next uncredited earning day; earnings already credited before deployment are not backfilled.

Each day is rounded independently to the nearest paise (half up). Catch-up accrual pays each newly due day, capped at the investment duration. Missing uplines receive nothing, deleted uplines are skipped without moving other levels, and self-referrals/cycles are stopped. A unique investment/day/level audit record and the existing investment row lock prevent repeat payment; earnings, commissions, audit records, and wallet history all commit or roll back together. Commission credits appear in the existing wallet transaction history as Referral Bonus with a level/rate/source note. Account login restrictions do not change entitlement to commission; nondeleted uplines receive it even if inactive/blocked.

Commissions run on the existing daily earnings paths (Home/Wallet and the CLI job). For automatic credits even when users do not open the app, upload `bin/accrue-earnings.php` outside `public_html` alongside `api/`, and schedule `php /absolute/path/to/backend/bin/accrue-earnings.php` hourly in Hostinger. Configure `PB_CONFIG` there if needed. The existing 24-hour investment earning intervals remain unchanged; repeat cron runs are safe.

Run the isolated database tests (never against production): `PB_TEST_DB_NAME=powerbank_referral_test PB_TEST_DB_PORT=33307 PB_TEST_DB_USER=root php tests/referral_commissions_test.php`. Create this empty database first. The name must end in `_test`; the test creates its schema, refuses existing users/plans, and removes its fixtures afterward. Optional `PB_TEST_DB_HOST` and `PB_TEST_DB_PASSWORD` configure the isolated connection.
