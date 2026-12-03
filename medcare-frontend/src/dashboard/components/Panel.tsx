import type { ReactNode } from 'react'
import clsx from 'clsx'

interface Props {
  title: string
  description?: string
  /** Right side of the panel header (filters, buttons, legends). */
  actions?: ReactNode
  className?: string
  children: ReactNode
}

/** White card with a title row. Used for tables, forms and charts. */
export function Panel({ title, description, actions, className, children }: Props) {
  return (
    <section className={clsx('vx-card mc-panel', className)}>
      <div className="mc-panel__head">
        <div>
          <h2 className="mc-panel__title">{title}</h2>
          {description && <p className="mc-panel__desc">{description}</p>}
        </div>
        {actions && <div className="mc-panel__actions">{actions}</div>}
      </div>
      {children}
    </section>
  )
}
