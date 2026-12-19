/// <reference types="vitest" />
import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'
import vueDevTools from 'vite-plugin-vue-devtools'
import tailwindcss from '@tailwindcss/vite' 

// https://vite.dev/config/
export default defineConfig({
  plugins: [
    vue(),
    vueDevTools(),
    tailwindcss(), 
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
  },
  test: {
    environment: 'jsdom',
    globals: true,
    include: [
      'src/**/*.{test,spec}.?(c|m)[jt]s?(x)',
      '../frontend-shared/src/**/*.{test,spec}.?(c|m)[jt]s?(x)',
    ],
    exclude: ['e2e/**/*', 'node_modules/**/*'],
  }
})