import { Link, useSearchParams } from 'react-router'
import { CalendarPlus } from 'lucide-react'
import { PageHeader } from '../../components/PageHeader'
import { Panel } from '../../components/Panel'
import { StatusTabs } from '../../components/StatusTabs'
import { ErrorAlert, LoadingBlock } from '../../components/QueryState'
import { APPOINTMENT_STATUSES, type AppointmentStatus } from '../../../api/dashboard/appointment'
import { AppointmentTable } from './components/AppointmentTable'
import { useAppointments } from './useAppointments'
import { ROUTES } from '../../routes'

/** web.appointments — appointment list, filtered by status (kept in the URL). */
export default function AppointmentsPage() {
  const [params, setParams] = useSearchParams()
  const raw = params.get('status') ?? ''
  const status = (APPOINTMENT_STATUSES as readonly string[]).includes(raw) ? (raw as AppointmentStatus) : ''

  const { data, isPending, isError, error, refetch, isRefetching } = useAppointments(status || undefined)

  return (
    <div className="mc-page">
      <PageHeader
        eyebrow="Appointments"
        title="Schedule"
        description={data ? `${data.meta?.count ?? data.data.length} appointments, newest first` : undefined}
        actions={
          <Link to={ROUTES.appointmentNew} className="vx-btn vx-btn--primary">
            <CalendarPlus size={15} aria-hidden="true" />
            <span className="vx-btn__text">Book appointment</span>
          </Link>
        }
      />

      <Panel
        title="Appointments"
        actions={
          <StatusTabs
            label="Filter by status"
            statuses={APPOINTMENT_STATUSES}
            value={status}
            onChange={(s) => setParams(s ? { status: s } : {})}
          />
        }
      >
        {isPending && <LoadingBlock />}
        {isError && <ErrorAlert error={error} onRetry={() => refetch()} retrying={isRefetching} />}
        {data && <AppointmentTable appointments={data.data} />}
      </Panel>
    </div>
  )
}
