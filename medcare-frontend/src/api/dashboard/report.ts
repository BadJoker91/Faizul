import { request, requestBlob } from '../jwt'

export interface RevenueRow {
  doctor: string
  billed: number
  collected: number
  invoices: string[]
}

export interface RevenueMeta {
  from: string | null
  to: string | null
  total_billed: number
  total_collected: number
  outstanding: number
}

export interface RevenueParams {
  /** `YYYY-MM-DD`. The date filter applies only when both `from` and `to` are given. */
  from?: string
  /** `YYYY-MM-DD` */
  to?: string
}

/** `GET /reports/revenue` — revenue by doctor (JSON). */
export async function getRevenueReport(params: RevenueParams = {}, signal?: AbortSignal) {
  return request<RevenueRow[], RevenueMeta>('GET', '/reports/revenue', {
    query: { from: params.from, to: params.to, format: 'json' },
    signal,
  })
}

/** `GET /reports/revenue?format=csv` — the CSV export as a Blob. */
export async function getRevenueCsv(params: RevenueParams = {}, signal?: AbortSignal): Promise<Blob> {
  return requestBlob('/reports/revenue', {
    query: { from: params.from, to: params.to, format: 'csv' },
    signal,
  })
}

/**
 * Download the CSV in the browser. A plain `<a href>` cannot send the
 * Authorization header, so the file is fetched first and saved as a blob (docs 10.13).
 */
export async function downloadRevenueCsv(params: RevenueParams = {}, filename = 'clinic_report.csv'): Promise<void> {
  const blob = await getRevenueCsv(params)
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}
