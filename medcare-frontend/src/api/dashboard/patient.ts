import { request } from '../jwt'

export type PatientGender = 'M' | 'F' | 'O'
export type PatientStatus = 'active' | 'pending' | 'inactive' | 'archived'

export interface Patient {
  id: number
  mrn: string
  first_name: string
  last_name: string
  full_name: string
  /** `YYYY-MM-DD` or `null` */
  dob: string | null
  gender: PatientGender
  phone: string | null
  email: string | null
  insurance_provider: string | null
  status: PatientStatus
}

export interface PatientDetail extends Patient {
  national_id_masked: string | null
  address: string | null
  insurance_policy_no_masked: string | null
  created_at: string | null
  updated_at: string | null
}

export interface PatientListMeta {
  count: number
  active: number
  pending: number
}

export interface PatientSearchParams {
  /** First / last name contains, or MRN exact match. */
  q?: string
  status?: PatientStatus
}

export interface CreatePatientInput {
  mrn: string
  first_name: string
  last_name: string
  gender: PatientGender
  /** `YYYY-MM-DD` */
  dob?: string
  national_id?: string
  phone?: string
  email?: string
  address?: string
  insurance_provider?: string
  insurance_policy_no?: string
}

/** `GET /patients` — list / search, sorted by last name then first name. */
export async function getPatients(params: PatientSearchParams = {}, signal?: AbortSignal) {
  return request<Patient[], PatientListMeta>('GET', '/patients', {
    query: { q: params.q, status: params.status },
    signal,
  })
}

/** `GET /patients/{id}` — one patient (identifiers masked by the server). */
export async function getPatient(id: number, signal?: AbortSignal): Promise<PatientDetail> {
  const { data } = await request<PatientDetail>('GET', `/patients/${id}`, { signal })
  return data
}

/**
 * `POST /patients` — create a patient, returns the new id.
 * Validate mrn / first_name / last_name / gender / dob in the form first (docs 10.6).
 */
export async function createPatient(input: CreatePatientInput): Promise<{ id: number }> {
  const { data } = await request<{ id: number }>('POST', '/patients', { body: { ...input } })
  return data
}
