import { DataTable } from '../../../components/DataTable'
import { StatusChip } from '../../../components/StatusChip'
import { remainingBalance, type Invoice } from '../../../../api/dashboard/billing'
import { money } from '../../../lib/format'

interface Props {
  invoices: Invoice[]
  selectedId: number | null
  onPay: (invoice: Invoice) => void
}

const canPay = (inv: Invoice) => inv.status === 'unpaid' || inv.status === 'partial'

export function InvoiceTable({ invoices, selectedId, onPay }: Props) {
  return (
    <DataTable<Invoice>
      caption="Invoices"
      rows={invoices}
      rowKey={(i) => i.id}
      isRowActive={(i) => i.id === selectedId}
      emptyText="No invoices for this filter."
      columns={[
        { key: 'no', header: 'Invoice', render: (i) => <span className="vx-num">{i.invoice_no}</span> },
        {
          key: 'patient',
          header: 'Patient',
          render: (i) => (
            <>
              {i.patient.full_name}
              <span className="mc-sub">{i.patient.mrn}</span>
            </>
          ),
        },
        { key: 'issued', header: 'Issued', render: (i) => i.issued_date },
        { key: 'total', header: 'Total due', align: 'right', render: (i) => money(i.total_due) },
        { key: 'paid', header: 'Paid', align: 'right', render: (i) => money(i.amount_paid) },
        { key: 'balance', header: 'Balance', align: 'right', render: (i) => money(remainingBalance(i)) },
        { key: 'status', header: 'Status', render: (i) => <StatusChip status={i.status} /> },
        {
          key: 'action',
          header: '',
          align: 'right',
          render: (i) =>
            canPay(i) ? (
              <button type="button" className="vx-btn vx-btn--soft mc-btn-sm" onClick={() => onPay(i)}>
                Record payment
              </button>
            ) : null,
        },
      ]}
    />
  )
}
