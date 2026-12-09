# PNR Tracker & TTL Alerts — Implementation Plan

Planned 2026-11-24, based on the team's Google Sheet "PNR Tracker" and on the existing Daily Cash Book.
Status: **implemented locally on 2026-11-24 (all 4 phases, recommended choices). Not deployed yet.**
See "Implementation & go-live" at the end.

## Where we start from

**The sheet** (tabs: PNR Tracker / Dashboard / Settings)
- One row per booking: PNR, passenger, vendor, pax, airline, channel, route, travel date, **TTL**, status
  (Reserved → Ticketed / Cancelled / Expired / Void / Refunded), ticket number(s), fare, received, net cost, agent, remarks.
- Live countdown and colour: ⛔ TTL passed · 🔴 ≤ 6 h · 🟠 ≤ 24 h · 🟡 ≤ 48 h · 🟢 on hold · ✅ ticketed · ⚪ closed
  (the hours are set in Settings).
- Hourly check: alert when a Reserved PNR turns 🟠, again at 🔴, and once when the TTL passes. Alerts go to the team
  emails and to the WhatsApp group "Sangu Group 26" through **Green-API**.

**The app already holds most of this data.** The Daily Cash Book (`daily_sale_tickets`) stores PNR, pax, system,
time limit, prices, payments, ticket number and status (`booked` = on hold, `issue` = ticketed). A scheduler
(`app/Console/Kernel.php`) already emails 4 hard-coded addresses 1 h and 20 min before the time limit.
It has problems that this work fixes:

| Problem found | Effect |
|---|---|
| Cash Book lists add `+2 h` to the time limit | A TTL entered as 14:00 shows as 16:00, so staff think they have more time |
| Reminders ignore the status and use a 3-minute window that is re-sent every minute | Ticketed/cancelled PNRs are still reminded, the same email can go out up to 3 times, and a missed cron run means a missed alert |
| `reissue` isn't in the DB status enum (`reissued` is), and MySQL strict mode is off | Choosing "Reissue" silently blanks the status |
| Ticket number is one integer | Many are stored as 2147483647 (truncated); "157-…" or several numbers are rejected |
| The list defaults to today's bookings | Yesterday's on-hold PNRs disappear from view |
| `system` is free text and the table is latin1 | "AMADUES / AMADUED / GALELIO…"; accents and Urdu can't be stored |

## Approach

**One record per PNR, in the existing Daily Cash Book table.** A PNR added in the tracker is the same row that the
Cash Book, payments, invoices and exports already use, so there is no double entry. On top of it we add a
**PNR Tracker** screen for everyone, an **alert engine** that replaces today's reminder, and a **settings** page.

Status mapping (existing values are kept, so current reports keep working):

| Sheet | Stored as |
|---|---|
| Reserved (on hold) | `booked` |
| Ticketed | `issue` |
| Reissued | `reissue` (fixed) |
| Cancelled | `cancel` |
| Expired / Void / Refunded | `expired` / `void` / `refunded` (new) |

## 1. Database (one migration)
- `daily_sale_tickets`:
  - convert to utf8mb4 and extend the status enum (raw `ALTER`, since DBAL can't change enums);
  - `ticket_number` → text ("Ticket number(s)");
  - add `airline_id` (existing Airlines list), `agent_id` (vendor, from the existing Agents list: FLY PLANET, ZAYAAN…),
    `route`, `travel_date`, `pax_count`, `customer_phone` and `ticketed_at`;
  - index on (`status`, `time_limit`).
- New `pnr_alert_logs`: PNR, level, the TTL it was sent for, channel, sent/failed, error. It is unique per
  (PNR, level, TTL, channel), so nothing is sent twice, and alerts re-arm automatically when the airline extends the TTL.
- New `settings` (key/value): alert hours, channels, team emails, WhatsApp connection (token encrypted) and the
  booking-channel list.
- Clean-up:
  - normalise `system` spellings;
  - mark PNRs whose TTL had already passed before go-live as notified, so day 1 brings no flood of alerts;
  - register the 2 migrations whose tables already exist, so `php artisan migrate` works again.

## 2. PNR Tracker page (all users)
Sidebar item **PNR Tracker**, visible to everyone, on one screen:
- **Cards:** Open · ⛔ Passed · 🔴 Urgent · 🟠 Due soon · 🟡 Upcoming · ✅ Ticketed this month. Clicking a card filters the list.
- **List:** open PNRs, soonest TTL first, with the sheet's row colours and a live "Time left" countdown that updates
  every minute without a reload. Tabs: Open · Ticketed · Closed · All, plus search.
- **One-click actions per row:**
  - ✅ **Ticketed**: a pop-up for ticket number(s), which is optional; "Ticketed on" fills itself.
  - ⏱ **New TTL**.
  - ▾ Cancelled / Expired / Void / Refunded.
  - Edit, and Add payment (reuses the existing payment pop-ups).
- **➕ Add PNR** pop-up with only 3 required fields:
  - PNR: auto-capitals, 5–8 letters/digits, with a duplicate warning;
  - passenger;
  - TTL in Madrid time, which also accepts GDS style such as `25NOV 1700`.

  Optional fields: airline, channel, vendor, route, travel date, pax, sale price, amount received with its method,
  and remarks. Booking date = today, agent = the current user, status = Reserved.
- **Who sees what:** everyone sees all team PNRs, so anyone can ticket when the agent is away. Net cost and profit
  are shown to admins only.
- **Header:** an ⏰ badge with the number of 🔴/⛔ PNRs, on every page, next to the 🔔.

## 3. Alert engine
`php artisan pnr:alerts` runs every 5 minutes and replaces today's every-minute reminder:
1. Take Reserved PNRs that have a TTL and work out their level from the settings.
2. Alert when a PNR enters 🟠 Due soon (24 h), 🔴 Urgent (6 h) or 🔴 Last call (1 h, which keeps today's 1-hour
   email), and once at ⛔ TTL passed.
3. Skip anything already in `pnr_alert_logs` for that PNR + level + TTL.
4. Send **one combined message per channel per run**, so there's no spam, and log the result. Failed sends are
   retried on the next run, up to 3 times.

A missed cron run no longer loses alerts, and Ticketed/Cancelled PNRs are never alerted.

WhatsApp example:
```
🔴 URGENT – ticket within 6h
• O75U32 · YASIR ALI (5 pax) · Emirates BCN–ISB
  TTL Wed 25 Nov 17:00 (in 5h 10m) · Agent: M Farooq · Due €3,885
Open: https://…/pnr-tracker
```

## 4. Channels
- **Email:** a new HTML email, coloured by level, sent to the team list in Settings. The list is pre-filled with the
  4 addresses hard-coded today, and the existing SMTP setup is used.
- **WhatsApp group:** a small Green-API service (Laravel HTTP client → `sendMessage` to the group id `…@g.us`). It
  reuses the Green-API instance the sheet uses today. Green-API is unofficial (it links a WhatsApp Web session), which
  is the same risk the sheet already carries. Twilio, which is already in the code, can't post into WhatsApp groups.

## 5. Settings page (admin only)
- Alert hours: 6 / 24 / 48, plus last call at 1.
- Send by: WhatsApp + Email / WhatsApp only / Email only.
- Team emails.
- WhatsApp: Instance ID + token → **Load groups** → pick a group → **Send test**. Shows a status line such as
  "✅ Connected · last alert 23 Nov 20:06".
- Booking-channels list.

Airlines and vendors stay in the existing Airlines / Agents pages.

## 6. Build order
1. **Phase 1 – Tracker:** the migration, the fixes above, the PNR Tracker page and the sidebar item. Useful on its
   own because of the colours and countdown.
2. **Phase 2 – Email alerts:** alert engine, email, settings page and header badge; remove the old reminder.
3. **Phase 3 – WhatsApp:** Green-API service, group picker, test button and logs.
4. **Phase 4 – Go-live:** import the sheet's open PNRs (a one-off command reading the sheet's CSV), deploy, then turn
   off the sheet's hourly trigger so alerts aren't sent twice.

Tests:
- Automated: level boundaries (6 / 24 / 48 h, passed), status exclusions, no duplicates, re-arming after a TTL
  change, and retry of failed sends, with mail and HTTP faked.
- Manual: locally, a test PNR with a TTL 70 minutes away, then watch 🔴 Last call fire.

## 7. Production checklist
- cPanel cron every minute running `php artisan schedule:run`. The alerts depend on it (Alert settings shows the exact
  line and whether it runs; see "Alerts not arriving" at the end).
- Run only the new migrations, after the migrations-table fix.
- Fill in Settings: team emails and the Green-API credentials (from console.green-api.com or the sheet's Apps
  Script), then click **Send test**.
- Disable the sheet's trigger (Extensions → Apps Script → Triggers).

## Decisions needed
1. **Same table as the Daily Cash Book** (recommended) or a separate PNR module?
2. ~~**Staff see all PNRs** (recommended) or only their own?~~ Decided 2026-11-29: **staff see only their own**, admins see all.
3. **Alert points 24 h / 6 h / 1 h / passed** (recommended), dropping the 20-minute email?
4. **Reuse the sheet's Green-API instance?** Its Instance ID, API token and group will be needed in Phase 3.
5. **Is the server cron running?** Do the current 1-hour / 20-minute emails arrive today?

---

## Implementation & go-live (done 2026-11-24)

### What was built
| Piece | Where |
|---|---|
| Migrations | `database/migrations/2026_11_24_000001_add_pnr_tracking_to_daily_sale_tickets.php`, `…000002_create_app_settings_and_pnr_alert_logs_tables.php`. The old `…_create_daily_sale_ticket_payments_table` now skips an existing table, so `php artisan migrate` works again. |
| Models | `DailySaleTicket` (statuses, relations, `balanceDue()`), `AppSetting` (key/value, encrypted token), `PnrAlertLog` |
| Levels, time-limit parser | `app/Services/Pnr/PnrTracker.php`, `TtlParser.php` |
| Alert engine | `app/Services/Pnr/PnrAlertSender.php` + `PnrAlertMessage.php`, email `app/Mail/PnrTtlAlert.php` / `resources/views/emails/pnr_ttl_alert.blade.php` |
| WhatsApp | `app/Services/GreenApiService.php` (Green-API; the token is never logged) |
| Screens | `PnrTrackerController` + `resources/views/admin/pnr/index.blade.php` (all users: admins see every PNR, staff only the ones they added, via `DailySaleTicket::visibleTo()`); `PnrSettingsController` + `settings.blade.php` (admins) |
| Badge | `app/Http/View/Composers/PnrAttentionComposer.php`: ⏰ in the header and a red count on the sidebar item (staff: their own PNRs only) |
| Commands | `pnr:alerts` (the scheduler runs the same check every minute in `app/Console/Kernel.php`, see the 2026-12-09 fix below), `pnr:import-sheet` |
| Removed | The every-minute closure in `Kernel.php` and `app/Mail/TimeLimitReminder.php` + its view (replaced) |
| Cash Book form | Create/edit forms have the same PNR-tracking fields (booking status, airline, route, travel date, pax, phone; `_pnr_tracking_fields.blade.php`) and a System dropdown. A Cash Book booking is the same row in the PNR Tracker. Shared PNR rules/lists: `app/Services/Pnr/PnrRules.php` |
| Cash Book fixes | No more `+2h` on time limits in the lists **and in the edit form**, which used to move the time limit 2h later on every save; `reissue` status works; ticket numbers are text; adding a ticket number marks the booking Ticketed; the booking date is Madrid's date (it was the UTC date) |
| Tests | `tests/Unit/Pnr/*` (parser, levels) and `tests/Feature/Pnr/*` (Green-API, alert engine, both entry points, staff visibility; run against the local DB inside a transaction) |
| Added 2026-12-01 | Daily travel-date reminders (`TravelReminderSender`, run by `pnr:alerts`): 🧳 on-hold PNRs from 30 days before travel, then weekly; ✈️ “travelling today” list in its own WhatsApp group. Logged in `pnr_alert_logs` (levels `travel_hold` / `travel_today`, `ttl_at` = the day, channel `whatsapp_today` for that group). Add PNR: issue price for everyone, card / bank account for card and bank payments; booking systems in the owner's order. No new migration. |
| Changed 2026-11-29 | **No vendor field** in either form or in the PNR list (owner's request). The `agent_id` column added by the migration stays in the table but is no longer read or written, and `pnr:import-sheet` ignores the sheet's Vendor column. **Staff see only their own PNRs** (list, cards, red badge; a colleague's PNR returns 404); admins see all. Alerts still go to the whole team. 2026-11-30: the Cash Book's single-ticket pages and actions (invoice, edit, save, delete, status, add payment) check the same rule. |

Run the tests one folder at a time (PHPUnit 9 takes one path):
`./dev.sh artisan test tests/Unit/Pnr` and `./dev.sh artisan test tests/Feature/Pnr`.

### Go-live on cPanel (in this order)
1. **Back up the production database** (phpMyAdmin → Export).
2. Upload the code. No new Composer packages are needed.
3. Run `php artisan migrate --force` (6 migrations: 2 old ones as no-ops, PNR tracking, alert settings, roles), then
   `php artisan optimize:clear`. **Without a terminal:** run `database/sql/2026-12-01_production_update.sql` in
   phpMyAdmin instead (same result, safe to run again), then sign in as the SuperAdmin and open `/config-clear` once.
4. **Cron** (cPanel → Cron Jobs → Common Settings “Once Per Minute”). **PNR Tracker → Alert settings → Automatic alert
   check** shows the exact command for the server, with a Copy button, e.g.
   `cd /home/<user>/<app folder> && /opt/cpanel/ea-php81/root/usr/bin/php artisan schedule:run >/dev/null 2>&1`
   (or `/usr/local/bin/php`). Two minutes later that card must say **✅ Running every minute**.
5. Check that `APP_URL` (used for the links in alerts) and the `MAIL_*` SMTP settings are right in the production env file.
6. **PNR Tracker → Alert settings:**
   - paste the Green-API **API token**;
   - **Load my groups**, choose the **alerts group** and the **“Travelling today” group**, then **Save settings**;
   - **Send test email**, **Send test to the alerts group** and **Send test to this group** (travelling today).
   - The first run after 08:00 sends a 🧳 reminder for every Reserved PNR with a travel date in the next 30 days.
7. Import the sheet's open PNRs:
   `php artisan pnr:import-sheet "<sheet link>" --dry-run`, then the same command without `--dry-run`. Without SSH or Terminal, type the few open PNRs in by hand.
8. **Turn off the Google Sheet's hourly trigger** (Extensions → Apps Script → Triggers → delete), otherwise alerts are sent twice.
9. In the tracker, clean up old bookings still marked Reserved (they show as ⛔ TTL passed): mark them Ticketed, Expired or Cancelled.

---

## Fix 2026-12-09: automatic alerts not arriving, "Ticketed this month" card

**Reported:** the WhatsApp test message arrived, but no automatic alert did; the "✅ Ticketed this month" card did nothing when tapped.

**Why the alerts didn't arrive.** The alert code only ran when the server's cron job started `schedule:run`, which then
started `php artisan pnr:alerts` as a second PHP process. If the cron job is missing, or that second process can't start
(on shared cPanel hosting `proc_open` is often switched off, or the sub-process picks another PHP), nothing ran and nothing
said so: the output went to `/dev/null`. The "Send test" button worked because it sends from the page itself. A failed
WhatsApp send was also given up after 3 tries (15 minutes).

**What changed**
| Change | Where |
|---|---|
| One alert check (time-limit alerts + travel reminders), one at a time (cache lock, so two triggers never double-send); records when it ran and what started it (`app_settings`: `pnr.alerts_last_run`, `pnr.alerts_last_cron`, `pnr.alerts_last_trigger`) | `app/Services/Pnr/AlertRunner.php` |
| The scheduler runs it **every minute, inside its own PHP process** (`$schedule->call`), no second process | `app/Console/Kernel.php` |
| **Backup check:** after a page is served to a signed-in user, if no check ran for 3 minutes the app runs one (after the response is sent; at most one look a minute). So alerts still go out during office hours even if the cron stops. Off in tests and on the local `php -S` server; `PNR_ALERTS_BACKUP_CHECK=false/true` overrides | `app/Http/Middleware/RunPnrAlertsWhenDue.php` (web group), `config/pnr.php` |
| **Alert settings → Automatic alert check:** ✅ running / ⛔ not running, the exact cron command for this server with Copy, and **Run the alert check now** (sends whatever is due and lists what happened). Admins also get a red warning on the PNR Tracker while the cron isn't running | `PnrSettingsController@run`, `settings.blade.php`, `index.blade.php` |
| Failed sends are retried 1, 2, 4, 8, then every 15 minutes (30 attempts, about 7 hours) while the PNR stays at that level; WhatsApp is sent before email | `PnrAlertLog::shouldSend()`, `PnrAlertSender`, `TravelReminderSender` |
| "✅ Ticketed this month" opens the Ticketed tab with only this month's tickets (`?tab=ticketed&period=month`); bookings issued before the "ticketed on" date existed count by their booking date, in the number and in the list | `PnrTrackerController@index`, `DailySaleTicket::scopeTicketedSince()` |

No database change. Tests: `tests/Feature/Pnr/AlertRunnerTest.php`, `TicketedThisMonthTest.php`, retry tests in `PnrAlertSenderTest.php`.

### Alerts not arriving: checklist
1. **Alert settings → Automatic alert check.** ⛔ “not running” = the cron job is missing or failing: add the command shown
   there in cPanel → Cron Jobs (Once Per Minute). Still ⛔ after 2 minutes: the PHP path is wrong for this server; ask the
   host for the command-line PHP 8.1 path.
2. Click **Run the alert check now**. It lists the PNRs at an alert level and what was sent, skipped (not set up) or failed
   (with Green-API's error). “Nothing new to send” = the alerts due so far have already gone out.
3. Alerts only go for **Reserved** PNRs at 24 h / 6 h / 1 h before the time limit and when it passes (Alert settings hours);
   ticketed or cancelled PNRs never alert, and a PNR whose time limit is further away has nothing to send yet.
4. The yellow “Last failed alert” box on Alert settings shows Green-API's last error (e.g. the phone is logged out).

---

## Added 2026-12-09: reminders while the time limit has passed

**Asked for:** a friendly reminder for Reserved PNRs whose time limit (TTL) has passed but whose travel date is still
ahead (often a month or more), repeated every week, then every day in the last week before travel, until the PNR is
ticketed or rebooked with a new PNR.

**How it works** (`TravelReminderSender::ttlPassed()`, part of the daily reminders, from the daily time, 08:00 Madrid):
- Which PNRs: status Reserved, time limit passed **before today**, travel date today or later, or no travel date.
- When: from the morning after the time limit passed (the ⛔ TTL passed alert goes out when it passes), then every 7 days;
  **every day** once the travel date is within 7 days, up to and including the travel day. No travel date: every 7 days.
- Stops as soon as the PNR is ticketed or reissued, its time limit is changed to a later time (rebooked: edit the booking
  with the new PNR and time limit; if that one passes too, the reminders start again the next morning), it is marked
  Expired / Cancelled / Void / Refunded, or the travel date has gone.
- One message a day to the alerts WhatsApp group and the team emails (same channels as the alerts), in three groups:
  travel within 7 days (every day), travel later (every week), no travel date. Text: `TravelReminderMessage::ttlPassed()`;
  email: `App\Mail\PnrPassedReminder` + `emails/pnr_passed_reminder.blade.php`.
- The 🧳 on-hold reminder now leaves out PNRs whose time limit has passed (they get these instead), unless these are switched off.
- Settings (Alert settings → 2): on/off `pnr.passed_reminders` (default on), every `pnr.passed_every` days (7), every day
  within `pnr.passed_daily_days` days of travel (7). A settings form sent without these fields leaves them as they are.
- Logged in `pnr_alert_logs` (level `ttl_passed`, `ttl_at` = the day); the weekly count starts again when the time limit
  changes. Failed sends are retried like the alerts.

**After deploying:** the first run after 08:00 lists every Reserved PNR whose time limit has passed and whose travel date
hasn't gone, old ones without a travel date included. Mark the finished ones Ticketed / Expired / Cancelled and they drop off.
No database change. Tests: `tests/Feature/Pnr/TtlPassedReminderTest.php`.
