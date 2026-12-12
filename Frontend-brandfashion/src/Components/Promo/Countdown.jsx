'use client'
import { useEffect, useState } from 'react'
import { msLeft, timerCell, timerView } from '../../lib/campaign'

// The countdown of a live campaign (Part 2, 2026-11-05). A TWIN.
//
// It counts to the campaign's real end on the server's clock (`offset`), once a second, and stops at zero —
// the parent removes the whole surface at that moment (useLiveCampaign), so a finished countdown is never
// left on the page and nothing here restarts.
//
// THE FIRST RENDER IS THE ANSWER'S OWN SECOND (2026-11-07, React #418 on the live site). The countdown is in the
// server HTML (nothing arrives late and shifts the page), and that HTML is held for minutes by the storefront's
// cache — so the second it printed and the second the browser hydrated on differed, and at a day boundary (the
// `3d` prefix, the day box) the two differed in SHAPE, which no `suppressHydrationWarning` covers. The first render
// now reads `now` — the moment of core's answer, carried in the same HTML as the campaign (useLiveCampaign
// `serverNow`) — identical on the server and in the hydration render; the first tick, right after mount, moves it
// to the browser's clock. No hydration warning is suppressed any more.
//
// `boxes`  — a unit per box with its name under it: the campaign page and the home sliders.
// `inline` — `02:14:58` as a clock: the header switch and the menu's Sale panel. Every character sits in a cell
//            of fixed width (promo.css), so the clock — and the control around it — is exactly as wide at 09:59:59
//            as at 10:00:00 whatever the shop's typeface does with its digits: nothing moves when a second passes.

// WHAT IS DRAWN is campaign.js's timerView (B5, 6 Dec): days and hours over 48 h, HH:MM:SS below, urgent under 1 h, a
// screen-reader text that changes once a minute.

export default function Countdown({ endsAt, offset = 0, now: serverNow = null, lang = 'en', variant = 'boxes', className = '' }) {
  // the answer's second when the page knows it (the same number on the server and in the hydration render), else this device's
  const [now, setNow] = useState(() => (Number.isFinite(serverNow) && serverNow > 0 ? serverNow : Date.now()))
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- this device's clock is only read after mount (the first render is the answer's second)
    setNow(Date.now())
    const id = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(id)
  }, [])

  const view = timerView(msLeft(endsAt, now, offset), lang)
  const urgent = view.urgent ? ' pm-urgent' : ''

  if (variant === 'inline') {
    return (
      <span className={`pm-clock${urgent} ${className}`} role="timer" aria-label={view.spoken} dir="ltr">
        {view.cells.split('').map((ch, i) => (
          <span key={i} className={`pm-clock__${timerCell(ch)}`} aria-hidden="true">
            {ch}
          </span>
        ))}
      </span>
    )
  }

  return (
    <span className={`pm-count${urgent} ${className}`} role="timer" aria-label={view.spoken} dir="ltr">
      {view.boxes.map(([value, name]) => (
        <span className="pm-count__box" key={name} aria-hidden="true">
          <span className="pm-count__num">{value}</span>
          <span className="pm-count__unit">{name}</span>
        </span>
      ))}
    </span>
  )
}
