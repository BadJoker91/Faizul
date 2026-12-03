import { PageHeader } from '../../components/PageHeader'
import { Panel } from '../../components/Panel'
import { ErrorAlert } from '../../components/QueryState'
import { PreviewTotalForm } from './components/PreviewTotalForm'
import { PreviewTotalResult } from './components/PreviewTotalResult'
import { usePreviewTotal } from './useBilling'

/** Invoice total preview (POST /invoices/preview-total). Nothing is saved. */
export default function BillingPreviewPage() {
  const preview = usePreviewTotal()

  return (
    <div className="mc-page">
      <PageHeader
        eyebrow="Billing"
        title="Total preview"
        description="Calculated by the server with the clinic's tax rules. Nothing is saved."
      />
      <div className="mc-grid mc-grid--2">
        <Panel title="Inputs">
          <PreviewTotalForm pending={preview.isPending} onSubmit={(input) => preview.mutate(input)} />
        </Panel>
        <Panel title="Result">
          {preview.isError && <ErrorAlert error={preview.error} title="Could not calculate." />}
          {preview.data ? (
            <PreviewTotalResult result={preview.data} />
          ) : (
            !preview.isError && <p className="mc-chart-empty">Enter a subtotal and calculate.</p>
          )}
        </Panel>
      </div>
    </div>
  )
}
