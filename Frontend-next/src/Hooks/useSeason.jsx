'use client'

import { createContext, useContext, useMemo } from 'react'

// THE SEASON, FOR CLIENT COMPONENTS (the Christmas release, 2026-11-29). A TWIN.
//
// The root layout reads the season that is on now (src/lib/serverSeason.js) and what its layer draws
// (src/lib/serverSeasonLayer.js) and hands both to <Providers>; a client component asks here whether to draw its
// seasonal part. null = no season: the component draws what it always drew.
// The value is the one the server rendered with, so the first client render agrees with the HTML (no flash, no
// hydration mismatch); it does not change while the page is open.
//
// THE LAYER (useSeasonLayer) is a plain object, the same on the server and in the browser:
//   season     'xmas'
//   copy       the season's words in the page's language (each shop's src/season/copy.js)
//   addon      the shop's first active cart add-on { id, name: {en, ar}, price }, or null
//   pickIds    the ids of the team's gift picks that are on sale now
//   guide      true while the gift guide has a tile to show (the menu's "Gift guide" item needs a section to go to)

const SeasonContext = createContext(null)

export function SeasonProvider({ season = null, layer = null, children }) {
  const value = useMemo(() => (season ? { pickIds: [], addon: null, guide: false, copy: {}, ...(layer || {}), season } : null), [season, layer])
  return <SeasonContext.Provider value={value}>{children}</SeasonContext.Provider>
}

/** 'xmas' while that season is on for this shop, else null */
export function useSeason() {
  return useContext(SeasonContext)?.season || null
}

/** what the season's layer draws (see the head of this file) while a season is on, else null */
export function useSeasonLayer() {
  return useContext(SeasonContext)
}

/** whether the team flagged this product as a gift pick; always false with no season */
export function isGiftPick(layer, productId) {
  return !!layer && productId != null && layer.pickIds.includes(Number(productId))
}
