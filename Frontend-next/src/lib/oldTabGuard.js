// THE OLD-TAB GUARD (2026-12-06, Michael's 5; P3 of 5 Dec). A TWIN, called first by both shops' middleware.js.
//
// A tab opened before a Next major upgrade keeps its old client, which sends the router-state header in the OLD shape
// (15.5: a dynamic segment as a 3-tuple, a boolean root flag). Next 16 cannot read it and answers the RSC request with a
// 500 before any render ("The router state header was sent but could not be parsed."). The old client already turns any
// non-flight answer into a full page load, so the visitor gets the page anyway - the cost was a 500 in the log for every
// click from an old tab.
//
// THE GUARD: an RSC request whose router-state header THIS build cannot read gets a plain, empty, no-store 200 that is
// NOT a flight answer (text/plain): the old client does its full page load at once, without a 500. The verdict is Next's
// own validator - the very function the render calls - so the guard and the render can never disagree, and the next
// upgrade's shape is covered with no change here. A request without the header, or one this build reads, is untouched.
import { parseAndValidateFlightRouterState } from 'next/dist/server/app-render/parse-and-validate-flight-router-state'

export const ROUTER_STATE_HEADER = 'next-router-state-tree'

/** whether this request is an RSC request carrying a router state this build cannot read */
export function unreadableRouterState(headers, validate = parseAndValidateFlightRouterState) {
  try {
    if (headers.get('rsc') !== '1') return false
    const state = headers.get(ROUTER_STATE_HEADER)
    if (state === null || typeof validate !== 'function') return false
    try {
      validate(state)
      return false
    } catch {
      return true
    }
  } catch {
    return false // never stand between a visitor and the page because of the guard itself
  }
}

/** the answer an old tab gets: not a flight answer, so its client loads the page in full */
export function oldTabAnswer() {
  return new Response('', {
    status: 200,
    headers: { 'Content-Type': 'text/plain; charset=utf-8', 'Cache-Control': 'private, no-store', 'X-Wz-Old-Tab': '1' },
  })
}
