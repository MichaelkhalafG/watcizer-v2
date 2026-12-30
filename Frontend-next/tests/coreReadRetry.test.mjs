import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { coreRead, __resetCoreRead } from '../src/lib/coreRead'

/*
 * THE ONE RETRY (W2, 29 Dec 2026). A TWIN. A refused read or a 5xx is asked once more after a random 300-900 ms; a read
 * that timed out is not asked again, because core is still at work on the first one.
 */
const status = (n) => Object.assign(new Error(String(n)), { response: { status: n } })
const code = (c) => Object.assign(new Error(c), { code: c })

describe('coreRead: the one retry', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    __resetCoreRead()
    vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
  })

  it.each([['ECONNABORTED'], ['ETIMEDOUT']])('does not ask again after a timeout (%s)', async (c) => {
    const load = vi.fn().mockRejectedValue(code(c))
    const read = expect(coreRead(`t:${c}`, load)).rejects.toThrow('core unavailable')
    await vi.runAllTimersAsync()
    await read
    expect(load).toHaveBeenCalledTimes(1)
  })

  it('gives the last good copy after a timeout', async () => {
    const load = vi.fn().mockResolvedValueOnce('good').mockRejectedValue(code('ECONNABORTED'))
    await coreRead('t:copy', load)
    expect(await coreRead('t:copy', load)).toBe('good')
    expect(load).toHaveBeenCalledTimes(2)
  })

  it.each([
    [0, 300],
    [0.9999, 900],
  ])('asks a refused read or a 5xx once more, after 300 to 900 ms (random %s)', async (random, ms) => {
    vi.spyOn(Math, 'random').mockReturnValue(random)
    const load = vi.fn().mockRejectedValueOnce(status(503)).mockResolvedValueOnce('ok')
    const read = coreRead(`r:${ms}`, load)
    await vi.advanceTimersByTimeAsync(ms - 1)
    expect(load).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    expect(await read).toBe('ok')
    expect(load).toHaveBeenCalledTimes(2)
  })
})
