-- =====================================================================================================
-- Sangu Accounts: production database update (2026-12-01)
--
-- Brings the production database (MySQL 8, state of the 2026-11-24 dump) to what the new code needs.
-- It does the same as `php artisan migrate --force` for these six migrations, and records them as run:
--   2026_03_01_112347_create_daily_sale_ticket_payments_table        table already exists: only recorded
--   2026_04_13_000001_create_card_payments_table                     table already exists: only recorded
--   2026_11_24_000001_add_pnr_tracking_to_daily_sale_tickets         PNR tracking on the Daily Cash Book table
--   2026_11_24_000002_create_app_settings_and_pnr_alert_logs_tables  PNR alert settings + alert log
--   2026_12_01_000001_set_up_superadmin_admin_staff_roles            SuperAdmin / Admin / Staff + permissions
--   2026_12_01_000002_make_booking_visibility_a_fixed_role_rule
--
-- SAFE TO RUN AGAIN: every step checks what is already there and skips it. If `php artisan migrate --force`
-- (or an earlier run of this file) already updated the database, it changes nothing. The role setup is only
-- applied if it was never applied, so roles and permissions changed later in the app are left alone.
--   1. Back up the database first (phpMyAdmin → Export → Quick → SQL).
--   2. Run this whole file (phpMyAdmin → select the database → Import, or SQL tab → paste → Go).
--      The last result shows the state: everything "yes" / 6 of 6 means up to date.
--   3. Then clear the app's cache (roles and permissions are cached for 24 h): sign in as the SuperAdmin
--      (qa@techswivel.com) and open /config-clear once, or run `php artisan optimize:clear`.
-- Starting roles: SuperAdmin = qa@techswivel.com, Admin = sanat.sango@gmail.com, everyone else = Staff.
-- =====================================================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------------------------------
-- 1. Daily Cash Book table (daily_sale_tickets): PNR tracking                       [2026_11_24_000001]
-- -----------------------------------------------------------------------------------------------------

-- accents (José, Peña…) and Urdu names could not be stored in latin1
ALTER TABLE `daily_sale_tickets` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- status: the code uses "reissue" (the old enum only had "reissued"), plus the new statuses
-- (`updated_at` = `updated_at` keeps MySQL from changing the dates of the updated rows)
ALTER TABLE `daily_sale_tickets` MODIFY `status` ENUM('issue','cancel','booked','reissued','reissue','expired','void','refunded') NULL DEFAULT 'issue';
UPDATE `daily_sale_tickets` SET `status` = 'reissue', `updated_at` = `updated_at` WHERE `status` IN ('reissued', '');
ALTER TABLE `daily_sale_tickets` MODIFY `status` ENUM('booked','issue','reissue','cancel','expired','void','refunded') NULL DEFAULT 'issue';

-- ticket numbers like "157-2412345678", one or more per booking: text instead of a number
ALTER TABLE `daily_sale_tickets` MODIFY `ticket_number` VARCHAR(255) NULL;

-- PNR-tracking columns (each one only if it is missing)
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets' AND COLUMN_NAME = 'airline_id') = 0,
    'ALTER TABLE `daily_sale_tickets` ADD `airline_id` BIGINT UNSIGNED NULL AFTER `system`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets' AND COLUMN_NAME = 'agent_id') = 0,
    'ALTER TABLE `daily_sale_tickets` ADD `agent_id` BIGINT UNSIGNED NULL AFTER `airline_id`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets' AND COLUMN_NAME = 'route') = 0,
    'ALTER TABLE `daily_sale_tickets` ADD `route` VARCHAR(100) NULL AFTER `agent_id`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets' AND COLUMN_NAME = 'travel_date') = 0,
    'ALTER TABLE `daily_sale_tickets` ADD `travel_date` DATE NULL AFTER `route`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets' AND COLUMN_NAME = 'pax_count') = 0,
    'ALTER TABLE `daily_sale_tickets` ADD `pax_count` SMALLINT UNSIGNED NULL AFTER `pax_name`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets' AND COLUMN_NAME = 'customer_phone') = 0,
    'ALTER TABLE `daily_sale_tickets` ADD `customer_phone` VARCHAR(60) NULL AFTER `pax_count`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets' AND COLUMN_NAME = 'ticketed_at') = 0,
    'ALTER TABLE `daily_sale_tickets` ADD `ticketed_at` DATETIME NULL AFTER `ticket_number`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets' AND INDEX_NAME = 'dst_status_time_limit_index') = 0,
    'ALTER TABLE `daily_sale_tickets` ADD INDEX `dst_status_time_limit_index` (`status`, `time_limit`)', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- one spelling per booking system
UPDATE `daily_sale_tickets` SET `system` = 'Amadeus', `updated_at` = `updated_at`
    WHERE UPPER(TRIM(`system`)) IN ('AMADUES', 'AMADUED', 'AMADEUS', 'AMADEUSE');
UPDATE `daily_sale_tickets` SET `system` = 'Sabre', `updated_at` = `updated_at`
    WHERE UPPER(TRIM(`system`)) IN ('SABRE', 'SBR');
UPDATE `daily_sale_tickets` SET `system` = 'Galileo / Travelport', `updated_at` = `updated_at`
    WHERE UPPER(TRIM(`system`)) IN ('GALELIO', 'GALILEO', 'TRAVELPORT');
UPDATE `daily_sale_tickets` SET `system` = 'NDC EK', `updated_at` = `updated_at`
    WHERE UPPER(TRIM(`system`)) IN ('NDC EK', 'EMIRATES NDC', 'NDC EMIRATES');

-- -----------------------------------------------------------------------------------------------------
-- 2. PNR alert settings and alert log                                               [2026_11_24_000002]
-- -----------------------------------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `app_settings` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(100) NOT NULL,
  `value` text,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `app_settings_key_unique` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pnr_alert_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `daily_sale_ticket_id` bigint unsigned NOT NULL,
  `level` varchar(20) NOT NULL,
  `ttl_at` datetime NOT NULL,
  `channel` varchar(20) NOT NULL,
  `status` varchar(10) NOT NULL,
  `attempts` tinyint unsigned NOT NULL DEFAULT '0',
  `error` text,
  `sent_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pnr_alert_logs_unique` (`daily_sale_ticket_id`,`level`,`ttl_at`,`channel`),
  KEY `pnr_alert_logs_daily_sale_ticket_id_index` (`daily_sale_ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- default settings, only where not set yet (change them in PNR Tracker → Alert settings).
-- The WhatsApp instance, API token and groups are NOT here: enter them in Alert settings on the live site.
INSERT IGNORE INTO `app_settings` (`key`, `value`, `created_at`, `updated_at`) VALUES
    ('pnr.hours_upcoming',  '48',   NOW(), NOW()),
    ('pnr.hours_due',       '24',   NOW(), NOW()),
    ('pnr.hours_urgent',    '6',    NOW(), NOW()),
    ('pnr.hours_last_call', '1',    NOW(), NOW()),
    ('pnr.alert_channels',  'both', NOW(), NOW()),
    ('pnr.alert_emails',    'sanat.saad@gmail.com\nsangutravel@gmail.com\nAI92470@GMAIL.COM\nSanguTravel@yahoo.com', NOW(), NOW()),
    ('pnr.booking_systems', 'NDC TK\nAmadeus\nSabre\nGalileo / Travelport\nAirline website\nConsolidator\nNDC EK\nNDC LLEGO', NOW(), NOW());

-- -----------------------------------------------------------------------------------------------------
-- 3. Roles: SuperAdmin, Admin, Staff + one permission per module         [2026_12_01_000001 + 000002]
--    Change roles afterwards on the Members page, permissions on Roles & permissions (SuperAdmin).
-- -----------------------------------------------------------------------------------------------------

-- Applied only once: if the roles were already set up (by this file or by `php artisan migrate`), every
-- statement below that changes roles or who has them does nothing (@roles_done = 1).
SET @roles_done := (SELECT COUNT(*) FROM `migrations` WHERE `migration` = '2026_12_01_000001_set_up_superadmin_admin_staff_roles');

-- the three roles (the old "admin" role becomes "Admin" and keeps its id)
UPDATE `roles` SET `name` = 'SuperAdmin', `updated_at` = NOW() WHERE `guard_name` = 'web' AND LOWER(`name`) = 'superadmin' AND @roles_done = 0;
UPDATE `roles` SET `name` = 'Admin',      `updated_at` = NOW() WHERE `guard_name` = 'web' AND LOWER(`name`) = 'admin' AND @roles_done = 0;
UPDATE `roles` SET `name` = 'Staff',      `updated_at` = NOW() WHERE `guard_name` = 'web' AND LOWER(`name`) = 'staff' AND @roles_done = 0;
INSERT INTO `roles` (`name`, `guard_name`, `created_at`, `updated_at`)
    SELECT 'SuperAdmin', 'web', NOW(), NOW() FROM DUAL
    WHERE NOT EXISTS (SELECT 1 FROM `roles` WHERE `guard_name` = 'web' AND LOWER(`name`) = 'superadmin') AND @roles_done = 0;
INSERT INTO `roles` (`name`, `guard_name`, `created_at`, `updated_at`)
    SELECT 'Admin', 'web', NOW(), NOW() FROM DUAL
    WHERE NOT EXISTS (SELECT 1 FROM `roles` WHERE `guard_name` = 'web' AND LOWER(`name`) = 'admin') AND @roles_done = 0;
INSERT INTO `roles` (`name`, `guard_name`, `created_at`, `updated_at`)
    SELECT 'Staff', 'web', NOW(), NOW() FROM DUAL
    WHERE NOT EXISTS (SELECT 1 FROM `roles` WHERE `guard_name` = 'web' AND LOWER(`name`) = 'staff') AND @roles_done = 0;

SET @role_super := (SELECT `id` FROM `roles` WHERE `guard_name` = 'web' AND `name` = 'SuperAdmin' LIMIT 1);
SET @role_admin := (SELECT `id` FROM `roles` WHERE `guard_name` = 'web' AND `name` = 'Admin' LIMIT 1);
SET @role_staff := (SELECT `id` FROM `roles` WHERE `guard_name` = 'web' AND `name` = 'Staff' LIMIT 1);

-- the permissions (one per module + the extra rights)
INSERT INTO `permissions` (`name`, `guard_name`, `created_at`, `updated_at`)
SELECT p.`name`, 'web', NOW(), NOW() FROM (
    SELECT 'module.dashboard' AS `name`
    UNION ALL SELECT 'module.members'
    UNION ALL SELECT 'module.queries'
    UNION ALL SELECT 'module.customers'
    UNION ALL SELECT 'module.tickets'
    UNION ALL SELECT 'module.pnr_tracker'
    UNION ALL SELECT 'module.pnr_settings'
    UNION ALL SELECT 'module.cash_book'
    UNION ALL SELECT 'module.ticket_rebranding'
    UNION ALL SELECT 'module.visa_umrah'
    UNION ALL SELECT 'module.expenses'
    UNION ALL SELECT 'module.card_payments'
    UNION ALL SELECT 'module.airlines'
    UNION ALL SELECT 'module.agents'
    UNION ALL SELECT 'module.vendors'
    UNION ALL SELECT 'module.messages'
    UNION ALL SELECT 'module.activity_log'
    UNION ALL SELECT 'records.edit'
    UNION ALL SELECT 'records.delete'
    UNION ALL SELECT 'payments.clear'
    UNION ALL SELECT 'finance.view' 
) AS p
WHERE NOT EXISTS (SELECT 1 FROM `permissions` x WHERE x.`guard_name` = 'web' AND x.`name` = p.`name`);

-- what each role can do (SuperAdmin needs none: it may do everything)
DELETE FROM `role_has_permissions` WHERE `role_id` IN (@role_super, @role_admin, @role_staff) AND @roles_done = 0;
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`)
    SELECT `id`, @role_admin FROM `permissions`
    WHERE @roles_done = 0 AND `guard_name` = 'web' AND `name` IN (
        'module.dashboard',
        'module.members',
        'module.queries',
        'module.customers',
        'module.tickets',
        'module.pnr_tracker',
        'module.pnr_settings',
        'module.cash_book',
        'module.ticket_rebranding',
        'module.visa_umrah',
        'module.expenses',
        'module.card_payments',
        'module.airlines',
        'module.agents',
        'module.vendors',
        'module.messages',
        'module.activity_log',
        'records.edit',
        'records.delete',
        'payments.clear',
        'finance.view'
    );
INSERT INTO `role_has_permissions` (`permission_id`, `role_id`)
    SELECT `id`, @role_staff FROM `permissions`
    WHERE @roles_done = 0 AND `guard_name` = 'web' AND `name` IN ('module.queries', 'module.pnr_tracker', 'module.cash_book', 'module.ticket_rebranding');

-- one role per member: SuperAdmin = qa@techswivel.com (if that account doesn't exist: the first account
-- that had the old admin role), Admin = sanat.sango@gmail.com, everyone else Staff
SET @has_qa := (SELECT COUNT(*) FROM `users` WHERE LOWER(TRIM(`email`)) = 'qa@techswivel.com');
SET @fallback_super := COALESCE(
    (SELECT MIN(`model_id`) FROM `model_has_roles` WHERE `role_id` = @role_admin AND `model_type` = 'App\\Models\\User'),
    (SELECT MIN(`id`) FROM `users`)
);
DELETE FROM `model_has_roles` WHERE `model_type` = 'App\\Models\\User' AND @roles_done = 0;
INSERT INTO `model_has_roles` (`role_id`, `model_type`, `model_id`)
SELECT CASE
           WHEN LOWER(TRIM(u.`email`)) = 'qa@techswivel.com' OR (@has_qa = 0 AND u.`id` = @fallback_super) THEN @role_super
           WHEN LOWER(TRIM(u.`email`)) = 'sanat.sango@gmail.com' THEN @role_admin
           ELSE @role_staff
       END,
       'App\\Models\\User', u.`id`
FROM `users` u
WHERE @roles_done = 0;

-- remove the old roles (seller, buyer, user, Test) and any permission that is no longer used
-- (the permission clean-up is always safe: the app only uses the 21 permissions listed here)
DELETE FROM `model_has_roles` WHERE `role_id` NOT IN (@role_super, @role_admin, @role_staff) AND @roles_done = 0;
DELETE FROM `role_has_permissions` WHERE `role_id` NOT IN (@role_super, @role_admin, @role_staff) AND @roles_done = 0;
DELETE FROM `roles` WHERE `id` NOT IN (@role_super, @role_admin, @role_staff) AND @roles_done = 0;

DELETE FROM `model_has_permissions` WHERE `permission_id` IN (
    SELECT `id` FROM `permissions` WHERE NOT (`guard_name` = 'web' AND `name` IN (
        'module.dashboard',
        'module.members',
        'module.queries',
        'module.customers',
        'module.tickets',
        'module.pnr_tracker',
        'module.pnr_settings',
        'module.cash_book',
        'module.ticket_rebranding',
        'module.visa_umrah',
        'module.expenses',
        'module.card_payments',
        'module.airlines',
        'module.agents',
        'module.vendors',
        'module.messages',
        'module.activity_log',
        'records.edit',
        'records.delete',
        'payments.clear',
        'finance.view'
    ))
);
DELETE FROM `role_has_permissions` WHERE `permission_id` IN (
    SELECT `id` FROM `permissions` WHERE NOT (`guard_name` = 'web' AND `name` IN (
        'module.dashboard',
        'module.members',
        'module.queries',
        'module.customers',
        'module.tickets',
        'module.pnr_tracker',
        'module.pnr_settings',
        'module.cash_book',
        'module.ticket_rebranding',
        'module.visa_umrah',
        'module.expenses',
        'module.card_payments',
        'module.airlines',
        'module.agents',
        'module.vendors',
        'module.messages',
        'module.activity_log',
        'records.edit',
        'records.delete',
        'payments.clear',
        'finance.view'
    ))
);
DELETE FROM `permissions` WHERE NOT (`guard_name` = 'web' AND `name` IN (
    'module.dashboard',
    'module.members',
    'module.queries',
    'module.customers',
    'module.tickets',
    'module.pnr_tracker',
    'module.pnr_settings',
    'module.cash_book',
    'module.ticket_rebranding',
    'module.visa_umrah',
    'module.expenses',
    'module.card_payments',
    'module.airlines',
    'module.agents',
    'module.vendors',
    'module.messages',
    'module.activity_log',
    'records.edit',
    'records.delete',
    'payments.clear',
    'finance.view'
));

-- -----------------------------------------------------------------------------------------------------
-- 4. Record the six migrations as run, so `php artisan migrate` won't run them again
-- -----------------------------------------------------------------------------------------------------
SET @batch := (SELECT COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`)
SELECT m.`migration`, @batch FROM (
    SELECT '2026_03_01_112347_create_daily_sale_ticket_payments_table' AS `migration`
    UNION ALL SELECT '2026_04_13_000001_create_card_payments_table'
    UNION ALL SELECT '2026_11_24_000001_add_pnr_tracking_to_daily_sale_tickets'
    UNION ALL SELECT '2026_11_24_000002_create_app_settings_and_pnr_alert_logs_tables'
    UNION ALL SELECT '2026_12_01_000001_set_up_superadmin_admin_staff_roles'
    UNION ALL SELECT '2026_12_01_000002_make_booking_visibility_a_fixed_role_rule'
) AS m
WHERE NOT EXISTS (SELECT 1 FROM `migrations` x WHERE x.`migration` = m.`migration`);

-- -----------------------------------------------------------------------------------------------------
-- 5. What the database has now: all "yes" and 6 of 6 = up to date
-- -----------------------------------------------------------------------------------------------------
SELECT
    IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_sale_tickets'
        AND COLUMN_NAME IN ('airline_id', 'agent_id', 'route', 'travel_date', 'pax_count', 'customer_phone', 'ticketed_at')) = 7, 'yes', 'NO') AS `pnr_columns`,
    IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME IN ('app_settings', 'pnr_alert_logs')) = 2, 'yes', 'NO') AS `alert_tables`,
    (SELECT GROUP_CONCAT(`name` ORDER BY `name`) FROM `roles`) AS `roles`,
    (SELECT COUNT(*) FROM `permissions`) AS `permissions`,
    (SELECT COUNT(*) FROM `migrations` WHERE `migration` IN ('2026_03_01_112347_create_daily_sale_ticket_payments_table', '2026_04_13_000001_create_card_payments_table', '2026_11_24_000001_add_pnr_tracking_to_daily_sale_tickets', '2026_11_24_000002_create_app_settings_and_pnr_alert_logs_tables', '2026_12_01_000001_set_up_superadmin_admin_staff_roles', '2026_12_01_000002_make_booking_visibility_a_fixed_role_rule')) AS `migrations_of_6`;

-- Done. Now clear the app's cache (see step 3 at the top).
