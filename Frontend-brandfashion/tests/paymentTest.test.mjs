import { beforeEach, describe, expect, it, vi } from 'vitest'
import { TRUST_PAGES } from '../src/content/trustPages.js'

/*
 * THE TEST CHECKOUT's pass on this shop (30 Dec 2026, src/lib/paymentTest.js): taken out of the address at once, held for
 * this tab, sent with two requests only. Every customer's page (no pass) is untouched.
 */
const use = vi.fn()
vi.mock('../src/Context/api', () => ({ default: { interceptors: { request: { use } } } }))

const PASS = 'ab'.repeat(24)
const store = new Map()
let replaced

function page(hash) {
  replaced = null
  globalThis.window = {
    location: { hash, pathname: '/en/checkout', search: '?a=1' },
    history: { state: { k: 1 }, replaceState: (_s, _t, url) => { replaced = url } },
    sessionStorage: { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v), removeItem: (k) => store.delete(k) },
    crypto: globalThis.crypto,
  }
}

const load = async () => { vi.resetModules(); return import('../src/lib/paymentTest.js') }
const send = (mod, url) => mod.withPaymentTest({ url, headers: {} }).headers['X-Payment-Test']

beforeEach(() => { store.clear(); use.mockClear() })

describe('the test checkout pass', () => {
  it('is taken out of the address at once and sent only with the methods list and the order', async () => {
    page('#paytest=' + PASS)
    const mod = await load()
    expect(replaced).toBe('/en/checkout?a=1')
    expect(use).toHaveBeenCalledTimes(1)
    const sent = send(mod, 'v2/brandfashion/payment-methods')
    expect(sent).toMatch(new RegExp('^' + PASS + '\\.[a-f0-9]{48}$'))
    expect(send(mod, '/v2/brandfashion/orders')).toBe(sent)
    expect(send(mod, 'v2/brandfashion/payment-methods?locale=en')).toBe(sent)
    for (const url of ['v2/brandfashion/cart', 'v2/brandfashion/orders/5', 'v2/brandfashion/me/orders', 'https://other.example/x', undefined]) {
      expect(send(mod, url)).toBeUndefined()
    }
  })

  it('leaves a customer\'s page alone', async () => {
    for (const hash of ['', '#top', '#paytest=', '#paytest=zz', '#paytest=' + PASS + '0']) {
      page(hash)
      const mod = await load()
      expect(replaced).toBeNull()
      expect(mod.paymentTestPass()).toBeNull()
      expect(send(mod, 'v2/brandfashion/orders')).toBeUndefined()
    }
    expect(store.size).toBe(0)
  })

  it('ends after an hour, and survives a browser without storage', async () => {
    page('#paytest=' + PASS)
    const mod = await load()
    const now = Date.now()
    vi.spyOn(Date, 'now').mockReturnValue(now + 61 * 60 * 1000)
    expect(mod.paymentTestPass()).toBeNull()
    expect(store.size).toBe(0)
    vi.restoreAllMocks()
    page('#paytest=' + PASS)
    globalThis.window.sessionStorage = { getItem() { throw new Error('no') }, setItem() { throw new Error('no') } }
    const bare = await load()
    expect(send(bare, 'v2/brandfashion/orders')).toBeUndefined()
  })
})

describe('the trust pages', () => {
  it('name both payment providers in the privacy page and the terms, in both languages', () => {
    for (const key of ['privacy', 'terms']) {
      for (const lang of ['en', 'ar']) {
        const text = JSON.stringify(TRUST_PAGES[key][lang])
        expect(text, `${key} ${lang}`).toContain('Paymob')
        // never one provider without the other in the same line
        for (const line of text.split('","')) expect(line.includes('Paymob'), line).toBe(line.includes('MyFatoorah'))
      }
    }
  })
})
