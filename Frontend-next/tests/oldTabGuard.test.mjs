import { describe, expect, it } from 'vitest'
import { oldTabAnswer, unreadableRouterState } from '../src/lib/oldTabGuard.js'

// THE OLD-TAB GUARD (Michael's 5, 2026-12-06; P3 of 5 Dec). A TWIN. Next's OWN validator (the function the render calls)
// on both shapes of the router-state header: the 15.5 one an old tab sends, and the one this build's client sends.

const enc = (state) => encodeURIComponent(JSON.stringify(state))
// a product page under [lang], as a 15.5 client describes it: the dynamic segment a 3-tuple, the root flag a boolean
const OLD = enc(['', { children: [['lang', 'en', 'd'], { children: ['product', { children: [['slug', 'x', 'd'], { children: ['__PAGE__', {}] }] }] }] }, null, null, true])
// the same page as this build's client describes it: 4-tuples (static siblings), a numeric flag
const NEW = enc(['', { children: [['lang', 'en', 'd', null], { children: ['product', { children: [['slug', 'x', 'd', null], { children: ['__PAGE__', {}] }] }] }] }, null, null, 0])
const headers = (h) => new Headers(h)

describe('the old-tab guard', () => {
  it('catches an RSC request from an old tab (the 15.5 shape)', () => {
    expect(unreadableRouterState(headers({ rsc: '1', 'next-router-state-tree': OLD }))).toBe(true)
  })

  it('leaves this build\'s own RSC requests, plain page loads and garbage-free requests alone', () => {
    expect(unreadableRouterState(headers({ rsc: '1', 'next-router-state-tree': NEW }))).toBe(false)
    expect(unreadableRouterState(headers({ rsc: '1' }))).toBe(false) // no router state: Next renders from the root
    expect(unreadableRouterState(headers({ 'next-router-state-tree': OLD }))).toBe(false) // not an RSC request
    expect(unreadableRouterState(headers({}))).toBe(false)
  })

  it('treats a header the validator cannot read at all as an old tab too (the render would 500 on it)', () => {
    expect(unreadableRouterState(headers({ rsc: '1', 'next-router-state-tree': '%E0%A4%A' }))).toBe(true)
    expect(unreadableRouterState(headers({ rsc: '1', 'next-router-state-tree': enc({ not: 'a tuple' }) }))).toBe(true)
  })

  it('never stands in the way when it cannot judge', () => {
    expect(unreadableRouterState(headers({ rsc: '1', 'next-router-state-tree': OLD }), null)).toBe(false)
    expect(unreadableRouterState(null)).toBe(false)
  })

  it('answers an old tab with an empty, no-store 200 that is NOT a flight answer (its client loads the page in full)', async () => {
    const r = oldTabAnswer()
    expect([r.status, r.headers.get('content-type'), r.headers.get('cache-control'), await r.text()])
      .toEqual([200, 'text/plain; charset=utf-8', 'private, no-store', ''])
    expect(r.headers.get('content-type').startsWith('text/x-component')).toBe(false)
  })
})
