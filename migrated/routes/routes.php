<?php

declare(strict_types=1);

/**
 * MedCare CRM — route table (the single list of every route in the application).
 *
 * Returned as plain data; nothing runs when this file is loaded.
 *
 * 'web' — the existing server-rendered pages (docs/architecture.md, "Entry Points"), listed
 *         for reference only. The gateway does not route, wrap or change them: PHP serves
 *         each file in public/ directly, at its own URL ('url' below), and each page still
 *         authenticates with its session + HttpOnly JWT cookie (require_login()).
 *
 * 'api' — the API gateway (public/api.php -> classes/Api/ApiGateway.php). Handlers are the
 *         functions in routes/api.php. Reached at /api/... (routes/server.php or a web
 *         server rewrite) or /api.php/... (no rewrite needed).
 *
 *         'auth' => true  : "Authorization: Bearer <JWT>" required (the default).
 *         'auth' => false : public. Only the login call; ApiGateway::PUBLIC_ROUTES also has
 *                           to list the route, otherwise a token is still required.
 *
 *         {id} placeholders match positive integers only. The tenant always comes from
 *         the token, never from the URL or body (CLAUDE.md rule 1).
 */

return [

    'web' => [
        ['name' => 'web.home',         'url' => '/index.php',        'file' => 'index.php',        'methods' => ['GET', 'POST'], 'description' => 'Session login / logout and main menu (no login required).'],
        ['name' => 'web.patients',     'url' => '/patients.php',     'file' => 'patients.php',     'methods' => ['GET', 'POST'], 'description' => 'Patient directory, search, inline patient creation.'],
        ['name' => 'web.appointments', 'url' => '/appointments.php', 'file' => 'appointments.php', 'methods' => ['GET', 'POST'], 'description' => 'Appointment listing and scheduling.'],
        ['name' => 'web.billing',      'url' => '/billing.php',      'file' => 'billing.php',      'methods' => ['GET', 'POST'], 'description' => 'Invoice list, total preview, payment recording.'],
        ['name' => 'web.reports',      'url' => '/reports.php',      'file' => 'reports.php',      'methods' => ['GET'],         'description' => 'Clinic revenue and doctor utilization report, CSV export.'],
    ],

    'api' => [
        // ---- Gateway --------------------------------------------------------------------
        ['name' => 'health',             'method' => 'GET',  'path' => '/health',                          'handler' => 'api_health',               'auth' => true],

        // ---- Authentication (includes/auth.php) -----------------------------------------
        // Login is the only call that issues a token without one.
        ['name' => 'auth.login',         'method' => 'POST', 'path' => '/login',                      'handler' => 'api_auth_login',           'auth' => false],
        ['name' => 'auth.me',            'method' => 'GET',  'path' => '/me',                         'handler' => 'api_auth_me',              'auth' => true],
        ['name' => 'auth.refresh',       'method' => 'POST', 'path' => '/refresh',                    'handler' => 'api_auth_refresh',         'auth' => true],

        // ---- Patients (public/patients.php, classes/PatientManager.php) ------------------
        ['name' => 'patients.index',     'method' => 'GET',  'path' => '/patients',                        'handler' => 'api_patients_index',       'auth' => true],
        ['name' => 'patients.store',     'method' => 'POST', 'path' => '/patients',                        'handler' => 'api_patients_store',       'auth' => true],
        ['name' => 'patients.show',      'method' => 'GET',  'path' => '/patients/{id}',                   'handler' => 'api_patients_show',        'auth' => true],

        // ---- Appointments (public/appointments.php, classes/AppointmentManager.php) ------
        ['name' => 'appointments.index', 'method' => 'GET',  'path' => '/appointments',                    'handler' => 'api_appointments_index',   'auth' => true],
        ['name' => 'appointments.store', 'method' => 'POST', 'path' => '/appointments',                    'handler' => 'api_appointments_store',   'auth' => true],

        // ---- Billing (public/billing.php, classes/BillingManager.php) --------------------
        ['name' => 'invoices.index',     'method' => 'GET',  'path' => '/invoices',                        'handler' => 'api_invoices_index',       'auth' => true],
        ['name' => 'invoices.preview',   'method' => 'POST', 'path' => '/invoices/preview-total',          'handler' => 'api_invoices_preview',     'auth' => true],
        ['name' => 'payments.store',     'method' => 'POST', 'path' => '/invoices/{id}/payments',          'handler' => 'api_payments_store',       'auth' => true],

        // ---- Reports (public/reports.php, classes/ReportService.php) ---------------------
        ['name' => 'reports.revenue',    'method' => 'GET',  'path' => '/reports/revenue',                 'handler' => 'api_reports_revenue',      'auth' => true],
    ],

];
