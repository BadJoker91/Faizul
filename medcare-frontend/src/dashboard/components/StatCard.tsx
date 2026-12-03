import clsx from 'clsx'
import type { LucideIcon } from 'lucide-react'

export type Tone = 'green' | 'purple' | 'blue' | 'amber'

interface Props {
  label: string
  value: string
  icon: LucideIcon
  tone: Tone
  /** Small text top-right, e.g. "64% collected". */
  meta?: string
}

/** KPI tile (uses the vx-stat / vx-icon-tile classes). */
export function StatCard({ label, value, icon: Icon, tone, meta }: Props) {
  return (
    <article className="vx-card vx-stat">
      <div className="vx-stat__top">
        <span className={clsx('vx-icon-tile', `vx-icon-tile--${tone}`)} aria-hidden="true">
          <Icon size={16} strokeWidth={2} />
        </span>
        {meta && <span className="vx-stat__meta">{meta}</span>}
      </div>
      <p className="vx-stat__value vx-num">{value}</p>
      <h3 className="vx-stat__label">{label}</h3>
    </article>
  )
}
