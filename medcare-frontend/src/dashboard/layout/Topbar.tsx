import { useNavigate } from 'react-router'
import { useQueryClient } from '@tanstack/react-query'
import { LogOut, Maximize, Menu, Moon, PanelLeftClose, Sun } from 'lucide-react'
import { logout } from '../../api/auth/auth'
import { useUiStore } from '../lib/ui-store'
import { initials } from '../lib/format'
import { useAuthUser } from '../auth/useAuth'
import { ROUTES } from '../routes'

export function Topbar({ onOpenMobileNav }: { onOpenMobileNav: () => void }) {
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const user = useAuthUser()
  const { theme, toggleTheme, toggleSidebar } = useUiStore()

  const isDesktop = () => window.matchMedia('(min-width: 1025px)').matches

  const toggleFullscreen = () => {
    if (document.fullscreenElement) void document.exitFullscreen()
    else void document.documentElement.requestFullscreen?.()
  }

  // No logout route on the API: dropping the in-memory token is the logout (docs 5.6).
  const handleLogout = () => {
    logout()
    queryClient.clear()
    navigate(ROUTES.login, { replace: true })
  }

  return (
    <header className="vx-header">
      <button
        type="button"
        className="vx-icon-btn vx-icon-btn--outlined"
        aria-label="Toggle sidebar"
        onClick={() => (isDesktop() ? toggleSidebar() : onOpenMobileNav())}
      >
        <PanelLeftClose size={17} strokeWidth={1.8} className="vx-hide-tablet" />
        <Menu size={17} className="vx-show-tablet" />
      </button>

      <div className="vx-header__spacer" />

      <div className="vx-header__actions">
        <button type="button" className="vx-icon-btn vx-hide-mobile" aria-label="Fullscreen" onClick={toggleFullscreen}>
          <Maximize size={17} strokeWidth={1.8} />
        </button>
        <button type="button" className="vx-icon-btn" aria-label="Toggle dark mode" onClick={toggleTheme}>
          {theme === 'light' ? <Moon size={17} strokeWidth={1.8} /> : <Sun size={17} strokeWidth={1.8} />}
        </button>

        <div className="vx-user" aria-label="Signed-in user">
          <span className="vx-avatar">{initials(user?.full_name ?? 'User')}</span>
          <span className="vx-user__text">
            <span className="vx-user__name">{user?.full_name ?? '—'}</span>
            <span className="vx-user__role">{user?.role ?? ''}</span>
          </span>
        </div>
        <button type="button" className="vx-icon-btn" aria-label="Sign out" title="Sign out" onClick={handleLogout}>
          <LogOut size={16} strokeWidth={1.8} />
        </button>
      </div>
    </header>
  )
}
