import mockLogo from './mock_logo2.png'

/**
 * Shared brand images. Import from here instead of the image files, so the logo
 * can be swapped in one place.
 */
export const APP_LOGO: string = mockLogo
export const APP_NAME = 'MedCare'

/** Use the app logo as the browser-tab icon (replaces index.html's default favicon). */
export function applyFavicon(href: string = APP_LOGO): void {
  let link = document.querySelector<HTMLLinkElement>('link[rel~="icon"]')
  if (!link) {
    link = document.createElement('link')
    link.rel = 'icon'
    document.head.appendChild(link)
  }
  link.type = 'image/png'
  link.href = href
}
