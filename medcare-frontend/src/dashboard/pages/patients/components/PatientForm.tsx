import { useState, type FormEvent } from 'react'
import { z } from 'zod'
import { FormField, firstErrors, formValues } from '../../../components/FormField'
import { ErrorAlert } from '../../../components/QueryState'
import type { CreatePatientInput } from '../../../../api/dashboard/patient'
import { useCreatePatient } from '../usePatients'
import { todayIso } from '../../../lib/format'

/** Rules from docs/api.md 10.6. The server does not check most of them, so the form must. */
const PatientSchema = z.object({
  mrn: z.string().min(1, 'MRN is required').max(32, 'At most 32 characters'),
  first_name: z.string().min(1, 'First name is required').max(80, 'At most 80 characters'),
  last_name: z.string().min(1, 'Last name is required').max(80, 'At most 80 characters'),
  gender: z.enum(['M', 'F', 'O'], 'Choose a gender'),
  dob: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, 'Use YYYY-MM-DD').optional(),
  national_id: z.string().max(32, 'At most 32 characters').optional(),
  phone: z.string().regex(/^\+?[0-9-]{7,18}$/, '7–18 digits or "-", optional leading +, no spaces').optional(),
  email: z.email('Enter a valid email').optional(),
  address: z.string().optional(),
  insurance_provider: z.string().optional(),
  insurance_policy_no: z.string().max(64, 'At most 64 characters').optional(),
})

interface Props {
  onCreated: (id: number) => void
}

export function PatientForm({ onCreated }: Props) {
  const [errors, setErrors] = useState<Record<string, string | undefined>>({})
  const mutation = useCreatePatient()

  const onSubmit = (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    // Empty inputs are left out, so optional fields are simply not sent.
    const parsed = PatientSchema.safeParse(formValues(e.currentTarget, { dropEmpty: true }))
    if (!parsed.success) {
      setErrors(firstErrors(parsed.error))
      return
    }
    setErrors({})
    const input: CreatePatientInput = parsed.data
    mutation.mutate(input, { onSuccess: ({ id }) => onCreated(id) })
  }

  return (
    <form className="mc-form" onSubmit={onSubmit} noValidate>
      <div className="mc-form__grid">
        <FormField label="MRN" required error={errors.mrn}>
          <input className="vx-input" name="mrn" maxLength={32} />
        </FormField>
        <FormField label="Gender" required error={errors.gender}>
          <select className="vx-input" name="gender" defaultValue="">
            <option value="" disabled>
              Select…
            </option>
            <option value="M">Male</option>
            <option value="F">Female</option>
            <option value="O">Other / not stated</option>
          </select>
        </FormField>
        <FormField label="First name" required error={errors.first_name}>
          <input className="vx-input" name="first_name" maxLength={80} />
        </FormField>
        <FormField label="Last name" required error={errors.last_name}>
          <input className="vx-input" name="last_name" maxLength={80} />
        </FormField>
        <FormField label="Date of birth" error={errors.dob}>
          <input className="vx-input" name="dob" type="date" max={todayIso()} />
        </FormField>
        <FormField label="National ID" error={errors.national_id} hint="Stored masked; never shown in full again.">
          <input className="vx-input" name="national_id" maxLength={32} autoComplete="off" />
        </FormField>
        <FormField label="Phone" error={errors.phone}>
          <input className="vx-input" name="phone" type="tel" placeholder="+65-6000-0000" />
        </FormField>
        <FormField label="Email" error={errors.email}>
          <input className="vx-input" name="email" type="email" />
        </FormField>
        <FormField label="Insurance provider" error={errors.insurance_provider}>
          <input className="vx-input" name="insurance_provider" />
        </FormField>
        <FormField label="Insurance policy no." error={errors.insurance_policy_no}>
          <input className="vx-input" name="insurance_policy_no" maxLength={64} autoComplete="off" />
        </FormField>
        <div className="mc-form__full">
          <FormField label="Address" error={errors.address}>
            <textarea className="vx-input mc-textarea" name="address" rows={2} />
          </FormField>
        </div>
      </div>

      {mutation.isError && <ErrorAlert error={mutation.error} title="Patient not saved." />}

      <div className="mc-form__actions">
        <button type="submit" className="vx-btn vx-btn--primary" disabled={mutation.isPending}>
          {mutation.isPending ? 'Saving…' : 'Register patient'}
        </button>
      </div>
    </form>
  )
}
