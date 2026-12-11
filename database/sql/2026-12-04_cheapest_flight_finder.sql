-- =====================================================================================================
-- Sangu Accounts: production database update (2026-12-04) - Cheapest Flight Finder
--
-- Does the same as `php artisan migrate --force` for these three migrations, and records them as run:
--   2026_12_04_000002_create_flight_searches_table          every search with its parameters and results
--   2026_12_04_000003_add_flight_finder_permission          permission module.flight_finder for Admin and Staff
--   2026_12_04_000004_add_flight_finder_settings_permission permission module.flight_finder_settings for Admin
--                                                           (the SerpApi keys page; the SuperAdmin has every permission)
--
-- SAFE TO RUN AGAIN: every step checks what is already there and skips it. If `php artisan migrate --force`
-- (or an earlier run of this file) already updated the database, it changes nothing. Each permission is given
-- to its roles only on the first run, so if the SuperAdmin later unticks it for a role, it stays unticked.
--   1. Back up the database first (phpMyAdmin → Export → Quick → SQL).
--   2. Run this whole file (phpMyAdmin → select the database → Import, or SQL tab → paste → Go).
--      The last result shows the state: everything "yes" / 3 of 3 means up to date.
--   3. Then clear the app's cache (roles and permissions are cached for 24 h): sign in as the SuperAdmin and
--      open /config-clear once, or run `php artisan optimize:clear`.
--   4. Sign in as Admin or SuperAdmin → Cheapest Flight Finder → Settings, and add the SerpApi keys.
-- Needs the 2026-12-01 update (roles Admin / Staff) first. No queue table and no cron job are needed.
-- =====================================================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- have the permission steps been applied before (by this file or by `php artisan migrate`)?
SET @ff_permission_done := (SELECT COUNT(*) FROM `migrations` WHERE `migration` = '2026_12_04_000003_add_flight_finder_permission');
SET @ff_settings_done := (SELECT COUNT(*) FROM `migrations` WHERE `migration` = '2026_12_04_000004_add_flight_finder_settings_permission');

-- -----------------------------------------------------------------------------------------------------
-- 1. Searches                                                                        [2026_12_04_000002]
-- -----------------------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `flight_searches` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED DEFAULT NULL,
    `trip_type` VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL,
    `summary` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
    `params` JSON NOT NULL,
    `params_hash` CHAR(40) COLLATE utf8mb4_unicode_ci NOT NULL,
    `status` VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued',
    `progress_done` INT UNSIGNED NOT NULL DEFAULT '0',
    `progress_total` INT UNSIGNED NOT NULL DEFAULT '0',
    `progress_note` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `source` VARCHAR(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `cheapest_price` DECIMAL(12,2) DEFAULT NULL,
    `currency` VARCHAR(3) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `results` JSON DEFAULT NULL,
    `error` TEXT COLLATE utf8mb4_unicode_ci,
    `from_cache` TINYINT(1) NOT NULL DEFAULT '0',
    `started_at` TIMESTAMP NULL DEFAULT NULL,
    `finished_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `flight_searches_user_id_index` (`user_id`),
    KEY `flight_searches_params_hash_index` (`params_hash`),
    KEY `flight_searches_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------------------------------
-- 2. Permission "Cheapest Flight Finder" for Admin and Staff                         [2026_12_04_000003]
-- -----------------------------------------------------------------------------------------------------
INSERT INTO `permissions` (`name`, `guard_name`, `created_at`, `updated_at`)
SELECT 'module.flight_finder', 'web', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `guard_name` = 'web' AND `name` = 'module.flight_finder');

SET @ff_permission := (SELECT `id` FROM `permissions` WHERE `guard_name` = 'web' AND `name` = 'module.flight_finder' LIMIT 1);

INSERT INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT @ff_permission, r.`id` FROM `roles` r
WHERE @ff_permission_done = 0
  AND r.`guard_name` = 'web' AND r.`name` IN ('Admin', 'Staff')
  AND NOT EXISTS (SELECT 1 FROM `role_has_permissions` x WHERE x.`permission_id` = @ff_permission AND x.`role_id` = r.`id`);

-- -----------------------------------------------------------------------------------------------------
-- 3. Permission "Flight Finder settings (SerpApi keys)" for Admin                    [2026_12_04_000004]
-- -----------------------------------------------------------------------------------------------------
INSERT INTO `permissions` (`name`, `guard_name`, `created_at`, `updated_at`)
SELECT 'module.flight_finder_settings', 'web', NOW(), NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `guard_name` = 'web' AND `name` = 'module.flight_finder_settings');

SET @ff_settings := (SELECT `id` FROM `permissions` WHERE `guard_name` = 'web' AND `name` = 'module.flight_finder_settings' LIMIT 1);

INSERT INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT @ff_settings, r.`id` FROM `roles` r
WHERE @ff_settings_done = 0
  AND r.`guard_name` = 'web' AND r.`name` IN ('Admin')
  AND NOT EXISTS (SELECT 1 FROM `role_has_permissions` x WHERE x.`permission_id` = @ff_settings AND x.`role_id` = r.`id`);

-- -----------------------------------------------------------------------------------------------------
-- 4. Record the three migrations as run, so `php artisan migrate` won't run them again
-- -----------------------------------------------------------------------------------------------------
SET @batch := (SELECT COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`)
SELECT m.`migration`, @batch FROM (
    SELECT '2026_12_04_000002_create_flight_searches_table' AS `migration`
    UNION ALL SELECT '2026_12_04_000003_add_flight_finder_permission'
    UNION ALL SELECT '2026_12_04_000004_add_flight_finder_settings_permission'
) AS m
WHERE NOT EXISTS (SELECT 1 FROM `migrations` x WHERE x.`migration` = m.`migration`);

-- -----------------------------------------------------------------------------------------------------
-- 5. What the database has now: all "yes" and 3 of 3 = up to date
-- -----------------------------------------------------------------------------------------------------
SELECT
    IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'flight_searches') = 1, 'yes', 'NO') AS `table`,
    IF(@ff_permission IS NOT NULL AND @ff_settings IS NOT NULL, 'yes', 'NO') AS `permissions`,
    (SELECT GROUP_CONCAT(r.`name` ORDER BY r.`name`) FROM `role_has_permissions` rp JOIN `roles` r ON r.`id` = rp.`role_id`
        WHERE rp.`permission_id` = @ff_permission) AS `flight_finder_roles`,
    (SELECT GROUP_CONCAT(r.`name` ORDER BY r.`name`) FROM `role_has_permissions` rp JOIN `roles` r ON r.`id` = rp.`role_id`
        WHERE rp.`permission_id` = @ff_settings) AS `settings_roles`,
    (SELECT COUNT(*) FROM `migrations` WHERE `migration` IN ('2026_12_04_000002_create_flight_searches_table',
        '2026_12_04_000003_add_flight_finder_permission', '2026_12_04_000004_add_flight_finder_settings_permission')) AS `migrations_of_3`;

-- Done. Now clear the app's cache (see step 3 at the top) and add the SerpApi keys (step 4).
