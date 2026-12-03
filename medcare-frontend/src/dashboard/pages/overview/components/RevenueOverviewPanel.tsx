import { Link } from 'react-router'
import { Panel } from '../../../components/Panel'
import { ErrorAlert, LoadingBlock } from '../../../components/QueryState'
import { RevenueByDoctorChart } from '../../../charts/RevenueByDoctorChart'
import { CollectionMeter } from '../../../charts/CollectionMeter'
import { useRevenueReport } from '../../reports/useRevenueReport'
import { ROUTES } from '../../../routes'

/** Revenue report chart (all dates) with the collection meter underneath. */
export function RevenueOverviewPanel() {
  const { data, isPending, isError, error, refetch, isRefetching } = useRevenueReport()

  return (
    <Panel
      title="Revenue by doctor"
      description="Billed vs collected, all dates. Void invoices are excluded."
      actions={
        <Link to={ROUTES.reports} className="vx-btn vx-btn--soft">
          Full report
        </Link>
      }
    >
      {isPending && <LoadingBlock height={300} />}
      {isError && <ErrorAlert error={error} onRetry={() => refetch()} retrying={isRefetching} />}
      {data && (
        <>
          <RevenueByDoctorChart rows={data.data} />
          {data.meta && <CollectionMeter meta={data.meta} />}
        </>
      )}
    </Panel>
  )
}
