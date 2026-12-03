import { useNavigate } from 'react-router'
import { PageHeader } from '../../components/PageHeader'
import { Panel } from '../../components/Panel'
import { PatientForm } from './components/PatientForm'
import { patientPath } from '../../routes'

/** Register a patient (POST /patients), then open the new record. */
export default function PatientNewPage() {
  const navigate = useNavigate()

  return (
    <div className="mc-page">
      <PageHeader
        eyebrow="Patients"
        title="Register patient"
        description="Search the directory first: the MRN must be unique in your clinic."
      />
      <Panel title="Patient details">
        <PatientForm onCreated={(id) => navigate(patientPath(id), { replace: true })} />
      </Panel>
    </div>
  )
}
