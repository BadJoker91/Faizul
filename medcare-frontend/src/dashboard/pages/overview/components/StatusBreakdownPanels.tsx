import { Panel } from '../../../components/Panel'
import { ErrorAlert, LoadingBlock } from '../../../components/QueryState'
import { StatusCountChart } from '../../../charts/StatusCountChart'
import { APPOINTMENT_STATUSES } from '../../../../api/dashboard/appointment'
import { useAppointments } from '../../appointments/useAppointments'
import { INVOICE_STATUSES, useInvoices } from '../../billing/useBilling'

export function AppointmentStatusPanel() {
  const { data, isPending, isError, error, refetch } = useAppointments()
  return (
    <Panel title="Appointments by status">
      {isPending && <LoadingBlock />}
      {isError && <ErrorAlert error={error} onRetry={() => refetch()} />}
      {data && (
        <StatusCountChart statuses={APPOINTMENT_STATUSES} items={data.data} label="Number of appointments per status" />
      )}
    </Panel>
  )
}

export function InvoiceStatusPanel() {
  const { data, isPending, isError, error, refetch } = useInvoices()
  return (
    <Panel title="Invoices by status">
      {isPending && <LoadingBlock />}
      {isError && <ErrorAlert error={error} onRetry={() => refetch()} />}
      {data && <StatusCountChart statuses={INVOICE_STATUSES} items={data.data} label="Number of invoices per status" />}
    </Panel>
  )
}
