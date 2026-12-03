'use client'

import { useEffect, useState } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { useAuthStore } from '@/src/Store/authStore'
import { useUIStore, UIStoreProvider, writeLanguageCookie } from '@/src/Store/uiStore'
import { SeasonProvider } from '@/src/Hooks/useSeason'

// Re-read the sessionStorage-backed auth AFTER hydration so the server (which
// renders logged-out) and the client (real session) agree, then flip to the real
// session — no hydration mismatch. Renders nothing.
function AuthHydrator() {
  const rehydrate = useAuthStore((s) => s.rehydrate)
  useEffect(() => {
    rehydrate()
  }, [rehydrate])
  return null
}

// Keep <html dir/lang> in sync with the active language. Replaces the effect at
// App.jsx:164-165 in the Vite app. Client-only (touches document). Renders nothing.
//
// The store no longer needs seeding from the cookie after mount: it STARTS in the request's
// language (S-AR stage 1 — the root layout passes it to <UIStoreProvider>), so the server HTML,
// the hydration pass and the first client render already agree.
function HtmlDirSync() {
  const language = useUIStore((s) => s.language)

  useEffect(() => {
    document.documentElement.dir = language === 'ar' ? 'rtl' : 'ltr'
    document.documentElement.lang = language
    // Visiting an Arabic page makes Arabic the shopper's preference (the wz-lang cookie the bare home page's redirect
    // reads). middleware.js set it on the /ar response until 2026-11-28; a CACHED page's response must never carry a
    // cookie (M3), so the page writes it here, once, after it has painted.
    if (language === 'ar' && !document.cookie.split('; ').includes('wz-lang=ar')) writeLanguageCookie('ar')
  }, [language])
  return null
}

// `season` (2026-11-29): the season that is on for the shop, as the root layout read it for this render, or null.
// Client components ask useSeason(); with no season nothing below draws anything seasonal. `layer`: what the season's
// layer draws (its words in this language, the gift picks, the cart add-on), null with no season.
export default function Providers({ language = 'en', season = null, layer = null, children }) {
  // One QueryClient, created lazily and held in state so it is stable across
  // re-renders (and, on the server, unique per request). Defaults mirror the Vite
  // app's main.jsx: 5-min staleTime, 10-min gcTime - IN THE BROWSER.
  // ON THE SERVER gcTime is Infinity, React Query's own server default (2026-12-03): a finite gcTime makes every query
  // set a timer, and on the server that timer kept the whole render (its data and, on a kept page, its RSC buffers:
  // about 1.3 MB a page view) alive for the ten minutes - the shops' memory growth, found in a heap snapshot
  // (checkpoints/2026-12-03_extend/mem). With Infinity no timer is set and a render is freed when it ends.
  const [queryClient] = useState(
    () =>
      new QueryClient({
        defaultOptions: {
          queries: {
            staleTime: 5 * 60 * 1000,
            gcTime: typeof window === 'undefined' ? Infinity : 10 * 60 * 1000,
          },
        },
      }),
  )

  // NOTE: <AppStateBridge/> (the former MyProvider effects) is intentionally NOT
  // here. It reads the lookup tables (useTables), so it must sit BELOW the
  // per-route HydrationBoundary (in the (main) layout) — otherwise it would create
  // pending query observers before hydration and the server render would show
  // skeletons instead of the data.
  return (
    <UIStoreProvider language={language}>
      <QueryClientProvider client={queryClient}>
        <AuthHydrator />
        <HtmlDirSync />
        <SeasonProvider season={season} layer={layer}>{children}</SeasonProvider>
      </QueryClientProvider>
    </UIStoreProvider>
  )
}
