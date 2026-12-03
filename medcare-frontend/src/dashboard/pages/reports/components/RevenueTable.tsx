import { DataTable } from '../../../components/DataTable'
import type { RevenueRow } from '../../../../api/dashboard/report'
import { money, percent } from '../../../lib/format'

/** Table view of the revenue chart (same numbers, readable without colour). */
export function RevenueTable({ rows }: { rows: RevenueRow[] }) {
  return (
    <DataTable<RevenueRow>
      caption="Revenue by doctor"
      rows={rows}
      rowKey={(r) => r.doctor}
      emptyText="No revenue in this period."
      columns={[
        { key: 'doctor', header: 'Doctor', render: (r) => r.doctor },
        { key: 'invoices', header: 'Invoices', align: 'right', render: (r) => r.invoices.length },
        { key: 'billed', header: 'Billed', align: 'right', render: (r) => money(r.billed) },
        { key: 'collected', header: 'Collected', align: 'right', render: (r) => money(r.collected) },
        { key: 'outstanding', header: 'Outstanding', align: 'right', render: (r) => money(r.billed - r.collected) },
        { key: 'rate', header: 'Collected %', align: 'right', render: (r) => percent(r.collected, r.billed) },
      ]}
    />
  )
}
