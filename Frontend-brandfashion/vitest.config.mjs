import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vitest/config'

// The storefront's own tests: the adapters that map core's v2 answers onto the shapes the pages read.
// Node, not a browser: these are pure functions over recorded answers. `pnpm test` runs them.
export default defineConfig({
  // the automatic JSX runtime, as Next compiles the components a test renders (Disclosure, 2026-10-22)
  esbuild: { jsx: 'automatic' },
  test: { environment: 'node', include: ['tests/**/*.test.mjs'] },
  // next/root-params exists only inside Next's compiler (Next 16, 2026-12-05): tests get tests/stubs/nextRootParams.mjs
  resolve: { alias: { 'next/root-params': fileURLToPath(new URL('./tests/stubs/nextRootParams.mjs', import.meta.url)) } },
})
