import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// https://vite.dev/config/
export default defineConfig({
  base: '/frontend/dist/',
  server: {
    proxy: {
      '/api.php': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      }
    }
  },
  plugins: [
    tailwindcss(),
    react(),
  ],
  build: {
    minify: 'esbuild',
    // Content-hashed filenames (Vite's default [name]-[hash] pattern): a
    // rebuild changes the URL, so browsers pick a new release up on a normal
    // reload. admin.php resolves the entry through .vite/manifest.json —
    // never a hardcoded filename.
    manifest: true,
    rollupOptions: {
      output: {
        // Libraries change far less often than the panel's own code: in a
        // chunk of their own they stay cached across releases (the hashed
        // assets are served with a one-year cache).
        // Only libraries the entry needs anyway: anything else from
        // node_modules (rrweb for replays, the date picker) stays with the
        // lazy section that imports it instead of loading on every page.
        manualChunks(id) {
          if (/[\\/]node_modules[\\/](react|react-dom|scheduler|axios|chart\.js|react-chartjs-2|@kurkle)[\\/]/.test(id)) {
            return 'vendor';
          }
          return undefined;
        },
      },
    },
  },
})
