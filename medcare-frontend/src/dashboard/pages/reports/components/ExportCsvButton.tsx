import { useMutation } from '@tanstack/react-query'
import { Download } from 'lucide-react'
import { downloadRevenueCsv, type RevenueParams } from '../../../../api/dashboard/report'
import { getErrorMessage } from '../../../lib/errors'

/** Fetches the CSV with the Bearer token and saves it (a plain link cannot send the header). */
export function ExportCsvButton({ params }: { params: RevenueParams }) {
  const mutation = useMutation({ mutationFn: () => downloadRevenueCsv(params) })

  return (
    <>
      <button type="button" className="vx-btn vx-btn--soft" onClick={() => mutation.mutate()} disabled={mutation.isPending}>
        <Download size={15} aria-hidden="true" />
        <span className="vx-btn__text">{mutation.isPending ? 'Exporting…' : 'Export CSV'}</span>
      </button>
      {mutation.isError && (
        <span className="vx-field__error" role="alert">
          {getErrorMessage(mutation.error)}
        </span>
      )}
    </>
  )
}
