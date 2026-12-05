'use client'
import { useEffect, useRef } from 'react'
import { useToastStore } from '@/src/Store/toastStore'
import './toast.css'

// Global toast host. Until 2026-12-05 this was MUI's Snackbar + Alert - the only MUI in the shop, which shipped MUI and
// emotion to every page for one message. The same behaviour, without the library (upgrade-all, UPGRADES.md G2):
// - where: phone (under 600 px) across the top with 8 px margins; 600-767 px top-left; from 768 px bottom-CENTRE, so it
//   does not land on the cart drawer's footer buttons (the old useMediaQuery breakpoint is now a CSS media query);
// - ABOVE the cart drawer (2026-09-29): z-index 3100 clears the drawer (2500), its overlay (2499) and the nav drawer
//   (3000/3001) - the product page's "Added to cart!" opens the drawer at the same moment;
// - Brand Fashion (DIVERGED 2026-10-19, spec 10.8): a failure stays 6 s - long enough to read what went wrong;
// - it closes after 3 s (an error: 6 s), on its close button, or on a tap/click anywhere else (MUI's click-away); the timer starts again
//   for a new message and waits while the pointer is over the message (MUI paused it too);
// - role="alert", like MUI's Alert, so a screen reader reads it at once.
const AUTO_HIDE_MS = 3000

function Icon({ type }) {
  const common = { width: 22, height: 22, viewBox: '0 0 24 24', 'aria-hidden': true, focusable: 'false' }
  if (type === 'success')
    return (
      <svg {...common}>
        <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" strokeWidth="2" />
        <path d="M7.5 12.5l3 3 6-6.5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
      </svg>
    )
  if (type === 'warning')
    return (
      <svg {...common}>
        <path d="M12 3.5l9.5 16.5h-19z" fill="none" stroke="currentColor" strokeWidth="2" strokeLinejoin="round" />
        <path d="M12 10v4.5" stroke="currentColor" strokeWidth="2" strokeLinecap="round" />
        <circle cx="12" cy="17.3" r="1.2" fill="currentColor" />
      </svg>
    )
  return (
    <svg {...common}>
      <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" strokeWidth="2" />
      {type === 'error' ? (
        <>
          <path d="M12 7v6" stroke="currentColor" strokeWidth="2" strokeLinecap="round" />
          <circle cx="12" cy="16.5" r="1.2" fill="currentColor" />
        </>
      ) : (
        <>
          <path d="M12 11v6" stroke="currentColor" strokeWidth="2" strokeLinecap="round" />
          <circle cx="12" cy="7.5" r="1.2" fill="currentColor" />
        </>
      )}
    </svg>
  )
}

export default function Toast() {
  const { open, type, message, hideToast } = useToastStore()
  const box = useRef(null)
  const timer = useRef(null)
  const kind = ['success', 'error', 'warning', 'info'].includes(type) ? type : 'success'

  const stop = () => clearTimeout(timer.current)
  const start = () => {
    stop()
    timer.current = setTimeout(() => hideToast(), type === 'error' ? 6000 : AUTO_HIDE_MS)
  }

  useEffect(() => {
    if (!open) return undefined
    start()
    // click-away: any pointer press outside the message closes it (MUI's ClickAwayListener)
    const away = (e) => {
      if (box.current && !box.current.contains(e.target)) hideToast()
    }
    // the press that OPENED the toast must not close it: listen from the next frame
    const raf = requestAnimationFrame(() => document.addEventListener('pointerdown', away))
    return () => {
      stop()
      cancelAnimationFrame(raf)
      document.removeEventListener('pointerdown', away)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, message, type])

  if (!open) return null
  return (
    <div className="wz-toast" role="presentation">
      <div ref={box} className={`wz-toast__alert wz-toast__alert--${kind}`} role="alert" onPointerEnter={stop} onPointerLeave={start}>
        <span className="wz-toast__icon">
          <Icon type={kind} />
        </span>
        <div className="wz-toast__message">{message}</div>
        <button type="button" className="wz-toast__close" aria-label="Close" title="Close" onClick={() => hideToast()}>
          <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path d="M6 6l12 12M18 6L6 18" stroke="currentColor" strokeWidth="2" strokeLinecap="round" />
          </svg>
        </button>
      </div>
    </div>
  )
}
