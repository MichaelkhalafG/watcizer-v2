'use client'

import { useEffect, useRef } from 'react'
import { useSeason } from '../../Hooks/useSeason'
import { SEASON_SET_FILES } from '../../season/files'

// ONE PIECE OF THE SEASON'S ART, WHERE IT IS SHOWN (the Christmas release, 2026-11-29). A TWIN.
//
// Draws a symbol of the page's sprite (SeasonSprite.jsx) by name: no art is in this file or in any script. Always a
// decoration: aria-hidden, and the season stylesheet gives every .ssn-art pointer-events: none, its size and its
// place. A component renders it only while the season is on.
//
// `loop`: the piece has parts that sway or twinkle (the spec's two looping animations). They run only while the piece
// is on screen: ONE IntersectionObserver for the whole page marks each piece, and the stylesheet pauses a piece that
// is marked off screen (--ssn-play, read by the animated parts inside the symbol). No JavaScript drives a frame.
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

export default function SeasonArt({ name, loop = false, set = null, eager = false, className = '' }) {
  const ref = useRef(null)
  const season = useSeason()
  useEffect(() => (loop && ref.current ? watch(ref.current) : undefined), [loop])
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
  return (
    <svg ref={ref} className={`ssn-art ssn-art--${name}${className ? ` ${className}` : ''}`} aria-hidden="true" focusable="false">
      <use href={`#ssn-${name}`} />
    </svg>
  )
}
