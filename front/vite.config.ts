/// <reference types="vitest" />

import legacy from '@vitejs/plugin-legacy';
import vue from '@vitejs/plugin-vue';
import path from 'path';
import { defineConfig } from 'vite';

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [vue(), legacy()],
  resolve: {
    alias: {
      '@': path.resolve(__dirname, './src'),
          '@dowardev/sso-client': path.resolve(__dirname, '../packages/sso-client/src/index.ts'),
    },
  },
  server: {
    port: 8101,
    fs: {
      allow: [path.resolve(__dirname, '..')],
    },
    proxy: {
      '/api': {
        // Configurable so the end-to-end suite can run against a backend on
        // another port (the CI job and any local scratch instance).
        target: process.env.VITE_PROXY_TARGET ?? 'http://localhost:8001',
        changeOrigin: true,
      },
    },
  },
  test: {
    globals: true,
    environment: 'jsdom',
    setupFiles: ['./tests/unit/setup.ts'],
    env: {
      VITE_API_URL: 'http://localhost:8001/api',
    },
    // Coverage is measured on every run so the untested gap is a number
    // instead of an assumption. The v8 provider needs no extra
    // instrumentation. The table is printed in the job log and the lcov
    // report is written to ./coverage for a local run; CI does not keep
    // the file, it only shows the table.
    coverage: {
      provider: 'v8',
      reporter: ['text', 'lcov'],
      reportsDirectory: './coverage',
    },
  },
});
