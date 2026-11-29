'use client'

import { createContext, useContext } from 'react'

// THE SEASON, FOR CLIENT COMPONENTS (the Christmas release, 2026-11-29). A TWIN.
//
// The root layout reads the season that is on now (src/lib/serverSeason.js) and hands it to <Providers>; a client
// component asks here whether to draw its seasonal part. null = no season: the component draws what it always drew.
// The value is the one the server rendered with, so the first client render agrees with the HTML (no flash, no
// hydration mismatch); it does not change while the page is open.

const SeasonContext = createContext(null)

export function SeasonProvider({ season = null, children }) {
  return <SeasonContext.Provider value={season || null}>{children}</SeasonContext.Provider>
}

/** 'xmas' while that season is on for this shop, else null */
export function useSeason() {
  return useContext(SeasonContext)
}
