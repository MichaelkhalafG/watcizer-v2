'use client'
import { Component, useState, useEffect, useCallback } from 'react'
import dynamic from 'next/dynamic'
import { useRouter } from '@/src/Hooks/useLocaleRouter'
import { useUIStore } from '../../Store/uiStore'
import './WatchHero.css'

// The 3D canvas pulls in three.js + drei (~950 kB) and needs WebGL, so it is
// CLIENT-ONLY (ssr:false) — never rendered on the server. The hero text + poster
// still server-render; the canvas mounts on idle and crossfades in over the poster.
// Genuine WebGL failures (e.g. no-WebGL devices) are handled INSIDE WatchCanvas
// (hasWebGL() gate + ModelErrorBoundary → poster fallback).
const WatchCanvas = dynamic(() => import('./WatchCanvas'), { ssr: false, loading: () => null })

// The 3D chunk itself failing to load (ChunkLoadError — a flaky connection, a blocker, or a stale
// chunk after a deploy) throws from the lazy component, OUTSIDE WatchCanvas, so its own
// ModelErrorBoundary never sees it: the error reached app/[lang]/(main)/error.jsx and the WHOLE home page
// became "This page is temporarily unavailable" (reproduced 2026-10-11 on a local build: aborted,
// 404 and empty-200 chunk responses alike). This boundary lives in the home page's own chunk, so
// any failure in the 3D subtree ends at the poster instead.
class HeroCanvasBoundary extends Component {
  state = { failed: false }
  static getDerivedStateFromError() {
    return { failed: true }
  }
  // Defining this (even empty) stops React from re-throwing the caught error.
  componentDidCatch() {}
  render() {
    if (this.state.failed) return null
    return this.props.children
  }
}

const WatchHero = () => {
  const router = useRouter()
  const language = useUIStore((s) => s.language)
  const isRTL = language === 'ar'

  // Defer the heavy 3D (three.js + Draco GLB) until AFTER first paint so it never
  // competes with the hero's LCP. The preloaded poster fills the slot immediately;
  // the canvas mounts on idle and crossfades in over it once the model is ready.
  const [mount3D, setMount3D] = useState(false)
  const [modelReady, setModelReady] = useState(false)
  useEffect(() => {
    const ric = window.requestIdleCallback || ((cb) => setTimeout(cb, 200))
    const cic = window.cancelIdleCallback || clearTimeout
    const id = ric(() => setMount3D(true))
    return () => cic(id)
  }, [])

  // Stable identity — a re-render of WatchHero (e.g. modelReady flip) must not
  // hand WatchCanvas a new onReady and churn it. mount3D only ever goes
  // false → true once, so the canvas mounts a single time and unmounts cleanly.
  const handleReady = useCallback(() => setModelReady(true), [])

  return (
    <div className="wz-hero" dir={isRTL ? 'rtl' : 'ltr'}>
      {/* Left — Text content */}
      <div className="wz-hero-text">
        {/* Top label */}
        <div className="wz-hero-label">
          <span className="wz-hero-label-line" />
          <span className="wz-hero-label-text">
            {isRTL ? 'إتقان سويسري · تأسست 2020' : 'Swiss Mastery · Est. 2020'}
          </span>
        </div>

        {/* Main headline */}
        <h1 className="wz-hero-headline">
          {isRTL ? (
            <>
              فنّ <span className="wz-hero-headline-accent">الدقة</span>
              {/* the <br /> is a VISUAL break and contributes no text: without the space the
                  accessible name of this h1 reads as one run-on word. */}
              <br />{' '}
              الخالدة
            </>
          ) : (
            <>
              The Art of
              <span className="wz-hero-headline-accent"> Timeless</span>
              <br />{' '}
              Precision
            </>
          )}
        </h1>

        {/* Body copy */}
        <p className="wz-hero-body">
          {isRTL
            ? 'اكتشف مجموعتنا المختارة من الساعات الفاخرة الأصلية — معتمدة ومضمونة وتُوصَّل إلى باب منزلك.'
            : 'Discover our curated collection of authentic luxury timepieces — certified, guaranteed, and delivered to your door.'}
        </p>

        {/* CTA buttons */}
        <div className="wz-hero-cta">
          <button className="wz-hero-cta-primary" onClick={() => router.push('/listing')}>
            {isRTL ? 'استكشف المجموعة' : 'Explore Collection'}
            <span className="wz-hero-cta-arrow">{isRTL ? '←' : '→'}</span>
          </button>
          <button className="wz-hero-cta-secondary" onClick={() => router.push('/listing')}>
            {isRTL ? 'تصفح العلامات' : 'View Brands'}
          </button>
        </div>
      </div>

      {/* Right — 3D Watch (lazy-loaded Three.js canvas). No spinner: the dark
          hero shows through until the model fades in, so the hero looks complete
          immediately and the model load never affects LCP/CLS. */}
      <div className="wz-hero-watch">
        {/* Lightweight PRELOADED poster = the hero's first paint in this slot, so
            the LCP is a cheap static image, not the three.js canvas. It crossfades
            out once the 3D model is ready (mounted on idle, below). */}
        <img
          className={`wz-hero-poster${modelReady ? ' is-hidden' : ''}`}
          src="/logo.svg"
          alt="Watchizer"
          width="180"
          height="55"
          fetchPriority="high"
          decoding="async"
        />
        {mount3D && (
          <HeroCanvasBoundary>
            <WatchCanvas onReady={handleReady} />
          </HeroCanvasBoundary>
        )}
      </div>

      {/* Corner brackets */}
      <div className="wz-hero-corner wz-hero-corner-tl" />
      <div className="wz-hero-corner wz-hero-corner-tr" />
      <div className="wz-hero-corner wz-hero-corner-bl" />
      <div className="wz-hero-corner wz-hero-corner-br" />
    </div>
  )
}

export default WatchHero