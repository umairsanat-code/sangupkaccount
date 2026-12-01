<?php

/**
 * Laravel - A PHP Framework For Web Artisans
 *
 * @package  Laravel
 * @author   Taylor Otwell <taylor@laravel.com>
 */

$uri = urldecode(
    parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)
);

// Built-in PHP web server only (local development: `php -S … index.php`): let it send the real file
// from public/. On Apache (cPanel) the .htaccess serves those files; returning false there would send
// an empty page instead of the file (that broke the CSS on 2026-12-01).
if (PHP_SAPI === 'cli-server' && $uri !== '/' && file_exists(__DIR__.'/public'.$uri)) {
    return false;
}

require_once __DIR__.'/public/index.php';
