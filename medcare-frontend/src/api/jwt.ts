import { jwtDecode } from 'jwt-decode'

/**
 * Shared HTTP + JWT layer for the MedCare API gateway (see docs/api.md).
 *
 * - The token lives in memory only (docs 5.7): never localStorage / sessionStorage / cookies.
 * - Expiry is computed from `expires_in`, not from the device clock (docs 5.6 rule 1).
 * - The token is refreshed when less than 60 s are left, and only once at a time (rules 2, 6).
 * - Any 401 clears the token; 500 / 503 keep it (rules 4, 5).
 */

// ---------------------------------------------------------------------------
// Base URL
// ---------------------------------------------------------------------------

// Vite only exposes env variables that match `envPrefix` (default `VITE_`) to the browser.
// BACKEND_URL is read first; VITE_BACKEND_URL is the fallback when the default prefix is used.
const env = import.meta.env as Record<string, string | undefined>
const RAW_BASE_URL = env.BACKEND_URL ?? env.VITE_BACKEND_URL ?? ''

/** API base URL including the `/api` prefix, e.g. `http://localhost:8083/api`. */
export const BASE_URL = RAW_BASE_URL.replace(/\/+$/, '')

function apiUrl(path: string): string {
  if (!BASE_URL) {
    throw new ApiError(0, 'config_error', 'BACKEND_URL is not configured.', null)
  }
  return `${BASE_URL}${path.startsWith('/') ? path : `/${path}`}`
}

// ---------------------------------------------------------------------------
// Types
// ---------------------------------------------------------------------------

export type UserRole = 'admin' | 'doctor' | 'receptionist'

export interface AuthUser {
  id: number
  tenant_id: number
  username: string
  full_name: string
  role: UserRole
}

/** Response `data` of `POST /login` and `POST /refresh`. */
export interface TokenResponse {
  access_token: string
  token_type: 'Bearer'
  expires_in: number
  expires_at: string
  user: AuthUser
}

/** Decoded JWT payload (docs 5.3). For display only, never for security decisions. */
export interface TokenClaims {
  iss: string
  aud: string
  iat: number
  nbf: number
  exp: number
  jti: string
  sub: number
  tid: number
  role: UserRole
}

export interface ApiResponse<T, M = Record<string, unknown>> {
  data: T
  meta?: M
}

export type ApiErrorCode =
  | 'bad_request'
  | 'unauthorized'
  | 'invalid_token'
  | 'invalid_credentials'
  | 'not_found'
  | 'method_not_allowed'
  | 'payload_too_large'
  | 'unsupported_media_type'
  | 'validation_failed'
  | 'internal_error'
  | 'service_unavailable'
  | 'network_error'
  | 'config_error'
  | 'unknown'

export class ApiError extends Error {
  readonly status: number
  readonly code: ApiErrorCode | string
  /** `X-Request-Id` response header — include it in bug reports. */
  readonly requestId: string | null

  constructor(status: number, code: ApiErrorCode | string, message: string, requestId: string | null) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.requestId = requestId
  }
}

// ---------------------------------------------------------------------------
// In-memory token store
// ---------------------------------------------------------------------------

const REFRESH_THRESHOLD_MS = 60_000

let accessToken: string | null = null
let expiresAtMs = 0
let currentUser: AuthUser | null = null
let refreshing: Promise<void> | null = null

type AuthListener = (user: AuthUser | null) => void
const listeners = new Set<AuthListener>()

/** Subscribe to login / logout / token-loss events. Returns an unsubscribe function. */
export function onAuthChange(listener: AuthListener): () => void {
  listeners.add(listener)
  return () => {
    listeners.delete(listener)
  }
}

function notify(): void {
  listeners.forEach((listener) => listener(currentUser))
}

export function saveToken(data: TokenResponse): void {
  // Make sure the server really returned a JWT before storing it.
  jwtDecode<TokenClaims>(data.access_token)
  accessToken = data.access_token
  expiresAtMs = Date.now() + data.expires_in * 1000
  currentUser = data.user
  notify()
}

export function clearToken(): void {
  const hadSession = accessToken !== null
  accessToken = null
  expiresAtMs = 0
  currentUser = null
  if (hadSession) notify()
}

export function getAccessToken(): string | null {
  return accessToken
}

export function getCurrentUser(): AuthUser | null {
  return currentUser
}

export function isAuthenticated(): boolean {
  return accessToken !== null && Date.now() < expiresAtMs
}

/** Decoded claims of the current token, or `null` when there is no valid token. */
export function getTokenClaims(): TokenClaims | null {
  if (!accessToken) return null
  try {
    return jwtDecode<TokenClaims>(accessToken)
  } catch {
    return null
  }
}

// ---------------------------------------------------------------------------
// Refresh
// ---------------------------------------------------------------------------

async function doRefresh(): Promise<void> {
  const token = accessToken
  if (!token) return

  let res: Response
  try {
    res = await fetch(apiUrl('/refresh'), {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    })
  } catch {
    return // network problem: keep the token, the next call will try again
  }

  if (res.ok) {
    const body = (await res.json()) as ApiResponse<TokenResponse>
    saveToken(body.data)
  } else if (res.status === 401) {
    clearToken()
  }
}

/** Refresh the token now (single-flight: parallel callers share one request). */
export function refreshToken(): Promise<void> {
  if (!refreshing) {
    refreshing = doRefresh().finally(() => {
      refreshing = null
    })
  }
  return refreshing
}

async function refreshIfNeeded(): Promise<void> {
  if (!accessToken) return
  if (expiresAtMs - Date.now() > REFRESH_THRESHOLD_MS) return
  await refreshToken()
}

// ---------------------------------------------------------------------------
// Requests
// ---------------------------------------------------------------------------

export type QueryParams = Record<string, string | number | undefined | null>

export function buildQuery(params?: QueryParams): string {
  if (!params) return ''
  const qs = new URLSearchParams()
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') qs.append(key, String(value))
  })
  const str = qs.toString()
  return str ? `?${str}` : ''
}

interface RequestOptions {
  body?: Record<string, unknown>
  query?: QueryParams
  /** Skip the Authorization header (only `POST /login`). */
  public?: boolean
  signal?: AbortSignal
}

async function send(method: 'GET' | 'POST', path: string, options: RequestOptions): Promise<Response> {
  if (!options.public) {
    await refreshIfNeeded()
    if (!accessToken) throw new ApiError(401, 'unauthorized', 'Not logged in.', null)
  }

  const headers: Record<string, string> = { Accept: 'application/json' }
  if (!options.public) headers.Authorization = `Bearer ${accessToken}`
  if (options.body !== undefined) headers['Content-Type'] = 'application/json'

  // Outside the try: a missing BACKEND_URL must surface as config_error, not network_error.
  const url = apiUrl(path + buildQuery(options.query))
  try {
    // Never `credentials: 'include'` — the API ignores cookies (docs 7).
    return await fetch(url, {
      method,
      headers,
      body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
      signal: options.signal,
    })
  } catch (err) {
    if (err instanceof DOMException && err.name === 'AbortError') throw err
    throw new ApiError(0, 'network_error', 'Unable to reach the server. Please try again.', null)
  }
}

async function toApiError(res: Response, isPublic: boolean): Promise<ApiError> {
  const requestId = res.headers.get('X-Request-Id')
  const json = (await res.json().catch(() => null)) as { error?: { code?: string; message?: string } } | null
  // Only 401 ends the session; 500 / 503 keep the token (docs 5.6 rule 5).
  if (res.status === 401 && !isPublic) clearToken()
  return new ApiError(
    res.status,
    json?.error?.code ?? 'unknown',
    json?.error?.message ?? 'Unexpected error.',
    requestId,
  )
}

/** JSON request. Throws `ApiError` on any non-2xx response. */
export async function request<T, M = Record<string, unknown>>(
  method: 'GET' | 'POST',
  path: string,
  options: RequestOptions = {},
): Promise<ApiResponse<T, M>> {
  const res = await send(method, path, options)
  if (!res.ok) throw await toApiError(res, !!options.public)
  return (await res.json()) as ApiResponse<T, M>
}

/** Raw (non-JSON) GET, e.g. the CSV export. Throws `ApiError` on any non-2xx response. */
export async function requestBlob(path: string, options: Omit<RequestOptions, 'body' | 'public'> = {}): Promise<Blob> {
  const res = await send('GET', path, options)
  if (!res.ok) throw await toApiError(res, false)
  return res.blob()
}
