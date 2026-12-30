import { describe, expect, it } from 'vitest'
import { NextRequest } from 'next/server'
import { middleware } from '../middleware'

// B1 (29 Dec 2026): /product/null is a plain 404, never a page; a real product goes on to its page.
const ask = (path) => middleware(new NextRequest(`https://watchizereg.com${path}`, { headers: { host: 'watchizereg.com' } }))

describe('the null product', () => {
  it('is a plain 404 in both languages', async () => {
    for (const p of ['/product/null', '/ar/product/null', '/product/undefined', '/product/null/']) expect((await ask(p)).status, p).toBe(404)
    expect((await ask('/product/nullarbor-watch')).status).toBe(200)
  })
})
