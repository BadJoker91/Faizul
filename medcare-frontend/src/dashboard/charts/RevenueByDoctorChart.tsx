import { Bar, BarChart, CartesianGrid, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import type { RevenueRow } from '../../api/dashboard/report'
import { compactMoney, money } from '../lib/format'
import { AXIS_TICK, BAR_RADIUS, GRID_STROKE, SERIES, TOOLTIP_CURSOR, TOOLTIP_STYLE } from './chartTheme'

interface Props {
  rows: RevenueRow[]
  height?: number
}

/** Billed vs collected per doctor (grouped bars, one money axis). */
export function RevenueByDoctorChart({ rows, height = 300 }: Props) {
  if (rows.length === 0) {
    return <p className="mc-chart-empty">No revenue in this period.</p>
  }

  return (
    <div className="mc-chart" role="img" aria-label="Billed and collected revenue by doctor">
      <ResponsiveContainer width="100%" height={height}>
        <BarChart data={rows} margin={{ top: 8, right: 8, bottom: 0, left: 0 }} barGap={2} barCategoryGap="28%">
          <CartesianGrid vertical={false} stroke={GRID_STROKE} />
          <XAxis dataKey="doctor" tick={AXIS_TICK} tickLine={false} axisLine={{ stroke: GRID_STROKE }} interval={0} />
          <YAxis tick={AXIS_TICK} tickLine={false} axisLine={false} width={64} tickFormatter={(v: number) => compactMoney(v)} />
          <Tooltip
            cursor={TOOLTIP_CURSOR}
            contentStyle={TOOLTIP_STYLE}
            formatter={(value) => money(Number(value))}
          />
          <Legend iconType="circle" wrapperStyle={{ fontSize: 12, color: 'var(--vx-text-2)' }} />
          <Bar dataKey="billed" name="Billed" fill={SERIES.billed} radius={BAR_RADIUS} maxBarSize={36} />
          <Bar dataKey="collected" name="Collected" fill={SERIES.collected} radius={BAR_RADIUS} maxBarSize={36} />
        </BarChart>
      </ResponsiveContainer>
    </div>
  )
}
