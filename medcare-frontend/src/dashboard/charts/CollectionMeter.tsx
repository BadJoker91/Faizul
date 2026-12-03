import type { RevenueMeta } from '../../api/dashboard/report'
import { money } from '../lib/format'

/**
 * Collected share of billed revenue. Two parts of one whole read best as a
 * single bar with the number beside it, not a donut.
 */
export function CollectionMeter({ meta }: { meta: RevenueMeta }) {
  const pct = meta.total_billed > 0 ? Math.round((meta.total_collected / meta.total_billed) * 100) : 0

  return (
    <div className="mc-meter">
      <div className="vx-plan__row">
        <span className="vx-plan__label">Collected of billed</span>
        <span className="vx-plan__pct vx-num">{pct}%</span>
      </div>
      <div className="vx-progress" role="progressbar" aria-label="Collected of billed" aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct}>
        <div className="vx-progress__bar" style={{ width: `${Math.min(100, pct)}%` }} />
      </div>
      <dl className="mc-meter__legend">
        <div>
          <dt>Collected</dt>
          <dd className="vx-num">{money(meta.total_collected)}</dd>
        </div>
        <div>
          <dt>Outstanding</dt>
          <dd className="vx-num">{money(meta.outstanding)}</dd>
        </div>
        <div>
          <dt>Billed</dt>
          <dd className="vx-num">{money(meta.total_billed)}</dd>
        </div>
      </dl>
    </div>
  )
}
