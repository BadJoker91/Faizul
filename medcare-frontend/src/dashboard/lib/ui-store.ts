import { create } from 'zustand'
import { createJSONStorage, persist } from 'zustand/middleware'

export type Theme = 'light' | 'dark'

interface UiState {
  theme: Theme
  sidebarCollapsed: boolean
  toggleTheme: () => void
  toggleSidebar: () => void
}

/** UI preferences only (safe to persist). NEVER persist tokens here. */
export const useUiStore = create<UiState>()(
  persist(
    (set) => ({
      theme: 'light',
      sidebarCollapsed: false,
      toggleTheme: () => set((s) => ({ theme: s.theme === 'light' ? 'dark' : 'light' })),
      toggleSidebar: () => set((s) => ({ sidebarCollapsed: !s.sidebarCollapsed })),
    }),
    { name: 'medcare-ui', storage: createJSONStorage(() => localStorage) },
  ),
)

/** Keeps `<html data-theme="...">` in sync. Call once at startup. */
export function bindThemeToDocument(): void {
  const apply = (t: Theme) => document.documentElement.setAttribute('data-theme', t)
  apply(useUiStore.getState().theme)
  useUiStore.subscribe((s) => apply(s.theme))
}
