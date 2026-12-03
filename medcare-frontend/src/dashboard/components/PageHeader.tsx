import type { ReactNode } from 'react'

interface Props {
  eyebrow?: string
  title: string
  description?: string
  /** Buttons shown on the right. */
  actions?: ReactNode
}

export function PageHeader({ eyebrow, title, description, actions }: Props) {
  return (
    <header className="mc-page-header">
      <div>
        {eyebrow && <p className="vx-eyebrow">{eyebrow}</p>}
        <h1 className="mc-page-title">{title}</h1>
        {description && <p className="mc-page-desc">{description}</p>}
      </div>
      {actions && <div className="mc-page-actions">{actions}</div>}
    </header>
  )
}
