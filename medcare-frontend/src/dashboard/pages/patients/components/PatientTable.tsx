import { Link } from 'react-router'
import { DataTable } from '../../../components/DataTable'
import { StatusChip } from '../../../components/StatusChip'
import type { Patient } from '../../../../api/dashboard/patient'
import { patientPath } from '../../../routes'

export function PatientTable({ patients }: { patients: Patient[] }) {
  return (
    <DataTable<Patient>
      caption="Patients"
      rows={patients}
      rowKey={(p) => p.id}
      emptyText="No patients match this search."
      columns={[
        { key: 'mrn', header: 'MRN', render: (p) => <span className="vx-num">{p.mrn}</span> },
        {
          key: 'name',
          header: 'Name',
          render: (p) => (
            <Link to={patientPath(p.id)} className="mc-link">
              {p.full_name}
            </Link>
          ),
        },
        { key: 'gender', header: 'Gender', render: (p) => p.gender },
        { key: 'dob', header: 'Date of birth', render: (p) => p.dob ?? '—' },
        { key: 'phone', header: 'Phone', render: (p) => p.phone ?? '—' },
        { key: 'insurance', header: 'Insurance', render: (p) => p.insurance_provider ?? '—' },
        { key: 'status', header: 'Status', render: (p) => <StatusChip status={p.status} /> },
      ]}
    />
  )
}
