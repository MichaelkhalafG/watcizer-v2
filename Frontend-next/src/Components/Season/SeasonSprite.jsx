import { DEFS, SYMBOLS, SETS } from '../../season/xmas/sprite.generated'

// THE SEASON'S ART, ONCE PER PAGE (the Christmas release, 2026-11-29). A TWIN. A SERVER component: the art is in the
// page's HTML and in no script.
//
// One hidden <svg> of <symbol>s; every place that shows a piece draws it with <use> (SeasonArt.jsx). The root layout
// carries the `base` set on every page (the header's and the menus' pieces, the shared gradients and patterns); a page
// with art of its own (home, Hot Deals, Flash Sale) carries its set beside its content. Rendered ONLY while the season
// is on. The spec's budget is 15 KB of SVG for a page: tests/seasonArt.test.mjs holds every page to it.

const BY_SEASON = { xmas: { DEFS, SYMBOLS, SETS } }

/** the markup of one set: its defs and its symbols */
export function spriteMarkup(season, set) {
  const art = BY_SEASON[season]
  if (!art || !art.SETS[set]) return ''
  return (
    (art.DEFS[set] || '') +
    art.SETS[set].map((name) => `<symbol id="ssn-${name}" viewBox="${art.SYMBOLS[name].viewBox}">${art.SYMBOLS[name].body}</symbol>`).join('')
  )
}

export default function SeasonSprite({ season, set = 'base' }) {
  const markup = spriteMarkup(season, set)
  if (!markup) return null
  return (
    <svg className="ssn-sprite" aria-hidden="true" focusable="false" width="0" height="0" style={{ position: 'absolute' }}>
      <defs dangerouslySetInnerHTML={{ __html: markup }} />
    </svg>
  )
}
