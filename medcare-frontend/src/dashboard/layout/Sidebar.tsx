import { NAV_SECTIONS } from './navigation'
import { SidebarGroup } from './SidebarGroup'

/** Main menu, rendered from navbar.json. */
export function Sidebar({ onNavigate }: { onNavigate?: () => void }) {
  return (
    <nav className="vx-sidebar" aria-label="Main navigation">
      {NAV_SECTIONS.map((section) => (
        <div key={section.id}>
          <div className="vx-sidebar__section-label">{section.label}</div>
          {section.items.map((item) => (
            <SidebarGroup key={item.id} item={item} onNavigate={onNavigate} />
          ))}
        </div>
      ))}
    </nav>
  )
}
