import { useState, type FormEvent } from 'react'
import { Search } from 'lucide-react'
import type { PatientStatus } from '../../../../api/dashboard/patient'
import { humanize } from '../../../lib/format'

const STATUSES: readonly PatientStatus[] = ['active', 'pending', 'inactive', 'archived']

interface Props {
  q: string
  status: PatientStatus | ''
  onChange: (next: { q: string; status: PatientStatus | '' }) => void
}

/** Search box (name contains / exact MRN) + status filter. Searches on submit. */
export function PatientFilters({ q, status, onChange }: Props) {
  const [text, setText] = useState(q)

  const onSubmit = (e: FormEvent) => {
    e.preventDefault()
    onChange({ q: text.trim(), status })
  }

  return (
    <form className="mc-toolbar" onSubmit={onSubmit} role="search">
      <label className="mc-toolbar__search">
        <span className="vx-sr-only">Search patients</span>
        <input
          className="vx-input"
          type="search"
          placeholder="Name or exact MRN"
          value={text}
          onChange={(e) => setText(e.target.value)}
        />
      </label>
      <label>
        <span className="vx-sr-only">Status</span>
        <select
          className="vx-input"
          value={status}
          onChange={(e) => onChange({ q: text.trim(), status: e.target.value as PatientStatus | '' })}
        >
          <option value="">All statuses</option>
          {STATUSES.map((s) => (
            <option key={s} value={s}>
              {humanize(s)}
            </option>
          ))}
        </select>
      </label>
      <button type="submit" className="vx-btn vx-btn--primary">
        <Search size={15} aria-hidden="true" />
        <span className="vx-btn__text">Search</span>
      </button>
    </form>
  )
}
