<?php

declare(strict_types=1);

/**
 * MedCare CRM — API gateway front controller.
 *
 * URLs (both reach the same routes from routes/routes.php):
 *   /api/...      with routes/server.php (composer start:api) or a web server rewrite of /api/* to this file
 *   /api.php/...  any PHP server, no rewrite needed (PATH_INFO)
 *
 * Stateless: MEDCARE_STATELESS stops includes/auth.php from starting a PHP session, so API
 * calls never create a session or session cookie. Authentication is the Bearer JWT only.
 */

const MEDCARE_STATELESS = true;

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../classes/Api/ApiException.php';
require_once __DIR__ . '/../classes/Api/ApiRequest.php';
require_once __DIR__ . '/../classes/Api/ApiResponse.php';
require_once __DIR__ . '/../classes/Api/ApiRouter.php';
require_once __DIR__ . '/../classes/Api/ApiGateway.php';
require_once __DIR__ . '/../routes/api.php';

/** @var array{web: list<array<string, mixed>>, api: list<array<string, mixed>>} $routes */
$routes = require __DIR__ . '/../routes/routes.php';

ApiGateway::fromRoutes($routes['api'])->run();
