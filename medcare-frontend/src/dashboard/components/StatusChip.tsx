import clsx from 'clsx'
import { humanize } from '../lib/format'

type ChipTone = 'green' | 'purple' | 'neutral' | 'danger'

/** Colour per status value used by patients, appointments and invoices. */
const TONES: Record<string, ChipTone> = {
  // patients
  active: 'green',
  pending: 'purple',
  inactive: 'neutral',
  archived: 'neutral',
  // appointments
  scheduled: 'purple',
  completed: 'green',
  cancelled: 'danger',
  no_show: 'danger',
  // invoices
  paid: 'green',
  partial: 'purple',
  unpaid: 'danger',
  void: 'neutral',
}

export function StatusChip({ status }: { status: string }) {
  const tone = TONES[status] ?? 'neutral'
  // vx-chip has no red variant; mc-chip--danger (dashboard-pages.css) adds it.
  const className = tone === 'danger' ? 'mc-chip--danger' : `vx-chip--${tone}`
  return <span className={clsx('vx-chip', className)}>{humanize(status)}</span>
}
