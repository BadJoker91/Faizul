import { useState, type FormEvent } from 'react'
import { Navigate, useLocation, useNavigate } from 'react-router'
import { useMutation } from '@tanstack/react-query'
import { z } from 'zod'
import { login } from '../../api/auth/auth'
import { getErrorMessage } from '../lib/errors'
import { useAuthUser } from './useAuth'
import { ROUTES } from '../routes'
import { APP_LOGO as logo } from '../../global_image/global'

const LoginSchema = z.object({
  username: z.string().trim().min(1, 'Username is required'),
  password: z.string().min(1, 'Password is required'),
})

type FieldErrors = Partial<Record<'username' | 'password', string>>

export default function LoginPage() {
  const navigate = useNavigate()
  const location = useLocation()
  const user = useAuthUser()
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})

  const from = (location.state as { from?: string } | null)?.from ?? ROUTES.home

  // Never retried automatically: the gateway has no login rate limit (docs 15).
  const mutation = useMutation({
    mutationFn: login,
    onSuccess: () => navigate(from, { replace: true }),
  })

  if (user) return <Navigate to={from} replace />

  const onSubmit = (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    const form = new FormData(e.currentTarget)
    const parsed = LoginSchema.safeParse({
      username: String(form.get('username') ?? ''),
      password: String(form.get('password') ?? ''),
    })
    if (!parsed.success) {
      const flat = z.flattenError(parsed.error).fieldErrors
      setFieldErrors({ username: flat.username?.[0], password: flat.password?.[0] })
      return
    }
    setFieldErrors({})
    mutation.mutate(parsed.data)
  }

  return (
    <div className="vx-login">
      <form className="vx-card vx-login__card" onSubmit={onSubmit} noValidate>
        <img src={logo} alt="MedCare" className="mc-login-logo" />
        <h1 className="vx-login__title">Sign in to MedCare</h1>
        <p className="vx-login__sub">Use your clinic account.</p>

        <label className="vx-field">
          <span className="vx-field__label">Username</span>
          <input className="vx-input" name="username" autoComplete="username" required />
          {fieldErrors.username && <span className="vx-field__error">{fieldErrors.username}</span>}
        </label>

        <label className="vx-field">
          <span className="vx-field__label">Password</span>
          <input className="vx-input" name="password" type="password" autoComplete="current-password" required />
          {fieldErrors.password && <span className="vx-field__error">{fieldErrors.password}</span>}
        </label>

        {mutation.isError && (
          <div className="vx-alert" role="alert">
            {getErrorMessage(mutation.error)}
          </div>
        )}

        <button type="submit" className="vx-btn vx-btn--primary vx-login__submit" disabled={mutation.isPending}>
          {mutation.isPending ? 'Signing in…' : 'Sign in'}
        </button>
      </form>
    </div>
  )
}
