import { beforeEach, describe, expect, it } from 'vitest'
import { coreRead, CoreUnavailableError, __coreReadKept, __resetCoreRead } from '../src/lib/coreRead'

/*
 * THE LAST GOOD COPIES ARE CAPPED BY SIZE AS WELL AS BY COUNT (2026-12-04). A TWIN.
 *
 * Measured in a Brand Fashion process after a 32-minute local load: the 2000 copies the count allowed were 193 MB of
 * live heap. Now the oldest copies go once the kept JSON passes the size cap; the newest copy is always kept.
 */

const MB = 1024 * 1024
const big = (mb) => ({ text: 'x'.repeat(mb * MB) })
const down = () => Promise.reject(Object.assign(new Error('down'), { code: 'ECONNABORTED' }))

describe('the last good copies', () => {
  beforeEach(() => __resetCoreRead())

  it('stay under the size cap: the oldest go first', async () => {
    const { maxBytes } = __coreReadKept()
    const each = 8
    const count = Math.ceil(maxBytes / (each * MB)) + 2
    for (let i = 0; i < count; i++) await coreRead(`k${i}`, () => Promise.resolve(big(each)))
    const kept = __coreReadKept()
    expect(kept.bytes).toBeLessThanOrEqual(maxBytes)
    expect(kept.entries).toBeLessThan(count)
    // the newest is still the fallback when core is down; the oldest is gone
    expect((await coreRead(`k${count - 1}`, down)).text.length).toBe(each * MB)
    await expect(coreRead('k0', down)).rejects.toBeInstanceOf(CoreUnavailableError)
  })

  it('counts a copy once when it is read again, and nothing after a definite miss', async () => {
    await coreRead('a', () => Promise.resolve(big(1)))
    const once = __coreReadKept().bytes
    await coreRead('a', () => Promise.resolve(big(1)))
    expect(__coreReadKept()).toMatchObject({ entries: 1, bytes: once })
    await coreRead('a', () => Promise.reject({ response: { status: 404, headers: { 'content-type': 'application/json' } } }))
    expect(__coreReadKept()).toMatchObject({ entries: 0, bytes: 0 })
  })

  it('keeps the newest copy even when it is larger than the cap on its own', async () => {
    const { maxBytes } = __coreReadKept()
    await coreRead('small', () => Promise.resolve(big(1)))
    await coreRead('huge', () => Promise.resolve(big(maxBytes / MB + 1)))
    expect(__coreReadKept().entries).toBe(1)
    expect((await coreRead('huge', down)).text.length).toBe(maxBytes + MB)
  })
})
