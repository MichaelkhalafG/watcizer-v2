import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { GONE_TTL_MS, goneKey, markGone, takeGone } from '../src/lib/goneMark.js'
import { installServiceUnavailable, mapStatus } from '../src/lib/serviceUnavailable.js'
import { askTheMap } from '../src/lib/notFoundReport.js'
import { landingParentPath, swapPath } from '../src/lib/facetFallback.js'

/*
 * ITEM 14 (Michael, 11 Dec 2026). A TWIN. Four rules for the addresses that answered 404:
 *   (a) the redirect map is asked before any 404 (askTheMap in notFoundReport.js);
 *   (b) an old product address core says nothing knows is GONE - the page marks it, the status line answers 410;
 *   (c) a landing address the shop does not have -> the brand's page (and, Brand Fashion's middleware, an old category's
 *       /feed and /page/N -> the category: tests/legacyRedirect.test.mjs);
 *   (d) /subtypes <-> /category, exact slug only.
 * Each with its negative: what must NOT move.
 */
const read = (p) => readFileSync(new URL('../' + p, import.meta.url), 'utf8')

describe('(b) a gone address answers 410', () => {
  it('keys an address without its query, /ar, trailing slash, %-escapes or case', () => {
    expect(goneKey('/ar/product/Old-Watch-1234/?x=1')).toBe('/product/old-watch-1234')
    expect(goneKey('/product/%D8%B3%D8%A7%D8%B9%D8%A9')).toBe('/product/ساعة')
    expect(goneKey('/ar')).toBe('/')
  })

  it('a mark is used once and lasts 30 s', () => {
    markGone('/product/a-1', 1000)
    expect(takeGone('/product/a-1', 1500)).toBe(true)
    expect(takeGone('/product/a-1', 1600)).toBe(false)
    markGone('/product/b-2', 1000)
    expect(takeGone('/product/b-2', 1000 + GONE_TTL_MS)).toBe(false)
  })

  it('turns only a MARKED 404 to a GET or HEAD into 410; a plain 404, a POST and a 200 stay as they were', () => {
    const marked = new Set(['/product/gone-1'])
    const take = (url) => marked.has(goneKey(url))
    expect(mapStatus(404, 'GET', '/product/gone-1', take)).toEqual([410, null])
    expect(mapStatus(404, 'HEAD', '/ar/product/gone-1', take)).toEqual([410, null])
    expect(mapStatus(404, 'GET', '/product/still-404', take)).toEqual([404, null])
    expect(mapStatus(404, 'POST', '/product/gone-1', take)).toEqual([404, null])
    expect(mapStatus(200, 'GET', '/product/gone-1', take)).toEqual([200, null])
    expect(mapStatus(404, 'GET', undefined, take)).toEqual([404, null])
    // the 503 rule is untouched
    expect(mapStatus(500, 'GET', '/x', take)).toEqual([503, 60])
  })

  it('the status line says 410 Gone, with no Retry-After, for the marked request only', () => {
    const calls = []
    const proto = {
      writeHead(status, ...rest) {
        calls.push([status, ...rest])
        return this
      },
      setHeader(k, v) {
        this.set = [...(this.set || []), [k, v]]
      },
    }
    installServiceUnavailable(proto)
    markGone('/product/old-name-qz1234567')
    const res = Object.create(proto)
    res.req = { method: 'GET', url: '/product/old-name-qz1234567' }
    res.writeHead(404, 'Not Found', {})
    expect(calls.at(-1)).toEqual([410, 'Gone', {}])
    expect(res.set).toBeUndefined()
    // the same address again, not marked this time: 404
    const again = Object.create(proto)
    again.req = { method: 'GET', url: '/product/old-name-qz1234567' }
    again.writeHead(404, {})
    expect(calls.at(-1)[0]).toBe(404)
  })

  it('is wired: core\'s "gone" is read, the product page and /product/null mark the address, the 404 path marks a gone answer', () => {
    expect(read('src/lib/serverV2.js')).toMatch(/to === null && Number\(data\?\.data\?\.status\) === 410\) return \{ gone: true \}/)
    const product = read('app/[lang]/(main)/product/[slug]/page.jsx')
    expect(product).toContain("import { markGone } from '@/src/lib/goneMark'")
    expect(product).toMatch(/if \(noSlug\(slug\)\) \{\s+markGone\(`\/product\/\$\{slug\}`\)\s+notFound\(\)/)
    // a gone answer is never followed as a redirect
    expect(product).toContain('if (moved?.to) (moved.status === 302 ? redirect : permanentRedirect)(')
    expect(product).not.toMatch(/if \(moved\) permanentRedirect/)
    const nf = read('src/lib/notFoundReport.js')
    expect(nf).toContain('if (moved?.gone) markGone(address)')
    expect(read('src/lib/serviceUnavailable.js')).toContain('mapStatus(statusCode, this.req?.method, this.req?.url)')
  })
})

describe('(a) the redirect map before any 404', () => {
  it('asks for the address as the map keys it: no /ar, no query, %-decoded', async () => {
    const asked = []
    const ask = async (p) => {
      asked.push(p)
      return p === '/old-article' ? { to: '/blog/new-article', status: 301 } : null
    }
    expect(await askTheMap('/ar/old-article?utm=x', ask)).toEqual({ to: '/blog/new-article', status: 301 })
    await askTheMap('/brand/%D8%B3', ask)
    await askTheMap('/ar', ask)
    expect(asked).toEqual(['/old-article', '/brand/س', '/'])
  })

  it('keeps the 404 when the map has nothing, when core cannot answer, or when there is no address', async () => {
    expect(await askTheMap('/nothing-here', async () => null)).toBeNull()
    expect(
      await askTheMap('/x', async () => {
        throw new Error('core down')
      }),
    ).toBeNull()
    let called = false
    const spy = async () => {
      called = true
      return { to: '/y' }
    }
    expect(await askTheMap('', spy)).toBeNull()
    expect(await askTheMap('//evil.example/x', spy)).toBeNull()
    expect(called).toBe(false)
  })

  it('is wired: reportedNotFound redirects on a hit, in the language asked, BEFORE notFound(), outside any try', () => {
    const nf = read('src/lib/notFoundReport.js')
    const body = nf.slice(nf.indexOf('export async function reportedNotFound'))
    const redirect = body.indexOf("if (moved?.to) permanentRedirect(localePath(moved.to, isArabic(address) ? 'ar' : 'en'))")
    expect(body.indexOf('const moved = await askTheMap(address)')).toBeGreaterThan(0)
    expect(redirect).toBeGreaterThan(0)
    expect(redirect).toBeLessThan(body.indexOf('  notFound()'))
    expect(body.slice(Math.max(0, redirect - 60), redirect)).not.toMatch(/try\s*\{\s*$/)
  })
})

const tables = {
  brands: [{ id: 1, brand_name: 'Tommy Hilfiger' }, { id: 2, brand_name: 'Guess' }],
  categoryTypes: [{ id: 10, category_type_name: 'Watches' }, { id: 11, category_type_name: 'Bags' }, { id: 12, category_type_name: 'Electronics' }],
  subTypes: [
    { id: 20, sub_type_name: 'Quartz' },
    { id: 21, sub_type_name: 'Wallets' },
    { id: 22, sub_type_name: 'Chargers & Cables' },
    { id: 23, sub_type_name: 'Smart' },
    { id: 24, sub_type_name: 'Smart' },
  ],
}

describe('(d) /subtypes <-> /category', () => {
  it('sends a sub-category asked as a category to its /subtypes page, and back, on an EXACT slug', () => {
    expect(swapPath('/category/quartz', tables)).toBe('/subtypes/quartz')
    expect(swapPath('/category/Wallets', tables)).toBe('/subtypes/wallets')
    expect(swapPath('/subtypes/bags', tables)).toBe('/category/bags')
  })

  it('never on a partial match, an ambiguous slug, a deeper path, or another route', () => {
    expect(swapPath('/category/charger', tables)).toBeNull()
    expect(swapPath('/subtypes/chargers', tables)).toBeNull()
    expect(swapPath('/category/smart', tables)).toBeNull()
    expect(swapPath('/category/quartz/men', tables)).toBeNull()
    expect(swapPath('/grade/quartz', tables)).toBeNull()
    expect(swapPath('/category/quartz', {})).toBeNull()
  })
})

describe('(c) a landing address the shop does not have', () => {
  it("goes to the brand's page when the brand is one of the shop's", () => {
    expect(landingParentPath('/brand/tommy-hilfiger/null', tables)).toBe('/brand/tommy-hilfiger')
    expect(landingParentPath('/brand/guess/women/watches', tables)).toBe('/brand/guess')
    expect(landingParentPath('/brand/Tommy%20Hilfiger/men', tables)).toBe('/brand/tommy-hilfiger')
  })

  it('stays a 404 for a brand the shop does not have, a partial brand, or the brand page itself', () => {
    expect(landingParentPath('/brand/rolex/men', tables)).toBeNull()
    expect(landingParentPath('/brand/tommy/men', tables)).toBeNull()
    expect(landingParentPath('/brand/guess', tables)).toBeNull()
    expect(landingParentPath('/category/guess/men', tables)).toBeNull()
  })

  it('is wired: the facet pages and both landing routes try it before the 404, only when the target holds products', () => {
    const facet = read('src/lib/facetListing.jsx')
    expect(facet).toMatch(/await redirectInsteadOf404\(pathname, page\)\s+await reportedNotFound\(\)/)
    expect(facet).toContain("served = target.ok && (target.listing?.v2?.data || []).length > 0")
    expect(facet).toContain('if (page > 1) return')
    for (const p of ['app/[lang]/(main)/brand/[brand]/[a]/page.jsx', 'app/[lang]/(main)/brand/[brand]/[a]/[b]/page.jsx']) {
      expect(read(p)).toMatch(/if \(!facet\) \{\s+await redirectInsteadOf404\(`\/brand\/\$\{brand\}\/\$\{a\}/)
    }
  })
})
