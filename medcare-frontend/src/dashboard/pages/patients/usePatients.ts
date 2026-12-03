import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  createPatient,
  getPatient,
  getPatients,
  type CreatePatientInput,
  type PatientSearchParams,
} from '../../../api/dashboard/patient'
import { queryKeys } from '../../lib/query-client'

/** `GET /patients` */
export function usePatients(params: PatientSearchParams = {}) {
  return useQuery({
    queryKey: queryKeys.patients(params.q, params.status),
    queryFn: ({ signal }) => getPatients(params, signal),
  })
}

/** `GET /patients/{id}` */
export function usePatient(id: number) {
  return useQuery({
    queryKey: queryKeys.patient(id),
    queryFn: ({ signal }) => getPatient(id, signal),
    enabled: Number.isInteger(id) && id > 0,
  })
}

/** `POST /patients` — not retried; search first to avoid duplicates (docs 15). */
export function useCreatePatient() {
  const queryClient = useQueryClient()
  return useMutation({
    mutationFn: (input: CreatePatientInput) => createPatient(input),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['patients'] }),
  })
}
