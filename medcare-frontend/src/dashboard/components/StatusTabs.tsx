import clsx from 'clsx'
import { humanize } from '../lib/format'

interface Props<S extends string> {
  statuses: readonly S[]
  value: S | ''
  onChange: (value: S | '') => void
  label: string
}

/** Row of pill buttons: "All" + one per status. */
export function StatusTabs<S extends string>({ statuses, value, onChange, label }: Props<S>) {
  const options: (S | '')[] = ['', ...statuses]
  return (
    <div className="mc-tabs" role="group" aria-label={label}>
      {options.map((s) => (
        <button
          key={s || 'all'}
          type="button"
          className={clsx('mc-tab', value === s && 'mc-tab--active')}
          aria-pressed={value === s}
          onClick={() => onChange(s)}
        >
          {s ? humanize(s) : 'All'}
        </button>
      ))}
    </div>
  )
}
