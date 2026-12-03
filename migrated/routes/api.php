<?php

declare(strict_types=1);

/**
 * MedCare CRM — API handlers: the links between the gateway and the existing system.
 *
 * Each route in routes/routes.php ('api' section) names one function here. A handler
 * gets an ApiRequest and returns an ApiResponse (or an array, sent as {"data": ...}).
 * Handlers contain no SQL of their own: they call the same layer the web pages use:
 *
 *   auth.*          -> includes/auth.php  (auth_api_login, jwt_issue_for_user)
 *   patients.*      -> classes/PatientManager.php
 *   appointments.*  -> classes/AppointmentManager.php (same SQL as public/appointments.php)
 *   invoices.*      -> classes/BillingManager.php, calculate_invoice_total()
 *   reports.*       -> classes/ReportService.php      (same SQL as public/reports.php)
 *
 * Security rules applied here:
 *  - Tenant and user ids come only from the verified token ($request->tenantId() /
 *    userId()), never from the request (CLAUDE.md rule 1).
 *  - national_id and insurance_policy_no are masked in responses; a card number is
 *    reduced to its last 4 digits before it reaches BillingManager; request bodies are
 *    never logged (CLAUDE.md rule 2).
 *  - Payment writes use BillingManager::recordPayment(), one DB transaction (rule 3).
 *  - Unexpected exceptions are turned into generic 500 / 503 responses by ApiGateway.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../classes/Api/ApiException.php';
require_once __DIR__ . '/../classes/Api/ApiRequest.php';
require_once __DIR__ . '/../classes/Api/ApiResponse.php';
require_once __DIR__ . '/../classes/PatientManager.php';
require_once __DIR__ . '/../classes/BillingManager.php';
require_once __DIR__ . '/../classes/AppointmentManager.php';
require_once __DIR__ . '/../classes/ReportService.php';

/** Base URL path of the API, for Location headers. */
const API_BASE_PATH = '/api';

/* =========================================================================
 * Gateway
 * ====================================================================== */

/**
 * GET /health — liveness only. Needs a token like every route except login.
 */
function api_health(ApiRequest $request): ApiResponse
{
    return ApiResponse::json(['status' => 'ok']);
}

/* =========================================================================
 * Authentication
 * ====================================================================== */

/**
 * POST /login — {"username": "...", "password": "..."}
 * The only call that does not need a token. Returns a Bearer JWT; sets no cookie.
 */
function api_auth_login(ApiRequest $request): ApiResponse
{
    $body     = $request->body();
    $username = $body['username'] ?? null;
    $password = $body['password'] ?? null;

    if (!is_string($username) || $username === '' || !is_string($password) || $password === '') {
        throw ApiException::unprocessable('username and password are required.');
    }

    $login = auth_api_login($username, $password);
    if ($login === null) {
        // Same message whether the user is unknown, inactive or the password is wrong.
        throw new ApiException(401, 'invalid_credentials', 'Invalid clinic credentials.');
    }

    return ApiResponse::json(api_token_payload($login['token'], $login['expires'], $login['user']));
}

/**
 * GET /me — the caller, from the token.
 */
function api_auth_me(ApiRequest $request): ApiResponse
{
    $user = $request->user();

    return ApiResponse::json(
        api_public_user($user),
        200,
        ['token_expires_at' => gmdate(DATE_ATOM, $user['exp'])]
    );
}

/**
 * POST /refresh — a new token for a caller whose token is still valid.
 * auth_api_user() has just re-checked that the account is active.
 */
function api_auth_refresh(ApiRequest $request): ApiResponse
{
    $user = $request->user();
    $jwt  = jwt_issue_for_user($user['id'], $user['tenant_id'], $user['role']);

    return ApiResponse::json(api_token_payload($jwt['token'], $jwt['expires'], $user));
}

/* =========================================================================
 * Patients
 * ====================================================================== */

/**
 * GET /patients?q=&status= — search by first / last name or exact MRN.
 */
function api_patients_index(ApiRequest $request): ApiResponse
{
    $manager  = api_patient_manager($request);
    $patients = $manager->searchPatients($request->query('q'), $request->query('status'));

    $counts = ['active' => 0, 'pending' => 0];
    foreach ($patients as $p) {
        if (isset($counts[$p['status']])) {
            $counts[$p['status']]++;
        }
    }

    return ApiResponse::json(
        array_map('api_patient_summary', $patients),
        200,
        ['count' => count($patients), 'active' => $counts['active'], 'pending' => $counts['pending']]
    );
}

/**
 * GET /patients/{id}
 */
function api_patients_show(ApiRequest $request): ApiResponse
{
    $patient = api_patient_manager($request)->getPatientById($request->param('id'));
    if ($patient === null) {
        throw ApiException::notFound('Patient not found.');
    }

    return ApiResponse::json(api_patient_detail($patient));
}

/**
 * POST /patients — same fields as the patients page form:
 * mrn, first_name, last_name, dob, gender, national_id, phone, email, address,
 * insurance_provider, insurance_policy_no.
 */
function api_patients_store(ApiRequest $request): ApiResponse
{
    $result = api_patient_manager($request)->createPatient($request->body());

    if (isset($result['error'])) {
        // PatientManager's messages are fixed strings ("Invalid email format", ...), safe to return.
        throw ApiException::unprocessable($result['error']);
    }

    return ApiResponse::created(['id' => $result['id']], API_BASE_PATH . '/patients/' . $result['id']);
}

/* =========================================================================
 * Appointments
 * ====================================================================== */

/**
 * GET /appointments?status=
 */
function api_appointments_index(ApiRequest $request): ApiResponse
{
    $rows = (new AppointmentManager($request->tenantId()))->listAppointments($request->query('status'));

    $appointments = array_map(static fn (array $a): array => [
        'id'               => (int) $a['id'],
        'appointment_date' => (string) $a['appointment_date'],
        'visit_type'       => (string) $a['visit_type'],
        'status'           => (string) $a['status'],
        'consultation_fee' => (float) $a['consultation_fee'],
        'patient'          => [
            'mrn'       => (string) $a['mrn'],
            'full_name' => trim((string) $a['first_name'] . ' ' . (string) $a['last_name']),
        ],
        'doctor_name'      => (string) $a['doctor_name'],
    ], $rows);

    return ApiResponse::json($appointments, 200, ['count' => count($appointments)]);
}

/**
 * POST /appointments — patient_id, doctor_id, appointment_date, visit_type,
 * chief_complaint, consultation_fee. Patient and doctor must belong to the caller's clinic.
 */
function api_appointments_store(ApiRequest $request): ApiResponse
{
    $patientId = api_positive_int($request->input('patient_id'));
    $doctorId  = api_positive_int($request->input('doctor_id'));
    $date      = trim($request->input('appointment_date'));
    $fee       = $request->input('consultation_fee');
    $fee       = $fee === '' ? '0' : $fee; // missing / empty = 0, as on the appointments page

    if ($patientId === null || $doctorId === null) {
        throw ApiException::unprocessable('patient_id and doctor_id must be positive integers.');
    }
    if ($date === '') {
        throw ApiException::unprocessable('appointment_date is required.');
    }
    if (!is_numeric($fee) || (float) $fee < 0) {
        throw ApiException::unprocessable('consultation_fee must be a number of zero or more.');
    }

    $result = (new AppointmentManager($request->tenantId()))->schedule(
        $patientId,
        $doctorId,
        $date,
        $request->input('visit_type'),
        $request->input('chief_complaint'),
        (float) $fee
    );

    if (isset($result['error'])) {
        throw ApiException::unprocessable($result['error']);
    }

    return ApiResponse::json(['id' => $result['id'], 'status' => 'scheduled'], 201);
}

/* =========================================================================
 * Billing
 * ====================================================================== */

/**
 * GET /invoices?status=
 */
function api_invoices_index(ApiRequest $request): ApiResponse
{
    $status   = $request->query('status');
    $invoices = api_billing_manager($request)->listInvoices($status !== '' ? $status : null);

    return ApiResponse::json(array_map('api_invoice', $invoices), 200, ['count' => count($invoices)]);
}

/**
 * POST /invoices/preview-total — subtotal, discount_percent, insurance_coverage.
 * Uses calculate_invoice_total() unchanged (MED-103 formula pending Finance confirmation).
 */
function api_invoices_preview(ApiRequest $request): ApiResponse
{
    $values = [];
    foreach (['subtotal' => null, 'discount_percent' => '0', 'insurance_coverage' => '0'] as $field => $default) {
        $raw = $request->input($field, $default ?? '');
        if (!is_numeric($raw)) {
            throw ApiException::unprocessable($field . ' must be a number.');
        }
        $values[$field] = (float) $raw;
    }

    return ApiResponse::json(calculate_invoice_total(
        $values['discount_percent'],
        $values['subtotal'],
        $values['insurance_coverage']
    ));
}

/**
 * POST /invoices/{id}/payments — amount, payment_method, card_number (optional).
 * The card number is reduced to its last 4 digits here; the full number goes no further.
 */
function api_payments_store(ApiRequest $request): ApiResponse
{
    $amount = $request->input('amount');
    $method = trim($request->input('payment_method'));

    if (!is_numeric($amount)) {
        throw ApiException::unprocessable('amount must be a number.');
    }
    if ($method === '' || strlen($method) > 32) {
        throw ApiException::unprocessable('payment_method is required (at most 32 characters).');
    }

    $result = api_billing_manager($request)->recordPayment(
        $request->param('id'),
        (float) $amount,
        $method,
        $request->userId(),
        api_mask_card($request->input('card_number'))
    );

    if (isset($result['error'])) {
        if ($result['error'] === 'Invoice not found') {
            throw ApiException::notFound('Invoice not found.');
        }
        throw ApiException::unprocessable($result['error']);
    }

    return ApiResponse::json($result, 201);
}

/* =========================================================================
 * Reports
 * ====================================================================== */

/**
 * GET /reports/revenue?from=Y-m-d&to=Y-m-d&format=json|csv
 * The date filter applies only when both dates are given (as in the reports page).
 */
function api_reports_revenue(ApiRequest $request): ApiResponse
{
    $from   = $request->query('from');
    $to     = $request->query('to');
    $format = strtolower($request->query('format', 'json'));

    foreach (['from' => $from, 'to' => $to] as $name => $value) {
        if ($value !== '' && !ReportService::isValidDate($value)) {
            throw ApiException::unprocessable($name . ' must be a date in Y-m-d format.');
        }
    }
    if (!in_array($format, ['json', 'csv'], true)) {
        throw ApiException::unprocessable('format must be json or csv.');
    }

    $report = (new ReportService($request->tenantId()))->revenueByDoctor($from, $to);

    if ($format === 'csv') {
        return ApiResponse::csv(
            'clinic_report.csv',
            ['Doctor', 'Billed', 'Collected', 'Invoices'],
            array_map(
                static fn (array $d): array => [$d['doctor'], $d['billed'], $d['collected'], implode('; ', $d['invoices'])],
                $report['doctors']
            )
        );
    }

    $doctors = array_map(static fn (array $d): array => [
        'doctor'    => $d['doctor'],
        'billed'    => round($d['billed'], 2),
        'collected' => round($d['collected'], 2),
        'invoices'  => $d['invoices'],
    ], $report['doctors']);

    return ApiResponse::json($doctors, 200, [
        'from'            => $from !== '' && $to !== '' ? $from : null,
        'to'              => $from !== '' && $to !== '' ? $to : null,
        'total_billed'    => $report['total_billed'],
        'total_collected' => $report['total_collected'],
        'outstanding'     => $report['outstanding'],
    ]);
}

/* =========================================================================
 * Helpers (internal to the handlers)
 * ====================================================================== */

function api_patient_manager(ApiRequest $request): PatientManager
{
    return new PatientManager(db_pdo(), $request->tenantId(), redis_cache(), rabbitmq_publisher());
}

function api_billing_manager(ApiRequest $request): BillingManager
{
    return new BillingManager($request->tenantId(), redis_cache(), rabbitmq_publisher());
}

/**
 * @param array{id: int, tenant_id: int, username: string, full_name: string, role: string} $user
 * @return array<string, mixed>
 */
function api_token_payload(string $token, int $expires, array $user): array
{
    return [
        'access_token' => $token,
        'token_type'   => 'Bearer',
        'expires_in'   => max(0, $expires - time()),
        'expires_at'   => gmdate(DATE_ATOM, $expires),
        'user'         => api_public_user($user),
    ];
}

/**
 * @param array<string, mixed> $user
 * @return array{id: int, tenant_id: int, username: string, full_name: string, role: string}
 */
function api_public_user(array $user): array
{
    return [
        'id'        => (int) $user['id'],
        'tenant_id' => (int) $user['tenant_id'],
        'username'  => (string) $user['username'],
        'full_name' => (string) $user['full_name'],
        'role'      => (string) $user['role'],
    ];
}

/**
 * List view: the same columns the patients page shows.
 *
 * @param array<string, mixed> $p
 * @return array<string, mixed>
 */
function api_patient_summary(array $p): array
{
    return [
        'id'                 => (int) $p['id'],
        'mrn'                => (string) $p['mrn'],
        'first_name'         => (string) $p['first_name'],
        'last_name'          => (string) $p['last_name'],
        'full_name'          => (string) $p['full_name'],
        'dob'                => api_date_or_null($p['dob'] ?? null),
        'gender'             => (string) $p['gender'],
        'phone'              => $p['phone'] !== null ? (string) $p['phone'] : null,
        'email'              => $p['email'] !== null ? (string) $p['email'] : null,
        'insurance_provider' => $p['insurance_provider'] !== null ? (string) $p['insurance_provider'] : null,
        'status'             => (string) $p['status'],
    ];
}

/**
 * Detail view: an explicit allow-list of columns (getPatientById() selects *).
 * national_id and insurance_policy_no are masked to their last 4 characters.
 *
 * @param array<string, mixed> $p
 * @return array<string, mixed>
 */
function api_patient_detail(array $p): array
{
    $p['full_name'] = (string) $p['first_name'] . ' ' . (string) $p['last_name'];

    return api_patient_summary($p) + [
        'national_id_masked'         => api_mask_last4($p['national_id'] ?? null),
        'address'                    => isset($p['address']) ? (string) $p['address'] : null,
        'insurance_policy_no_masked' => api_mask_last4($p['insurance_policy_no'] ?? null),
        'created_at'                 => isset($p['created_at']) ? (string) $p['created_at'] : null,
        'updated_at'                 => isset($p['updated_at']) ? (string) $p['updated_at'] : null,
    ];
}

/**
 * @param array<string, mixed> $inv a listInvoices() row
 * @return array<string, mixed>
 */
function api_invoice(array $inv): array
{
    return [
        'id'                 => (int) $inv['id'],
        'invoice_no'         => (string) $inv['invoice_no'],
        'patient_id'         => (int) $inv['patient_id'],
        'appointment_id'     => $inv['appointment_id'] !== null ? (int) $inv['appointment_id'] : null,
        'patient'            => [
            'mrn'       => (string) $inv['mrn'],
            'full_name' => trim((string) $inv['first_name'] . ' ' . (string) $inv['last_name']),
        ],
        'subtotal'           => (float) $inv['subtotal'],
        'discount_percent'   => (float) $inv['discount_percent'],
        'insurance_coverage' => (float) $inv['insurance_coverage'],
        'tax_amount'         => (float) $inv['tax_amount'],
        'total_due'          => (float) $inv['total_due'],
        'amount_paid'        => (float) $inv['amount_paid'],
        'payment_method'     => $inv['payment_method'] !== null ? (string) $inv['payment_method'] : null,
        'card_last4'         => $inv['card_last4'] !== null ? (string) $inv['card_last4'] : null,
        'status'             => (string) $inv['status'],
        'issued_date'        => (string) $inv['issued_date'],
        'paid_at'            => $inv['paid_at'] !== null ? (string) $inv['paid_at'] : null,
    ];
}

/** PCI DSS: "****1234", or '' when fewer than 4 digits were sent (same rule as billing.php). */
function api_mask_card(string $raw): string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';

    return strlen($digits) >= 4 ? '****' . substr($digits, -4) : '';
}

/** "S1234567A" -> "****567A"; null / '' -> null; 4 characters or fewer -> "****". */
function api_mask_last4(mixed $value): ?string
{
    if (!is_scalar($value) || (string) $value === '') {
        return null;
    }
    $value = (string) $value;

    return '****' . (strlen($value) > 4 ? substr($value, -4) : '');
}

/** The legacy '0000-00-00' "no date" value becomes null. */
function api_date_or_null(mixed $value): ?string
{
    return is_string($value) && $value !== '' && !str_starts_with($value, '0000-00-00') ? $value : null;
}

function api_positive_int(string $value): ?int
{
    $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2_147_483_647]]);

    return $int === false ? null : $int;
}
