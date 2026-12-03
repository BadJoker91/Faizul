import { useSearchParams } from 'react-router'
import { PageHeader } from '../../components/PageHeader'
import { Panel } from '../../components/Panel'
import { ErrorAlert, LoadingBlock } from '../../components/QueryState'
import { RevenueByDoctorChart } from '../../charts/RevenueByDoctorChart'
import { CollectionMeter } from '../../charts/CollectionMeter'
import type { RevenueParams } from '../../../api/dashboard/report'
import { ReportFilters } from './components/ReportFilters'
import { ExportCsvButton } from './components/ExportCsvButton'
import { RevenueSummary } from './components/RevenueSummary'
import { RevenueTable } from './components/RevenueTable'
import { useRevenueReport } from './useRevenueReport'

/** web.reports — clinic revenue by doctor, with chart, table and CSV export. */
export default function ReportsPage() {
  const [search, setSearch] = useSearchParams()
  const params: RevenueParams = {
    from: search.get('from') ?? undefined,
    to: search.get('to') ?? undefined,
  }

  const { data, isPending, isError, error, refetch, isRefetching } = useRevenueReport(params)

  const apply = (next: RevenueParams) => {
    setSearch(next.from && next.to ? { from: next.from, to: next.to } : {})
  }

  const period = data?.meta?.from && data.meta.to ? `${data.meta.from} to ${data.meta.to}` : 'All dates'

  return (
    <div className="mc-page">
      <PageHeader
        eyebrow="Reports"
        title="Revenue by doctor"
        description={`${period}. Void invoices are excluded.`}
        actions={<ExportCsvButton params={params} />}
      />

      <Panel title="Period">
        <ReportFilters value={params} onApply={apply} />
      </Panel>

      {isPending && <LoadingBlock height={360} />}
      {isError && <ErrorAlert error={error} onRetry={() => refetch()} retrying={isRefetching} />}

      {data && (
        <>
          {data.meta && <RevenueSummary meta={data.meta} rows={data.data} />}

          <div className="mc-grid mc-grid--2-1">
            <Panel title="Billed vs collected" description="Per doctor, in clinic currency.">
              <RevenueByDoctorChart rows={data.data} height={340} />
            </Panel>
            <Panel title="Collection">{data.meta && <CollectionMeter meta={data.meta} />}</Panel>
          </div>

          <Panel title="Breakdown">
            <RevenueTable rows={data.data} />
          </Panel>
        </>
      )}
    </div>
  )
}
