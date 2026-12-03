import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, dirname, sep } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { QueryClient } from '@tanstack/react-query'

// NO QUERY TIMER ON THE SERVER (2026-12-03). A TWIN. app/providers.jsx renders on the server for every page; with a
// finite gcTime each query set a ten-minute timer there, and the timer kept the whole render in memory until it fired
// (about 1.3 MB a page view: the shops' memory growth, measured and traced in checkpoints/2026-12-03_extend/mem).

const root = join(dirname(fileURLToPath(import.meta.url)), '..')

describe('the query client on the server', () => {
  it('providers.jsx gives gcTime Infinity on the server and ten minutes in the browser', () => {
    const src = readFileSync(join(root, 'app', 'providers.jsx'), 'utf8')
    expect(src).toContain("gcTime: typeof window === 'undefined' ? Infinity : 10 * 60 * 1000,")
  })

  it('no other file sets a gcTime (a hook or a page with its own would bring the timer back)', () => {
    const hits = []
    const walk = (dir) => {
      for (const name of readdirSync(dir)) {
        const p = join(dir, name)
        if (statSync(p).isDirectory()) walk(p)
        else if (name.endsWith('.js') || name.endsWith('.jsx') || name.endsWith('.mjs')) {
          for (const line of readFileSync(p, 'utf8').split('\n')) {
            const code = line.trim()
            if (!code.startsWith('//') && !code.startsWith('*') && (code.includes('gcTime:') || code.includes('cacheTime:'))) {
              hits.push(p.slice(root.length + 1).split(sep).join('/'))
            }
          }
        }
      }
    }
    walk(join(root, 'app'))
    walk(join(root, 'src'))
    expect(hits).toEqual(['app/providers.jsx'])
  })

  it('React Query sets no timer for a query whose gcTime is Infinity, and one for ten minutes', async () => {
    const real = globalThis.setTimeout
    const long = []
    globalThis.setTimeout = (fn, ms, ...rest) => {
      if (ms >= 60_000) {
        long.push(ms)
        return real(fn, 0, ...rest)
      }
      return real(fn, ms, ...rest)
    }
    try {
      const server = new QueryClient({ defaultOptions: { queries: { gcTime: Infinity } } })
      await server.prefetchQuery({ queryKey: ['a'], queryFn: async () => 1 })
      expect(long).toEqual([])
      const browser = new QueryClient({ defaultOptions: { queries: { gcTime: 10 * 60 * 1000 } } })
      await browser.prefetchQuery({ queryKey: ['a'], queryFn: async () => 1 })
      expect(long.length).toBeGreaterThan(0)
      expect([...new Set(long)]).toEqual([600_000])
      browser.clear()
      server.clear()
    } finally {
      globalThis.setTimeout = real
    }
  })
})
