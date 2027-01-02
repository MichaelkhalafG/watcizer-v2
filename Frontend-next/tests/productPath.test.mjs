import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, dirname, sep } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { productPath, productUrl, noSlug } from '../src/utils/productUrl.js'

// NO LINK TO '/product/null' (2026-12-03). A TWIN. Search engines kept asking both shops for /product/null: somewhere a
// link was built as `/product/${x.slug}` from a product that came without a slug. Every product link built from a slug
// goes through productPath(), which gives the listing instead; and the product route answers the address itself with
// a plain 404, without reading core.

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const ROUTE = 'app/[lang]/(main)/product/[slug]/page.jsx'

describe('a product link built from a slug', () => {
  it('is the product address for a slug, and the listing for none', () => {
    expect(productPath('casio-mtp-1302')).toBe('/product/casio-mtp-1302')
    expect(productPath('  casio-mtp-1302 ')).toBe('/product/casio-mtp-1302')
    expect(productPath(77)).toBe('/product/77')
    for (const none of [null, undefined, '', '   ', 'null', 'undefined', {}, []]) {
      expect(productPath(none)).toBe('/listing')
      expect(noSlug(none)).toBe(true)
    }
    expect(noSlug('null-watch')).toBe(false)
  })

  it('is never written as a raw template outside productUrl.js and the product route', () => {
    const hits = []
    const walk = (dir) => {
      for (const name of readdirSync(dir)) {
        const p = join(dir, name)
        if (statSync(p).isDirectory()) walk(p)
        else if (name.endsWith('.js') || name.endsWith('.jsx') || name.endsWith('.mjs')) {
          const rel = p.slice(root.length + 1).split(sep).join('/')
          if (rel === 'src/utils/productUrl.js' || rel === ROUTE) continue
          if (readFileSync(p, 'utf8').includes('`/product/${')) hits.push(rel)
        }
      }
    }
    walk(join(root, 'app'))
    walk(join(root, 'src'))
    expect(hits).toEqual([])
  })

  it('the product route answers a missing slug with a plain 404 before it reads anything', () => {
    const src = readFileSync(join(root, ...ROUTE.split('/')), 'utf8')
    expect(src).toContain("import { noSlug } from '@/src/utils/productUrl'")
    expect(src).toMatch(/if \(noSlug\(slug\)\) \{\s+markGone\(`\/product\/\$\{slug\}`\)\s+notFound\(\)/)
    // before the first read of core in the function that takes the slug (item 14 (b): marked gone, 410, no read)
    const at = src.indexOf('if (noSlug(slug)) {')
    const firstRead = Math.min(...['resolveProduct(slug)', 'getServerV2Product(slug)'].map((c) => src.indexOf(c, src.indexOf('const { slug } = await params'))).filter((i) => i >= 0))
    expect(at).toBeGreaterThan(0)
    expect(at).toBeLessThan(firstRead)
  })
})

// THE STORED SLUG (2026-12-06, the Tissot ads). A TWIN. On 5 Dec two titles gained a model code; an ad was built from
// the new title, and that address had never been a slug: 404. A link is the slug core stored for this shop - compat
// rows carry it as `storefront_slug`, v2 cards as `slug` - and never moves with a title.
describe('a product link from a product', () => {
  it('is the stored slug, never the title, whichever row shape carries it', () => {
    const title = { name: 'Tissot PRS 516 Mens Silver Dial TIS032', id: 26214 }
    expect(productUrl({ ...title, storefront_slug: 'tissot-prs-516-mens-silver-dial' })).toBe('/product/tissot-prs-516-mens-silver-dial')
    expect(productUrl({ ...title, slug: 'tissot-prs-516-mens-silver-dial' })).toBe('/product/tissot-prs-516-mens-silver-dial')
    // compat's key wins over a stray `slug` on the same row
    expect(productUrl({ ...title, storefront_slug: 'stored', slug: 'other' })).toBe('/product/stored')
  })

  it('falls back to the English title only for a row without a slug, then the id, then the listing', () => {
    expect(productUrl({ name: 'Casio MTP 1302', slug: null, storefront_slug: '' })).toBe('/product/casio-mtp-1302')
    expect(productUrl({ name: '', id: 77 })).toBe('/product/77')
    expect(productUrl(null)).toBe('/listing')
  })

  it('the product route asks the redirect map of core before it answers 404, and a failure there is not caught', () => {
    const src = readFileSync(join(root, ...ROUTE.split('/')), 'utf8')
    const ask = src.indexOf('await getServerV2Redirect(`/product/${decoded}`)')
    expect(ask).toBeGreaterThan(0)
    // permanent, but for a product group whose page is off for now (core says 302, 2 Jan 2027)
    expect(src).toContain('if (moved?.to) (moved.status === 302 ? redirect : permanentRedirect)(localePath(moved.to, ')
    // the 404 report comes after the ask, and the ask is not wrapped in a try that would turn a failure into 404
    expect(src.indexOf('reportedNotFound({', ask)).toBeGreaterThan(ask)
    const before = src.slice(Math.max(0, ask - 120), ask)
    expect(before).not.toMatch(/try\s*\{\s*$/)
  })
})
