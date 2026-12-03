import { z } from 'zod'
import {
  BarChart3,
  Calendar,
  Circle,
  LayoutDashboard,
  Receipt,
  Users,
  type LucideIcon,
} from 'lucide-react'
import navbarJson from '../navbar.json'

/**
 * Sidebar menu, loaded from navbar.json.
 * To add a feature: add an item (or a child) to navbar.json, a route in router.tsx
 * and, for a new icon name, one line in NAV_ICONS below.
 */
const NavChildSchema = z.object({
  id: z.string(),
  label: z.string(),
  path: z.string().startsWith('/'),
})

const NavItemSchema = z.object({
  id: z.string(),
  label: z.string(),
  icon: z.string(),
  /** Name of the matching 'web' route in migrated/routes/routes.php (reference only). */
  route: z.string().optional(),
  children: z.array(NavChildSchema).min(1),
})

const NavSectionSchema = z.object({
  id: z.string(),
  label: z.string(),
  items: z.array(NavItemSchema),
})

const NavbarSchema = z.object({
  sections: z.array(NavSectionSchema),
})

export type NavChild = z.infer<typeof NavChildSchema>
export type NavItem = z.infer<typeof NavItemSchema>
export type NavSection = z.infer<typeof NavSectionSchema>

/** Fails loudly at startup when navbar.json has a typo. */
export const NAV_SECTIONS: NavSection[] = NavbarSchema.parse(navbarJson).sections

const NAV_ICONS: Record<string, LucideIcon> = {
  'layout-dashboard': LayoutDashboard,
  users: Users,
  calendar: Calendar,
  receipt: Receipt,
  'bar-chart': BarChart3,
}

export function navIcon(name: string): LucideIcon {
  return NAV_ICONS[name] ?? Circle
}

/** True when the current path belongs to one of the item's children. */
export function isItemActive(item: NavItem, pathname: string): boolean {
  return item.children.some((c) =>
    c.path === '/' ? pathname === '/' : pathname === c.path || pathname.startsWith(`${c.path}/`),
  )
}
