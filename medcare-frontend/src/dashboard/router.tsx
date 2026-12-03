import { lazy, Suspense, type ComponentType, type LazyExoticComponent } from 'react'
import { createBrowserRouter, Navigate } from 'react-router'
import { AppShell } from './layout/AppShell'
import { RequireAuth } from './auth/RequireAuth'
import LoginPage from './auth/LoginPage'
import { LoadingBlock } from './components/QueryState'
import { ROUTES } from './routes'

/** Pages are code-split; each one loads on first visit. */
const OverviewPage = lazy(() => import('./pages/overview/OverviewPage'))
const PatientsPage = lazy(() => import('./pages/patients/PatientsPage'))
const PatientNewPage = lazy(() => import('./pages/patients/PatientNewPage'))
const PatientDetailPage = lazy(() => import('./pages/patients/PatientDetailPage'))
const AppointmentsPage = lazy(() => import('./pages/appointments/AppointmentsPage'))
const AppointmentNewPage = lazy(() => import('./pages/appointments/AppointmentNewPage'))
const BillingPage = lazy(() => import('./pages/billing/BillingPage'))
const BillingPreviewPage = lazy(() => import('./pages/billing/BillingPreviewPage'))
const ReportsPage = lazy(() => import('./pages/reports/ReportsPage'))

function page(Component: LazyExoticComponent<ComponentType>) {
  return (
    <Suspense fallback={<LoadingBlock height={360} label="Loading page" />}>
      <Component />
    </Suspense>
  )
}

/** Keep paths in sync with routes.ts and navbar.json. */
export const router = createBrowserRouter([
  { path: ROUTES.login, element: <LoginPage /> },
  {
    element: <RequireAuth />,
    children: [
      {
        element: <AppShell />,
        children: [
          { path: ROUTES.home, element: page(OverviewPage) },
          { path: ROUTES.patients, element: page(PatientsPage) },
          { path: ROUTES.patientNew, element: page(PatientNewPage) },
          { path: ROUTES.patientDetail, element: page(PatientDetailPage) },
          { path: ROUTES.appointments, element: page(AppointmentsPage) },
          { path: ROUTES.appointmentNew, element: page(AppointmentNewPage) },
          { path: ROUTES.billing, element: page(BillingPage) },
          { path: ROUTES.billingPreview, element: page(BillingPreviewPage) },
          { path: ROUTES.reports, element: page(ReportsPage) },
        ],
      },
    ],
  },
  { path: '*', element: <Navigate to={ROUTES.home} replace /> },
])
