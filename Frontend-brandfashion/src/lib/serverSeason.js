import serverHttp from './serverFetch'
import { STOREFRONT_CODE } from './env'
import { SEASON_GLOBAL, SEASON_UNKNOWN_GLOBAL, cleanSeason } from './season'

// THE SEASON THAT IS ON NOW, FOR THE SERVER RENDER (the Christmas release, 2026-11-29). A TWIN. Server only.
//
// It comes from core's cache-stamp answer, the one the page cache already asks for (cache-handler.js), and is kept in
// ONE record of the server process that both write: { season, at }.
//
// WHY THE SAME ANSWER AS THE STAMP. A cached page is dropped when core's stamp changes, and the season is part of that
// stamp. The page cache asks for the stamp BEFORE it serves or drops a page, and records the season of that same
// answer here; the render that follows reads it. So a page rendered for a new stamp carries the season of that stamp,
// never the one before it. A page that is not in the cache at all (a first visit, the cart, the checkout, a listing)
// asks here instead: an answer younger than FRESH_MS is used as it is, an older one is asked again first (one small
// request to core, at most one every FRESH_MS for each server process, with a short timeout).
//
// Core slow or down: the last answer stands. Nothing ever answered: no season - the shop exactly as it always is.
// THAT RENDER IS MARKED (2026-12-05). Right after a start, core's first answer can come later than TIMEOUT_MS: the page
// was rendered with no season and the page cache kept it as good for five minutes (seen locally on 4 Dec: the English
// home without Christmas while every other page had it). The time of such a render is written under
// SEASON_UNKNOWN_GLOBAL, and cache-handler.js keeps a page stored just after it for a few seconds only.
// Through serverHttp (axios), not fetch(): a fetch() here would make every page that renders this layout dynamic, and
// no page could be cached.

const FRESH_MS = 10_000
const TIMEOUT_MS = 1500

// tests replace `now` and `ask`
export const seasonState = {
  now: () => Date.now(),
  // the season, or { season, stamp }: the stamp of the same answer is kept with it (serverSeasonLayer.js reads it)
  ask: async () => (await serverHttp.get(`v2/${STOREFRONT_CODE}/cache-stamp`, { timeout: TIMEOUT_MS })).data?.data,
  inflight: null,
}

function held() {
  const record = globalThis[SEASON_GLOBAL]
  return record && typeof record === 'object' && typeof record.at === 'number' ? record : null
}

function refresh() {
  if (!seasonState.inflight) {
    seasonState.inflight = Promise.resolve()
      .then(() => seasonState.ask())
      .then((answer) => {
        const season = typeof answer === 'string' ? answer : answer?.season
        const stamp = typeof answer?.stamp === 'string' && answer.stamp !== '' ? answer.stamp : undefined
        if (typeof season === 'string') globalThis[SEASON_GLOBAL] = { season, at: seasonState.now(), stamp }
      })
      .catch(() => {})
      .finally(() => {
        seasonState.inflight = null
      })
  }
  return seasonState.inflight
}

/** the season that is on for this shop now ('xmas'), or null: none, or one this app does not draw */
export async function getServerSeason() {
  const record = held()
  if (record && seasonState.now() - record.at < FRESH_MS) return cleanSeason(record.season)
  await refresh()
  const after = held()
  if (!after) globalThis[SEASON_UNKNOWN_GLOBAL] = seasonState.now()
  return cleanSeason(after?.season)
}
