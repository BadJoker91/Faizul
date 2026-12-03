import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Calculator } from 'lucide-react'
import { PageHeader } from '../../components/PageHeader'
import { Panel } from '../../components/Panel'
import { StatusTabs } from '../../components/StatusTabs'
import { ErrorAlert, LoadingBlock } from '../../components/QueryState'
import type { Invoice, InvoiceStatus } from '../../../api/dashboard/billing'
import { InvoiceTable } from './components/InvoiceTable'
import { PaymentForm } from './components/PaymentForm'
import { INVOICE_STATUSES, useInvoices } from './useBilling'
import { ROUTES } from '../../routes'

/** web.billing — invoice list and payment recording. */
export default function BillingPage() {
  const [params, setParams] = useSearchParams()
  const raw = params.get('status') ?? ''
  const status = (INVOICE_STATUSES as readonly string[]).includes(raw) ? (raw as InvoiceStatus) : ''
  const [paying, setPaying] = useState<Invoice | null>(null)

  const { data, isPending, isError, error, refetch, isRefetching } = useInvoices(status || undefined)

  return (
    <div className="mc-page">
      <PageHeader
        eyebrow="Billing"
        title="Invoices"
        description={data ? `${data.meta?.count ?? data.data.length} invoices, highest total first` : undefined}
        actions={
          <Link to={ROUTES.billingPreview} className="vx-btn vx-btn--soft">
            <Calculator size={15} aria-hidden="true" />
            <span className="vx-btn__text">Total preview</span>
          </Link>
        }
      />

      {paying && (
        <Panel title="Record payment">
          {/* key: a fresh form (and mutation state) per invoice */}
          <PaymentForm key={paying.id} invoice={paying} onClose={() => setPaying(null)} />
        </Panel>
      )}

      <Panel
        title="Invoices"
        actions={
          <StatusTabs
            label="Filter by status"
            statuses={INVOICE_STATUSES}
            value={status}
            onChange={(s) => setParams(s ? { status: s } : {})}
          />
        }
      >
        {isPending && <LoadingBlock />}
        {isError && <ErrorAlert error={error} onRetry={() => refetch()} retrying={isRefetching} />}
        {data && <InvoiceTable invoices={data.data} selectedId={paying?.id ?? null} onPay={setPaying} />}
      </Panel>
    </div>
  )
}
