import { CircleDollarSign, HandCoins, Receipt, Stethoscope } from 'lucide-react'
import { StatCard } from '../../../components/StatCard'
import type { RevenueMeta, RevenueRow } from '../../../../api/dashboard/report'
import { money, percent } from '../../../lib/format'

export function RevenueSummary({ meta, rows }: { meta: RevenueMeta; rows: RevenueRow[] }) {
  return (
    <div className="mc-kpis">
      <StatCard label="Total billed" value={money(meta.total_billed)} icon={Receipt} tone="blue" />
      <StatCard
        label="Total collected"
        value={money(meta.total_collected)}
        meta={`${percent(meta.total_collected, meta.total_billed)} of billed`}
        icon={CircleDollarSign}
        tone="green"
      />
      <StatCard label="Outstanding" value={money(meta.outstanding)} icon={HandCoins} tone="amber" />
      <StatCard label="Doctors billed" value={String(rows.length)} icon={Stethoscope} tone="purple" />
    </div>
  )
}
