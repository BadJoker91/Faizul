import { useState, type FormEvent } from 'react'
import { z } from 'zod'
import { FormField, firstErrors, formValues } from '../../../components/FormField'
import { ErrorAlert } from '../../../components/QueryState'
import { VISIT_TYPES } from '../../../../api/dashboard/appointment'
import { humanize, toClinicDateTime } from '../../../lib/format'
import { useAuthUser } from '../../../auth/useAuth'
import { useCreateAppointment } from '../useAppointments'
import { PatientSelect } from './PatientSelect'

/** Rules from docs/api.md 10.9. The server checks almost nothing, so the form must. */
const AppointmentSchema = z.object({
  patient_id: z.coerce.number('Choose a patient').int().positive('Choose a patient'),
  doctor_id: z.coerce.number('Enter the doctor id').int('Whole number only').positive('Enter the doctor id'),
  appointment_date: z
    .string('Date and time are required')
    .regex(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/, 'Date and time are required')
    .transform(toClinicDateTime),
  visit_type: z.enum(VISIT_TYPES, 'Choose a visit type'),
  chief_complaint: z.string().max(500, 'At most 500 characters').optional(),
  consultation_fee: z.coerce.number('Must be a number').min(0, 'Must be 0 or more').optional(),
})

export function AppointmentForm({ onCreated }: { onCreated: (id: number) => void }) {
  const user = useAuthUser()
  const [errors, setErrors] = useState<Record<string, string | undefined>>({})
  const mutation = useCreateAppointment()

  const onSubmit = (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    const parsed = AppointmentSchema.safeParse(formValues(e.currentTarget, { dropEmpty: true }))
    if (!parsed.success) {
      setErrors(firstErrors(parsed.error))
      return
    }
    setErrors({})
    mutation.mutate(parsed.data, { onSuccess: ({ id }) => onCreated(id) })
  }

  return (
    <form className="mc-form" onSubmit={onSubmit} noValidate>
      <div className="mc-form__grid">
        <FormField label="Patient" required error={errors.patient_id}>
          <PatientSelect name="patient_id" />
        </FormField>
        <FormField
          label="Doctor id"
          required
          error={errors.doctor_id}
          hint="The API has no doctor list yet; ask the backend team for ids."
        >
          <input
            className="vx-input"
            name="doctor_id"
            type="number"
            min={1}
            step={1}
            defaultValue={user?.role === 'doctor' ? user.id : undefined}
          />
        </FormField>
        <FormField label="Date and time (clinic time)" required error={errors.appointment_date}>
          <input className="vx-input" name="appointment_date" type="datetime-local" step={60} />
        </FormField>
        <FormField label="Visit type" required error={errors.visit_type}>
          <select className="vx-input" name="visit_type" defaultValue="consultation">
            {VISIT_TYPES.map((v) => (
              <option key={v} value={v}>
                {humanize(v)}
              </option>
            ))}
          </select>
        </FormField>
        <FormField label="Consultation fee" error={errors.consultation_fee}>
          <input className="vx-input" name="consultation_fee" type="number" min={0} step="0.01" placeholder="0.00" />
        </FormField>
        <div className="mc-form__full">
          <FormField label="Chief complaint" error={errors.chief_complaint} hint="Avoid unnecessary personal details.">
            <textarea className="vx-input mc-textarea" name="chief_complaint" rows={2} />
          </FormField>
        </div>
      </div>

      {mutation.isError && <ErrorAlert error={mutation.error} title="Appointment not saved." />}

      <div className="mc-form__actions">
        <button type="submit" className="vx-btn vx-btn--primary" disabled={mutation.isPending}>
          {mutation.isPending ? 'Saving…' : 'Book appointment'}
        </button>
      </div>
    </form>
  )
}
