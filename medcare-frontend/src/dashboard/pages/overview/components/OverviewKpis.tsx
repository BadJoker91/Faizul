import { CalendarClock, CircleDollarSign, HandCoins, Users } from 'lucide-react'
import { StatCard } from '../../../components/StatCard'
import { money, percent } from '../../../lib/format'
import { usePatients } from '../../patients/usePatients'
import { useAppointments } from '../../appointments/useAppointments'
import { useRevenueReport } from '../../reports/useRevenueReport'

/** Four headline numbers. Each tile shows "…" until its own query has loaded. */
export function OverviewKpis() {
  const patients = usePatients()
  const scheduled = useAppointments('scheduled')
  const revenue = useRevenueReport()

  const pMeta = patients.data?.meta
  const rMeta = revenue.data?.meta
  const pending = '…'

  return (
    <div className="mc-kpis">
      <StatCard
        label="Patients"
        value={pMeta ? String(pMeta.count) : pending}
        meta={pMeta ? `${pMeta.active} active` : undefined}
        icon={Users}
        tone="blue"
      />
      <StatCard
        label="Scheduled appointments"
        value={scheduled.data ? String(scheduled.data.meta?.count ?? scheduled.data.data.length) : pending}
        icon={CalendarClock}
        tone="purple"
      />
      <StatCard
        label="Revenue collected"
        value={rMeta ? money(rMeta.total_collected) : pending}
        meta={rMeta ? `${percent(rMeta.total_collected, rMeta.total_billed)} of billed` : undefined}
        icon={CircleDollarSign}
        tone="green"
      />
      <StatCard
        label="Outstanding"
        value={rMeta ? money(rMeta.outstanding) : pending}
        icon={HandCoins}
        tone="amber"
      />
    </div>
  )
}
