import { Bar, BarChart, CartesianGrid, LabelList, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { humanize } from '../lib/format'
import { AXIS_TICK, BAR_RADIUS, GRID_STROKE, SERIES, TOOLTIP_CURSOR, TOOLTIP_STYLE } from './chartTheme'

interface Props<S extends string> {
  /** Every possible status, in display order (empty ones show as 0). */
  statuses: readonly S[]
  items: { status: S }[]
  label: string
  height?: number
}

/** Count of records per status. One series, so no legend: the panel title names it. */
export function StatusCountChart<S extends string>({ statuses, items, label, height = 220 }: Props<S>) {
  const data = statuses.map((status) => ({
    status: humanize(status),
    count: items.filter((i) => i.status === status).length,
  }))

  return (
    <div className="mc-chart" role="img" aria-label={label}>
      <ResponsiveContainer width="100%" height={height}>
        <BarChart data={data} margin={{ top: 20, right: 8, bottom: 0, left: 0 }}>
          <CartesianGrid vertical={false} stroke={GRID_STROKE} />
          <XAxis dataKey="status" tick={AXIS_TICK} tickLine={false} axisLine={{ stroke: GRID_STROKE }} />
          <YAxis allowDecimals={false} tick={AXIS_TICK} tickLine={false} axisLine={false} width={32} />
          <Tooltip cursor={TOOLTIP_CURSOR} contentStyle={TOOLTIP_STYLE} />
          <Bar dataKey="count" name="Count" fill={SERIES.single} radius={BAR_RADIUS} maxBarSize={40}>
            <LabelList dataKey="count" position="top" fill="var(--vx-text-2)" fontSize={12} />
          </Bar>
        </BarChart>
      </ResponsiveContainer>
    </div>
  )
}
