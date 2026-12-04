import { createRequire } from 'node:module'
import { readFileSync } from 'node:fs'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

// THE SEASON (the Christmas release, 2026-11-29). A TWIN. Which season the server render uses, where it comes from, and
// that the page cache and the render share ONE record - so a page rendered for a new stamp carries that stamp's season.

vi.mock('../src/lib/serverFetch', () => ({ default: { get: async () => ({ data: { data: { season: 'none' } } }) } }))

const { SEASONS, SEASON_GLOBAL, cleanSeason } = await import('../src/lib/season.js')
const { getServerSeason, seasonState } = await import('../src/lib/serverSeason.js')
const require = createRequire(import.meta.url)
const Handler = require('../cache-handler.js')

let clock
let answer
let asked
beforeEach(() => {
  delete globalThis[SEASON_GLOBAL]
  clock = 5_000_000
  answer = 'xmas'
  asked = 0
  seasonState.now = () => clock
  seasonState.ask = async () => {
    asked++
    if (answer instanceof Error) throw answer
    return answer
  }
  seasonState.inflight = null
})
afterEach(() => {
  delete globalThis[SEASON_GLOBAL]
})

describe('the seasons this app draws', () => {
  it('knows xmas, and treats none, an unknown season and anything that is not a word as no season', () => {
    expect(SEASONS).toEqual(['xmas'])
    expect(cleanSeason('xmas')).toBe('xmas')
    for (const v of ['none', 'easter', '', null, undefined, 1, {}, ['xmas']]) expect(cleanSeason(v)).toBe(null)
  })
})

describe('the season of a server render', () => {
  it('asks core once, then answers from the record while it is fresh', async () => {
    expect(await getServerSeason()).toBe('xmas')
    expect(asked).toBe(1)
    clock += 9_999
    expect(await getServerSeason()).toBe('xmas')
    expect(asked).toBe(1)
  })

  it('asks again before answering once the record is ten seconds old, so a switch is never rendered late', async () => {
    expect(await getServerSeason()).toBe('xmas')
    answer = 'none'
    clock += 10_000
    expect(await getServerSeason()).toBe(null)
    expect(asked).toBe(2)
  })

  it('keeps the last answer while core cannot be asked, and is no season when core never answered', async () => {
    answer = new Error('core is down')
    expect(await getServerSeason()).toBe(null)
    answer = 'xmas'
    clock += 10_000
    expect(await getServerSeason()).toBe('xmas')
    answer = new Error('core is down')
    clock += 60_000
    expect(await getServerSeason()).toBe('xmas')
  })

  it('marks a render that core never told the season, and only that one (2026-12-05)', async () => {
    delete globalThis.__wzSeasonUnknownAt
    answer = new Error('core is slow to give its first answer')
    expect(await getServerSeason()).toBe(null)
    expect(globalThis.__wzSeasonUnknownAt).toBe(clock)
    delete globalThis.__wzSeasonUnknownAt
    answer = 'xmas'
    clock += 10_000
    expect(await getServerSeason()).toBe('xmas')
    answer = new Error('core is down')
    clock += 60_000
    // the last answer stands: this render knows its season, so it is not marked
    expect(await getServerSeason()).toBe('xmas')
    expect(globalThis.__wzSeasonUnknownAt).toBeUndefined()
  })

  it('makes one request for renders that arrive together', async () => {
    const all = await Promise.all([getServerSeason(), getServerSeason(), getServerSeason()])
    expect(all).toEqual(['xmas', 'xmas', 'xmas'])
    expect(asked).toBe(1)
  })

  it('is no season for a season core names that this app does not draw', async () => {
    answer = 'easter'
    expect(await getServerSeason()).toBe(null)
  })
})

describe('one record for the page cache and the render', () => {
  it('writes the record under the name the render reads, in both files', () => {
    const handler = readFileSync(new URL('../cache-handler.js', import.meta.url), 'utf8')
    expect(handler).toContain(`const SEASON_GLOBAL = '${SEASON_GLOBAL}'`)
  })

  it('records the season of the stamp answer the page cache just took, and the render uses it without asking', async () => {
    const { state, recordSeason } = Handler.__test
    expect(typeof recordSeason).toBe('function')
    state.now = () => clock
    recordSeason('xmas')
    answer = 'none' // the render must not need to ask: the page cache's answer is fresh
    expect(await getServerSeason()).toBe('xmas')
    expect(asked).toBe(0)
    recordSeason('none')
    expect(await getServerSeason()).toBe(null)
    recordSeason(undefined) // an older core's answer has no season: nothing is recorded over what is there
    expect(globalThis[SEASON_GLOBAL].season).toBe('none')
    state.now = () => Date.now()
  })
})
