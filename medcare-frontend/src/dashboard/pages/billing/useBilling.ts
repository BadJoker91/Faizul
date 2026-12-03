import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  getInvoices,
  previewInvoiceTotal,
  recordPayment,
  type InvoiceStatus,
  type PaymentInput,
  type PreviewTotalInput,
} from '../../../api/dashboard/billing'
import { queryKeys } from '../../lib/query-client'

export const INVOICE_STATUSES: readonly InvoiceStatus[] = ['unpaid', 'partial', 'paid', 'void']

/** `GET /invoices` */
export function useInvoices(status?: InvoiceStatus) {
  return useQuery({
    queryKey: queryKeys.invoices(status),
    queryFn: ({ signal }) => getInvoices(status, signal),
  })
}

/** `POST /invoices/preview-total` — server-side calculation, nothing saved. */
export function usePreviewTotal() {
  // Wrapped: React Query passes a context object as the 2nd argument, which must not
  // reach previewInvoiceTotal's 2nd parameter (an AbortSignal).
  return useMutation({ mutationFn: (input: PreviewTotalInput) => previewInvoiceTotal(input) })
}

/**
 * `POST /invoices/{id}/payments` — NOT idempotent, never retried.
 * Invoices and the revenue report are reloaded afterwards, success or failure,
 * so the user sees the real `amount_paid` before trying again (docs 10.12).
 */
export function useRecordPayment() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: ({ invoiceId, input }: { invoiceId: number; input: PaymentInput }) => recordPayment(invoiceId, input),
    retry: false,
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: ['invoices'] })
      void queryClient.invalidateQueries({ queryKey: ['reports'] })
    },
  })
}
