import { Link, useParams } from 'react-router'
import { ArrowLeft } from 'lucide-react'
import { PageHeader } from '../../components/PageHeader'
import { Panel } from '../../components/Panel'
import { ErrorAlert, LoadingBlock } from '../../components/QueryState'
import { PatientDetailCard } from './components/PatientDetailCard'
import { usePatient } from './usePatients'
import { ROUTES } from '../../routes'

/** One patient (GET /patients/{id}). */
export default function PatientDetailPage() {
  const id = Number(useParams().id)
  const valid = Number.isInteger(id) && id > 0
  const { data, isPending, isError, error, refetch } = usePatient(id)

  return (
    <div className="mc-page">
      <PageHeader
        eyebrow="Patients"
        title="Patient record"
        actions={
          <Link to={ROUTES.patients} className="vx-btn vx-btn--soft">
            <ArrowLeft size={15} aria-hidden="true" />
            <span className="vx-btn__text">Directory</span>
          </Link>
        }
      />
      <Panel title="Details">
        {!valid && <p className="mc-chart-empty">Invalid patient id.</p>}
        {valid && isPending && <LoadingBlock height={320} />}
        {isError && <ErrorAlert error={error} onRetry={() => refetch()} />}
        {data && <PatientDetailCard patient={data} />}
      </Panel>
    </div>
  )
}
