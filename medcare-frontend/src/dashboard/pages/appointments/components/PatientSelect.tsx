import { usePatients } from '../../patients/usePatients'

/** Drop-down of active patients (value = patient id). */
export function PatientSelect({ name }: { name: string }) {
  const { data, isPending, isError } = usePatients({ status: 'active' })

  return (
    <select className="vx-input" name={name} defaultValue="" disabled={isPending || isError}>
      <option value="" disabled>
        {isPending ? 'Loading patients…' : isError ? 'Could not load patients' : 'Select a patient…'}
      </option>
      {data?.data.map((p) => (
        <option key={p.id} value={p.id}>
          {p.full_name} ({p.mrn})
        </option>
      ))}
    </select>
  )
}
