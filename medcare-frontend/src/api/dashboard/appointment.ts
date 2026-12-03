import { request } from '../jwt'

export const APPOINTMENT_STATUSES = ['scheduled', 'completed', 'cancelled', 'no_show'] as const
export const VISIT_TYPES = ['consultation', 'follow_up', 'lab_review', 'vaccination'] as const

export type AppointmentStatus = (typeof APPOINTMENT_STATUSES)[number]
export type VisitType = (typeof VISIT_TYPES)[number]

export interface Appointment {
  id: number
  /** `YYYY-MM-DD HH:MM:SS`, clinic time. */
  appointment_date: string
  visit_type: VisitType
  status: AppointmentStatus
  consultation_fee: number
  patient: {
    mrn: string
    full_name: string
  }
  doctor_name: string
}

export interface AppointmentListMeta {
  count: number
}

export interface CreateAppointmentInput {
  patient_id: number
  doctor_id: number
  /** `YYYY-MM-DD HH:MM:SS`, clinic local time. */
  appointment_date: string
  visit_type: VisitType
  chief_complaint?: string
  consultation_fee?: number
}

/** `GET /appointments` — sorted by `appointment_date`, newest first. */
export async function getAppointments(status?: AppointmentStatus, signal?: AbortSignal) {
  return request<Appointment[], AppointmentListMeta>('GET', '/appointments', { query: { status }, signal })
}

/**
 * `POST /appointments` — schedule an appointment (always created as `scheduled`).
 * The server does not validate the date format or `visit_type`: validate in the form first (docs 10.9).
 * Not idempotent: never retry automatically.
 */
export async function createAppointment(input: CreateAppointmentInput): Promise<{ id: number; status: 'scheduled' }> {
  const { data } = await request<{ id: number; status: 'scheduled' }>('POST', '/appointments', { body: { ...input } })
  return data
}
