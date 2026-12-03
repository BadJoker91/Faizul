import { Navigate, Outlet, useLocation } from 'react-router'
import { useAuthUser } from './useAuth'
import { ROUTES } from '../routes'

/**
 * Route guard. The token lives in memory only, so a page reload always
 * returns to the login page (there is no refresh cookie, docs 15).
 */
export function RequireAuth() {
  const user = useAuthUser()
  const location = useLocation()

  if (!user) {
    return <Navigate to={ROUTES.login} replace state={{ from: location.pathname }} />
  }
  return <Outlet />
}
