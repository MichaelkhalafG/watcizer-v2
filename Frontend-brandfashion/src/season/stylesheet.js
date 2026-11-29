// THE SEASON'S STYLESHEET, BY ITS ADDRESS (the Christmas release, 2026-11-29). The same lines in each shop; the
// version is each shop's own (its stylesheet is its own).
//
// public/season/season-<name>.css is ONE static file with every rule scoped under [data-season="<name>"] (the spec: no
// existing stylesheet is edited). The root layout links it ONLY while the season is on. The address carries the
// version of the file's content, and public/season/ is kept by the browser for a year (next.config.js), so:
//   AFTER ANY CHANGE TO THE FILE, set its version here to the first 10 characters of its sha256
//   (tests/seasonLayer.test.mjs fails until the two agree, and prints the value).

export const SEASON_CSS_VERSION = { xmas: '6306af9665' }

/** the stylesheet's address for the season that is on, or null */
export function seasonStylesheet(season) {
  return season && SEASON_CSS_VERSION[season] ? `/season/season-${season}.css?v=${SEASON_CSS_VERSION[season]}` : null
}
