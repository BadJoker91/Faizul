import { Link, useSearchParams } from 'react-router'
import { UserPlus } from 'lucide-react'
import { PageHeader } from '../../components/PageHeader'
import { Panel } from '../../components/Panel'
import { ErrorAlert, LoadingBlock } from '../../components/QueryState'
import type { PatientStatus } from '../../../api/dashboard/patient'
import { PatientFilters } from './components/PatientFilters'
import { PatientTable } from './components/PatientTable'
import { usePatients } from './usePatients'
import { ROUTES } from '../../routes'

/** web.patients — patient directory and search. Filters live in the URL. */
export default function PatientsPage() {
  const [params, setParams] = useSearchParams()
  const q = params.get('q') ?? ''
  const status = (params.get('status') ?? '') as PatientStatus | ''

  const { data, isPending, isError, error, refetch, isRefetching } = usePatients({
    q: q || undefined,
    status: status || undefined,
  })

  const updateFilters = (next: { q: string; status: PatientStatus | '' }) => {
    const sp = new URLSearchParams()
    if (next.q) sp.set('q', next.q)
    if (next.status) sp.set('status', next.status)
    setParams(sp)
  }

  const meta = data?.meta

  return (
    <div className="mc-page">
      <PageHeader
        eyebrow="Patients"
        title="Patient directory"
        description={meta ? `${meta.count} patients · ${meta.active} active · ${meta.pending} pending` : undefined}
        actions={
          <Link to={ROUTES.patientNew} className="vx-btn vx-btn--primary">
            <UserPlus size={15} aria-hidden="true" />
            <span className="vx-btn__text">Register patient</span>
          </Link>
        }
      />

      <Panel title="Patients" actions={<PatientFilters q={q} status={status} onChange={updateFilters} />}>
        {isPending && <LoadingBlock />}
        {isError && <ErrorAlert error={error} onRetry={() => refetch()} retrying={isRefetching} />}
        {data && <PatientTable patients={data.data} />}
      </Panel>
    </div>
  )
}
