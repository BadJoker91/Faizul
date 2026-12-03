<?php

declare(strict_types=1);

/**
 * AppointmentManager — appointment listing and scheduling for one tenant.
 *
 * Same SQL and rules as public/appointments.php (MED-102), moved into a class so the
 * API gateway (routes/api.php) can use them. public/appointments.php is not changed;
 * moving the page onto this class is a separate refactoring step.
 *
 *  - Rule 1: every query is scoped to tenant_id; the patient and doctor must belong to the
 *    same tenant before an insert, and the list JOINs require it too.
 *  - Rule 3: prepared statements only (config/db.php).
 *  - Database errors are thrown (PDOException) for the caller to handle.
 *
 * Not changed (MED-102 open questions, business decisions): appointment_date and
 * visit_type are not validated beyond what MySQL accepts.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class AppointmentManager
{
    public function __construct(private readonly int $tenantId)
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('A valid tenant id is required.');
        }
    }

    /**
     * This tenant's appointments, newest first; $status '' = all.
     *
     * @return array<int, array<string, mixed>>
     * @throws PDOException
     */
    public function listAppointments(string $status = ''): array
    {
        $sql = 'SELECT a.id, a.appointment_date, a.visit_type, a.status, a.consultation_fee, '
             . 'p.mrn, p.first_name, p.last_name, u.full_name AS doctor_name '
             . 'FROM appointments a '
             . 'JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id '
             . 'JOIN users u ON u.id = a.doctor_id AND u.tenant_id = a.tenant_id '
             . 'WHERE a.tenant_id = :tenant_id';
        $params = ['tenant_id' => $this->tenantId];

        if ($status !== '') {
            $sql .= ' AND a.status = :status';
            $params['status'] = $status;
        }
        $sql .= ' ORDER BY a.appointment_date DESC';

        return db_fetch_rows($sql, $params);
    }

    /**
     * Schedule an appointment for a patient and doctor of this tenant.
     *
     * @return array{id: int}|array{error: string}
     * @throws PDOException
     */
    public function schedule(
        int $patientId,
        int $doctorId,
        string $appointmentDate,
        string $visitType,
        string $chiefComplaint,
        float $consultationFee
    ): array {
        $ownsPatient = db_fetch_one(
            'SELECT id FROM patients WHERE id = :patient_id AND tenant_id = :tenant_id LIMIT 1',
            ['patient_id' => $patientId, 'tenant_id' => $this->tenantId]
        );
        $ownsDoctor = db_fetch_one(
            'SELECT id FROM users WHERE id = :doctor_id AND tenant_id = :tenant_id LIMIT 1',
            ['doctor_id' => $doctorId, 'tenant_id' => $this->tenantId]
        );

        if ($ownsPatient === null || $ownsDoctor === null) {
            return ['error' => 'Patient or doctor not found for this clinic.'];
        }

        db_execute(
            'INSERT INTO appointments '
            . '(tenant_id, patient_id, doctor_id, appointment_date, visit_type, status, chief_complaint, consultation_fee) '
            . "VALUES (:tenant_id, :patient_id, :doctor_id, :appointment_date, :visit_type, 'scheduled', :chief_complaint, :consultation_fee)",
            [
                'tenant_id'        => $this->tenantId,
                'patient_id'       => $patientId,
                'doctor_id'        => $doctorId,
                'appointment_date' => $appointmentDate,
                'visit_type'       => $visitType,
                'chief_complaint'  => sanitize_input($chiefComplaint),
                'consultation_fee' => $consultationFee,
            ]
        );

        return ['id' => (int) db_pdo()->lastInsertId()];
    }
}
