import { useQuery } from '@tanstack/react-query'
import { getRevenueReport, type RevenueParams } from '../../../api/dashboard/report'
import { queryKeys } from '../../lib/query-client'

/** `GET /reports/revenue` — the date filter applies only when both dates are set. */
export function useRevenueReport(params: RevenueParams = {}) {
  const from = params.from && params.to ? params.from : undefined
  const to = params.from && params.to ? params.to : undefined

  return useQuery({
    queryKey: queryKeys.revenue(from, to),
    queryFn: ({ signal }) => getRevenueReport({ from, to }, signal),
  })
}
