import type { CSSProperties } from 'react'

/**
 * Chart colours by role. The values live in dashboard-pages.css (--mc-series-*),
 * with separate light and dark steps, so the theme toggle re-colours every chart.
 * Categorical slots are assigned in fixed order and follow the entity, never its rank.
 */
export const SERIES = {
  billed: 'var(--mc-series-1)',
  collected: 'var(--mc-series-2)',
  single: 'var(--mc-series-1)',
} as const

export const AXIS_TICK = { fill: 'var(--vx-text-muted)', fontSize: 12 }
export const GRID_STROKE = 'var(--vx-border)'

export const TOOLTIP_STYLE: CSSProperties = {
  background: 'var(--vx-surface)',
  border: '1px solid var(--vx-border)',
  borderRadius: 10,
  boxShadow: 'var(--vx-shadow)',
  color: 'var(--vx-text)',
  fontSize: 13,
}

export const TOOLTIP_CURSOR = { fill: 'var(--vx-surface-2)' }

/** 4 px rounded data-end, square at the baseline. */
export const BAR_RADIUS: [number, number, number, number] = [4, 4, 0, 0]
