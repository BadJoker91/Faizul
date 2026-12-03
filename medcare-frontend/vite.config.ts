import react from '@vitejs/plugin-react'
import { defineConfig, loadEnv } from 'vite'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  return {
    devtools: {
      // Remove this `apply` property to enable devtools for build as well
      apply: 'serve',
    },
    plugins: [react()],
    server: {
      proxy: {
        // Browser calls /api/... → forwarded to the PHP backend (avoids CORS in dev)
        '/api': {
          target: env.DEV_PHP_BACKEND_URL || 'http://localhost:8083',
          changeOrigin: true,
        },
      },
    },
  }
})
