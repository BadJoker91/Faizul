import { useState, type FormEvent } from 'react'
import { z } from 'zod'
import { FormField, firstErrors, formValues } from '../../../components/FormField'
import { ErrorAlert, SuccessNote } from '../../../components/QueryState'
import { remainingBalance, type Invoice } from '../../../../api/dashboard/billing'
import { ApiError } from '../../../../api/jwt'
import { humanize, money } from '../../../lib/format'
import { useRecordPayment } from '../useBilling'

/** Fixed list, as docs/api.md section 14 recommends. */
const PAYMENT_METHODS = ['cash', 'card', 'nets', 'insurance'] as const

function buildSchema(balance: number) {
  return z
    .object({
      amount: z.coerce
        .number('Enter an amount')
        .gt(0, 'Must be greater than 0')
        .max(balance, `At most ${money(balance)}`),
      payment_method: z.enum(PAYMENT_METHODS, 'Choose a method'),
      card_last4: z.string().regex(/^\d{4}$/, 'Last 4 digits only').optional(),
    })
    .refine((v) => v.payment_method !== 'card' || Boolean(v.card_last4), {
      path: ['card_last4'],
      message: 'Enter the last 4 card digits',
    })
}

interface Props {
  invoice: Invoice
  onClose: () => void
}

/**
 * Record a payment on one invoice. Never retried automatically: after a failure the
 * invoice list is reloaded (useRecordPayment) so the user can check `amount_paid` first.
 */
export function PaymentForm({ invoice, onClose }: Props) {
  const balance = remainingBalance(invoice)
  const [errors, setErrors] = useState<Record<string, string | undefined>>({})
  const [method, setMethod] = useState<string>('cash')
  const mutation = useRecordPayment()

  const onSubmit = (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    if (mutation.isPending) return
    const parsed = buildSchema(balance).safeParse(formValues(e.currentTarget, { dropEmpty: true }))
    if (!parsed.success) {
      setErrors(firstErrors(parsed.error))
      return
    }
    setErrors({})
    const { amount, payment_method, card_last4 } = parsed.data
    mutation.mutate({
      invoiceId: invoice.id,
      input: { amount, payment_method, card_number: payment_method === 'card' ? card_last4 : undefined },
    })
  }

  if (mutation.isSuccess) {
    const r = mutation.data
    return (
      <div className="mc-form">
        <SuccessNote>
          Payment recorded. Reference <strong className="vx-num">{r.reference_no}</strong> · paid to date{' '}
          {money(r.new_paid)} · invoice is now {humanize(r.status)}.
        </SuccessNote>
        <div className="mc-form__actions">
          <button type="button" className="vx-btn vx-btn--primary" onClick={onClose}>
            Done
          </button>
        </div>
      </div>
    )
  }

  // 5xx / network: the payment may or may not have been saved (docs 10.12).
  const uncertain = mutation.isError && (!(mutation.error instanceof ApiError) || mutation.error.status === 0 || mutation.error.status >= 500)

  return (
    <form className="mc-form" onSubmit={onSubmit} noValidate>
      <p className="mc-panel__desc">
        {invoice.invoice_no} · {invoice.patient.full_name} · balance <strong className="vx-num">{money(balance)}</strong>
      </p>

      <div className="mc-form__grid">
        <FormField label="Amount" required error={errors.amount}>
          <input className="vx-input" name="amount" type="number" min={0.01} max={balance} step="0.01" defaultValue={balance} />
        </FormField>
        <FormField label="Payment method" required error={errors.payment_method}>
          <select className="vx-input" name="payment_method" value={method} onChange={(e) => setMethod(e.target.value)}>
            {PAYMENT_METHODS.map((m) => (
              <option key={m} value={m}>
                {m === 'nets' ? 'NETS' : humanize(m)}
              </option>
            ))}
          </select>
        </FormField>
        {method === 'card' && (
          <FormField label="Card last 4 digits" required error={errors.card_last4} hint="Never enter the full card number.">
            <input
              className="vx-input"
              name="card_last4"
              inputMode="numeric"
              maxLength={4}
              pattern="\d{4}"
              autoComplete="off"
            />
          </FormField>
        )}
      </div>

      {mutation.isError && (
        <ErrorAlert
          error={mutation.error}
          title={
            uncertain
              ? 'The payment may not have been saved. The invoice list has been reloaded: check "Paid" before trying again.'
              : 'Payment not saved.'
          }
        />
      )}

      <div className="mc-form__actions">
        <button type="button" className="vx-btn vx-btn--soft" onClick={onClose}>
          Cancel
        </button>
        <button type="submit" className="vx-btn vx-btn--primary" disabled={mutation.isPending}>
          {mutation.isPending ? 'Saving…' : 'Record payment'}
        </button>
      </div>
    </form>
  )
}
