/// <reference types="vitest" />
import { fileURLToPath, URL } from 'node:url'
import { loadEnv } from 'vite'
import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'
import vueDevTools from 'vite-plugin-vue-devtools'
import tailwindcss from '@tailwindcss/vite'
import { VitePWA } from 'vite-plugin-pwa'
import {
  navigateFallbackAllowlist,
  navigateFallbackDenylist,
} from './src/features/public-pay/constants/workboxPatterns'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const apiBaseUrl =
    process.env.VITE_API_BASE_URL ?? env.VITE_API_BASE_URL ?? 'http://selarasa:8000/api/v1'
  const apiOrigin = (() => {
    try {
      return new URL(apiBaseUrl).origin
    } catch {
      return 'http://selarasa:8000'
    }
  })()
  const storageProxyTarget =
    process.env.VITE_STORAGE_PROXY_TARGET ?? env.VITE_STORAGE_PROXY_TARGET ?? apiOrigin

  return {
    plugins: [
      vue(),
      vueDevTools(),
      tailwindcss(),
      VitePWA({
        registerType: 'autoUpdate',
        injectRegister: 'auto',
        includeAssets: ['favicon.ico'],
        manifest: {
          name: 'SelaRasa POS',
          short_name: 'SelaRasa POS',
          description: 'SelaRasa point of sale with bounded offline outbox',
          theme_color: '#8a4b2a',
          background_color: '#f7f1ea',
          display: 'standalone',
          start_url: '/home',
          icons: [
            {
              src: '/favicon.ico',
              sizes: 'any',
              type: 'image/x-icon',
            },
          ],
        },
        workbox: {
          // App shell only: API/auth/payment calls must never be served from cache.
          globPatterns: ['**/*.{js,css,html,ico,png,svg,woff2}'],
          navigateFallback: '/index.html',
          navigateFallbackDenylist,
          cleanupOutdatedCaches: true,
          clientsClaim: true,
          skipWaiting: true,
          runtimeCaching: [
            {
              urlPattern: ({ url }) =>
                url.pathname.startsWith('/api/') ||
                url.pathname.startsWith('/api/v1/public/pay/') ||
                url.pathname.startsWith('/api/v1/public/self-order/') ||
                url.pathname.startsWith('/sanctum/') ||
                url.pathname.startsWith('/api-test/') ||
                url.pathname === '/pay' ||
                url.pathname.startsWith('/pay/') ||
                url.pathname === '/order' ||
                url.pathname.startsWith('/order/'),
              handler: 'NetworkOnly',
              options: {
                cacheName: 'selarasa-network-only',
              },
            },
            {
              // Product photos are immutable per uploaded filename and can be
              // cached briefly on the tablet, bounded to protect storage.
              // Keep the matcher self-contained: Workbox serializes this
              // callback into the service worker where imported module
              // bindings do not exist.
              urlPattern: ({ url }) => url.pathname.startsWith('/storage/products/'),
              handler: 'CacheFirst',
              options: {
                cacheName: 'pos-product-images',
                expiration: {
                  maxEntries: 100,
                  maxAgeSeconds: 7 * 24 * 60 * 60,
                },
                cacheableResponse: {
                  statuses: [0, 200],
                },
              },
            },
            {
              // Dev E2E runs against the Vite dev server (unbundled modules);
              // cache same-origin app-shell modules/styles only. API/auth paths
              // are excluded here too and matched by NetworkOnly above.
              urlPattern: ({ url, request }) =>
                request.method === 'GET' &&
                url.origin === self.location.origin &&
                !url.pathname.startsWith('/api/') &&
                !url.pathname.startsWith('/api/v1/public/pay/') &&
                !url.pathname.startsWith('/api/v1/public/self-order/') &&
                !url.pathname.startsWith('/sanctum/') &&
                !url.pathname.startsWith('/api-test/') &&
                url.pathname !== '/pay' &&
                !url.pathname.startsWith('/pay/') &&
                url.pathname !== '/order' &&
                !url.pathname.startsWith('/order/') &&
                !url.pathname.startsWith('/storage/') &&
                !url.pathname.startsWith('/__devtools__'),
              handler: 'StaleWhileRevalidate',
              options: {
                cacheName: 'selarasa-app-shell',
                expiration: {
                  maxEntries: 250,
                  maxAgeSeconds: 7 * 24 * 60 * 60,
                },
              },
            },
          ],
        },
        devOptions: {
          enabled: true,
          type: 'module',
          navigateFallback: '/index.html',
          navigateFallbackAllowlist,
        },
      }),
    ],
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
        '@shared': fileURLToPath(new URL('../frontend-shared/src', import.meta.url)),
        'axios-mock-adapter': fileURLToPath(
          new URL('./node_modules/axios-mock-adapter/src/index.js', import.meta.url),
        ),
      },
      dedupe: ['vue', 'vue-router', 'pinia', 'axios', '@vue/test-utils'],
    },
    server: {
      host: true,
      allowedHosts: ['selarasa'],
      fs: {
        allow: ['..'],
      },
      proxy: {
        '/storage': {
          target: storageProxyTarget,
          changeOrigin: true,
        },
      },
    },
    test: {
      environment: 'jsdom',
      globals: true,
      include: [
        'src/**/*.{test,spec}.?(c|m)[jt]s?(x)',
        '../frontend-shared/src/**/*.{test,spec}.?(c|m)[jt]s?(x)',
      ],
      exclude: ['e2e/**/*', 'node_modules/**/*'],
    },
  }
})
