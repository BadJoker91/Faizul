import { useSyncExternalStore } from 'react'
import { getCurrentUser, onAuthChange } from '../../api/auth/auth'
import type { AuthUser } from '../../api/jwt'

/**
 * Current user from the in-memory token store (api/jwt.ts).
 * Re-renders on login, logout and token loss (any 401 clears the token).
 */
export function useAuthUser(): AuthUser | null {
  return useSyncExternalStore(onAuthChange, getCurrentUser, () => null)
}
