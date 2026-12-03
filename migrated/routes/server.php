<?php

declare(strict_types=1);

/**
 * Router script for PHP's built-in web server (composer start:api):
 *   php -S localhost:8083 -t public routes/server.php
 *
 * Kept outside public/ so it cannot be requested directly.
 *
 *  - /api and /api/...  -> the API gateway (public/api.php)
 *  - everything else    -> return false: the built-in server serves the request exactly as
 *                          plain `composer start` does. The frontend pages are never touched.
 *
 * In production, point the web server's /api/* rewrite at public/api.php instead.
 */

$path = rawurldecode((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/'));

if ($path === '/api' || str_starts_with($path, '/api/')) {
    require __DIR__ . '/../public/api.php';

    return true;
}

return false;
