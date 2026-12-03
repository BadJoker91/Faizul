import type { PreviewTotalResult as Result } from '../../../../api/dashboard/billing'
import { money } from '../../../lib/format'

/** Breakdown returned by POST /invoices/preview-total. */
export function PreviewTotalResult({ result }: { result: Result }) {
  const rows: [string, string][] = [
    ['Subtotal', money(result.subtotal)],
    ['Discount', `− ${money(result.discount_amount)}`],
    ['Insurance coverage', `− ${money(result.insurance_coverage)}`],
    ['Tax', money(result.tax_amount)],
  ]

  return (
    <dl className="mc-detail mc-breakdown">
      {rows.map(([label, value]) => (
        <div key={label} className="mc-detail__row">
          <dt>{label}</dt>
          <dd className="vx-num">{value}</dd>
        </div>
      ))}
      <div className="mc-detail__row mc-breakdown__total">
        <dt>Total due</dt>
        <dd className="vx-num">{money(result.total_due)}</dd>
      </div>
    </dl>
  )
}
