import type { ReactNode } from 'react'
import clsx from 'clsx'

export interface Column<T> {
  key: string
  header: string
  render: (row: T) => ReactNode
  align?: 'left' | 'right'
}

interface Props<T> {
  caption: string
  columns: Column<T>[]
  rows: T[]
  rowKey: (row: T) => string | number
  emptyText?: string
  /** Optional row highlight (e.g. the selected invoice). */
  isRowActive?: (row: T) => boolean
}

/** Plain, accessible table used by every list page. */
export function DataTable<T>({ caption, columns, rows, rowKey, emptyText = 'No records found.', isRowActive }: Props<T>) {
  return (
    <div className="mc-table-wrap">
      <table className="mc-table">
        <caption className="vx-sr-only">{caption}</caption>
        <thead>
          <tr>
            {columns.map((c) => (
              <th key={c.key} scope="col" className={clsx(c.align === 'right' && 'mc-right')}>
                {c.header}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.length === 0 ? (
            <tr>
              <td colSpan={columns.length} className="mc-table__empty">
                {emptyText}
              </td>
            </tr>
          ) : (
            rows.map((row) => (
              <tr key={rowKey(row)} className={clsx(isRowActive?.(row) && 'mc-row--active')}>
                {columns.map((c) => (
                  <td key={c.key} className={clsx(c.align === 'right' && 'mc-right vx-num')}>
                    {c.render(row)}
                  </td>
                ))}
              </tr>
            ))
          )}
        </tbody>
      </table>
    </div>
  )
}
