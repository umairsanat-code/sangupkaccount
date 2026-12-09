# Sangu Accounts — Project Notes

Internal accounting / back-office app for **Sangu Travel** (sangupk.com). It covers airline ticket sales,
payments, vendor (agent) payables, expenses, daily sale reports and a Visa/Umrah booking module.

## Stack
- **Laravel 8.83** (PHP), Blade views + jQuery + Yajra DataTables, Fortify auth, Spatie roles/permissions
- MySQL 8.4 database `sangupkc_account`
- PDF: barryvdh/laravel-dompdf, Excel: maatwebsite/excel
- Leftover packages from an older marketplace project ("eLoumo"): Firebase, Braintree, Twilio, Socialite,
  categories/products/buyers/sellers. Most of them are unused by the accounts features.

## Local dev (this machine)
Portable tools live in `.devtools/` (git-ignored): PHP 8.3 CLI, Composer, MySQL 8.4.

```bash
./dev.sh start            # starts MySQL (if needed) + app at http://127.0.0.1:8000
./dev.sh stop             # stops MySQL
./dev.sh mysql            # MySQL shell on sangupkc_account
./dev.sh artisan <cmd>    # php artisan ...
./dev.sh composer <cmd>   # composer ...
```

- Env file: **`.local.env`**, not `.env`. `bootstrap/environment.php` chooses the file by OS user:
  `staging` → `.staging.env`, `acceptance` → `.acceptance.env`, `production` → `.production.env`,
  anything else → `.local.env`.
- The repo has no `server.php`. The root `index.php` is the router (cPanel layout), so the dev server is
  `php -S 127.0.0.1:8000 -t public index.php`, not `artisan serve`.
- Composer is pinned to `platform.php = 8.1.31`, because production `.htaccess` uses `ea-php81`.
  Install with: `./dev.sh composer install --no-blocking --ignore-platform-req=php+ --ignore-platform-req=ext-grpc`
  (Laravel 8 packages carry security advisories, and laminas-code 3.x declares PHP ≤8.0).

## Domain model (main tables)
| Area | Tables | Notes |
|---|---|---|
| Tickets | `tickets`, `sales`, `profits`, `payment_tickets` | Creating a ticket (`TicketController@store`) writes Ticket + Sale + Profit (sale − purchase) and, optionally, a PaymentTicket in one transaction. |
| Customers / airlines | `customers`, `airlines` | |
| Agents/vendors (payables) | `agents`, `vendors` | `/agents` is backed by `AgencyController` and works on the `agents` table. `vendors` = payments made to agents. |
| Daily sale report | `daily_sale_tickets`, `daily_sale_ticket_payments` | Largest controller (`DailySaleTicketController`, ~1700 lines). Excel/PDF export. Non-admin staff mostly work here. |
| Expenses / cards | `expenses`, `card_payments` | |
| Visa & Umrah | `agencies`, `visa_umrah_bookings/services/payments/documents/expenses` | Under `/visa-umrah/*`, with its own dashboard and reports. |
| Inquiries, messages | `inquiries`, `import_messages` | |
| Audit | `activity_logs` | `LogsActivity` trait plus login/logout listeners. |
| Users/roles | `users` (camelCase columns: `firstName`, `createdAt`…), Spatie tables | Admins: users 1–3 (role `admin`). |

Routes: `routes/web.php`. Most screens sit behind `auth` + `admin.only` (`RedirectIfNotAdmin`).

## Users & access levels (role-based since 2026-12-01)
Spatie laravel-permission with **three roles** and one permission per module / extra right. The catalogue, the
URL → permission map and helpers are in `app/Support/Access.php`; the setup migration is
`2026_12_01_000001_set_up_superadmin_admin_staff_roles.php` (it removed the old roles admin/seller/buyer/user/Test).

| Role | Can use |
|---|---|
| **SuperAdmin** | Everything, always (`Gate::before` in `AppServiceProvider`). The only role that sees **Roles & permissions** (`/roles`). |
| **Admin** | What is ticked for it on Roles & permissions — starts with every module and extra right. Can never change, ban or delete a SuperAdmin, or make one. |
| **Staff** | Starts with Query (Task), PNR Tracker, Daily Cash Book and Ticket Rebranding. |

- **Bookings are a fixed rule by role, not a tick box** (`Access::seesAllBookings`, migration `2026_12_01_000002`): in the Daily
  Cash Book and PNR Tracker (lists, counts, badge, exports, details) Staff see only the entries they added themselves;
  Admin and SuperAdmin see everyone's (Staff, Admin and SuperAdmin entries).

- Every page goes through the `access` middleware (`App\Http\Middleware\CheckAccess`): the URL's first segment(s) map to a
  permission in `Access::PATHS` (longest match; unknown pages = SuperAdmin only). No access → back to the member's first
  page with a message (AJAX: 403). Banned members are refused at login and signed out on their next page.
- Extra rights: `records.edit` / `records.delete`
  (customers, tickets, expenses, airlines, agents, vendors — also enforced in the controllers), `payments.clear`
  (Cash Book "remaining payment clear"), `finance.view` (dashboard profit/reservations/vendor balances, the Cash Book
  summary grid and its totals, profit in the PNR Tracker).
- **Members** (`UserController`): add members with a role, change roles, edit, ban/activate, delete. Only a SuperAdmin can touch
  a SuperAdmin; nobody changes their own role or bans/deletes themselves; the last active SuperAdmin stays; members with
  bookings/records can't be deleted (ban them instead). The edit data no longer includes the password hash.
- Starting roles: SuperAdmin = qa@techswivel.com (M Farooq), Admin = Sanat, everyone else Staff. Umair has no account yet:
  add him on Members as Admin.
- Public sign-up is **off** (`Features::registration()` commented out in `config/fortify.php`, 2026-12-01): `/register` is a 404
  and members are only added on the Members page. If production caches its config, run `php artisan config:clear` after deploying.

Local test logins (one per role, `@sangu.test`, shared password) are in
`database/seeders/LocalTestUsersSeeder.php`. Run `./dev.sh artisan db:seed --class=LocalTestUsersSeeder`.
**Delete them before exporting a DB for production.** `model_has_roles` has no FK to `users`, so remove both:
```sql
DELETE FROM model_has_roles WHERE model_type='App\\Models\\User' AND model_id IN (SELECT id FROM users WHERE email LIKE '%@sangu.test');
DELETE FROM users WHERE email LIKE '%@sangu.test';
```

## Ticket Rebranding module (added 2026-11-24)
A browser-only tool (pdf.js + pdf-lib) that replaces another agency's branding on airline-ticket PDFs with
Planet Sangu Travels' branding. Tickets are processed in the user's browser and never uploaded.
- Sidebar: **Ticket Rebranding** (permission `module.ticket_rebranding`; Staff and Admin have it by default).
- `/ticket-rebranding` → `Admin\TicketRebrandingController@index` → view `admin/ticket_rebranding/index.blade.php`,
  which shows the module in an iframe inside the normal layout. The iframe keeps the module's CSS (`.btn`, `.toast`,
  `.row`, global `svg`…) from clashing with the AdminLTE/Bootstrap theme.
- `/ticket-rebranding/app/{path}` serves the module's own files from `resources/modules/ticket-rebranding`
  (only `index.html` and `assets/**`, whitelisted file types, `private` cache headers), behind `auth`.
- Module files are an **unmodified copy** of the standalone module (`~/Desktop/Ticket-Rebranding-SanguPK`).
  To update: replace `index.html` and `assets/` in `resources/modules/ticket-rebranding`. No other change is needed.
  Its default branding lives in `FACTORY` in `assets/app.js`. "Save as default" is stored in each browser's
  `localStorage` (key `ticketRebranding.defaults.v2`).

## PNR Tracker & TTL alerts (added 2026-11-24)
Replaces the team's Google Sheet. Full details, file map and go-live steps are in [PNR_ALERTS_PLAN.md](PNR_ALERTS_PLAN.md).
- Sidebar **PNR Tracker** (all users) at `/pnr-tracker`. Admins see every PNR; staff see and change only the PNRs they added
  (`DailySaleTicket::visibleTo()`, also used by the red badge). No vendor field (removed 2026-11-29; the `agent_id` column is unused).
  Each PNR is a `daily_sale_tickets` row (same as the Daily Cash
  Book). Statuses: `booked` = Reserved, `issue` = Ticketed, `reissue`, `cancel`, `expired`, `void`, `refunded`.
- Both entry points (tracker pop-up, Cash Book create/edit form) have the same PNR fields and rules
  (`App\Services\Pnr\PnrRules`), so a booking added in either shows on both pages.
- Alerts: one check every minute (`App\Services\Pnr\AlertRunner`, run in-process by the scheduler, also `php artisan pnr:alerts`)
  → WhatsApp group (Green-API) + email at 🟠 24h, 🔴 6h, 🔴 last call 1h and ⛔ passed (hours editable). Dedupe/retry log in
  `pnr_alert_logs`. Settings in `app_settings` (admins: PNR Tracker → Alert settings; the Green-API token is stored encrypted with APP_KEY).
- Daily reminders (same alert check, from 08:00 Madrid; `App\Services\Pnr\TravelReminderSender`):
  🔔 (2026-12-09) Reserved PNRs whose time limit has passed: from the next morning every 7 days, every day in the last
  7 days before travel, until ticketed, given a new time limit or closed (also without a travel date);
  🧳 (2026-12-01) Reserved PNRs whose time limit hasn't passed: from 30 days before the travel date, then every 7 days;
  ✈️ bookings travelling today (ticketed + on hold, flagged) go to a separate **“Travelling today” WhatsApp group**.
  Days, time, on/off and that group are in Alert settings.
- Add PNR has the **issue price** for every user (was admin-only “Net cost”) and the booking system / route / travel date
  in the main part. Card and bank payments (Add PNR, Add payment, Cash Book form) pick the account from
  `CardPayment::BANK_NAMES` (SANTANDER/BBVA/LACIAXA SANGU, BBVA/LACIAXA IMRO), saved as `daily_sale_ticket_payments.card_name`.
  `DailySaleTicketPayment` was missing `card_name` and `payment_stage` in `$fillable` (they were silently dropped) — fixed.
- **Needs the server cron** (`schedule:run` every minute; Alert settings shows the command and ✅/⛔ status, and “Run the alert
  check now”). Without it, alerts only go out from the backup check while someone uses the app (fix of 2026-12-09 in PNR_ALERTS_PLAN.md).
- Local: `MAIL_MAILER=log`, so alert emails go to `storage/logs/laravel.log`. Running `pnr:alerts` locally with the
  WhatsApp token saved **posts real messages to the team group**.

## UI rules (after the 2026-11-24 UI audit)
- `public/js/app.js` already contains jQuery 3.5, Bootstrap **4**, AdminLTE and toastr. `layouts/master.blade.php` loads
  DataTables 1.13.8 with Bootstrap 4 styling, Buttons and Responsive **once for every page**. Pages must not load their own
  jQuery, Bootstrap 5 or DataTables core/theme files: those caused different-looking tables, unstyled controls and broken
  modals. Page-specific libraries (JSZip/pdfmake for exports, select2, sweetalert) are fine.
- Shared spacing, alignment and font fixes live in `public/css/ui-fixes.css` (loaded after the layout's styles).
- Sidebar (2026-12-01): **Daily Cash Book** is one item that opens the tickets list (`/daily_report`, the old "New Tickets").
  The "Confirm Ticket" page is no longer shown: `/with-ticket` redirects to the Cash Book (`routes/web.php`); its
  controller method and view are kept in case it is wanted back.
- List pages: use `dom: DT_DOM` (defined in the layout) for the same toolbar everywhere.
- Card headers: `card-header d-flex justify-content-between align-items-center` with the title first and buttons last.
- Write Bootstrap 4 markup (`mr-2`, `font-weight-bold`, `text-right`, `data-toggle`). Bootstrap 5 classes/attributes
  (`me-2`, `fw-bold`, `data-bs-toggle`, `btn-close`, `form-select`, `g-3`) are shimmed for older pages only.
- Put page CSS/`<link>` tags inside `@section('style')`. Anything printed before `@section('content')` appears before
  `<!doctype>` and switches the browser to quirks mode.

## Known issues / things to watch (found during setup)
1. ~~Non-admin redirect to `testing_project.test`~~ fixed 2026-11-24: login + `RedirectIfNotAdmin` now use `route('daily_report.index')`.
2. **Public, unauthenticated utility routes:** `/test-cron`, `/config-clear`, `/run-activity-log-migration`
   (runs a migration with `--force`), `/test-email`. These should be protected or removed.
3. `/clients` returns 500 because the `clients` table doesn't exist in the DB (leftover module).
4. `php artisan route:list` fails because `routes/api.php` points to missing `Api\*` controllers (old marketplace API).
5. Migrations: tables `daily_sale_tickets`, `customer_files`, `inquiries`, `import_messages`, `visa_umrah_expenses`
   have no create-migration in the repo (a fresh install won't work). ~~The 2 unrecorded migrations broke
   `php artisan migrate`~~ fixed 2026-11-24: they now skip existing tables, so `migrate` works locally and on production.
   Daily Cash Book fixes done the same day: the `+2h` time-limit display, the edit form that moved the time limit
   2h later on every save, `reissue` blanking the status, and ticket numbers truncated to 2147483647 (the column is now text).
   Still open: editing a Cash Book ticket recomputes "pending" as sale − the edited stage's payment, ignoring
   payments added later with "Add payment".
   Since 2026-11-30 every Cash Book action on one ticket (invoice, edit, save, delete, status, add payment, details, history,
   add ticket number) loads it with `DailySaleTicket::visibleTo()`, so staff get 404 for a colleague's ticket.
   Since 2026-12-01 (role-based access) those Cash Book screens (Details, Payment history, Add ticket number, exports) belong
   to the Daily Cash Book module, so staff can use them on their own tickets.
6. No `composer.lock` in git (it's in `.gitignore`), so production's vendor versions are unknown.
7. Laravel 8 is end-of-life. `composer audit` reports 26 advisories in 7 packages.
8. **Check the production document root.** The repo-root `index.php` + cPanel-generated `.htaccess` suggest the domain
   points at the project root, not `public/`. If so, files such as `.local.env` (DB password, APP_KEY),
   `storage/logs/laravel.log` and `composer.json` may be downloadable. Verify, then block them.

## Deploying DB changes to cPanel later
- The production DB was dumped from phpMyAdmin (MySQL 8.4.3). Prefer **incremental SQL / migrations** over
  re-importing a full dump, because production keeps receiving new data while we develop.
- Production deploy previously ran via Bitbucket Pipelines + git-ftp (`bitbucket-pipelines.yml`).
- **Update of 2026-12-01** (PNR Tracker, alerts, roles): either `php artisan migrate --force` or, without a terminal,
  run [`database/sql/2026-12-01_production_update.sql`](database/sql/2026-12-01_production_update.sql) in phpMyAdmin
  (back up first). It is the same as the six pending migrations and records them in `migrations`, and it is **safe to run
  again**: done steps are skipped and the role setup is applied only once (later role changes are kept). Its last result
  shows the state (all "yes", 6 of 6 = up to date). Checked against copies of the production dump in 5 states. Then clear the cache (`/config-clear` as
  SuperAdmin, or `php artisan optimize:clear`), because Spatie caches roles/permissions for 24 h.
