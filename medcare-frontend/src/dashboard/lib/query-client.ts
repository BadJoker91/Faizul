import { QueryClient } from '@tanstack/react-query'
import { isClientError } from './errors'

export const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      refetchOnWindowFocus: true,
      // Never retry 4xx (bad input, 401, 404); retry network / 5xx up to 2 times.
      retry: (failureCount, error) => !isClientError(error) && failureCount < 2,
    },
    mutations: {
      // POST /patients, /appointments and /invoices/{id}/payments are not idempotent (docs 15).
      retry: false,
    },
  },
})

/** Query keys, one namespace per API resource. */
export const queryKeys = {
  patients: (q?: string, status?: string) => ['patients', { q, status }] as const,
  patient: (id: number) => ['patients', 'detail', id] as const,
  appointments: (status?: string) => ['appointments', { status }] as const,
  invoices: (status?: string) => ['invoices', { status }] as const,
  revenue: (from?: string, to?: string) => ['reports', 'revenue', { from, to }] as const,
}
