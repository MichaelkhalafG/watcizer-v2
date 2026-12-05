import { createRequire } from 'node:module'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { CACHED_PAGES, isCachedPage } from '../src/lib/cachedPages.js'

// THE LINKS TO PAGES THE SHOP KEEPS (2026-12-03). A TWIN. src/lib/cachedPages.js names the pages cache-handler.js keeps,
// in the shopper's address, so LocaleLink prefetches them on intent only (the 28 Nov release's prefetch renders:
// checkpoints/2026-12-03_extend/mem/FINDINGS-20261203-db-connections.md). These tests hold the list to the cache's own
// and to every route that is cached.

const require = createRequire(import.meta.url)
const { isPage } = require('../cache-handler.js').__test
const here = dirname(fileURLToPath(import.meta.url))
const root = join(here, '..')

const SAMPLES = ['/', '/product/tissot-prx', '/product/a-b-c', '/experience/hugo-boss-grand-prix-1513477', '/listing', '/hot-deals',
  '/brand/tommy-hilfiger', '/category/watches', '/cart', '/checkout', '/account', '/blog/x', '/product/x/y', '/experience/other',
  '/products/12', '/flash-sale', '/gift-guide', '/search', '/offers', '/about-us']

describe('the pages the shop keeps, for its links', () => {
  it('names the home, a product and the Grand Prix page, in either language, with or without a query', () => {
    for (const p of ['/', '/ar', '/ar/', '/product/x', '/ar/product/x', '/product/x?ref=1', '/product/x#reviews', '/experience/hugo-boss-grand-prix-1513477',
      { pathname: '/product/x' }]) expect([p, isCachedPage(p)]).toEqual([p, true])
    for (const p of ['/listing', '/ar/listing', '/hot-deals', '/brand/x', '/product/x/y', 'https://watchizereg.com/', '//x.com/product/y', '#top', '', null,
      undefined, { query: { a: 1 } }]) expect([p, isCachedPage(p)]).toEqual([p, false])
  })

  it("is the same list as cache-handler.js's PAGES, in both languages", () => {
    expect(CACHED_PAGES.length).toBe(require('../cache-handler.js').__test.PAGES.length)
    for (const p of SAMPLES) {
      for (const lang of ['en', 'ar']) {
        const routeKey = p === '/' ? `/${lang}` : `/${lang}${p}`
        const address = lang === 'ar' ? (p === '/' ? '/ar' : `/ar${p}`) : p
        expect([address, isCachedPage(address)]).toEqual([address, isPage(routeKey)])
      }
    }
  })

  it('names every page route that exports revalidate (a cached page)', () => {
    const pages = []
    const walk = (dir) => {
      for (const name of readdirSync(dir)) {
        const p = join(dir, name)
        if (statSync(p).isDirectory()) walk(p)
        else if (name === 'page.jsx' && /^export const revalidate\b/m.test(readFileSync(p, 'utf8'))) pages.push(p)
      }
    }
    walk(join(root, 'app', '[lang]'))
    expect(pages.length).toBeGreaterThan(0)
    for (const p of pages) {
      const route = '/' + p.slice(join(root, 'app', '[lang]').length + 1).split(/[\/]/).slice(0, -1)
        .filter((s) => !/^\(.*\)$/.test(s)).map((s) => (/^\[.*\]$/.test(s) ? 'sample' : s)).join('/')
      expect([route, isCachedPage(route)]).toEqual([route, true])
    }
  })

  it('LocaleLink prefetches such a link on intent only, and keeps a caller’s own choice', () => {
    const src = readFileSync(join(root, 'src', 'Components', 'LocaleLink.jsx'), 'utf8')
    expect(src).toMatch(/prefetch !== undefined \|\| !isCachedPage\(target\)/)
    expect(src).toMatch(/prefetch=\{false\}/)
    for (const h of ['onMouseEnter', 'onTouchStart', 'onFocus']) expect(src).toContain(h + '={onIntent(' + h + ')}')
    expect(src).toMatch(/router\.prefetch\(path\)/)
  })

  it('LocaleLink does not prefetch a page the shop does not keep, unless its caller asks (Next 16)', () => {
    const src = readFileSync(join(root, 'src', 'Components', 'LocaleLink.jsx'), 'utf8')
    expect(src).toMatch(/prefetch=\{prefetch === undefined \? false : prefetch\}/)
  })

  it('no next/link outside LocaleLink points at a kept page with Next’s default prefetch', () => {
    const footer = readFileSync(join(root, 'src', 'Components', 'Footer', 'SiteFooter.jsx'), 'utf8')
    expect(footer).toMatch(/<Link href=\{href\('\/'\)\} prefetch=\{false\}/)
    // Next 16 (2026-12-05): no footer link prefetches in view (each would render its whole page on the server)
    expect(footer.match(/<Link /g).length).toBe(footer.match(/<Link [^>]*prefetch=\{false\}/g).length)
  })
})
