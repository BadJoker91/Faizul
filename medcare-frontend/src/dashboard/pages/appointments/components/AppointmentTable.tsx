import { DataTable } from '../../../components/DataTable'
import { StatusChip } from '../../../components/StatusChip'
import type { Appointment } from '../../../../api/dashboard/appointment'
import { clinicDateTime, humanize, money } from '../../../lib/format'

export function AppointmentTable({ appointments }: { appointments: Appointment[] }) {
  return (
    <DataTable<Appointment>
      caption="Appointments"
      rows={appointments}
      rowKey={(a) => a.id}
      emptyText="No appointments for this filter."
      columns={[
        { key: 'date', header: 'Date', render: (a) => <span className="vx-num">{clinicDateTime(a.appointment_date)}</span> },
        {
          key: 'patient',
          header: 'Patient',
          render: (a) => (
            <>
              {a.patient.full_name}
              <span className="mc-sub">{a.patient.mrn}</span>
            </>
          ),
        },
        { key: 'doctor', header: 'Doctor', render: (a) => a.doctor_name },
        { key: 'type', header: 'Visit type', render: (a) => humanize(a.visit_type) },
        { key: 'fee', header: 'Fee', align: 'right', render: (a) => money(a.consultation_fee) },
        { key: 'status', header: 'Status', render: (a) => <StatusChip status={a.status} /> },
      ]}
    />
  )
}
