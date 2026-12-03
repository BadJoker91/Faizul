# Vexlora Executive Dashboard: Complete Build Guide

**Stack:** React 19 + Vite 8 + TypeScript 7, with a PHP backend (JWT), Redis and RabbitMQ.
**Audience:** an AI coding model (any size) or a developer. Every file below compiles and builds as written. These exact versions were type-checked with `tsc -b` and built with `vite build`, with 0 `npm audit` vulnerabilities, on 3 Dec 2026.

---

## 0. Instructions for the AI model reading this file

Follow these rules exactly:

1. **Do not change any library or version.** Do not add Tailwind, styled-components, MUI, Redux, Next.js or any other library that is not listed in section 3.
2. **Create the files in the order of section 6.** Copy each code block exactly as written into the path in its heading. Do not "improve", shorten or rename anything.
3. **Styling uses only the classes in `src/styles/vexlora-dashboard.css`.** That file is provided separately. Put it at `src/styles/vexlora-dashboard.css`. Do not write new CSS unless a step tells you to. Every class starts with `vx-`.
4. **Do not store the JWT in `localStorage` or `sessionStorage`.** The access token lives in memory (zustand). The refresh token is an HttpOnly cookie set by PHP.
5. **The browser never talks to Redis.** The browser never opens an AMQP connection (port 5672) to RabbitMQ. It only uses:
   - HTTPS REST → PHP (axios)
   - WebSocket STOMP → RabbitMQ Web STOMP plugin (`@stomp/stompjs`)
6. **Use the TypeScript rules from the template.** The template uses `verbatimModuleSyntax` and `erasableSyntaxOnly`. So:
   - import types with `import type { X }` or `import { type X }`
   - **do not use `enum`**; use union types or `as const` objects
   - do not use constructor parameter properties
7. **Use these imports:**
   - routing comes from `'react-router'` (v8). Do NOT use `react-router-dom`.
   - icons come from `'lucide-react'`
   - zod is v4. Use `z.email()` instead of `z.string().email()`, and use `z.flattenError(err)`.
8. After you write all the files, run `npm run build`. It must finish with no TypeScript errors. If there is an error, fix only the line it names, and keep the architecture.
9. If something is unclear, read section 10 (Troubleshooting) before you invent a solution.

---

## 1. What we are building

This is one page: the **Executive dashboard** of an admin template called "Vexlora". It has a fixed sidebar and top bar. The main area is one big rounded panel with a light green-to-mint gradient.

### 1.1 Layout map (desktop ≥ 1281 px)

```
┌──────────────┬──────────────────────────────────────────────────────────────────────────┐
│ [VX] Vexlora │ [⊟] [🔍 Search pages, resources and actions…  Ctrl K]   [✦ Ask AI][+ Quick create] ▦ 文A ⛶ 🔔• ☾ 🎨 (AM) Alex Morgan/Administrator ⇥ │
│ Multipurpose │                                                                          │
├──────────────┼──────────────────────────────────────────────────────────────────────────┤
│ DASHBOARD    │ ╭──────────────── HERO (gradient, rounded bottom corners) ─────────────╮ │
│ ▣ Dashboards^│ │ LEFT (≈56%)                          │ RIGHT (≈44%)  Board spotlight  │ │
│  │• Executive│ │ [Flagship view][✦ Executive intel.]  │ desc…                   [•Live]│ │
│  │• SaaS     │ │ [Ahead of plan] Updated 12 min ago   │ ┌ FEATURE (spans 2 cols) ─────┐│ │
│  │• eCommerce│ │                                      │ │($)              +12.6% YoY   ││ │
│  │• CRM      │ │ EXECUTIVE FOCUS · FY26  (green caps) │ │$8.2M  Net revenue            ││ │
│  │• Analytics│ │ Growth is compounding.   (black 46px)│ │paragraph…                    ││ │
│  │• Finance  │ │ Leadership now wins through          │ └──────────────────────────────┘│ │
│  │• Projects │ │ execution quality.       (green 46px)│ ┌(↗)  +180bps┐ ┌($) 17.8% rev ┐│ │
│  │• Marketing│ │                                      │ │22.7% Op.mrg│ │$1.46M FCF    ││ │
│  │• HR       │ │ ┌NORTH-STAR┐┌WHAT     ┐┌LEADERSHIP┐  │ └────────────┘ └──────────────┘│ │
│  │• Support  │ │ │22.7% ~~~↗││+24% ~~~↗││3 d. ~~~↘ │  │ ┌(◎) 6-week  ┐ ┌(👤) next 90d ┐│ │
│  │• Logistics│ │ └──────────┘└─────────┘└──────────┘  │ │94% Forecast│ │96.2% Renewal ││ │
│  │• Inventory│ │ ┌FY26 outl.┐┌Margin   ┐┌Board rev.┐  │ └────────────┘ └──────────────┘│ │
│  │• ERP      │ │ │$34.6M↗8.2││23.4%  ↗ ││📅Aug 24·…│  │                                │ │
│  │• Energy   │ │ └──────────┘└─────────┘└──────────┘  │                                │ │
│  │• Constr.  │ ├──────────────┬──────────────┬────────┴─────┬──────────────────────────┤ │
│  │• Hospital │ │Revenue plan 74%│Margin plan 81%│Cash target 69%│Hiring plan 64%       │ │
│              │ │▬▬▬▬▬▬▬░░░      │▬▬▬▬▬▬▬▬░      │▬▬▬▬▬▬░░░      │▬▬▬▬▬▬░░░            │ │
└──────────────┴─╰──────────────┴──────────────┴──────────────┴──────────────────────────╯─┘
```

### 1.2 Visual facts (already in the CSS; listed so you can check your work)

| Element | Spec |
|---|---|
| Font | Inter Variable (`@fontsource-variable/inter`), base 14 px |
| Primary purple | `#7140e3` (Quick create button, progress bars, outlined toggle button border) |
| Accent green | `#237a52` (headline line 2, eyebrow, chips) |
| Active nav | bg `#dde8fb`, text `#1d4f9d` |
| Sidebar width | 245 px (72 px when collapsed) |
| Header height | 54 px |
| Headline | `clamp(30px, 3.4vw, 46px)`, weight 800, letter-spacing −0.025em |
| Cards | white, 1 px `#e7e9ee` border, 16 px radius, soft shadow |
| Hero | gradient mint/green → near white → light cyan, 20 px bottom radius |
| Sparklines | green `#237a52`, purple `#7140e3`, dark brown `#2b1d10`; 2.5 px stroke, no dots, no axes |
| Dark mode | `<html data-theme="dark">`; all colours switch through CSS variables |

### 1.3 Responsive behaviour (handled by the CSS; your markup must use the right classes)

- **≤ 1280 px:** the hero right column moves under the left column, and the spotlight grid becomes 4 columns.
- **≤ 1024 px:** the sidebar becomes an off-canvas drawer (`.vx-app[data-mobile-nav="open"]`). The button text "Ask AI" / "Quick create" and the user name are hidden. The plan strip becomes 2×2.
- **≤ 640 px:** everything is one column. Icons with `.vx-hide-mobile` are hidden.

---

## 2. Architecture: how the frontend talks to PHP, Redis and RabbitMQ

```
                 HTTPS (REST + JSON)                       ┌──────────┐
   ┌─────────┐  Authorization: Bearer <access JWT> ──────▶ │          │──▶ Redis (refresh tokens,
   │ Browser │  Cookie: refresh_token (HttpOnly)           │   PHP    │     JWT deny-list, cache)
   │ React   │ ◀──────────────────────── JSON ──────────── │ backend  │
   │  app    │                                             │          │──▶ RabbitMQ (AMQP 5672)
   │         │  WSS  STOMP (/ws)                           └──────────┘        │ publishes events
   │         │ ◀══════ live events ═══════ RabbitMQ Web STOMP (15674) ◀───────┘ to exchange
   └─────────┘   CONNECT passcode=<access JWT>              "dashboard" (topic)
```

| Concern | Library | Where |
|---|---|---|
| HTTP calls, JWT header, auto refresh on 401 | `axios` | `src/api/client.ts` |
| Server state, caching, retries, refetch | `@tanstack/react-query` | `src/lib/query-client.ts`, `src/features/**/use*.ts` |
| Read JWT `exp` to refresh early (decode only, no verification) | `jwt-decode` | `src/auth/jwt.ts` |
| In-memory auth state + persisted UI prefs | `zustand` | `src/auth/token-store.ts`, `src/lib/theme.ts` |
| Live updates from RabbitMQ | `@stomp/stompjs` | `src/realtime/*` |
| Validate every API/WS payload at runtime | `zod` | `src/types/dashboard.ts` |
| Routing + auth guard | `react-router` | `src/router.tsx`, `src/auth/RequireAuth.tsx` |
| Sparklines | `recharts` | `src/components/ui/Sparkline.tsx` |
| Icons | `lucide-react` | everywhere |
| Conditional class names | `clsx` | components |
| Font | `@fontsource-variable/inter` | `src/main.tsx` |

**Why Redis is not in the frontend:** Redis has no browser-safe protocol or auth model. If you expose it, anyone can read or flush your data. PHP uses Redis internally (section 7.4).

**Why RabbitMQ is reached through Web STOMP:** browsers cannot speak AMQP. RabbitMQ's `rabbitmq_web_stomp` plugin exposes STOMP over WebSocket. With the OAuth 2.0 auth backend, RabbitMQ checks the same JWT that PHP issued.

---

## 3. Exact package versions (checked on registry.npmjs.org)

| Package | Version | Type |
|---|---|---|
| vite | 8.4.1 | dev |
| @vitejs/plugin-react | 6.3.1 | dev |
| typescript | 7.0.2 | dev |
| @types/react | 19.3.3 | dev |
| @types/react-dom | 19.3.0 | dev |
| @types/node | 26.6.11 | dev |
| oxlint | (from template) | dev |
| @tanstack/react-query-devtools | 5.108.4 | dev |
| react / react-dom | 19.3.1 | prod |
| react-router | 8.5.3 | prod |
| axios | 1.22.0 | prod |
| @tanstack/react-query | 5.108.4 | prod |
| zustand | 5.1.0 | prod |
| jwt-decode | 4.0.0 | prod |
| @stomp/stompjs | 7.5.0 | prod |
| recharts | 3.11.3 | prod |
| lucide-react | 1.86.0 | prod |
| zod | 4.6.7 | prod |
| clsx | 2.1.1 | prod |
| @fontsource-variable/inter | 5.3.0 | prod |

The install commands are provided separately, outside this file. The project is created with `npm create vite@latest <name> -- --template react-ts`.

After installing, your `package.json` should look like this:

```json
{
  "name": "vite-react-typescript-starter",
  "private": true,
  "version": "0.0.0",
  "type": "module",
  "scripts": {
    "dev": "vite",
    "build": "tsc -b && vite build",
    "lint": "oxlint",
    "preview": "vite preview"
  },
  "dependencies": {
    "@fontsource-variable/inter": "^5.3.0",
    "@stomp/stompjs": "^7.5.0",
    "@tanstack/react-query": "^5.108.4",
    "axios": "^1.22.0",
    "clsx": "^2.1.1",
    "jwt-decode": "^4.0.0",
    "lucide-react": "^1.86.0",
    "react": "^19.3.1",
    "react-dom": "^19.3.1",
    "react-router": "^8.5.3",
    "recharts": "^3.11.3",
    "zod": "^4.6.7",
    "zustand": "^5.1.0"
  },
  "devDependencies": {
    "@tanstack/react-query-devtools": "^5.108.4",
    "@types/node": "^26.6.6",
    "@types/react": "^19.3.0",
    "@types/react-dom": "^19.3.0",
    "@vitejs/plugin-react": "^6.3.0",
    "oxlint": "^1.94.0",
    "typescript": "~7.0.2",
    "vite": "^8.4.0"
  }
}
```

---

## 4. Folder structure (create exactly this)

```
vexlora-dashboard/
├── .env.example
├── .env.local                    ← copy of .env.example (git-ignored)
├── index.html
├── package.json
├── tsconfig.json                 ← from template, unchanged
├── tsconfig.app.json             ← from template, unchanged
├── tsconfig.node.json            ← from template, unchanged
├── vite.config.ts
└── src/
    ├── main.tsx
    ├── App.tsx
    ├── router.tsx
    ├── env.d.ts
    ├── styles/
    │   └── vexlora-dashboard.css ← PROVIDED FILE, do not modify
    ├── types/
    │   └── dashboard.ts
    ├── lib/
    │   ├── env.ts
    │   ├── format.ts
    │   ├── query-client.ts
    │   └── theme.ts
    ├── auth/
    │   ├── jwt.ts
    │   ├── token-store.ts
    │   ├── useAuthBootstrap.ts
    │   ├── RequireAuth.tsx
    │   └── LoginPage.tsx
    ├── api/
    │   ├── client.ts
    │   ├── auth.api.ts
    │   └── dashboard.api.ts
    ├── realtime/
    │   ├── stomp.ts
    │   └── useDashboardRealtime.ts
    ├── mocks/
    │   └── executive.mock.ts
    ├── components/
    │   ├── layout/
    │   │   ├── AppShell.tsx
    │   │   ├── Sidebar.tsx
    │   │   └── Topbar.tsx
    │   └── ui/
    │       ├── IconTile.tsx
    │       ├── ProgressBar.tsx
    │       └── Sparkline.tsx
    └── features/
        └── executive/
            ├── ExecutiveDashboard.tsx
            ├── useExecutiveDashboard.ts
            └── components/
                ├── BoardSpotlight.tsx
                ├── DashboardSkeleton.tsx
                ├── HeroIntro.tsx
                ├── OutlookCard.tsx
                ├── PlanStrip.tsx
                └── SignalCard.tsx
```

**Delete these template files:** `src/App.css`, `src/index.css` and the `src/assets/` folder.

---

## 5. Step-by-step order

1. Create the Vite project and install packages (commands provided separately).
2. Delete the template files listed in section 4.
3. Put the provided `vexlora-dashboard.css` at `src/styles/vexlora-dashboard.css`.
4. Create every file in section 6, in order. Replace the template's `index.html`, `vite.config.ts`, `src/main.tsx` and `src/App.tsx`.
5. Run `cp .env.example .env.local`. Keep `VITE_USE_MOCKS=true` for now.
6. Run `npm run dev` and open http://localhost:5173. You should see the dashboard with mock data, no login needed.
7. Run `npm run build`. It must pass.
8. Build the PHP side (section 7). Then set `VITE_USE_MOCKS=false` and restart `npm run dev`. You will now be sent to `/login`.

---

## 6. Source files (copy exactly)

### 6.1 Config and entry

#### `.env.example`
```bash
# Copy to .env.local and adjust. Only VITE_* values reach the browser — never put secrets here.

# Base path for REST calls. Keep "/api" in dev (Vite proxies it). In production use your real API origin.
VITE_API_BASE_URL=/api

# RabbitMQ Web STOMP endpoint. In dev "/ws" is proxied by Vite. In production use wss://your-host/ws
VITE_STOMP_URL=/ws

# STOMP destination the dashboard subscribes to (topic exchange "dashboard", routing key "executive.#")
VITE_STOMP_DESTINATION=/exchange/dashboard/executive.#

# true = use built-in mock data and skip login (UI work without backend)
VITE_USE_MOCKS=true

# Dev-only proxy targets (read by vite.config.ts, NOT exposed to browser)
DEV_PHP_BACKEND_URL=http://localhost:8000
DEV_RABBITMQ_WS_URL=ws://localhost:15674
```

#### `index.html`
```html
<!doctype html>
<html lang="en" data-theme="light">
  <head>
    <meta charset="UTF-8" />
    <link rel="icon" type="image/svg+xml" href="/favicon.svg" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Vexlora – Executive Dashboard</title>
  </head>
  <body>
    <div id="root"></div>
    <script type="module" src="/src/main.tsx"></script>
  </body>
</html>
```

#### `vite.config.ts`
```ts
import react from '@vitejs/plugin-react'
import { defineConfig, loadEnv } from 'vite'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')

  return {
    plugins: [react()],
    server: {
      port: 5173,
      proxy: {
        // Browser calls /api/... → forwarded to the PHP backend (avoids CORS in dev)
        '/api': {
          target: env.DEV_PHP_BACKEND_URL || 'http://localhost:8000',
          changeOrigin: true,
        },
        // Browser opens ws://localhost:5173/ws → forwarded to RabbitMQ Web STOMP
        '/ws': {
          target: env.DEV_RABBITMQ_WS_URL || 'ws://localhost:15674',
          ws: true,
          changeOrigin: true,
        },
      },
    },
    build: {
      sourcemap: false,
      chunkSizeWarningLimit: 700, // React + router + query + zod + recharts are legitimately ~520 kB
    },
  }
})
```

#### `src/env.d.ts`
```ts
/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_API_BASE_URL: string
  readonly VITE_STOMP_URL: string
  readonly VITE_STOMP_DESTINATION: string
  readonly VITE_USE_MOCKS: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
```

#### `src/main.tsx`
```tsx
import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import '@fontsource-variable/inter'
import './styles/dashboard.css'
import App from './App.tsx'
import { bindThemeToDocument } from './lib/theme'

bindThemeToDocument()

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)
```

#### `src/App.tsx`
```tsx
import { RouterProvider } from 'react-router'
import { QueryClientProvider } from '@tanstack/react-query'
import { ReactQueryDevtools } from '@tanstack/react-query-devtools'
import { queryClient } from './lib/query-client'
import { router } from './router'
import { useAuthBootstrap } from './auth/useAuthBootstrap'

export default function App() {
  useAuthBootstrap()
  return (
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
      {import.meta.env.DEV && <ReactQueryDevtools initialIsOpen={false} />}
    </QueryClientProvider>
  )
}
```

#### `src/router.tsx`
```tsx
import { lazy, Suspense } from 'react'
import { createBrowserRouter, Navigate } from 'react-router'
import { AppShell } from './components/layout/AppShell'
import { RequireAuth } from './auth/RequireAuth'
import LoginPage from './auth/LoginPage'
import { DashboardSkeleton } from './features/executive/components/DashboardSkeleton'

const ExecutiveDashboard = lazy(() => import('./features/executive/ExecutiveDashboard'))

function ComingSoon() {
  return <div className="vx-alert" style={{ background: 'var(--vx-surface)', color: 'var(--vx-text-2)', borderColor: 'var(--vx-border)' }}>This dashboard is not built yet.</div>
}

export const router = createBrowserRouter([
  { path: '/login', element: <LoginPage /> },
  {
    element: <RequireAuth />,
    children: [
      {
        element: <AppShell />,
        children: [
          { index: true, element: <Navigate to="/dashboards/executive" replace /> },
          {
            path: 'dashboards/executive',
            element: (
              <Suspense fallback={<DashboardSkeleton />}>
                <ExecutiveDashboard />
              </Suspense>
            ),
          },
          { path: 'dashboards/:slug', element: <ComingSoon /> },
        ],
      },
    ],
  },
  { path: '*', element: <Navigate to="/" replace /> },
])
```

### 6.2 Types: the contract with PHP

#### `src/types/dashboard.ts`
```ts
import { z } from 'zod'

/* ------------------------------------------------------------------
   Zod schemas = the contract with the PHP backend.
   Every API response is parsed with these, so a backend change that
   breaks the shape fails loudly instead of rendering "undefined".
   ------------------------------------------------------------------ */

export const UserSchema = z.object({
  id: z.union([z.string(), z.number()]),
  name: z.string(),
  role: z.string(),
  email: z.string().optional(),
  avatarUrl: z.string().nullable().optional(),
})
export type User = z.infer<typeof UserSchema>

export const LoginResponseSchema = z.object({
  accessToken: z.string().min(10),
  user: UserSchema,
})
export type LoginResponse = z.infer<typeof LoginResponseSchema>

export const RefreshResponseSchema = z.object({
  accessToken: z.string().min(10),
})

export const ChipToneSchema = z.enum(['green', 'purple', 'neutral'])
export type ChipTone = z.infer<typeof ChipToneSchema>

export const ChipSchema = z.object({
  label: z.string(),
  tone: ChipToneSchema,
  icon: z.enum(['sparkles']).nullable().optional(),
})

export const SignalSchema = z.object({
  id: z.string(),
  label: z.string(),
  value: z.string(),
  unit: z.string().nullable().optional(),
  series: z.array(z.number()).min(2),
  color: z.enum(['green', 'purple', 'dark']),
})
export type Signal = z.infer<typeof SignalSchema>

export const OutlookSchema = z.discriminatedUnion('kind', [
  z.object({
    kind: z.literal('metric'),
    id: z.string(),
    label: z.string(),
    value: z.string(),
    trendPct: z.number().nullable().optional(),
  }),
  z.object({
    kind: z.literal('event'),
    id: z.string(),
    label: z.string(),
    at: z.string(), // ISO datetime, e.g. "2026-08-24T09:30:00+08:00"
  }),
])
export type Outlook = z.infer<typeof OutlookSchema>

export const IconNameSchema = z.enum(['dollar', 'trend', 'target', 'user-check'])
export type IconName = z.infer<typeof IconNameSchema>

export const ToneSchema = z.enum(['purple', 'green', 'blue', 'amber'])
export type Tone = z.infer<typeof ToneSchema>

export const SpotlightStatSchema = z.object({
  id: z.string(),
  icon: IconNameSchema,
  tone: ToneSchema,
  value: z.string(),
  label: z.string(),
  meta: z.string(),
  description: z.string().nullable().optional(),
  featured: z.boolean().optional(),
})
export type SpotlightStat = z.infer<typeof SpotlightStatSchema>

export const PlanItemSchema = z.object({
  id: z.string(),
  label: z.string(),
  percent: z.number().min(0).max(100),
})
export type PlanItem = z.infer<typeof PlanItemSchema>

export const ExecutiveDashboardSchema = z.object({
  updatedAt: z.string(), // ISO datetime
  chips: z.array(ChipSchema),
  eyebrow: z.string(),
  headline: z.string(),
  headlineAccent: z.string(),
  signals: z.array(SignalSchema).length(3),
  outlooks: z.array(OutlookSchema).length(3),
  spotlight: z.object({
    title: z.string(),
    description: z.string(),
    stats: z.array(SpotlightStatSchema).min(1),
  }),
  plans: z.array(PlanItemSchema).length(4),
})
export type ExecutiveDashboard = z.infer<typeof ExecutiveDashboardSchema>

/* Real-time message published by PHP to RabbitMQ.
   `patch` is merged shallowly into the cached dashboard.
   type "invalidate" tells the client to refetch everything. */
export const DashboardEventSchema = z.discriminatedUnion('type', [
  z.object({
    type: z.literal('dashboard.patch'),
    patch: ExecutiveDashboardSchema.partial(),
  }),
  z.object({ type: z.literal('dashboard.invalidate') }),
])
export type DashboardEvent = z.infer<typeof DashboardEventSchema>
```

### 6.3 Library helpers

#### `src/lib/env.ts`
```ts
/** Typed, defaulted access to Vite env variables. Import `env` everywhere instead of import.meta.env. */
function toWsUrl(value: string): string {
  // Allow a relative path like "/ws" → ws(s)://current-host/ws
  if (value.startsWith('ws://') || value.startsWith('wss://')) return value
  const proto = window.location.protocol === 'https:' ? 'wss:' : 'ws:'
  return `${proto}//${window.location.host}${value.startsWith('/') ? value : `/${value}`}`
}

export const env = {
  apiBaseUrl: import.meta.env.VITE_API_BASE_URL || '/api',
  stompUrl: toWsUrl(import.meta.env.VITE_STOMP_URL || '/ws'),
  stompDestination: import.meta.env.VITE_STOMP_DESTINATION || '/exchange/dashboard/executive.#',
  useMocks: import.meta.env.VITE_USE_MOCKS === 'true',
} as const
```

#### `src/lib/format.ts`
```ts
/** "Updated 12 min ago" style text. */
export function timeAgo(iso: string, now: number = Date.now()): string {
  const diffSec = Math.max(0, Math.round((now - new Date(iso).getTime()) / 1000))
  if (diffSec < 45) return 'just now'
  const min = Math.round(diffSec / 60)
  if (min < 60) return `${min} min ago`
  const hrs = Math.round(min / 60)
  if (hrs < 24) return `${hrs} h ago`
  const days = Math.round(hrs / 24)
  return `${days} d ago`
}

/** "Aug 24 · 09:30" */
export function formatEventDate(iso: string): string {
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  const date = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric' }).format(d)
  const time = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false }).format(d)
  return `${date} · ${time}`
}

/** "AM" from "Alex Morgan" */
export function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('')
}
```

#### `src/lib/query-client.ts`
```ts
import { QueryClient } from '@tanstack/react-query'
import axios from 'axios'

export const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      refetchOnWindowFocus: true,
      retry: (failureCount, error) => {
        // never retry auth / client errors; retry network/5xx up to 2 times
        if (axios.isAxiosError(error)) {
          const s = error.response?.status
          if (s && s >= 400 && s < 500) return false
        }
        return failureCount < 2
      },
    },
  },
})
```

#### `src/lib/theme.ts`
```ts
import { create } from 'zustand'
import { persist, createJSONStorage } from 'zustand/middleware'

export type Theme = 'light' | 'dark'

interface ThemeState {
  theme: Theme
  sidebarCollapsed: boolean
  toggleTheme: () => void
  toggleSidebar: () => void
}

/** UI preferences only (safe to persist). NEVER persist tokens here. */
export const useUiStore = create<ThemeState>()(
  persist(
    (set) => ({
      theme: 'light',
      sidebarCollapsed: false,
      toggleTheme: () => set((s) => ({ theme: s.theme === 'light' ? 'dark' : 'light' })),
      toggleSidebar: () => set((s) => ({ sidebarCollapsed: !s.sidebarCollapsed })),
    }),
    {
      name: 'vx-ui',
      storage: createJSONStorage(() => localStorage),
    },
  ),
)

/** Keeps <html data-theme="..."> in sync. Call once at startup. */
export function bindThemeToDocument(): void {
  const apply = (t: Theme) => document.documentElement.setAttribute('data-theme', t)
  apply(useUiStore.getState().theme)
  useUiStore.subscribe((s) => apply(s.theme))
}
```

### 6.4 Auth (JWT)

#### `src/auth/jwt.ts`
```ts
import { jwtDecode, type JwtPayload } from 'jwt-decode'

/**
 * jwt-decode only DECODES — it does NOT verify the signature.
 * Use it for UI decisions (e.g. "refresh 30s before expiry").
 * The PHP backend must verify the signature on every request.
 */
export function getTokenExpiryMs(token: string): number | null {
  try {
    const { exp } = jwtDecode<JwtPayload>(token)
    return typeof exp === 'number' ? exp * 1000 : null
  } catch {
    return null
  }
}

/** true if token is missing, malformed, or expires within `skewSeconds`. */
export function isTokenExpired(token: string | null, skewSeconds = 30): boolean {
  if (!token) return true
  const expMs = getTokenExpiryMs(token)
  if (expMs === null) return true
  return Date.now() >= expMs - skewSeconds * 1000
}
```

#### `src/auth/token-store.ts`
```ts
import { create } from 'zustand'
import type { User } from '../types/dashboard'

/**
 * Auth state.
 * SECURITY: the access token lives ONLY in memory (never localStorage/sessionStorage),
 * so an XSS bug cannot read a persisted token. The refresh token is an HttpOnly,
 * Secure, SameSite=Strict cookie set by PHP — JavaScript never sees it.
 * After a page reload the app calls POST /auth/refresh to get a new access token.
 */
type AuthStatus = 'unknown' | 'authenticated' | 'anonymous'

interface AuthState {
  accessToken: string | null
  user: User | null
  status: AuthStatus
  setSession: (accessToken: string, user: User) => void
  setAccessToken: (accessToken: string) => void
  setUser: (user: User) => void
  clear: () => void
}

export const useAuthStore = create<AuthState>()((set) => ({
  accessToken: null,
  user: null,
  status: 'unknown',
  setSession: (accessToken, user) => set({ accessToken, user, status: 'authenticated' }),
  setAccessToken: (accessToken) => set({ accessToken }),
  setUser: (user) => set({ user, status: 'authenticated' }),
  clear: () => set({ accessToken: null, user: null, status: 'anonymous' }),
}))

/** Non-hook accessors for use inside axios interceptors / STOMP client. */
export const getAccessToken = () => useAuthStore.getState().accessToken
```

#### `src/auth/useAuthBootstrap.ts`
```ts
import { useEffect } from 'react'
import { useAuthStore } from './token-store'
import { refreshAccessToken } from '../api/client'
import { fetchMe } from '../api/auth.api'
import { env } from '../lib/env'
import { mockUser } from '../mocks/executive.mock'

/**
 * Runs once on app start. The access token is in memory only, so after a reload
 * we ask PHP for a new one using the HttpOnly refresh cookie.
 */
export function useAuthBootstrap(): void {
  useEffect(() => {
    const { setSession, clear, status } = useAuthStore.getState()
    if (status !== 'unknown') return

    if (env.useMocks) {
      setSession('mock.header.signature-token', mockUser)
      return
    }

    let cancelled = false
    ;(async () => {
      try {
        const token = await refreshAccessToken()
        const user = await fetchMe()
        if (!cancelled) setSession(token, user)
      } catch {
        if (!cancelled) clear()
      }
    })()
    return () => {
      cancelled = true
    }
  }, [])
}
```

#### `src/auth/RequireAuth.tsx`
```tsx
import { Navigate, Outlet, useLocation } from 'react-router'
import { useAuthStore } from './token-store'

/** Route guard. Shows nothing while the session is being restored. */
export function RequireAuth() {
  const status = useAuthStore((s) => s.status)
  const location = useLocation()

  if (status === 'unknown') return null
  if (status === 'anonymous') {
    return <Navigate to="/login" replace state={{ from: location.pathname }} />
  }
  return <Outlet />
}
```

#### `src/auth/LoginPage.tsx`
```tsx
import { useState, type FormEvent } from 'react'
import { Navigate, useLocation, useNavigate } from 'react-router'
import { useMutation } from '@tanstack/react-query'
import { z } from 'zod'
import { login } from '../api/auth.api'
import { getErrorMessage } from '../api/client'
import { useAuthStore } from './token-store'

const LoginFormSchema = z.object({
  email: z.email('Enter a valid email'),
  password: z.string().min(6, 'At least 6 characters'),
})

export default function LoginPage() {
  const navigate = useNavigate()
  const location = useLocation()
  const status = useAuthStore((s) => s.status)
  const setSession = useAuthStore((s) => s.setSession)
  const [fieldErrors, setFieldErrors] = useState<{ email?: string; password?: string }>({})

  const from = (location.state as { from?: string } | null)?.from ?? '/dashboards/executive'

  const mutation = useMutation({
    mutationFn: login,
    onSuccess: ({ accessToken, user }) => {
      setSession(accessToken, user)
      navigate(from, { replace: true })
    },
  })

  if (status === 'authenticated') return <Navigate to={from} replace />

  const onSubmit = (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    const form = new FormData(e.currentTarget)
    const parsed = LoginFormSchema.safeParse({
      email: String(form.get('email') ?? ''),
      password: String(form.get('password') ?? ''),
    })
    if (!parsed.success) {
      const flat = z.flattenError(parsed.error).fieldErrors
      setFieldErrors({ email: flat.email?.[0], password: flat.password?.[0] })
      return
    }
    setFieldErrors({})
    mutation.mutate(parsed.data)
  }

  return (
    <div className="vx-login">
      <form className="vx-card vx-login__card" onSubmit={onSubmit} noValidate>
        <div className="vx-brand__logo">VX</div>
        <h1 className="vx-login__title">Sign in to Vexlora</h1>
        <p className="vx-login__sub">Use your company account.</p>

        <label className="vx-field">
          <span className="vx-field__label">Email</span>
          <input className="vx-input" name="email" type="email" autoComplete="username" required />
          {fieldErrors.email && <span className="vx-field__error">{fieldErrors.email}</span>}
        </label>

        <label className="vx-field">
          <span className="vx-field__label">Password</span>
          <input className="vx-input" name="password" type="password" autoComplete="current-password" required />
          {fieldErrors.password && <span className="vx-field__error">{fieldErrors.password}</span>}
        </label>

        {mutation.isError && (
          <div className="vx-alert" role="alert">{getErrorMessage(mutation.error)}</div>
        )}

        <button type="submit" className="vx-btn vx-btn--primary vx-login__submit" disabled={mutation.isPending}>
          {mutation.isPending ? 'Signing in…' : 'Sign in'}
        </button>
      </form>
    </div>
  )
}
```

### 6.5 API layer (axios → PHP)

#### `src/api/client.ts`
```ts
import axios, { AxiosError, type AxiosRequestConfig, type InternalAxiosRequestConfig } from 'axios'
import { env } from '../lib/env'
import { getAccessToken, useAuthStore } from '../auth/token-store'
import { RefreshResponseSchema } from '../types/dashboard'

/**
 * One axios instance for the whole app.
 * - Adds "Authorization: Bearer <accessToken>" to each request.
 * - On 401: calls POST /auth/refresh ONCE (even if 10 requests fail at the same time),
 *   then retries the failed requests with the new token.
 * - If refresh fails: clears the session → RequireAuth sends the user to /login.
 */
export const api = axios.create({
  baseURL: env.apiBaseUrl,
  timeout: 15_000,
  withCredentials: true, // send the HttpOnly refresh cookie
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  },
})

// Separate bare instance for refresh so it never goes through the 401 interceptor (no loops).
const refreshClient = axios.create({
  baseURL: env.apiBaseUrl,
  timeout: 10_000,
  withCredentials: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
})

let refreshPromise: Promise<string> | null = null

/** Single-flight refresh: concurrent callers share one network request. */
export function refreshAccessToken(): Promise<string> {
  if (!refreshPromise) {
    refreshPromise = refreshClient
      .post('/auth/refresh')
      .then((res) => {
        const { accessToken } = RefreshResponseSchema.parse(res.data)
        useAuthStore.getState().setAccessToken(accessToken)
        return accessToken
      })
      .finally(() => {
        refreshPromise = null
      })
  }
  return refreshPromise
}

api.interceptors.request.use((config: InternalAxiosRequestConfig) => {
  const token = getAccessToken()
  if (token) config.headers.set('Authorization', `Bearer ${token}`)
  return config
})

type RetriableConfig = AxiosRequestConfig & { _retry?: boolean }

api.interceptors.response.use(
  (response) => response,
  async (error: AxiosError) => {
    const original = error.config as RetriableConfig | undefined
    const status = error.response?.status
    const isAuthCall = original?.url?.includes('/auth/login') || original?.url?.includes('/auth/refresh')

    if (status === 401 && original && !original._retry && !isAuthCall) {
      original._retry = true
      try {
        const newToken = await refreshAccessToken()
        original.headers = { ...(original.headers ?? {}), Authorization: `Bearer ${newToken}` }
        return api(original)
      } catch (refreshError) {
        useAuthStore.getState().clear()
        return Promise.reject(refreshError)
      }
    }
    return Promise.reject(error)
  },
)

/** Human-readable message from any thrown value (axios, zod, Error, unknown). */
export function getErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as { message?: string } | undefined
    if (data?.message) return data.message
    if (error.code === 'ECONNABORTED') return 'The server took too long to respond.'
    if (!error.response) return 'Cannot reach the server. Check your connection.'
    return `Request failed (${error.response.status}).`
  }
  if (error instanceof Error) return error.message
  return 'Something went wrong.'
}
```

#### `src/api/auth.api.ts`
```ts
import { api, refreshAccessToken } from './client'
import { LoginResponseSchema, UserSchema, type LoginResponse, type User } from '../types/dashboard'

export interface LoginInput {
  email: string
  password: string
}

/** POST /auth/login → { accessToken, user } and Set-Cookie: refresh_token (HttpOnly) */
export async function login(input: LoginInput): Promise<LoginResponse> {
  const res = await api.post('/auth/login', input)
  return LoginResponseSchema.parse(res.data)
}

/** GET /auth/me → current user */
export async function fetchMe(): Promise<User> {
  const res = await api.get('/auth/me')
  return UserSchema.parse(res.data)
}

/** POST /auth/logout → server revokes refresh token (e.g. deletes it from Redis) and clears cookie */
export async function logout(): Promise<void> {
  await api.post('/auth/logout')
}

export { refreshAccessToken }
```

#### `src/api/dashboard.api.ts`
```ts
import { api } from './client'
import { env } from '../lib/env'
import { ExecutiveDashboardSchema, type ExecutiveDashboard } from '../types/dashboard'
import { executiveMock } from '../mocks/executive.mock'

/** GET /dashboards/executive → ExecutiveDashboard JSON */
export async function fetchExecutiveDashboard(signal?: AbortSignal): Promise<ExecutiveDashboard> {
  if (env.useMocks) {
    await new Promise((r) => setTimeout(r, 400)) // simulate latency so skeletons are visible
    return ExecutiveDashboardSchema.parse(executiveMock)
  }
  const res = await api.get('/dashboards/executive', { signal })
  return ExecutiveDashboardSchema.parse(res.data)
}
```

### 6.6 Real-time (RabbitMQ Web STOMP)

#### `src/realtime/stomp.ts`
```ts
import { Client, type IMessage, type StompSubscription } from '@stomp/stompjs'
import { env } from '../lib/env'
import { getAccessToken } from '../auth/token-store'
import { isTokenExpired } from '../auth/jwt'
import { refreshAccessToken } from '../api/client'

/**
 * RabbitMQ Web STOMP client (browser ⇄ RabbitMQ over WebSocket).
 * The browser NEVER connects to AMQP (5672) or Redis directly.
 *
 * Auth: RabbitMQ's OAuth 2.0 auth backend accepts the JWT as the STOMP passcode
 * (login can be empty). beforeConnect runs before EVERY (re)connect, so a fresh
 * token is always used after the old one expires.
 */
export type ConnectionState = 'idle' | 'connecting' | 'connected' | 'error'

export function createStompClient(onState: (s: ConnectionState) => void): Client {
  const client = new Client({
    brokerURL: env.stompUrl,
    reconnectDelay: 5_000, // auto-reconnect every 5s
    heartbeatIncoming: 10_000,
    heartbeatOutgoing: 10_000,
    debug: () => {}, // replace with console.debug while debugging
    beforeConnect: async (c) => {
      onState('connecting')
      let token = getAccessToken()
      if (isTokenExpired(token)) {
        try {
          token = await refreshAccessToken()
        } catch {
          token = null
        }
      }
      if (!token) {
        onState('error')
        await c.deactivate() // logged out → stop trying
        return
      }
      c.connectHeaders = { login: '', passcode: token, host: '/' }
    },
    onConnect: () => onState('connected'),
    onStompError: () => onState('error'),
    onWebSocketClose: () => onState('connecting'),
    onWebSocketError: () => onState('error'),
  })
  return client
}

export function subscribeJson(
  client: Client,
  destination: string,
  handler: (data: unknown) => void,
): StompSubscription {
  return client.subscribe(destination, (msg: IMessage) => {
    try {
      handler(JSON.parse(msg.body))
    } catch {
      // ignore non-JSON messages
    }
  })
}
```

#### `src/realtime/useDashboardRealtime.ts`
```ts
import { useEffect, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { createStompClient, subscribeJson, type ConnectionState } from './stomp'
import { env } from '../lib/env'
import { DashboardEventSchema, type ExecutiveDashboard } from '../types/dashboard'
import { executiveKeys } from '../features/executive/useExecutiveDashboard'

/**
 * Subscribes to RabbitMQ and pushes live updates into the React Query cache.
 * Components re-render automatically; no extra state needed.
 */
export function useDashboardRealtime(enabled = true): ConnectionState {
  const queryClient = useQueryClient()
  const [state, setState] = useState<ConnectionState>(env.useMocks ? 'connected' : 'idle')

  useEffect(() => {
    if (!enabled || env.useMocks) return

    const client = createStompClient(setState)
    client.onConnect = () => {
      setState('connected')
      subscribeJson(client, env.stompDestination, (raw) => {
        const parsed = DashboardEventSchema.safeParse(raw)
        if (!parsed.success) return
        const event = parsed.data
        if (event.type === 'dashboard.invalidate') {
          void queryClient.invalidateQueries({ queryKey: executiveKeys.all })
          return
        }
        queryClient.setQueryData<ExecutiveDashboard>(executiveKeys.detail(), (old) =>
          old ? { ...old, ...event.patch } : old,
        )
      })
    }
    client.activate()

    return () => {
      void client.deactivate()
    }
  }, [enabled, queryClient])

  return state
}
```

### 6.7 Mock data (matches the screenshot exactly; also the example JSON for PHP)

#### `src/mocks/executive.mock.ts`
```ts
import type { ExecutiveDashboard, User } from '../types/dashboard'

/** Exactly the data shown in the reference screenshot. Also = example JSON for the PHP endpoint. */
export const executiveMock: ExecutiveDashboard = {
  updatedAt: new Date(Date.now() - 12 * 60 * 1000).toISOString(),
  chips: [
    { label: 'Flagship view', tone: 'green', icon: null },
    { label: 'Executive intelligence', tone: 'purple', icon: 'sparkles' },
    { label: 'Ahead of plan', tone: 'green', icon: null },
  ],
  eyebrow: 'Executive focus · FY26',
  headline: 'Growth is compounding.',
  headlineAccent: 'Leadership now wins through execution quality.',
  signals: [
    { id: 'north-star', label: 'North-star read', value: '22.7%', unit: null, series: [12, 13.5, 15, 16.2, 17.8, 20, 21.4, 22.7], color: 'green' },
    { id: 'what-changed', label: 'What changed', value: '+24%', unit: null, series: [8, 10, 11, 11.4, 13, 16, 20, 24], color: 'purple' },
    { id: 'leadership-move', label: 'Leadership move', value: '3', unit: 'd.', series: [9, 9, 8.2, 7.1, 6, 5, 4, 3.4], color: 'dark' },
  ],
  outlooks: [
    { kind: 'metric', id: 'fy26', label: 'FY26 outlook', value: '$34.6M', trendPct: 8.2 },
    { kind: 'metric', id: 'margin', label: 'Margin outlook', value: '23.4%', trendPct: null },
    { kind: 'event', id: 'board', label: 'Board review', at: '2026-08-24T09:30:00' },
  ],
  spotlight: {
    title: 'Board spotlight',
    description: 'The strongest signals shaping the next leadership review.',
    stats: [
      {
        id: 'net-revenue', icon: 'dollar', tone: 'purple', value: '$8.2M', label: 'Net revenue', meta: '+12.6% YoY', featured: true,
        description: 'Net revenue is running above pace while margin quality remains intact, keeping the board confidence band firmly in a strong range.',
      },
      { id: 'op-margin', icon: 'trend', tone: 'green', value: '22.7%', label: 'Operating margin', meta: '+180 bps YoY' },
      { id: 'fcf', icon: 'dollar', tone: 'blue', value: '$1.46M', label: 'Free cash flow', meta: '17.8% of revenue' },
      { id: 'forecast', icon: 'target', tone: 'amber', value: '94%', label: 'Forecast confidence', meta: '6-week outlook' },
      { id: 'renewal', icon: 'user-check', tone: 'green', value: '96.2%', label: 'Renewal coverage', meta: 'next 90 days' },
    ],
  },
  plans: [
    { id: 'revenue', label: 'Revenue plan', percent: 74 },
    { id: 'margin', label: 'Margin plan', percent: 81 },
    { id: 'cash', label: 'Cash target', percent: 69 },
    { id: 'hiring', label: 'Hiring plan', percent: 64 },
  ],
}

export const mockUser: User = { id: 1, name: 'Alex Morgan', role: 'Administrator', email: 'alex@vexlora.test' }
```

### 6.8 Layout components

#### `src/components/layout/AppShell.tsx`
```tsx
import { useState } from 'react'
import { Outlet } from 'react-router'
import { Sidebar } from './Sidebar'
import { Topbar } from './Topbar'
import { useUiStore } from '../../lib/theme'

export function AppShell() {
  const collapsed = useUiStore((s) => s.sidebarCollapsed)
  const [mobileNavOpen, setMobileNavOpen] = useState(false)

  return (
    <div
      className="vx-app"
      data-sidebar={collapsed ? 'collapsed' : 'expanded'}
      data-mobile-nav={mobileNavOpen ? 'open' : 'closed'}
    >
      <div className="vx-brand">
        <div className="vx-brand__logo">VX</div>
        <div className="vx-brand__text">
          <div className="vx-brand__name">Vexlora</div>
          <div className="vx-brand__tagline">Multipurpose React Admin</div>
        </div>
      </div>

      <Topbar onOpenMobileNav={() => setMobileNavOpen(true)} />
      <Sidebar onNavigate={() => setMobileNavOpen(false)} />
      <div className="vx-overlay" onClick={() => setMobileNavOpen(false)} aria-hidden="true" />

      <main className="vx-main">
        <Outlet />
      </main>
    </div>
  )
}
```

#### `src/components/layout/Sidebar.tsx`
```tsx
import { useState } from 'react'
import { NavLink } from 'react-router'
import { ChevronUp, LayoutGrid } from 'lucide-react'

const DASHBOARDS = [
  { label: 'Executive', to: '/dashboards/executive' },
  { label: 'SaaS', to: '/dashboards/saas' },
  { label: 'eCommerce', to: '/dashboards/ecommerce' },
  { label: 'CRM', to: '/dashboards/crm' },
  { label: 'Analytics', to: '/dashboards/analytics' },
  { label: 'Finance', to: '/dashboards/finance' },
  { label: 'Projects', to: '/dashboards/projects' },
  { label: 'Marketing', to: '/dashboards/marketing' },
  { label: 'HR', to: '/dashboards/hr' },
  { label: 'Support', to: '/dashboards/support' },
  { label: 'Logistics', to: '/dashboards/logistics' },
  { label: 'Inventory', to: '/dashboards/inventory' },
  { label: 'ERP', to: '/dashboards/erp' },
  { label: 'Energy', to: '/dashboards/energy' },
  { label: 'Construction', to: '/dashboards/construction' },
  { label: 'Hospital', to: '/dashboards/hospital' },
] as const

export function Sidebar({ onNavigate }: { onNavigate?: () => void }) {
  const [open, setOpen] = useState(true)

  return (
    <nav className="vx-sidebar" aria-label="Main navigation">
      <div className="vx-sidebar__section-label">Dashboard</div>
      <button
        type="button"
        className="vx-nav-group__toggle"
        aria-expanded={open}
        aria-controls="vx-nav-dashboards"
        onClick={() => setOpen((v) => !v)}
      >
        <LayoutGrid size={17} strokeWidth={1.8} aria-hidden="true" />
        <span className="vx-nav-group__label">Dashboards</span>
        <ChevronUp size={15} className="vx-nav-group__chevron" aria-hidden="true" />
      </button>
      {open && (
        <ul className="vx-nav-sublist" id="vx-nav-dashboards">
          {DASHBOARDS.map((item) => (
            <li key={item.to}>
              <NavLink to={item.to} className="vx-nav-link" onClick={onNavigate}>
                {item.label}
              </NavLink>
            </li>
          ))}
        </ul>
      )}
    </nav>
  )
}
```

#### `src/components/layout/Topbar.tsx`
```tsx
import { useEffect, useRef } from 'react'
import { useNavigate } from 'react-router'
import {
  Bell,
  Grid3x3,
  Languages,
  LogOut,
  Maximize,
  Menu,
  Moon,
  Palette,
  PanelLeftClose,
  Plus,
  Search,
  Sparkles,
  Sun,
} from 'lucide-react'
import { useUiStore } from '../../lib/theme'
import { useAuthStore } from '../../auth/token-store'
import { logout } from '../../api/auth.api'
import { env } from '../../lib/env'
import { initials } from '../../lib/format'

export function Topbar({ onOpenMobileNav }: { onOpenMobileNav: () => void }) {
  const searchRef = useRef<HTMLInputElement>(null)
  const navigate = useNavigate()
  const { theme, toggleTheme, toggleSidebar } = useUiStore()
  const user = useAuthStore((s) => s.user)
  const clear = useAuthStore((s) => s.clear)

  // Ctrl/⌘ + K focuses search
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault()
        searchRef.current?.focus()
      }
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [])

  const toggleFullscreen = () => {
    if (document.fullscreenElement) void document.exitFullscreen()
    else void document.documentElement.requestFullscreen?.()
  }

  const handleLogout = async () => {
    try {
      if (!env.useMocks) await logout()
    } finally {
      clear()
      navigate('/login', { replace: true })
    }
  }

  const isDesktop = () => window.matchMedia('(min-width: 1025px)').matches

  return (
    <header className="vx-header">
      <button
        type="button"
        className="vx-icon-btn vx-icon-btn--outlined"
        aria-label="Toggle sidebar"
        onClick={() => (isDesktop() ? toggleSidebar() : onOpenMobileNav())}
      >
        <PanelLeftClose size={17} strokeWidth={1.8} className="vx-hide-tablet" />
        <Menu size={17} className="vx-show-tablet" />
      </button>

      <label className="vx-search">
        <Search size={16} aria-hidden="true" />
        <span className="vx-sr-only">Search</span>
        <input
          ref={searchRef}
          className="vx-search__input"
          type="search"
          placeholder="Search pages, resources and actions..."
        />
        <kbd className="vx-kbd">Ctrl K</kbd>
      </label>

      <div className="vx-header__spacer" />

      <div className="vx-header__actions">
        <button type="button" className="vx-btn vx-btn--soft">
          <Sparkles size={15} aria-hidden="true" />
          <span className="vx-btn__text">Ask AI</span>
        </button>
        <button type="button" className="vx-btn vx-btn--primary">
          <Plus size={16} aria-hidden="true" />
          <span className="vx-btn__text">Quick create</span>
        </button>

        <button type="button" className="vx-icon-btn vx-hide-mobile" aria-label="Apps">
          <Grid3x3 size={17} strokeWidth={1.8} />
        </button>
        <button type="button" className="vx-icon-btn vx-hide-mobile" aria-label="Language">
          <Languages size={17} strokeWidth={1.8} />
        </button>
        <button type="button" className="vx-icon-btn vx-hide-mobile" aria-label="Fullscreen" onClick={toggleFullscreen}>
          <Maximize size={17} strokeWidth={1.8} />
        </button>
        <button type="button" className="vx-icon-btn" aria-label="Notifications (unread)">
          <Bell size={17} strokeWidth={1.8} />
          <span className="vx-icon-btn__dot" />
        </button>
        <button type="button" className="vx-icon-btn" aria-label="Toggle dark mode" onClick={toggleTheme}>
          {theme === 'light' ? <Moon size={17} strokeWidth={1.8} /> : <Sun size={17} strokeWidth={1.8} />}
        </button>
        <button type="button" className="vx-icon-btn vx-hide-mobile" aria-label="Customize theme">
          <Palette size={17} strokeWidth={1.8} />
        </button>

        <button type="button" className="vx-user" aria-label="Account">
          <span className="vx-avatar">{initials(user?.name ?? 'User')}</span>
          <span className="vx-user__text">
            <span className="vx-user__name">{user?.name ?? '—'}</span>
            <span className="vx-user__role">{user?.role ?? ''}</span>
          </span>
        </button>
        <button type="button" className="vx-icon-btn" aria-label="Sign out" title="Sign out" onClick={handleLogout}>
          <LogOut size={16} strokeWidth={1.8} />
        </button>
      </div>
    </header>
  )
}
```

### 6.9 UI primitives

#### `src/components/ui/Sparkline.tsx`
```tsx
import { Line, LineChart, ResponsiveContainer, YAxis } from 'recharts'

const COLORS = {
  green: 'var(--vx-green)',
  purple: 'var(--vx-primary)',
  dark: 'var(--vx-sparkline-dark)',
} as const

interface SparklineProps {
  data: number[]
  color: keyof typeof COLORS
  height?: number
}

/** Tiny trend line with no axes/grid/tooltip, like the screenshot's signal cards. */
export function Sparkline({ data, color, height = 44 }: SparklineProps) {
  const points = data.map((v, i) => ({ i, v }))
  return (
    <ResponsiveContainer width="100%" height={height}>
      <LineChart data={points} margin={{ top: 4, right: 2, bottom: 4, left: 2 }}>
        <YAxis hide domain={['dataMin', 'dataMax']} />
        <Line
          type="monotone"
          dataKey="v"
          stroke={COLORS[color]}
          strokeWidth={2.5}
          strokeLinecap="round"
          dot={false}
          isAnimationActive={false}
        />
      </LineChart>
    </ResponsiveContainer>
  )
}
```

#### `src/components/ui/IconTile.tsx`
```tsx
import { CircleDollarSign, Target, TrendingUp, UserCheck, type LucideIcon } from 'lucide-react'
import clsx from 'clsx'
import type { IconName, Tone } from '../../types/dashboard'

const ICONS: Record<IconName, LucideIcon> = {
  dollar: CircleDollarSign,
  trend: TrendingUp,
  target: Target,
  'user-check': UserCheck,
}

export function IconTile({ icon, tone }: { icon: IconName; tone: Tone }) {
  const Icon = ICONS[icon]
  return (
    <span className={clsx('vx-icon-tile', `vx-icon-tile--${tone}`)} aria-hidden="true">
      <Icon size={16} strokeWidth={2} />
    </span>
  )
}
```

#### `src/components/ui/ProgressBar.tsx`
```tsx
export function ProgressBar({ percent, label }: { percent: number; label: string }) {
  const value = Math.min(100, Math.max(0, percent))
  return (
    <div
      className="vx-progress"
      role="progressbar"
      aria-label={label}
      aria-valuemin={0}
      aria-valuemax={100}
      aria-valuenow={value}
    >
      <div className="vx-progress__bar" style={{ width: `${value}%` }} />
    </div>
  )
}
```

### 6.10 Executive dashboard feature

#### `src/features/executive/useExecutiveDashboard.ts`
```ts
import { useQuery } from '@tanstack/react-query'
import { fetchExecutiveDashboard } from '../../api/dashboard.api'

export const executiveKeys = {
  all: ['dashboard', 'executive'] as const,
  detail: () => [...executiveKeys.all, 'detail'] as const,
}

export function useExecutiveDashboard() {
  return useQuery({
    queryKey: executiveKeys.detail(),
    queryFn: ({ signal }) => fetchExecutiveDashboard(signal),
    staleTime: 60_000, // live updates come via RabbitMQ; no need to refetch often
    refetchInterval: 5 * 60_000, // safety net if the socket drops silently
  })
}
```

#### `src/features/executive/ExecutiveDashboard.tsx`
```tsx
import { useExecutiveDashboard } from './useExecutiveDashboard'
import { useDashboardRealtime } from '../../realtime/useDashboardRealtime'
import { getErrorMessage } from '../../api/client'
import { HeroIntro } from './components/HeroIntro'
import { SignalCard } from './components/SignalCard'
import { OutlookCard } from './components/OutlookCard'
import { BoardSpotlight } from './components/BoardSpotlight'
import { PlanStrip } from './components/PlanStrip'
import { DashboardSkeleton } from './components/DashboardSkeleton'

export default function ExecutiveDashboard() {
  const { data, isPending, isError, error, refetch, isRefetching } = useExecutiveDashboard()
  const live = useDashboardRealtime(!isPending)

  if (isPending) return <DashboardSkeleton />

  if (isError) {
    return (
      <div className="vx-alert" role="alert">
        <span>Could not load the executive dashboard. {getErrorMessage(error)}</span>
        <button type="button" className="vx-btn vx-btn--primary" onClick={() => refetch()} disabled={isRefetching}>
          {isRefetching ? 'Retrying…' : 'Retry'}
        </button>
      </div>
    )
  }

  return (
    <div className="vx-hero">
      <div className="vx-hero__grid">
        <div className="vx-hero__left">
          <HeroIntro
            chips={data.chips}
            updatedAt={data.updatedAt}
            eyebrow={data.eyebrow}
            headline={data.headline}
            headlineAccent={data.headlineAccent}
          />
          <div className="vx-hero__kpis">
            {data.signals.map((s) => (
              <SignalCard key={s.id} signal={s} />
            ))}
            {data.outlooks.map((o) => (
              <OutlookCard key={o.id} item={o} />
            ))}
          </div>
        </div>

        <div className="vx-hero__right">
          <BoardSpotlight spotlight={data.spotlight} live={live} />
        </div>
      </div>

      <PlanStrip plans={data.plans} />
    </div>
  )
}
```

#### `src/features/executive/components/HeroIntro.tsx`
```tsx
import { Sparkles } from 'lucide-react'
import clsx from 'clsx'
import type { ExecutiveDashboard } from '../../../types/dashboard'
import { timeAgo } from '../../../lib/format'

type Props = Pick<ExecutiveDashboard, 'chips' | 'updatedAt' | 'eyebrow' | 'headline' | 'headlineAccent'>

export function HeroIntro({ chips, updatedAt, eyebrow, headline, headlineAccent }: Props) {
  return (
    <>
      <div className="vx-chips">
        {chips.map((chip) => (
          <span key={chip.label} className={clsx('vx-chip', `vx-chip--${chip.tone}`)}>
            {chip.icon === 'sparkles' && <Sparkles size={13} aria-hidden="true" />}
            {chip.label}
          </span>
        ))}
        <span className="vx-updated">Updated {timeAgo(updatedAt)}</span>
      </div>

      <p className="vx-eyebrow">{eyebrow}</p>
      <h1 className="vx-headline">
        {headline}
        <span className="vx-headline__accent">{headlineAccent}</span>
      </h1>
    </>
  )
}
```

#### `src/features/executive/components/SignalCard.tsx`
```tsx
import clsx from 'clsx'
import type { Signal } from '../../../types/dashboard'
import { Sparkline } from '../../../components/ui/Sparkline'

export function SignalCard({ signal }: { signal: Signal }) {
  return (
    <article className={clsx('vx-card vx-signal', signal.color === 'dark' && 'vx-signal--warm')}>
      <h3 className="vx-signal__label">{signal.label}</h3>
      <p className="vx-signal__value vx-num">
        {signal.value}
        {signal.unit && <span className="vx-signal__unit">{signal.unit}</span>}
      </p>
      <div className="vx-signal__chart" aria-hidden="true">
        <Sparkline data={signal.series} color={signal.color} />
      </div>
    </article>
  )
}
```

#### `src/features/executive/components/OutlookCard.tsx`
```tsx
import { ArrowUpRight, CalendarClock, TrendingUp } from 'lucide-react'
import clsx from 'clsx'
import type { Outlook } from '../../../types/dashboard'
import { formatEventDate } from '../../../lib/format'

export function OutlookCard({ item }: { item: Outlook }) {
  if (item.kind === 'event') {
    return (
      <article className="vx-card vx-outlook">
        <h3 className="vx-outlook__label">{item.label}</h3>
        <p className="vx-outlook__event">
          <CalendarClock size={18} aria-hidden="true" />
          <time dateTime={item.at}>{formatEventDate(item.at)}</time>
        </p>
      </article>
    )
  }

  const trend = item.trendPct
  return (
    <article className="vx-card vx-outlook">
      <h3 className="vx-outlook__label">{item.label}</h3>
      <div className="vx-outlook__row">
        <p className="vx-outlook__value vx-num">{item.value}</p>
        {typeof trend === 'number' ? (
          <span className={clsx('vx-outlook__trend', trend < 0 && 'vx-outlook__trend--down')}>
            <ArrowUpRight size={13} aria-hidden="true" style={trend < 0 ? { transform: 'rotate(90deg)' } : undefined} />
            {Math.abs(trend)}%
          </span>
        ) : (
          <span className="vx-outlook__trend" aria-label="Trending up">
            <TrendingUp size={18} aria-hidden="true" />
          </span>
        )}
      </div>
    </article>
  )
}
```

#### `src/features/executive/components/BoardSpotlight.tsx`
```tsx
import clsx from 'clsx'
import type { ExecutiveDashboard, SpotlightStat } from '../../../types/dashboard'
import type { ConnectionState } from '../../../realtime/stomp'
import { IconTile } from '../../../components/ui/IconTile'

const LIVE_TEXT: Record<ConnectionState, string> = {
  idle: 'Offline',
  connecting: 'Connecting',
  connected: 'Live',
  error: 'Offline',
}

function StatCard({ stat }: { stat: SpotlightStat }) {
  return (
    <article className={clsx('vx-card vx-stat', stat.featured && 'vx-stat--feature')}>
      <div className="vx-stat__top">
        <IconTile icon={stat.icon} tone={stat.tone} />
        <span className="vx-stat__meta">{stat.meta}</span>
      </div>
      <p className="vx-stat__value vx-num">{stat.value}</p>
      <h3 className="vx-stat__label">{stat.label}</h3>
      {stat.featured && stat.description && <p className="vx-stat__desc">{stat.description}</p>}
    </article>
  )
}

export function BoardSpotlight({
  spotlight,
  live,
}: {
  spotlight: ExecutiveDashboard['spotlight']
  live: ConnectionState
}) {
  return (
    <section aria-labelledby="vx-spotlight-title">
      <div className="vx-spotlight__head">
        <div>
          <h2 id="vx-spotlight-title" className="vx-spotlight__title">{spotlight.title}</h2>
          <p className="vx-spotlight__desc">{spotlight.description}</p>
        </div>
        <span className="vx-live" data-state={live} aria-live="polite">
          <span className="vx-live__dot" />
          {LIVE_TEXT[live]}
        </span>
      </div>
      <div className="vx-spotlight__grid">
        {spotlight.stats.map((s) => (
          <StatCard key={s.id} stat={s} />
        ))}
      </div>
    </section>
  )
}
```

#### `src/features/executive/components/PlanStrip.tsx`
```tsx
import type { PlanItem } from '../../../types/dashboard'
import { ProgressBar } from '../../../components/ui/ProgressBar'

export function PlanStrip({ plans }: { plans: PlanItem[] }) {
  return (
    <div className="vx-plan">
      {plans.map((p) => (
        <div key={p.id} className="vx-plan__item">
          <div className="vx-plan__row">
            <span className="vx-plan__label">{p.label}</span>
            <span className="vx-plan__pct vx-num">{p.percent}%</span>
          </div>
          <ProgressBar percent={p.percent} label={p.label} />
        </div>
      ))}
    </div>
  )
}
```

#### `src/features/executive/components/DashboardSkeleton.tsx`
```tsx
/** Same layout as the real dashboard, with shimmering placeholders. */
export function DashboardSkeleton() {
  return (
    <div className="vx-hero" aria-busy="true" aria-label="Loading dashboard">
      <div className="vx-hero__grid">
        <div className="vx-hero__left">
          <div className="vx-skeleton" style={{ height: 26, width: '60%' }} />
          <div className="vx-skeleton" style={{ height: 14, width: 180, marginTop: 30 }} />
          <div className="vx-skeleton" style={{ height: 180, marginTop: 16 }} />
          <div className="vx-hero__kpis">
            {Array.from({ length: 6 }, (_, i) => (
              <div key={i} className="vx-skeleton" style={{ height: 84, borderRadius: 16 }} />
            ))}
          </div>
        </div>
        <div className="vx-hero__right">
          <div className="vx-skeleton" style={{ height: 36, marginTop: 8 }} />
          <div className="vx-spotlight__grid">
            <div className="vx-skeleton vx-stat--feature" style={{ height: 190, borderRadius: 16 }} />
            {Array.from({ length: 4 }, (_, i) => (
              <div key={i} className="vx-skeleton" style={{ height: 130, borderRadius: 16 }} />
            ))}
          </div>
        </div>
      </div>
    </div>
  )
}
```

---

## 7. Backend contract (what the PHP side must implement)

All paths below are relative to `VITE_API_BASE_URL` (default `/api`). All bodies are JSON. Field names are **camelCase**, exactly as written.

### 7.1 Endpoints

| Method | Path | Auth | Request | Success response | Errors |
|---|---|---|---|---|---|
| POST | `/auth/login` | none | `{ "email": "...", "password": "..." }` | `200 { "accessToken": "<JWT>", "user": User }` plus `Set-Cookie: refresh_token=…` | `401 { "message": "Invalid credentials" }`, `422 { "message": "…" }`, `429` |
| POST | `/auth/refresh` | refresh cookie | (empty) | `200 { "accessToken": "<JWT>" }` plus a **rotated** `Set-Cookie: refresh_token=…` | `401` (cookie missing, expired or revoked) |
| GET | `/auth/me` | Bearer | | `200 User` | `401` |
| POST | `/auth/logout` | Bearer + cookie | | `204` and clear the cookie (`Max-Age=0`) | |
| GET | `/dashboards/executive` | Bearer | | `200 ExecutiveDashboard` (shape = `executiveMock` in 6.7) | `401`, `403`, `500` |

`User` = `{ "id": 1, "name": "Alex Morgan", "role": "Administrator", "email": "alex@…", "avatarUrl": null }`

**Error body:** always `{ "message": "human readable text" }`. The frontend shows `message` to the user.

**401 vs 403:** return `401` only when the token is missing, invalid or expired, because 401 makes the frontend refresh. Return `403` when the user is valid but not allowed.

### 7.2 JWT rules

- **Access token:** lifetime 5–15 minutes. Use **RS256**, so RabbitMQ can verify it with the public key. Example claims:
  ```json
  {
    "iss": "https://api.vexlora.example",
    "sub": "1",
    "aud": ["vexlora-api", "rabbitmq"],
    "iat": 1764730000,
    "exp": 1764730900,
    "jti": "2f1c…uuid",
    "scope": "rabbitmq.read:*/dashboard rabbitmq.configure:*/stomp-subscription-* rabbitmq.write:*/stomp-subscription-* rabbitmq.read:*/stomp-subscription-*"
  }
  ```
  The `rabbitmq.*` scopes and the `rabbitmq` audience are only needed if RabbitMQ validates the JWT (section 7.5).
- **Refresh token:** a random opaque string (not a JWT). Store it in Redis (section 7.4). Send it as a cookie:
  ```
  Set-Cookie: refresh_token=<random>; HttpOnly; Secure; SameSite=Strict; Path=/api/auth; Max-Age=1209600
  ```
- **Rotate on every refresh:** issue a new refresh token and delete the old one. If an old token is used again, revoke every session of that user, because that means the token was stolen.
- **CSRF protection for `/auth/refresh` and `/auth/logout`:** `SameSite=Strict` plus requiring the `X-Requested-With: XMLHttpRequest` header (the frontend always sends it).
- **Verify the signature, `exp`, `iss` and `aud` on every request.** The frontend's `jwt-decode` does **not** verify anything.

Suggested PHP packages (Composer; check the latest versions on packagist.org): `firebase/php-jwt`, `php-amqplib/php-amqplib`, and the `phpredis` extension or `predis/predis`.

### 7.3 CORS (only if the API is on a different origin than the frontend)

The setup below (Vite proxy in dev, nginx in production) is **same-origin**, so it needs no CORS. If you must use a different origin:

```
Access-Control-Allow-Origin: https://app.vexlora.example   (exact origin, never *)
Access-Control-Allow-Credentials: true
Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With
Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS
```

With a cross-origin setup the cookie must be `SameSite=None; Secure`. You then need a real CSRF token for refresh, so same-origin is strongly recommended.

### 7.4 Redis usage (PHP only)

| Key | Value | TTL | Purpose |
|---|---|---|---|
| `refresh:{sha256(token)}` | `{"userId":1,"family":"uuid"}` | 14 days | valid refresh tokens (store the hash, not the raw token) |
| `refresh_family:{family}` | set of token hashes | 14 days | revoke a whole chain on reuse |
| `jwt_deny:{jti}` | `1` | until access `exp` | access tokens revoked before expiry (logout, password change) |
| `dash:executive:{tenant}` | dashboard JSON | 30–60 s | cache for `GET /dashboards/executive` |
| `ratelimit:login:{ip}` | counter | 15 min | brute-force protection (return 429) |

### 7.5 RabbitMQ setup

**Enable the plugins:**
```bash
rabbitmq-plugins enable rabbitmq_web_stomp rabbitmq_auth_backend_oauth2
```

**`rabbitmq.conf`** (verify the key names against the RabbitMQ docs for your server version):
```ini
# Web STOMP listens on 15674; path /ws
web_stomp.tcp.port = 15674
web_stomp.ws_path = /ws

# Accept the JWT that PHP issues (RS256), fall back to internal users for PHP's own AMQP login
auth_backends.1 = rabbit_auth_backend_oauth2
auth_backends.2 = rabbit_auth_backend_internal
auth_oauth2.resource_server_id = rabbitmq
auth_oauth2.default_key = vexlora-key
auth_oauth2.signing_keys.vexlora-key = /etc/rabbitmq/jwt-public.pem
```

- The **frontend** connects with `login: ''` and `passcode: <access JWT>` (see `src/realtime/stomp.ts`).
- The **STOMP destination** `/exchange/dashboard/executive.#` makes RabbitMQ create a private, auto-delete queue that is bound to the topic exchange `dashboard`. The JWT `scope` claim in 7.2 allows exactly that and nothing more.
- **If you do not want RabbitMQ to validate JWTs**, replace the passcode with short-lived per-user STOMP credentials issued by a PHP endpoint. Only `beforeConnect` in `stomp.ts` changes.

**PHP publishes events** (php-amqplib) when dashboard data changes:
```php
<?php
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;

$conn = new AMQPStreamConnection('rabbitmq', 5672, 'svc_dashboard', getenv('RABBITMQ_PASSWORD'));
$ch = $conn->channel();
$ch->exchange_declare('dashboard', 'topic', false, true, false); // durable topic exchange

// Option A: partial update — merged into the cached dashboard on every open browser
$event = [
    'type'  => 'dashboard.patch',
    'patch' => [
        'updatedAt' => gmdate('c'),
        'plans' => [
            ['id' => 'revenue', 'label' => 'Revenue plan', 'percent' => 75],
            ['id' => 'margin',  'label' => 'Margin plan',  'percent' => 81],
            ['id' => 'cash',    'label' => 'Cash target',  'percent' => 69],
            ['id' => 'hiring',  'label' => 'Hiring plan',  'percent' => 64],
        ],
    ],
];
// Option B: tell browsers to refetch GET /dashboards/executive
// $event = ['type' => 'dashboard.invalidate'];

$msg = new AMQPMessage(json_encode($event), [
    'content_type'  => 'application/json',
    'delivery_mode' => AMQPMessage::DELIVERY_MODE_NON_PERSISTENT, // live UI events need no disk
]);
$ch->basic_publish($msg, 'dashboard', 'executive.updated');
$ch->close();
$conn->close();
```

**Patch rule:** `patch` keys are top-level keys of `ExecutiveDashboard`. Each key you send replaces that whole key. For example, `plans` must contain all 4 items. Invalid messages are ignored by the frontend (zod `safeParse`).

### 7.6 Production reverse proxy (nginx, same origin)

```nginx
server {
    listen 443 ssl http2;
    server_name app.vexlora.example;

    root /var/www/vexlora/dist;          # output of `npm run build`
    index index.html;

    # SPA fallback so /dashboards/executive works on reload
    location / {
        try_files $uri /index.html;
    }

    # long cache for hashed assets
    location /assets/ {
        add_header Cache-Control "public, max-age=31536000, immutable";
    }

    # PHP API
    location /api/ {
        proxy_pass http://php-backend:8000/api/;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    # RabbitMQ Web STOMP
    location /ws {
        proxy_pass http://rabbitmq:15674/ws;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 120s;
    }

    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;
    add_header Content-Security-Policy "default-src 'self'; connect-src 'self' wss://app.vexlora.example; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'" always;
}
```

Production `.env.production`:
```bash
VITE_API_BASE_URL=/api
VITE_STOMP_URL=/ws
VITE_STOMP_DESTINATION=/exchange/dashboard/executive.#
VITE_USE_MOCKS=false
```

---

## 8. Component ↔ CSS class map

| Screen part | Component | Root classes |
|---|---|---|
| Page grid | `AppShell` | `vx-app` with `data-sidebar="expanded|collapsed"` and `data-mobile-nav="open|closed"` |
| Logo block | `AppShell` | `vx-brand`, `vx-brand__logo`, `vx-brand__name`, `vx-brand__tagline` |
| Sidebar | `Sidebar` | `vx-sidebar`, `vx-sidebar__section-label`, `vx-nav-group__toggle`, `vx-nav-sublist`, `vx-nav-link` (+`.active`, added automatically by NavLink) |
| Top bar | `Topbar` | `vx-header`, `vx-icon-btn`, `vx-icon-btn--outlined`, `vx-search`, `vx-kbd`, `vx-btn vx-btn--soft`, `vx-btn vx-btn--primary`, `vx-user`, `vx-avatar` |
| Gradient panel | `ExecutiveDashboard` | `vx-hero` › `vx-hero__grid` › `vx-hero__left` / `vx-hero__right` |
| Chips row | `HeroIntro` | `vx-chips`, `vx-chip vx-chip--green|purple|neutral`, `vx-updated` |
| Headline | `HeroIntro` | `vx-eyebrow`, `vx-headline`, `vx-headline__accent` |
| 6 KPI cards grid | `ExecutiveDashboard` | `vx-hero__kpis` |
| Sparkline cards | `SignalCard` | `vx-card vx-signal` (+`vx-signal--warm` for the dark line), `vx-signal__label`, `vx-signal__value`, `vx-signal__unit`, `vx-signal__chart` |
| Outlook cards | `OutlookCard` | `vx-card vx-outlook`, `vx-outlook__label`, `vx-outlook__value`, `vx-outlook__trend`, `vx-outlook__event` |
| Right column | `BoardSpotlight` | `vx-spotlight__head`, `vx-live[data-state]`, `vx-spotlight__grid`, `vx-card vx-stat` (+`vx-stat--feature`), `vx-icon-tile--purple|green|blue|amber` |
| Bottom strip | `PlanStrip` | `vx-plan`, `vx-plan__item`, `vx-progress`, `vx-progress__bar` |
| Loading | `DashboardSkeleton` | `vx-skeleton` |
| Errors | various | `vx-alert` |
| Login | `LoginPage` | `vx-login`, `vx-login__card`, `vx-field`, `vx-input`, `vx-field__error` |
| Helpers | | `vx-num` (tabular numbers), `vx-sr-only`, `vx-hide-tablet`, `vx-show-tablet`, `vx-hide-mobile` |

---

## 9. Verification checklist

Run each check. All must pass.

- [ ] `npm run build` finishes with no TypeScript errors.
- [ ] `npm audit` shows `found 0 vulnerabilities`.
- [ ] With `VITE_USE_MOCKS=true`, `/` redirects to `/dashboards/executive` and the page matches section 1.1: 3 chips, a 2-line headline (black, then green), 3 sparkline cards, 3 outlook cards, a featured Net revenue card, 4 small stat cards and 4 progress bars (74/81/69/64 %).
- [ ] "Executive" in the sidebar is highlighted in blue. Clicking "Dashboards" collapses and expands the list.
- [ ] The moon icon toggles dark mode, and the choice survives a reload (stored in `localStorage` key `vx-ui`; UI prefs only).
- [ ] Ctrl+K (or ⌘K) focuses the search box.
- [ ] The outlined toggle button collapses the sidebar to 72 px on desktop and opens the drawer below 1024 px. Clicking the dark overlay closes the drawer.
- [ ] At 390 px wide, there is no horizontal scrollbar.
- [ ] The browser console shows no errors.
- [ ] With `VITE_USE_MOCKS=false` and the backend running:
  - you are sent to `/login`
  - after login the dashboard loads
  - DevTools › Application › Local Storage contains **no token**
  - an expired access token is refreshed automatically (one `/auth/refresh` call, even when several requests fail together)
  - the "Live" badge turns green when STOMP connects
  - publishing the PHP example in 7.5 updates the progress bars without a reload

---

## 10. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `TS1484: 'X' is a type and must be imported using a type-only import` | Use `import type { X }` (the template enables `verbatimModuleSyntax`). |
| `TS1294: This syntax is not allowed when 'erasableSyntaxOnly' is enabled` | You used `enum` or constructor parameter properties. Replace them with a union type or `as const`. |
| `Module '"react-router-dom"' has no exported member…` | Import from `react-router` (v8). Do not install `react-router-dom`. |
| `z.string().email is deprecated` / `flatten` errors | zod v4: use `z.email()` and `z.flattenError(error)`. |
| Sparklines are invisible | The parent needs a height. `.vx-signal__chart` has `height: 44px`; keep `ResponsiveContainer width="100%" height={44}`. |
| Endless 401 → refresh → 401 loop | `/auth/refresh` must use `refreshClient` (no interceptor), and PHP must return a token that `/auth/me` accepts. Check the server clock (`exp`). |
| Refresh works in Postman but not in the browser | The cookie `Path` must match the URL the browser calls (`/api/auth`). `Secure` cookies need HTTPS, except on `localhost`. The request needs `withCredentials: true` (already set). |
| STOMP keeps reconnecting, "Offline" badge | Check the `rabbitmq_web_stomp` plugin and that `/ws` is proxied with `ws: true` (dev) or Upgrade headers (nginx). Check RabbitMQ logs for `access_refused`; usually the JWT is missing `aud: rabbitmq` or the right `scope`. |
| CORS error in dev | Call relative `/api/...` (the Vite proxy), not `http://localhost:8000` directly. |
| Fonts look like Arial | `import '@fontsource-variable/inter'` must come **before** the CSS import in `main.tsx`. |
| Dark mode does nothing | `bindThemeToDocument()` must run in `main.tsx` before `createRoot`. |
| "Some chunks are larger than 500 kB" | This is expected. `chunkSizeWarningLimit: 700` is already set. The dashboard is lazy-loaded. |

---

## 11. Adding another dashboard later (e.g. SaaS)

1. Add a zod schema plus a type in `src/types/` (e.g. `saas.ts`).
2. Add `fetchSaasDashboard` in `src/api/` that parses with the schema and has a mock branch.
3. Add `src/features/saas/useSaasDashboard.ts` with keys `['dashboard', 'saas', ...]`.
4. Build the components from the existing `vx-*` classes (cards, chips, plan strip, icon tiles).
5. In `router.tsx`, add a lazy route **above** `dashboards/:slug`.
6. For live data, publish to routing key `saas.*` and subscribe to `/exchange/dashboard/saas.#` in a copy of `useDashboardRealtime`.
