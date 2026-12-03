import { ApiError } from '../../api/jwt'

/** User-facing message for any error thrown by the API layer. */
export function getErrorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    const ref = error.requestId ? ` (ref ${error.requestId})` : ''
    return `${error.message}${ref}`
  }
  if (error instanceof Error) return error.message
  return 'Something went wrong.'
}

/** 4xx errors are the caller's fault: retrying will not help. */
export function isClientError(error: unknown): boolean {
  return error instanceof ApiError && error.status >= 400 && error.status < 500
}
