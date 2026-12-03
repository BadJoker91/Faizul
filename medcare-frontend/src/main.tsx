import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import '@fontsource-variable/inter'
import './dashboard.css'
import './dashboard/dashboard-pages.css'
import App from './App.tsx'
import { bindThemeToDocument } from './dashboard/lib/ui-store'
import { applyFavicon } from './global_image/global'

bindThemeToDocument()
applyFavicon()

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)
