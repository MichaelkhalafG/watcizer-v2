'use client'

import { useEffect, useRef } from 'react'
import { useSeason } from '../../Hooks/useSeason'
import { SEASON_MOVERS, SEASON_SET_FILES } from '../../season/files'

// ONE PIECE OF THE SEASON'S ART, WHERE IT IS SHOWN (the Christmas release, 2026-11-29). A TWIN.
//
// Draws a symbol of the page's sprite (SeasonSprite.jsx) by name: no art is in this file or in any script. Always a
// decoration: aria-hidden, and the season stylesheet gives every .ssn-art pointer-events: none, its size and its
// place. A component renders it only while the season is on.
//
// THE MOVING PARTS (30 Nov, after Lighthouse measured the sway inside one big drawing repainting it on every frame): a
// piece with parts that move (SEASON_MOVERS, written with the art) is its still drawing (ssn-st) plus one small <svg> per
// moving part, each drawing its own symbol (`name--K`) in a frame the size of the drawn area (ssn-fr; the Kth part's box
// is the stylesheet's, by its place in the frame). The stylesheet moves those small
// layers with transform and opacity only, which the browser does on the compositor: the drawing is painted once.
// A few parts per piece move; the rest are in the still drawing. The loops start when the browser is first idle after
// the page's own work (data-ssn-live on <html>); the gift box's entrance runs at once.
//
// `loop`: the piece's parts loop (sway, twinkle). They run only while the piece is on screen: ONE IntersectionObserver
// for the whole page marks each piece, and the stylesheet pauses a piece that is marked off screen (--ssn-play, which
// its parts inherit). No JavaScript drives a frame.
//
// `scope` (5 Dec, the mixed motion): a selector of an ancestor that moves WITH the piece (the banner around its drawing:
// its hanging photos and its band of light; the box around the wreath: the candle's glow). That ancestor is the one
// watched and marked, so everything in it pauses and runs together with the piece.
//
// `set`: the piece belongs to a set the page's HTML does not carry (src/season/files.js, written with the art): the
// home's pieces below its first screen, and the Hot Deals hero the home draws in Hot Deals mode. Each set is one file
// PER SCREEN (wide, over 768 px; phone), so a screen fetches only its own, once, from the browser's cache after the
// first time (public/season/ is kept for a year under a content version). It is added to the page as one more hidden
// sprite. The piece's box is sized by the stylesheet before it arrives and it is drawn over the page's own boxes, so
// nothing moves when it does. `eager`: fetched at once (the Hot Deals hero: the mode is already drawn); otherwise when
// the browser is idle, after the page's own work. Never on the path of the page's largest paint.

const PHONE = '(max-width: 768px)'

let observer = null
function watch(el) {
  if (typeof IntersectionObserver === 'undefined') return () => {}
  if (!observer) {
    observer = new IntersectionObserver((entries) => {
      for (const e of entries) e.target.style.setProperty('--ssn-play', e.isIntersecting ? 'running' : 'paused')
    })
  }
  observer.observe(el)
  return () => observer.unobserve(el)
}

function idle(fn) {
  if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(fn, { timeout: 3000 })
  else window.setTimeout(fn, 200)
}

// the loops start once, for the whole page, when the browser is first idle
let live = false
function goLive() {
  if (live) return
  live = true
  idle(() => document.documentElement.setAttribute('data-ssn-live', ''))
}

/** the file of `set` for the screen this page is on now: { url, names } or null */
function fileFor(season, set) {
  const screens = SEASON_SET_FILES[season]?.[set]
  if (!screens || typeof window.matchMedia !== 'function') return null
  return screens[window.matchMedia(PHONE).matches ? 'phone' : 'wide'] || null
}

const asked = new Set()
function load(file) {
  if (!file || asked.has(file.url)) return
  // the page already carries every piece of it (the Hot Deals page draws its hero from its own HTML)
  if (file.names.every((n) => document.getElementById(`ssn-${n}`))) return
  asked.add(file.url)
  fetch(file.url)
    .then((r) => (r.ok ? r.text() : ''))
    .then((text) => {
      const svg = text ? new DOMParser().parseFromString(text, 'image/svg+xml').documentElement : null
      if (!svg || svg.nodeName !== 'svg') return
      svg.setAttribute('aria-hidden', 'true')
      svg.setAttribute('focusable', 'false')
      svg.setAttribute('width', '0')
      svg.setAttribute('height', '0')
      svg.setAttribute('class', 'ssn-sprite')
      svg.style.position = 'absolute'
      document.body.appendChild(document.importNode(svg, true))
    })
    .catch(() => asked.delete(file.url))
}

/** the file of a set for this screen, fetched when the browser is idle (the Hot Deals switch asks for the hero's) */
export function prefetchSeasonSet(season, set) {
  if (typeof window === 'undefined' || !season) return
  idle(() => load(fileFor(season, set)))
}

export default function SeasonArt({ name, loop = false, set = null, eager = false, scope = null, className = '' }) {
  const ref = useRef(null)
  const season = useSeason()
  const parts = SEASON_MOVERS[season]?.[name] || ''
  useEffect(() => {
    if (!loop || !ref.current) return undefined
    goLive()
    return watch((scope && ref.current.closest(scope)) || ref.current)
  }, [loop, scope])
  useEffect(() => {
    if (!set || !season || typeof window.matchMedia !== 'function') return undefined
    // only the screen this piece is drawn on fetches it; a window that crosses 768 px fetches the other one then
    const mine = () => {
      const file = fileFor(season, set)
      return file && file.names.includes(name) ? file : null
    }
    const go = () => {
      const file = mine()
      if (file) (eager ? load : (f) => idle(() => load(f)))(file)
    }
    go()
    const mq = window.matchMedia(PHONE)
    mq.addEventListener?.('change', go)
    return () => mq.removeEventListener?.('change', go)
  }, [set, season, name, eager])
  if (!parts) {
    return (
      <svg ref={ref} className={`ssn-art ssn-art--${name}${className ? ` ${className}` : ''}`} aria-hidden="true" focusable="false">
        <use href={`#ssn-${name}`} />
      </svg>
    )
  }
  return (
    <span ref={ref} className={`ssn-art ssn-mov ssn-art--${name}${className ? ` ${className}` : ''}`} aria-hidden="true">
      <svg className="ssn-st">
        <use href={`#ssn-${name}`} />
      </svg>
      <span className="ssn-fr">
        {[...parts].map((kind, k) => (
          <svg key={k} className={`ssn-mv ssn-mv--${kind}`}>
            <use href={`#ssn-${name}--${k}`} />
          </svg>
        ))}
      </span>
    </span>
  )
}
