import type { PatientDetail } from '../../../../api/dashboard/patient'
import { StatusChip } from '../../../components/StatusChip'
import { clinicDateTime } from '../../../lib/format'

const GENDER: Record<PatientDetail['gender'], string> = { M: 'Male', F: 'Female', O: 'Other / not stated' }

/** Read-only patient record. Identifiers arrive already masked by the server. */
export function PatientDetailCard({ patient }: { patient: PatientDetail }) {
  const rows: [string, string][] = [
    ['MRN', patient.mrn],
    ['Gender', GENDER[patient.gender]],
    ['Date of birth', patient.dob ?? '—'],
    ['National ID', patient.national_id_masked ?? '—'],
    ['Phone', patient.phone ?? '—'],
    ['Email', patient.email ?? '—'],
    ['Address', patient.address ?? '—'],
    ['Insurance provider', patient.insurance_provider ?? '—'],
    ['Policy no.', patient.insurance_policy_no_masked ?? '—'],
    ['Created', clinicDateTime(patient.created_at)],
    ['Updated', clinicDateTime(patient.updated_at)],
  ]

  return (
    <div>
      <div className="mc-detail__head">
        <h2 className="mc-panel__title">{patient.full_name}</h2>
        <StatusChip status={patient.status} />
      </div>
      <dl className="mc-detail">
        {rows.map(([label, value]) => (
          <div key={label} className="mc-detail__row">
            <dt>{label}</dt>
            <dd>{value}</dd>
          </div>
        ))}
      </dl>
    </div>
  )
}
