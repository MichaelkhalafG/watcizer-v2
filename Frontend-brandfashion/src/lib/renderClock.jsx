'use client'
import { createContext, useContext } from 'react'

// THE PAGE'S OWN CLOCK (2026-11-28, Michael's M3). Brand Fashion only, not a twin. A card says "New" for a product
// created within NEW_WINDOW_MS (src/lib/cardData.js), measured from NOW - and a CACHED page's HTML was rendered up to
// five minutes before the browser renders it again. For a product that crossed the line in between, the browser drew
// the card without the badge the HTML had: a hydration mismatch (React error #418, measured on the cached home), and
// React then renders the whole page again in the browser (Lighthouse: TBT 520 -> 878 ms). The root layout hands its
// render time down here, and the cards measure from it, so the browser's first render is the HTML's; a badge is then
// at most as old as the page.
const Clock = createContext(null)

export function RenderClock({ now, children }) {
  return <Clock.Provider value={now}>{children}</Clock.Provider>
}

// without a RenderClock above (none today: the root layout always sets one) the time this module was loaded
const LOADED_AT = Date.now()

/** the time the page was rendered at (the server's) */
export function useRenderNow() {
  const now = useContext(Clock)
  return typeof now === 'number' ? now : LOADED_AT
}
