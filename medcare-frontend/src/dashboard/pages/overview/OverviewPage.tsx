import { PageHeader } from '../../components/PageHeader'
import { useAuthUser } from '../../auth/useAuth'
import { OverviewKpis } from './components/OverviewKpis'
import { RevenueOverviewPanel } from './components/RevenueOverviewPanel'
import { AppointmentStatusPanel, InvoiceStatusPanel } from './components/StatusBreakdownPanels'
import { UpcomingAppointments } from './components/UpcomingAppointments'

/** web.home — main dashboard. */
export default function OverviewPage() {
  const user = useAuthUser()

  return (
    <div className="mc-page">
      <PageHeader
        eyebrow="Clinic overview"
        title={`Welcome back${user ? `, ${user.full_name}` : ''}`}
        description="Patients, appointments and revenue for your clinic at a glance."
      />

      <OverviewKpis />

      <div className="mc-grid mc-grid--2-1">
        <RevenueOverviewPanel />
        <div className="mc-stack">
          <AppointmentStatusPanel />
          <InvoiceStatusPanel />
        </div>
      </div>

      <UpcomingAppointments />
    </div>
  )
}
