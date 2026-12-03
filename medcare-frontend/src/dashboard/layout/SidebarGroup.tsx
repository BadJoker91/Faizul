import { useState } from 'react'
import { NavLink, useLocation } from 'react-router'
import { ChevronUp } from 'lucide-react'
import { isItemActive, navIcon, type NavItem } from './navigation'

interface Props {
  item: NavItem
  onNavigate?: () => void
}

/** One collapsible menu entry (e.g. "Patients") with its sub items. */
export function SidebarGroup({ item, onNavigate }: Props) {
  const { pathname } = useLocation()
  const [open, setOpen] = useState(() => isItemActive(item, pathname))
  const Icon = navIcon(item.icon)
  const listId = `mc-nav-${item.id}`

  return (
    <>
      <button
        type="button"
        className="vx-nav-group__toggle"
        aria-expanded={open}
        aria-controls={listId}
        onClick={() => setOpen((v) => !v)}
        title={item.label}
      >
        <Icon size={17} strokeWidth={1.8} aria-hidden="true" />
        <span className="vx-nav-group__label">{item.label}</span>
        <ChevronUp size={15} className="vx-nav-group__chevron" aria-hidden="true" />
      </button>

      {open && (
        <ul className="vx-nav-sublist" id={listId}>
          {item.children.map((child) => (
            <li key={child.id}>
              <NavLink to={child.path} end className="vx-nav-link" onClick={onNavigate}>
                {child.label}
              </NavLink>
            </li>
          ))}
        </ul>
      )}
    </>
  )
}
