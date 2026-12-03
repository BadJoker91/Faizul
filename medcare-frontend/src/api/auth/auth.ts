import { clearToken, request, saveToken } from '../jwt'
import type { AuthUser, TokenResponse } from '../jwt'

export interface LoginCredentials {
  username: string
  password: string
}

/**
 * `POST /login` — log in and keep the token in memory.
 * Throws `ApiError`: 422 `validation_failed`, 401 `invalid_credentials`.
 * Never retry automatically (docs 15).
 */
export async function login({ username, password }: LoginCredentials): Promise<AuthUser> {
  const { data } = await request<TokenResponse>('POST', '/login', {
    body: { username, password },
    public: true,
  })
  saveToken(data)
  return data.user
}

/**
 * Log out. The API has no logout route (docs 5.6 rule 7):
 * deleting the token from memory is the whole logout.
 */
export function logout(): void {
  clearToken()
}

/** `GET /me` — current user and token expiry. */
export async function getMe(): Promise<{ user: AuthUser; tokenExpiresAt: string | null }> {
  const { data, meta } = await request<AuthUser, { token_expires_at: string }>('GET', '/me')
  return { user: data, tokenExpiresAt: meta?.token_expires_at ?? null }
}

export {
  getCurrentUser,
  getTokenClaims,
  isAuthenticated,
  onAuthChange,
  refreshToken,
} from '../jwt'
