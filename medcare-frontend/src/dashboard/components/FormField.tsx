import type { ReactNode } from 'react'
import { z } from 'zod'

interface Props {
  label: string
  error?: string
  hint?: string
  required?: boolean
  children: ReactNode
}

/** Label + control + error text (vx-field classes). */
export function FormField({ label, error, hint, required, children }: Props) {
  return (
    <label className="vx-field">
      <span className="vx-field__label">
        {label}
        {required && <span aria-hidden="true"> *</span>}
      </span>
      {children}
      {hint && !error && <span className="mc-field__hint">{hint}</span>}
      {error && <span className="vx-field__error">{error}</span>}
    </label>
  )
}

/** First error message per field from a failed zod parse. */
export function firstErrors(error: z.ZodError): Record<string, string | undefined> {
  const flat = z.flattenError(error).fieldErrors as Record<string, string[] | undefined>
  return Object.fromEntries(Object.entries(flat).map(([k, v]) => [k, v?.[0]]))
}

/** FormData -> plain object of trimmed strings (optionally without empty ones). */
export function formValues(form: HTMLFormElement, { dropEmpty = false } = {}): Record<string, string> {
  const out: Record<string, string> = {}
  new FormData(form).forEach((value, key) => {
    const text = typeof value === 'string' ? value.trim() : ''
    if (!dropEmpty || text !== '') out[key] = text
  })
  return out
}
