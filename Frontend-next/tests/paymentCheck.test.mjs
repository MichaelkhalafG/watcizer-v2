// The page that waits for a payment (2 Jan 2027): when it asks, when it stops, and what it does with each answer.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { askPaid, MAX_CHECKS, pauseAfter, watchPayment } from '../src/lib/paymentCheck'

const page = () => {
  const heard = new Set()
  return {
    hidden: false,
    heard,
    addEventListener: (_, f) => heard.add(f),
    removeEventListener: (_, f) => heard.delete(f),
    show(hidden) {
      this.hidden = hidden
      heard.forEach((f) => f())
    },
  }
}

describe('watchPayment', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('asks at once, every 5 seconds for a minute, every 15 up to 5 minutes, then stops: 29 questions', async () => {
    const at = []
    const start = Date.now()
    const doc = page()
    watchPayment('t', () => at.push('paid'), { ask: async () => (at.push((Date.now() - start) / 1000), false), doc })
    await vi.advanceTimersByTimeAsync(3600 * 1000)
    expect(at).toEqual([...Array.from({ length: 13 }, (_, i) => i * 5), ...Array.from({ length: 16 }, (_, i) => 75 + i * 15)])
    expect(at).toHaveLength(MAX_CHECKS)
    expect(at.at(-1)).toBe(300)
    expect(pauseAfter(MAX_CHECKS)).toBe(null)
    expect(doc.heard.size).toBe(0)
  })

  it('stops at the first yes, and says it once', async () => {
    const answers = [false, false, true, true]
    const ask = vi.fn(async () => answers.shift())
    const paid = vi.fn()
    watchPayment('t', paid, { ask, doc: page() })
    await vi.advanceTimersByTimeAsync(600 * 1000)
    expect(ask).toHaveBeenCalledTimes(3)
    expect(paid).toHaveBeenCalledTimes(1)
  })

  it('asks nothing while the tab is hidden, and at once when it is seen again', async () => {
    const doc = page()
    const ask = vi.fn(async () => false)
    watchPayment('t', () => {}, { ask, doc })
    await vi.advanceTimersByTimeAsync(0)
    doc.show(true)
    await vi.advanceTimersByTimeAsync(600 * 1000)
    expect(ask).toHaveBeenCalledTimes(1)
    doc.show(false)
    await vi.advanceTimersByTimeAsync(0)
    expect(ask).toHaveBeenCalledTimes(2)
  })

  it('stops when the page is left, also with a question in the air, and when core knows no such ticket', async () => {
    const paid = vi.fn()
    let answer
    const stop = watchPayment('t', paid, { ask: () => new Promise((r) => (answer = r)), doc: page() })
    stop()
    answer(true)
    await vi.advanceTimersByTimeAsync(60 * 1000)
    expect(paid).not.toHaveBeenCalled()

    const gone = vi.fn(async () => null)
    watchPayment('t', paid, { ask: gone, doc: page() })
    await vi.advanceTimersByTimeAsync(600 * 1000)
    expect(gone).toHaveBeenCalledTimes(1)
  })
})

describe('askPaid', () => {
  const answer = (status, body) => async (url, init) => ({ status, ok: status < 400, json: async () => body, url, init })
  it('reads yes, no, no ticket, and takes every fault for "not yet"', async () => {
    expect(await askPaid('t', { fetcher: answer(200, { data: { paid: true } }) })).toBe(true)
    expect(await askPaid('t', { fetcher: answer(200, { data: { paid: false } }) })).toBe(false)
    expect(await askPaid('t', { fetcher: answer(200, { data: { paid: 1 } }) })).toBe(false)
    expect(await askPaid('t', { fetcher: answer(404, {}) })).toBe(null)
    expect(await askPaid('t', { fetcher: answer(503, {}) })).toBe(false)
    expect(await askPaid('t', { fetcher: async () => Promise.reject(new Error('offline')) })).toBe(false)
  })

  it('asks our own API only, with no header that would cost a second request', async () => {
    const fetcher = vi.fn(answer(200, { data: { paid: false } }))
    await askPaid('a-1-e-x-f', { fetcher })
    expect(fetcher.mock.calls[0][0]).toMatch(/\/v2\/[a-z]+\/orders\/a-1-e-x-f\/payment$/)
    expect(fetcher.mock.calls[0][1].headers).toBeUndefined()
  })
})
