import { useState, type FormEvent } from 'react'
import { z } from 'zod'
import { FormField, firstErrors, formValues } from '../../../components/FormField'
import type { PreviewTotalInput } from '../../../../api/dashboard/billing'

const PreviewSchema = z.object({
  subtotal: z.coerce.number('Enter a subtotal').min(0, 'Must be 0 or more'),
  discount_percent: z.coerce.number('Must be a number').min(0, '0–100').max(100, '0–100').optional(),
  insurance_coverage: z.coerce.number('Must be a number').min(0, 'Must be 0 or more').optional(),
})

interface Props {
  pending: boolean
  onSubmit: (input: PreviewTotalInput) => void
}

/** Inputs for the server-side total calculation. The formula itself stays on the server. */
export function PreviewTotalForm({ pending, onSubmit }: Props) {
  const [errors, setErrors] = useState<Record<string, string | undefined>>({})

  const handleSubmit = (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    const parsed = PreviewSchema.safeParse(formValues(e.currentTarget, { dropEmpty: true }))
    if (!parsed.success) {
      setErrors(firstErrors(parsed.error))
      return
    }
    setErrors({})
    onSubmit(parsed.data)
  }

  return (
    <form className="mc-form" onSubmit={handleSubmit} noValidate>
      <div className="mc-form__grid">
        <FormField label="Subtotal" required error={errors.subtotal}>
          <input className="vx-input" name="subtotal" type="number" min={0} step="0.01" />
        </FormField>
        <FormField label="Discount %" error={errors.discount_percent}>
          <input className="vx-input" name="discount_percent" type="number" min={0} max={100} step="0.01" placeholder="0" />
        </FormField>
        <FormField label="Insurance coverage" error={errors.insurance_coverage}>
          <input className="vx-input" name="insurance_coverage" type="number" min={0} step="0.01" placeholder="0.00" />
        </FormField>
      </div>
      <div className="mc-form__actions">
        <button type="submit" className="vx-btn vx-btn--primary" disabled={pending}>
          {pending ? 'Calculating…' : 'Calculate total'}
        </button>
      </div>
    </form>
  )
}
