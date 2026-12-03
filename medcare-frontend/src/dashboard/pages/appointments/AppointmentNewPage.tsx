import { useNavigate } from 'react-router'
import { PageHeader } from '../../components/PageHeader'
import { Panel } from '../../components/Panel'
import { AppointmentForm } from './components/AppointmentForm'
import { ROUTES } from '../../routes'

/** Book an appointment (POST /appointments), then return to the schedule. */
export default function AppointmentNewPage() {
  const navigate = useNavigate()

  return (
    <div className="mc-page">
      <PageHeader eyebrow="Appointments" title="Book appointment" description="New appointments are always created as scheduled." />
      <Panel title="Appointment details">
        <AppointmentForm onCreated={() => navigate(`${ROUTES.appointments}?status=scheduled`, { replace: true })} />
      </Panel>
    </div>
  )
}
