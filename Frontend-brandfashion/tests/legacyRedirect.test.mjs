import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { NextRequest } from 'next/server'

// The old WordPress shop's URLs in middleware.js (D-17, 2026-11-11): which paths ask core's redirect map, the one
// 301 they get, the 410 for WordPress internals, and the canonical host (D-3). core is a stub fetch.

let middleware
const asked = []

beforeAll(async () => {
  process.env.LARAVEL_ORIGIN = 'http://core.test'
  process.env.SITE_CANONICAL_HOST = 'www.brandfashionegy.com'
  ;({ middleware } = await import('../middleware.js'))
})

afterEach(() => {
  asked.length = 0
  vi.unstubAllGlobals()
})

// core's map for these tests
const MAP = {
  '/product-category/men/men-watches/': '/category/watches',
  '/sale/': '/listing?sale=1',
  '/product/old-slug-copy/': '/product/old-slug',
  '/product/old-slug-copy': '/product/old-slug',
  '/brand-category/hugo-boss': '/brand/hugo-boss',
  '/product-category/women': '/listing?gender=Women',
  '/wp-content/uploads/2025/05/NF5053-RG-BE-1.jpg': 'https://api.brandfashionegy.com/Uploads_Images/Product/1.webp',
}

function stubCore() {
  vi.stubGlobal('fetch', async (url) => {
    const path = new URL(url).searchParams.get('path')
    asked.push(path)
    const to = MAP[path]
    return new Response(JSON.stringify({ data: to ? { to, status: 301 } : null }), { status: to ? 200 : 404 })
  })
}

const run = (url) => middleware(new NextRequest(url, { headers: { host: new URL(url).host } }))

describe('the old shop URLs', () => {
  it('sends an old URL to its new one in ONE 301', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/product-category/men/men-watches/')
    expect(r.status).toBe(301)
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/category/watches')
  })

  it('keeps a target query, and the Arabic twin for ?lang=ar', async () => {
    stubCore()
    expect((await run('https://www.brandfashionegy.com/sale/')).headers.get('location')).toBe('https://www.brandfashionegy.com/listing?sale=1')
    expect((await run('https://www.brandfashionegy.com/sale/?lang=ar')).headers.get('location')).toBe('https://www.brandfashionegy.com/ar/listing?sale=1')
  })

  it('sends an old image URL to the master on the API host', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/wp-content/uploads/2025/05/NF5053-RG-BE-1.jpg')
    expect(r.headers.get('location')).toBe('https://api.brandfashionegy.com/Uploads_Images/Product/1.webp')
  })

  it('answers 410 to an old picture the map does not know (2026-12-04)', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/wp-content/uploads/2023/11/unknown.jpg')
    expect(r.status).toBe(410)
    expect(asked.length).toBe(0) // since 29 Dec 2026 the shop knows this itself (src/lib/oldPictures.js)
  })

  it('does not call an old picture gone while core cannot say (2026-12-04)', async () => {
    vi.stubGlobal('fetch', async () => new Response('busy', { status: 503 }))
    expect((await run('https://www.brandfashionegy.com/wp-content/uploads/2025/05/NF5053-RG-BE-1.jpg')).status).not.toBe(410)
    vi.stubGlobal('fetch', async () => { throw new Error('timeout') })
    expect((await run('https://www.brandfashionegy.com/wp-content/uploads/2025/05/NF5053-RG-BE-1.jpg')).status).not.toBe(410)
  })

  it('drops a trailing slash with one 301 when the map has no row', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/product/kept-slug/')
    expect(r.status).toBe(301)
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/product/kept-slug')
  })

  it('never asks core for an ordinary page view', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/product/kept-slug')
    expect(asked).toEqual([])
    expect(r.headers.get('location')).toBeNull()
  })

  it('answers 410 to WordPress internals without asking core', async () => {
    stubCore()
    for (const p of ['/wp-admin/', '/wp-login.php', '/wp-json/wp/v2/posts', '/feed/', '/xmlrpc.php', '/wp-content/plugins/x.js', '/?p=123']) {
      expect((await run(`https://www.brandfashionegy.com${p}`)).status).toBe(410)
    }
    expect(asked).toEqual([])
  })

  it('sends a bare old base (no row in the map) to the whole catalogue in one 301 (2026-11-14: an article linked /product-category)', async () => {
    stubCore()
    for (const p of ['/product-category', '/product-category/', '/brand-category', '/product-tag/']) {
      const r = await run(`https://www.brandfashionegy.com${p}`)
      expect(r.status).toBe(301)
      expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/listing')
    }
    const ar = await run('https://www.brandfashionegy.com/product-category/?lang=ar')
    expect(ar.headers.get('location')).toBe('https://www.brandfashionegy.com/ar/listing')
    // a base WITH a rest is still the map's business: no row and no slash → the page as it is
    expect((await run('https://www.brandfashionegy.com/product-category/men')).headers.get('location')).toBeNull()
  })

  it('serves the page as it is when core is down', async () => {
    vi.stubGlobal('fetch', async () => {
      throw new Error('down')
    })
    const r = await run('https://www.brandfashionegy.com/product-category/men')   // no slash: nothing else to do
    expect(r.headers.get('location')).toBeNull()
    expect(r.status).toBe(200)
  })
})

// ITEM 14 (c) (Michael, 11 Dec 2026): an old category or brand page's RSS feed and its page N are the page itself
describe("an old category's /feed and /page/N", () => {
  it('asks the map for the base and sends it there in ONE 301, in Arabic for ?lang=ar', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/brand-category/hugo-boss/page/2/')
    expect(r.status).toBe(301)
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/brand/hugo-boss')
    expect(asked).toEqual(['/brand-category/hugo-boss'])
    expect((await run('https://www.brandfashionegy.com/product-category/women/feed')).headers.get('location')).toBe('https://www.brandfashionegy.com/listing?gender=Women')
    expect((await run('https://www.brandfashionegy.com/product-category/women/feed/?lang=ar')).headers.get('location')).toBe('https://www.brandfashionegy.com/ar/listing?gender=Women')
  })

  it("sends a base the map has no row for to the whole catalogue, and a bare base's feed too", async () => {
    stubCore()
    expect((await run('https://www.brandfashionegy.com/brand-category/generic/feed')).headers.get('location')).toBe('https://www.brandfashionegy.com/listing')
    expect((await run('https://www.brandfashionegy.com/product-category/page/3')).headers.get('location')).toBe('https://www.brandfashionegy.com/listing')
  })

  it('never on a slow or failing core (the 404 as before), and never outside the old bases', async () => {
    vi.stubGlobal('fetch', async () => new Response('busy', { status: 503 }))
    const r = await run('https://www.brandfashionegy.com/brand-category/hugo-boss/feed')
    expect(r.headers.get('location')).toBeNull()
    expect(r.status).toBe(200)
    stubCore()
    for (const p of ['/brand/hugo-boss/page/2', '/blogs/page/2', '/category/watches/feed']) {
      expect((await run(`https://www.brandfashionegy.com${p}`)).headers.get('location'), p).toBeNull()
    }
    expect(asked).toEqual([])
  })
})

describe('the canonical host (D-3)', () => {
  it('sends the bare domain to www, path and query kept', async () => {
    const r = await run('https://brandfashionegy.com/listing?sort=newest')
    expect(r.status).toBe(301)
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/listing?sort=newest')
  })

  it('leaves the canonical host alone', async () => {
    const r = await run('https://www.brandfashionegy.com/listing')
    expect(r.headers.get('location')).toBeNull()
  })
})

// THE OLD SHOP'S QUERY PARAMETERS AND PRODUCT FEEDS (2026-11-17)
describe("WooCommerce's query parameters and a product's feed", () => {
  it('sends ?add-to-wishlist= on an old product page to the new product, the parameter gone, in ONE 301', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/product/old-slug-copy/?add-to-wishlist=4411')
    expect(r.status).toBe(301)
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/product/old-slug')
  })

  it('drops every WooCommerce parameter and keeps the others, on a path the map does not know', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/product/new-slug?add-to-cart=12&orderby=price&_wpnonce=ab&yith_wcwl_add=1&q=x')
    expect(r.status).toBe(301)
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/product/new-slug?q=x')
  })

  it('sends /product/<slug>/feed to the product', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/product/old-slug-copy/feed/')
    expect(r.status).toBe(301)
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/product/old-slug')
    expect(asked).toEqual(['/product/old-slug-copy'])
    const bare = await run('https://www.brandfashionegy.com/product/unknown-slug/feed')
    expect(bare.headers.get('location')).toBe('https://www.brandfashionegy.com/product/unknown-slug')
  })

  it('keeps the Arabic of ?lang=ar while dropping the WooCommerce parameter', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/product/new-slug/?add-to-wishlist=9&lang=ar')
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/ar/product/new-slug')
  })

  it("leaves the app's own parameters alone", async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/listing?sort=newest&page=2')
    expect(r.status).toBe(200)
  })
})

describe('stray quotes after a product path (2026-11-24)', () => {
  it('drops the quotes and sends the old address to its new page in ONE 301', async () => {
    MAP['/product/tommy-hilfiger-mens-dark-green-dial-rubber-belt-1792121'] = '/product/tommy-hilfiger-watch-for-men-1792121'
    stubCore()
    for (const tail of ['/%22%22', '/""', '%22%22', '/%E2%80%9D%E2%80%9D', "/''"]) {
      const r = await run(`https://www.brandfashionegy.com/product/tommy-hilfiger-mens-dark-green-dial-rubber-belt-1792121${tail}`)
      expect(r.status).toBe(301)
      expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/product/tommy-hilfiger-watch-for-men-1792121')
    }
  })

  it('sends a current page with stray quotes to the clean path, and leaves an ordinary page alone', async () => {
    stubCore()
    const r = await run('https://www.brandfashionegy.com/product/new-slug/%22%22')
    expect(r.status).toBe(301)
    expect(r.headers.get('location')).toBe('https://www.brandfashionegy.com/product/new-slug')
    asked.length = 0
    const plain = await run('https://www.brandfashionegy.com/product/new-slug')
    expect(plain.status).not.toBe(301)
    expect(asked).toEqual([])
  })
})
