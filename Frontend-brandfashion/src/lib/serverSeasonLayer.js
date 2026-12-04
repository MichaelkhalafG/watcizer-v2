import serverHttp from './serverFetch'
import { STOREFRONT_CODE } from './env'
import { SEASON_GLOBAL, SEASON_UNKNOWN_GLOBAL } from './season'
import { seasonCopy } from '../season/copy'

// WHAT THE SEASON'S LAYER DRAWS, FOR THE SERVER RENDER (the Christmas release, 2026-11-29). A TWIN. Server only.
//
// Asked ONLY while a season is on: with none this file makes no request and answers null. It is core's
// GET /api/v2/{shop}/season (the season's end, the shop's first cart add-on, the gift guide's tiles, the gift picks)
// joined with the season's words for the page's language (each shop's src/season/copy.js).
//
// HELD FOR THE STAMP IT WAS READ UNDER. Every write behind that answer (a tile, a pick, an add-on, the season) flushes
// the shop at core, which changes the stamp; the page cache and serverSeason.js record each stamp answer in the
// process (the same record as the season). So one answer serves every render under that stamp, and a page rendered
// again after a write is rendered from a fresh one. With no stamp on record yet the answer is held for FRESH_MS.
// Core slow or down: the last answer stands; nothing ever answered: the layer draws its words and art, with no
// tiles, no picks and no add-on notice.
// Through serverHttp (axios), not fetch(): a fetch() here would make every page dynamic (see serverSeason.js).

const FRESH_MS = 10_000
const TIMEOUT_MS = 2500

// tests replace `now` and `ask`
export const layerState = {
  now: () => Date.now(),
  ask: async () => (await serverHttp.get(`v2/${STOREFRONT_CODE}/season`, { timeout: TIMEOUT_MS })).data?.data,
  held: null, // { stamp, at, data }
  inflight: null,
}

function stampNow() {
  const record = globalThis[SEASON_GLOBAL]
  return record && typeof record.stamp === 'string' ? record.stamp : null
}

function fresh() {
  const held = layerState.held
  if (!held) return false
  const stamp = stampNow()
  return stamp !== null ? held.stamp === stamp : layerState.now() - held.at < FRESH_MS
}

function refresh() {
  if (!layerState.inflight) {
    const stamp = stampNow()
    layerState.inflight = Promise.resolve()
      .then(() => layerState.ask())
      .then((data) => {
        if (data && typeof data === 'object') layerState.held = { stamp, at: layerState.now(), data }
      })
      .catch(() => {})
      .finally(() => {
        layerState.inflight = null
      })
  }
  return layerState.inflight
}

const list = (v) => (Array.isArray(v) ? v : [])

/**
 * The layer of the season that is on, for one language; null with no season.
 * `layer` goes to the browser (useSeasonLayer); `tiles` and `pickCards` stay with the server components that draw them.
 */
export async function getServerSeasonLayer(season, lang) {
  if (!season) return null
  if (!fresh()) await refresh()
  // nothing ever answered: this render draws no tiles, no picks and no add-on notice. It is marked like a render that
  // did not know the season (serverSeason.js), so the page cache keeps such a page for a few seconds only (2026-12-05)
  if (!layerState.held) globalThis[SEASON_UNKNOWN_GLOBAL] = layerState.now()
  const data = layerState.held?.data || {}
  // an answer for another season than the one being rendered (the season changed between the two requests): its
  // words and art are drawn, its data is not
  const same = data.season === season
  const tiles = same ? list(data.gift_guide).filter((t) => t && t.link) : []
  const addon = same && data.addon && Number(data.addon.price) >= 0 ? { id: data.addon.id, name: data.addon.name, price: Number(data.addon.price) } : null
  return {
    layer: {
      copy: seasonCopy(season, lang === 'ar' ? 'ar' : 'en', { endsAt: same ? data.ends_at || null : null }),
      addon,
      pickIds: same ? list(data.gift_picks?.ids).map(Number) : [],
      guide: tiles.length > 0,
    },
    tiles,
    pickCards: same ? list(data.gift_picks?.cards) : [],
  }
}
