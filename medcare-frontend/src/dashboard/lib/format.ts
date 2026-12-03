const moneyFormatter = new Intl.NumberFormat('en-SG', {
  style: 'currency',
  currency: 'SGD',
  minimumFractionDigits: 2,
})

const compactMoneyFormatter = new Intl.NumberFormat('en-SG', {
  style: 'currency',
  currency: 'SGD',
  notation: 'compact',
  maximumFractionDigits: 1,
})

/** "S$1,234.50" */
export function money(value: number): string {
  return moneyFormatter.format(value)
}

/** "S$1.2K" — for chart axes. */
export function compactMoney(value: number): string {
  return compactMoneyFormatter.format(value)
}

/** "64%" (0 when the total is 0). */
export function percent(part: number, total: number): string {
  if (!total) return '0%'
  return `${Math.round((part / total) * 100)}%`
}

/**
 * Clinic date-times arrive as `YYYY-MM-DD HH:MM:SS` (clinic local time).
 * They are shown as written, without converting through the device time zone.
 */
export function clinicDateTime(value: string | null): string {
  if (!value) return '—'
  const [date, time = ''] = value.split(' ')
  return time ? `${date} ${time.slice(0, 5)}` : date
}

/** `YYYY-MM-DD` of today on this device (used for form defaults only). */
export function todayIso(): string {
  const d = new Date()
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/** `<input type="datetime-local">` value -> `YYYY-MM-DD HH:MM:SS`. */
export function toClinicDateTime(localValue: string): string {
  return `${localValue.replace('T', ' ')}:00`.slice(0, 19)
}

/** "consultation" / "no_show" -> "Consultation" / "No show" */
export function humanize(value: string): string {
  const text = value.replace(/_/g, ' ')
  return text.charAt(0).toUpperCase() + text.slice(1)
}

/** "MT" from "Mei Ling Tan" */
export function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('')
}
