import { defineConfig } from "vite";
import { resolve } from "path";
import dts from "vite-plugin-dts";

export default defineConfig({
  plugins: [dts({ rollupTypes: true })],
  test: {
    // The PBKDF2 derivation in `crypto/ZkeClient.test.ts` needs about 1.5 s on a
    // warm machine and roughly ten times that on a cold CI runner, while
    // vitest's default budget is 5 s. A cold run timed out on it once in
    // twelve runs, and a cold run is exactly what the pipeline does. The
    // budget is raised so a slow machine does not fail a correct test; no
    // assertion changes.
    testTimeout: 20000,
  },
  // Relative base so emitted worker URLs resolve against this package's own
  // dist/ when bundled by consumers (absolute "/assets/..." breaks PWA builds).
  base: "./",
  build: {
    lib: {
      entry: resolve(__dirname, "src/index.ts"),
      name: "SSOClient",
      fileName: "index",
      formats: ["es", "umd"],
    },
    rollupOptions: {
      external: ["axios"],
      output: {
        globals: {
          axios: "axios",
        },
      },
    },
  },
});