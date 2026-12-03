/**
 * Front-end paths for the dashboard.
 *
 * Each page mirrors one 'web' route of migrated/routes/routes.php and reads its data
 * from the matching 'api' routes (comments below). Keep names in sync with that file.
 */
export const ROUTES = {
  login: '/login', //                       api: auth.login
  home: '/', //                             web.home         api: reports.revenue, invoices.index, patients.index, appointments.index
  patients: '/patients', //                 web.patients     api: patients.index
  patientNew: '/patients/new', //                            api: patients.store
  patientDetail: '/patients/:id', //                         api: patients.show
  appointments: '/appointments', //         web.appointments api: appointments.index
  appointmentNew: '/appointments/new', //                    api: appointments.store
  billing: '/billing', //                   web.billing      api: invoices.index, payments.store
  billingPreview: '/billing/preview', //                     api: invoices.preview
  reports: '/reports', //                   web.reports      api: reports.revenue (json + csv)
} as const

export function patientPath(id: number): string {
  return `/patients/${id}`
}
