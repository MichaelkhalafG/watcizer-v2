import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, dirname, sep } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { productPath, noSlug } from '../src/utils/productUrl.js'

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
    expect(src).toContain('if (noSlug(slug)) notFound()')
    // before the first read of core in the function that takes the slug
    const at = src.indexOf('if (noSlug(slug)) notFound()')
    const firstRead = Math.min(...['resolveProduct(slug)', 'getServerV2Product(slug)'].map((c) => src.indexOf(c, src.indexOf('const { slug } = await params'))).filter((i) => i >= 0))
    expect(at).toBeGreaterThan(0)
    expect(at).toBeLessThan(firstRead)
  })
})
