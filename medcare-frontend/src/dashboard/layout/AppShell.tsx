import { useState } from 'react'
import { Outlet } from 'react-router'
import { Sidebar } from './Sidebar'
import { Topbar } from './Topbar'
import { useUiStore } from '../lib/ui-store'
import { APP_LOGO as logo } from '../../global_image/global'

export function AppShell() {
  const collapsed = useUiStore((s) => s.sidebarCollapsed)
  const [mobileNavOpen, setMobileNavOpen] = useState(false)

  return (
    <div
      className="vx-app"
      data-sidebar={collapsed ? 'collapsed' : 'expanded'}
      data-mobile-nav={mobileNavOpen ? 'open' : 'closed'}
    >
      <div className="vx-brand">
        <img src={logo} alt="" className="vx-brand__logo mc-brand-img" />
        <div className="vx-brand__text">
          <div className="vx-brand__name">MedCare</div>
          <div className="vx-brand__tagline">Clinic CRM</div>
        </div>
      </div>

      <Topbar onOpenMobileNav={() => setMobileNavOpen(true)} />
      <Sidebar onNavigate={() => setMobileNavOpen(false)} />
      <div className="vx-overlay" onClick={() => setMobileNavOpen(false)} aria-hidden="true" />

      <main className="vx-main">
        <Outlet />
      </main>
    </div>
  )
}
