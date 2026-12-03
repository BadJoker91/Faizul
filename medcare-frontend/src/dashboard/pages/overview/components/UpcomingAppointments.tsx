import { Link } from 'react-router'
import { Panel } from '../../../components/Panel'
import { ErrorAlert, LoadingBlock } from '../../../components/QueryState'
import { DataTable } from '../../../components/DataTable'
import { clinicDateTime, humanize } from '../../../lib/format'
import { useAppointments } from '../../appointments/useAppointments'
import type { Appointment } from '../../../../api/dashboard/appointment'
import { ROUTES } from '../../../routes'

const LIMIT = 6

/** Next scheduled visits. The API sorts newest first, so the list is reversed. */
export function UpcomingAppointments() {
  const { data, isPending, isError, error, refetch } = useAppointments('scheduled')
  const rows = data ? [...data.data].reverse().slice(0, LIMIT) : []

  return (
    <Panel
      title="Upcoming appointments"
      actions={
        <Link to={ROUTES.appointments} className="vx-btn vx-btn--soft">
          View all
        </Link>
      }
    >
      {isPending && <LoadingBlock height={180} />}
      {isError && <ErrorAlert error={error} onRetry={() => refetch()} />}
      {data && (
        <DataTable<Appointment>
          caption="Upcoming appointments"
          rows={rows}
          rowKey={(a) => a.id}
          emptyText="No scheduled appointments."
          columns={[
            { key: 'date', header: 'Date', render: (a) => clinicDateTime(a.appointment_date) },
            { key: 'patient', header: 'Patient', render: (a) => a.patient.full_name },
            { key: 'doctor', header: 'Doctor', render: (a) => a.doctor_name },
            { key: 'type', header: 'Visit', render: (a) => humanize(a.visit_type) },
          ]}
        />
      )}
    </Panel>
  )
}
