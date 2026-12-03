import { useState, type FormEvent } from 'react'
import type { RevenueParams } from '../../../../api/dashboard/report'

interface Props {
  value: RevenueParams
  onApply: (next: RevenueParams) => void
}

/** From / to dates. The API applies the filter only when both are set. */
export function ReportFilters({ value, onApply }: Props) {
  const [from, setFrom] = useState(value.from ?? '')
  const [to, setTo] = useState(value.to ?? '')
  const incomplete = Boolean(from) !== Boolean(to)
  const reversed = Boolean(from && to && from > to)

  const onSubmit = (e: FormEvent) => {
    e.preventDefault()
    if (incomplete || reversed) return
    onApply({ from: from || undefined, to: to || undefined })
  }

  const clear = () => {
    setFrom('')
    setTo('')
    onApply({})
  }

  return (
    <form className="mc-toolbar" onSubmit={onSubmit}>
      <label className="mc-toolbar__date">
        <span className="mc-toolbar__label">From</span>
        <input className="vx-input" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
      </label>
      <label className="mc-toolbar__date">
        <span className="mc-toolbar__label">To</span>
        <input className="vx-input" type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} />
      </label>
      <button type="submit" className="vx-btn vx-btn--primary" disabled={incomplete || reversed}>
        Apply
      </button>
      <button type="button" className="vx-btn vx-btn--soft" onClick={clear}>
        All dates
      </button>
      {incomplete && <span className="vx-field__error">Set both dates.</span>}
      {reversed && <span className="vx-field__error">"From" is after "To".</span>}
    </form>
  )
}
