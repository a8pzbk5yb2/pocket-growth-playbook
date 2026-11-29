# PowerBank API (PHP 8.2 + MySQL 8) — Hostinger setup

## Historical level commission recovery
Existing installations: import `database/migrations/008_historical_recovery.sql` after 007, then upload `services/historical-recovery.php`, `controllers/AdminRecoveryController.php` and the updated `controllers/admin.routes.php`. Publish the frontend. No recovery runs on deployment, page load or cron.

Open Admin → Commission Recovery. An admin creates an immutable draft policy specifying historical earning dates, the real commission-feature introduction timestamp (UTC), and documentary evidence that the existing referral edges reflect the hierarchy at those earning dates. B/C/D rules are explicitly 8%/4%/2%, half-up per-day paise rounding. A super admin must approve this policy before Preview. Do not approve the hierarchy attestation if historical edges changed or cannot be verified; the existing schema has no versioned referral history. Dates must end strictly before the feature start timestamp. No default historical entitlement is assumed.

Preview reconstructs 24-hour earning days only up to `days_credited`, within investment duration, and reconciles the full investment earning amount against successful original earning ledger entries. Mismatches and conflicting existing commission records are blocked for manual review, not topped up. Edges created after an earning date, deleted uplines, missing edges and cycles are excluded. Narrow dates if a preview exceeds 10,000 rows; it never silently truncates. Preview stores immutable line evidence and a SHA-256 snapshot. CSV exports include policy/batch/hash, original credits and recovered transaction references and neutralize spreadsheet formulas.

A super admin reviews the preview and explicitly Approves & Credits with a reason. Each credit inserts into the existing unique investment/day/level commission table and a separate append-only `promotional_reward_ledger` with deterministic `HCR-investment-day-level` references and unique commission/item constraints. Rewards are promotional only: they do not increase deposit/withdrawable/spendable balances, and existing wallet APIs/financial flows are unchanged. There is no redemption or conversion endpoint. Original investments, earnings and wallet transactions are never updated. Credits are dated at approval time, not backdated.

The complete batch is transactional. Original investments are locked in ID order using the same lock as live accrual; policy/batch locks and shared commission uniqueness prevent overlapping recovery/live payouts. Changed source data or existing credits invalidate an old preview. Repeated approval of a processed batch is a no-op. Policy creation/approval, preview, export, credit approval/result and failed credit attempts are recorded in admin activity logs. Preview snapshots and reward rows preserve beneficiaries, amounts and evidence. Viewer accounts can inspect/export only; ordinary admins can draft/preview; super admins alone approve policies or credit.

Run `tests/historical_recovery_test.php` against a disposable empty MySQL/MariaDB database ending in `_test` using the same PB_TEST_DB_* options as the referral tests. Never use production credentials. Historical policy dates and documentary hierarchy evidence require business approval before live use.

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
