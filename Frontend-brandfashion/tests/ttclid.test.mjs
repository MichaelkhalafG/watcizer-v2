import { afterEach, expect, it, vi } from 'vitest'

// TikTok's click id (2026-11-28, src/lib/ttclid.js): read from the landing URL only, kept 7 days, sent with the cart and
// the order - on WATCHIZER only; Brand Fashion's copy of the helper does nothing. A TWIN.

const fakeWindow = (search) => {
  const store = new Map()
  return {
    location: { search },
    localStorage: { getItem: (k) => (store.has(k) ? store.get(k) : null), setItem: (k, v) => store.set(k, String(v)) },
  }
}

const load = async (code) => {
  vi.resetModules()
  process.env.NEXT_PUBLIC_STOREFRONT_CODE = code
  return import('../src/lib/ttclid.js')
}

afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
  delete process.env.NEXT_PUBLIC_STOREFRONT_CODE
})

it('keeps a ttclid from the address on Watchizer and sends it for 7 days, then no more', async () => {
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2026-11-28T10:00:00Z'))
  const w = fakeWindow('?utm_source=tiktok&ttclid=E.C.P.abc123-XYZ_9')
  vi.stubGlobal('window', w)
  const { rememberTtclid, ttclidField } = await load('watchizer')
  expect(ttclidField()).toEqual({})
  rememberTtclid()
  expect(ttclidField()).toEqual({ ttclid: 'E.C.P.abc123-XYZ_9' })
  // a later page without one keeps the kept one
  w.location.search = '?page=2'
  rememberTtclid()
  expect(ttclidField()).toEqual({ ttclid: 'E.C.P.abc123-XYZ_9' })
  vi.setSystemTime(new Date('2026-12-05T10:00:01Z'))
  expect(ttclidField()).toEqual({})
})

it('ignores a value that is not a click id', async () => {
  vi.stubGlobal('window', fakeWindow('?ttclid=%3Cscript%3E'))
  const { rememberTtclid, ttclidField } = await load('watchizer')
  rememberTtclid()
  expect(ttclidField()).toEqual({})
})

it('does nothing on Brand Fashion', async () => {
  vi.stubGlobal('window', fakeWindow('?ttclid=E.C.P.abc123-XYZ_9'))
  const { rememberTtclid, ttclidField } = await load('brandfashion')
  rememberTtclid()
  expect(ttclidField()).toEqual({})
})
