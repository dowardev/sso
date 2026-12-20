/// <reference types="vitest" />

import legacy from '@vitejs/plugin-legacy';
import vue from '@vitejs/plugin-vue';
import path from 'path';
import { defineConfig, loadEnv } from 'vite';
import type { UserConfigEnv } from 'vite';
import { frontPortEnv, resolveDevPorts } from './config/devPorts';

// https://vitejs.dev/config/
export default defineConfig((env) => {
  const { mode, command } = env;

  // The directory of the env files of the frontend. It is the package
  // itself; the tests point it at a scratch directory, so they never read
  // the env files of the machine that runs them.
  const frontDir =
    (env as UserConfigEnv & { frontDir?: string }).frontDir ?? path.resolve(__dirname);

  // Vite only exposes the variables of the env files that carry the VITE_
  // prefix, so the ports are read explicitly. The env files of the project
  // are the default and the shell overrides them for a single run.
  //
  // The env files are the ones of this package, not the ones of the working
  // directory: the Ionic CLI starts Vite from the package, and a run started
  // from another directory has to read the same files.
  const fileEnv = loadEnv(mode, path.resolve(__dirname), '');
  const devPorts = resolveDevPorts({
    shell: process.env,
    // The port of the frontend comes from the env files of the mode. The
    // generic file is the base of every mode and the file of the mode
    // overrides it, so it never decides the port.
    file: frontPortEnv({ dir: frontDir, mode }),
    // The port of the backend lives in the env file of the backend, because
    // that is the file `artisan serve` reads.
    backendDir: path.resolve(__dirname, '../back'),
    appEnv: process.env.APP_ENV,
  });

  // The Ionic CLI hands the port to Vite through the PORT variable. The
  // `serve:before` hook of `ionic.config.json` gives it the port of this
  // project, so the two normally agree. When they do not, the developer is
  // running a server that the backend of this project does not know about,
  // so the run says so.
  const imposedPort = command === 'serve' ? process.env.PORT : undefined;

  if (imposedPort && Number(imposedPort) !== devPorts.front) {
    console.warn(
      `[warn] The development server is on port ${imposedPort}, which is not the port of this project (${devPorts.front}).\n` +
        '[warn] The URL of the frontend and the stateful domains of Sanctum follow the port of this project.\n' +
        '[warn] Start the frontend without a port argument, or with `pnpm run dev`, to use the port of this project.',
    );
  }

  return {
    plugins: [vue(), legacy()],
    resolve: {
      alias: {
        '@': path.resolve(__dirname, './src'),
        '@dowardev/sso-client': path.resolve(__dirname, '../packages/sso-client/src/index.ts'),
      },
    },
    server: {
      port: devPorts.front,
      // The port is either free or the run fails: a Vite server that silently
      // moves to the next free port leaves two instances of the same project
      // running, and the second one talks to the backend of the first one.
      strictPort: true,
      fs: {
        allow: [path.resolve(__dirname, '..')],
      },
      proxy: {
        '/api': {
          // Configurable so the end-to-end suite can run against a backend on
          // another port (the CI job and any local scratch instance). Without an
          // explicit target it follows BACK_PORT, so the front of this run
          // always reaches the backend of this run.
          target:
            process.env.VITE_PROXY_TARGET ??
            fileEnv.VITE_PROXY_TARGET ??
            `http://localhost:${devPorts.back}`,
          changeOrigin: true,
        },
      },
    },
    test: {
      globals: true,
      environment: 'jsdom',
      setupFiles: ['./tests/unit/setup.ts'],
      env: {
        VITE_API_URL: 'http://localhost:8000/api',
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
  };
});
