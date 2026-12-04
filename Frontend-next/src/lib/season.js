// THE SHOP'S SEASON (the Christmas release, 2026-11-29). A TWIN.
//
// Core decides which season is on for the shop NOW (the developer's Seasons page: a season per shop, with optional
// Cairo dates that switch it on and off by themselves) and says it in the cache-stamp answer. The root layout reads it
// (serverSeason.js) and puts it on <html data-season="...">; everything seasonal hangs off that one attribute:
//   - the season's stylesheet, where every rule is scoped under [data-season="<season>"], is linked ONLY while the
//     season is on;
//   - the season's markup (ornaments, the gift guide, the product page's lines) is rendered ONLY while it is on.
// With no season on there is no attribute, no stylesheet and no seasonal markup: the shop is exactly what it was.
//
// ADDING A SEASON: its code here (and in core's App\Domain\Seasons\Seasons::SEASONS), then its layer in each shop.

/** every season this app can draw; core may name one it does not know yet (a newer core): that is no season here */
export const SEASONS = ['xmas']

/** where the last stamp answer's season is kept in the server process (cache-handler.js writes the same record) */
export const SEASON_GLOBAL = '__wzSeason'

/**
 * When a server render last had to go WITHOUT knowing the season (core had never answered this process), as a time in
 * ms. cache-handler.js reads it under the same name: a page rendered then is kept for a few seconds only (2026-12-05).
 */
export const SEASON_UNKNOWN_GLOBAL = '__wzSeasonUnknownAt'

/** a season this app can draw, or null */
export function cleanSeason(value) {
  return typeof value === 'string' && SEASONS.includes(value) ? value : null
}
