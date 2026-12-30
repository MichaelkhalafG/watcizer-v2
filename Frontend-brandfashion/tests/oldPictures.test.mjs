import { describe, expect, it } from 'vitest'
import { NextRequest } from 'next/server'
import { knownOldPicture } from '../src/lib/oldPictures'
import { middleware } from '../middleware'

// B3 (29 Dec 2026): an old picture with no new address is 410 without a question to core; one with a new address is asked.
const ask = (path) => middleware(new NextRequest(`https://brandfashionegy.com${path}`, { headers: { host: 'brandfashionegy.com' } }))

describe('old WordPress addresses', () => {
  it('knows a mapped picture and the copies WordPress made of it, in any case or encoding', () => {
    for (const p of ['NF5053-RG-BE-1.jpg', 'NF5053-RG-BE-1-300x300.jpg', 'NF5053-RG-BE-1-scaled.jpg', 'NF5053-RG-BE-1.jpg.webp', 'NF5053-RG-BE-1-e1712345678-150x150.webp', 'nf5053-rg-be-1.JPG', 'NF5053%2DRG-BE-1.jpg'])
      expect(knownOldPicture(`/wp-content/uploads/2025/05/${p}`), p).toBe(true)
  })

  it('answers 410 at once, without asking core, for the pictures and pages nobody kept', async () => {
    const real = globalThis.fetch
    let asked = 0
    globalThis.fetch = async () => {
      asked++
      return new Response('{}', { status: 404 })
    }
    try {
      for (const p of [
        '/wp-content/uploads/2026/01/WhatsApp-Image-2026-01-12-at-3.53.29-PM-1.jpeg',
        '/wp-content/uploads/2026/10/Luxury-Black-Friday-Fashion-Showcase-2.png',
        '/wp-content/themes/x/style.css',
        '/wishlist/WOOSW',
        '/ar/wishlist/WOOSW',
        '/wishlist/ABC?add-to-cart=1',
      ])
        expect((await ask(p)).status, p).toBe(410)
      expect(asked).toBe(0)
    } finally {
      globalThis.fetch = real
    }
  })

  it('the null product is a plain 404 in both languages; a real product goes on to its page', async () => {
    for (const p of ['/product/null', '/ar/product/null', '/product/undefined']) expect((await ask(p)).status, p).toBe(404)
    expect((await ask('/product/nullarbor-watch')).status).toBe(200)
  })
})
