import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  createAppointment,
  getAppointments,
  type AppointmentStatus,
  type CreateAppointmentInput,
} from '../../../api/dashboard/appointment'
import { queryKeys } from '../../lib/query-client'

/** `GET /appointments` (not cached by the server). */
export function useAppointments(status?: AppointmentStatus) {
  return useQuery({
    queryKey: queryKeys.appointments(status),
    queryFn: ({ signal }) => getAppointments(status, signal),
  })
}

/** `POST /appointments` — not retried automatically. */
export function useCreateAppointment() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: (input: CreateAppointmentInput) => createAppointment(input),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['appointments'] }),
  })
}
