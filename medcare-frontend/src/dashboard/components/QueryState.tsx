import type { ReactNode } from 'react'
import { getErrorMessage } from '../lib/errors'

/** Shimmering placeholder while a query is loading. */
export function LoadingBlock({ height = 220, label = 'Loading' }: { height?: number; label?: string }) {
  return <div className="vx-skeleton" style={{ height, borderRadius: 16 }} aria-busy="true" aria-label={label} />
}

interface ErrorAlertProps {
  error: unknown
  title?: string
  onRetry?: () => void
  retrying?: boolean
}

/** Error banner with an optional Retry button (for GET queries only). */
export function ErrorAlert({ error, title = 'Could not load data.', onRetry, retrying }: ErrorAlertProps) {
  return (
    <div className="vx-alert" role="alert">
      <span>
        {title} {getErrorMessage(error)}
      </span>
      {onRetry && (
        <button type="button" className="vx-btn vx-btn--primary" onClick={onRetry} disabled={retrying}>
          {retrying ? 'Retrying…' : 'Retry'}
        </button>
      )}
    </div>
  )
}

/** Green confirmation line after a successful save. */
export function SuccessNote({ children }: { children: ReactNode }) {
  return (
    <p className="mc-success" role="status">
      {children}
    </p>
  )
}
