import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { coreRead, isDefiniteMiss, keyType, CoreUnavailableError, MISS, HOLD, __resetCoreRead } from '../src/lib/coreRead'

/*
 * ONLY CORE SAYS "NO SUCH PRODUCT", AND EVERY FAILURE LEAVES ONE READABLE LINE (2026-12-06, P1 + item 13). A TWIN.
 *
 * The Tissot 404s of 6 Dec: three fast answers that each said 404 - and nothing in any log said who said it or why.
 * Core answers every /api/* error as JSON; a 404 that is not JSON (the API host's allow-list, the hosting edge) is a
 * failure, never a verdict. And a failed read of core writes one line: time, endpoint type, status, duration, what was
 * served - never the slug, the query or an address.
 */

const json = (status) => Object.assign(new Error(String(status)), { response: { status, headers: { 'content-type': 'application/json; charset=utf-8' } } })
const html = (status) => Object.assign(new Error(String(status)), { response: { status, headers: { 'content-type': 'text/html; charset=iso-8859-1' } } })
const axiosLike = (status, type) => {
  const headers = new Map([['content-type', type]])
  return Object.assign(new Error(String(status)), { response: { status, headers: { get: (n) => headers.get(n.toLowerCase()) ?? null } } })
}

describe("core's verdict", () => {
  beforeEach(() => {
    __resetCoreRead()
    vi.useFakeTimers()
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
  })

  it('is a JSON 404 or 422 from core, and nothing else', () => {
    expect(isDefiniteMiss(json(404))).toBe(true)
    expect(isDefiniteMiss(json(422))).toBe(true)
    expect(isDefiniteMiss(axiosLike(404, 'application/json'))).toBe(true)
    // an HTML 404 from in front of core, a 404 with no type, other statuses: not a verdict
    expect(isDefiniteMiss(html(404))).toBe(false)
    expect(isDefiniteMiss(axiosLike(404, 'text/html'))).toBe(false)
    expect(isDefiniteMiss(Object.assign(new Error('404'), { response: { status: 404 } }))).toBe(false)
    expect(isDefiniteMiss(json(429))).toBe(false)
    expect(isDefiniteMiss(json(500))).toBe(false)
    expect(isDefiniteMiss({ code: 'ECONNRESET' })).toBe(false)
  })

  it('an HTML 404 is retried and then served from the last good copy, never a miss', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => {})
    const load = vi.fn().mockResolvedValueOnce({ price: 100 }).mockRejectedValue(html(404))
    expect(await coreRead('v2:product:tissot-prs-516', load)).toEqual({ price: 100 })
    const p = coreRead('v2:product:tissot-prs-516', load)
    await vi.runAllTimersAsync()
    expect(await p).toEqual({ price: 100 })
    expect(load).toHaveBeenCalledTimes(3) // the first read, then two tries
  })

  it('an HTML 404 with no copy is CoreUnavailableError (a 5xx page), not MISS', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => {})
    const p = coreRead('v2:product:tissot-prs-516', vi.fn().mockRejectedValue(html(404)), HOLD.product)
    p.catch(() => {})
    await vi.runAllTimersAsync()
    await expect(p).rejects.toBeInstanceOf(CoreUnavailableError)
  })

  it('a JSON 404 is MISS at once, with no retry and no failure line', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    const load = vi.fn().mockRejectedValue(json(404))
    expect(await coreRead('v2:product:no-such', load)).toBe(MISS)
    expect(load).toHaveBeenCalledTimes(1)
    expect(warn).not.toHaveBeenCalled()
  })
})

describe('the failure line', () => {
  beforeEach(() => {
    __resetCoreRead()
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-06T09:54:12.000Z'))
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
  })

  it('names the endpoint type, never what was asked for', () => {
    expect(keyType('v2:product:tissot-prs-516-tis032')).toBe('v2:product')
    expect(keyType('v2:redirect:/product/x')).toBe('v2:redirect')
    expect(keyType('listing:brand=12&q=rolex')).toBe('listing')
    expect(keyType('byname:Tissot PRS 516')).toBe('byname')
    expect(keyType('product:tissot-prs-516')).toBe('product')
    expect(keyType('home')).toBe('home')
  })

  it('is one line per failed read: UTC time, type, status, duration, what was served - no slug', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    const p = coreRead('v2:product:tissot-prs-516-tis032', vi.fn().mockRejectedValue(json(429)))
    p.catch(() => {})
    await vi.runAllTimersAsync()
    await expect(p).rejects.toThrow('core unavailable for v2:product: 429')
    expect(warn).toHaveBeenCalledTimes(1)
    const line = String(warn.mock.calls[0][0])
    expect(line).toMatch(/^\[core-failure\] 2026-12-06T09:54:12\.\d{3}Z type=v2:product status=429 ms=\d+ served=none$/)
    expect(line).not.toContain('tissot')
    // a second read inside the 5-second failure hold asks nothing and writes nothing
    const again = coreRead('v2:product:tissot-prs-516-tis032', vi.fn())
    again.catch(() => {})
    await expect(again).rejects.toBeInstanceOf(CoreUnavailableError)
    expect(warn).toHaveBeenCalledTimes(1)
  })

  it('says served=last-good when the page got the last good copy, and a network code when there was no answer', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    const load = vi.fn().mockResolvedValueOnce('kept').mockRejectedValue({ code: 'ECONNREFUSED' })
    await coreRead('home', load)
    const p = coreRead('home', load)
    await vi.runAllTimersAsync()
    expect(await p).toBe('kept')
    expect(String(warn.mock.calls[0][0])).toMatch(/ type=home status=ECONNREFUSED ms=\d+ served=last-good$/)
  })

  it('keeps the slug out of the error object a page logs', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => {})
    const p = coreRead('v2:product:tissot-prs-516-tis032', vi.fn().mockRejectedValue(json(503)))
    p.catch(() => {})
    await vi.runAllTimersAsync()
    const err = await p.catch((e) => e)
    expect(err.type).toBe('v2:product')
    expect(JSON.stringify({ ...err, message: err.message })).not.toContain('tissot')
  })
})
