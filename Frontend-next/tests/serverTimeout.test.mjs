import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

/*
 * HOW LONG THE SHOP WAITS FOR CORE (2026-12-04). A TWIN.
 *
 * Measured in a local load: with a 5 second limit, a core that was only SLOW around a catalog:warm run (answers in 5
 * to 12 seconds for about ten seconds) became 17 to 35 error pages in that minute; with 15 seconds, none. The file is
 * read as text: importing it would build a client from this machine's environment.
 */
const source = readFileSync(fileURLToPath(new URL('../src/lib/serverFetch.js', import.meta.url)), 'utf8')

describe('the wait for core', () => {
  it('is at least 15 seconds and at most 20: slow is not down, and a page must still end', () => {
    const ms = Number(source.match(/export const SERVER_TIMEOUT_MS = (\d+)/)?.[1])
    expect(ms).toBeGreaterThanOrEqual(15000)
    expect(ms).toBeLessThanOrEqual(20000)
  })

  it('is the limit the client is made with, and no other number is written beside it', () => {
    expect(source).toMatch(/axios\.create\(\{ baseURL, timeout: SERVER_TIMEOUT_MS \}\)/)
    expect(source).not.toMatch(/timeout: \d/)
  })
})
