import { request } from '../jwt'

export type InvoiceStatus = 'unpaid' | 'partial' | 'paid' | 'void'

export interface Invoice {
  id: number
  invoice_no: string
  patient_id: number
  appointment_id: number | null
  patient: {
    mrn: string
    full_name: string
  }
  subtotal: number
  discount_percent: number
  insurance_coverage: number
  tax_amount: number
  total_due: number
  amount_paid: number
  payment_method: string | null
  card_last4: string | null
  status: InvoiceStatus
  /** `YYYY-MM-DD` */
  issued_date: string
  /** `YYYY-MM-DD HH:MM:SS`, clinic time; `null` until fully paid. */
  paid_at: string | null
}

export interface InvoiceListMeta {
  count: number
}

export interface PreviewTotalInput {
  subtotal: number
  discount_percent?: number
  insurance_coverage?: number
}

export interface PreviewTotalResult {
  subtotal: number
  discount_amount: number
  insurance_coverage: number
  tax_amount: number
  total_due: number
}

export interface PaymentInput {
  amount: number
  payment_method: string
  /** Last 4 digits only. Omit for cash. */
  card_number?: string
}

export interface PaymentResult {
  reference_no: string
  new_paid: number
  status: Extract<InvoiceStatus, 'paid' | 'partial'>
}

/** `GET /invoices` — sorted by `total_due`, highest first. */
export async function getInvoices(status?: InvoiceStatus, signal?: AbortSignal) {
  return request<Invoice[], InvoiceListMeta>('GET', '/invoices', { query: { status }, signal })
}

/**
 * `POST /invoices/preview-total` — server-side total calculation, nothing saved.
 * Never copy the formula into the app (docs 10.11).
 */
export async function previewInvoiceTotal(input: PreviewTotalInput, signal?: AbortSignal): Promise<PreviewTotalResult> {
  const { data } = await request<PreviewTotalResult>('POST', '/invoices/preview-total', {
    body: { ...input },
    signal,
  })
  return data
}

/**
 * `POST /invoices/{id}/payments` — record a payment.
 *
 * NOT idempotent: never retry automatically. On timeout / 500 / 503, reload
 * `getInvoices()` and compare `amount_paid` before letting the user try again.
 * Only the last 4 card digits are ever sent from here.
 */
export async function recordPayment(invoiceId: number, input: PaymentInput): Promise<PaymentResult> {
  const body: Record<string, unknown> = {
    amount: input.amount,
    payment_method: input.payment_method,
  }
  if (input.card_number) {
    body.card_number = input.card_number.replace(/\D/g, '').slice(-4)
  }
  const { data } = await request<PaymentResult>('POST', `/invoices/${invoiceId}/payments`, { body })
  return data
}

/** Remaining balance for display (`total_due - amount_paid`). */
export function remainingBalance(invoice: Pick<Invoice, 'total_due' | 'amount_paid'>): number {
  return Math.round((invoice.total_due - invoice.amount_paid) * 100) / 100
}
