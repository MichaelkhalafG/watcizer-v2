import '../globals.css'
import ReactDOM from 'react-dom'
import { notFound } from 'next/navigation'
import { ASSET_BASE } from '@/src/lib/env'
import { requestLang } from '@/src/lib/requestLang'
import { getServerSeason } from '@/src/lib/serverSeason'
import { getServerSeasonLayer } from '@/src/lib/serverSeasonLayer'
import { seasonStylesheet } from '@/src/season/stylesheet'
import SeasonSprite from '@/src/Components/Season/SeasonSprite'
import { elMessiriClass } from '../fonts/elMessiri'
import Providers from '../providers'
import Analytics from '../analytics'
import Toast from '../toast'
import ScrollToTop from '@/src/Components/ScrollToTop/ScrollToTop'

// El Messiri (Arabic serif) — self-hosted from app/fonts/ (2026-11-05: next/font/local, no request to Google at
// build time) and exposed as the CSS var --font-el-messiri that globals.css references (English stays on system
// Georgia). The same weights (400 to 700), the same `swap`, the same variable name as before.

// Static <head> parity with Frontend/index.html + the global SEO defaults from
// App.jsx (each page overrides title/description/canonical in Phase 3).
export const metadata = {
  metadataBase: new URL('https://watchizereg.com'),
  title: 'Watchizer - أفخم الساعات والإكسسوارات | تسوق الآن بأسعار مميزة',
  description:
    'اكتشف أفخم الساعات والإكسسوارات في Watchizer. تسوق الآن أرقى الساعات الفاخرة بتصاميم أنيقة وجودة عالمية بأسعار تنافسية.',
  authors: [{ name: 'Watchizer - خبراء الساعات الفاخرة' }],
  robots: 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
  alternates: { canonical: 'https://watchizereg.com' },
  manifest: '/manifest.json',
  // NOTE: no `icons` key here on purpose. The icons come from the Next.js file
  // conventions app/favicon.ico + app/icon.png + app/apple-icon.png, which Next
  // hashes and injects itself. Declaring them here too used to point the browser
  // at /logo.png — the full LANDSCAPE lockup, which Google rejects/letterboxes as
  // a favicon — while app/favicon.ico was still the create-next-app default, so
  // Google showed the Next.js mark. The file-convention assets are the square
  // Watchizer "W" monogram generated from public/logo.png.
  verification: { google: 'ySFGJkGj9eU9lzj8qAvuoqI9xt4Wcaswa_Q0Ke4Uoqg' },
  // The link-preview image (2026-09-27): a 1200×630 JPG. It was logo.svg, and Facebook,
  // WhatsApp, X and LinkedIn refuse SVG, so a shared link showed no picture at all. Replace
  // public/og-image.jpg with new artwork under the same name and nothing here changes.
  openGraph: {
    type: 'website',
    title: 'Watchizer - أفخم الساعات والإكسسوارات الفاخرة',
    description:
      'اكتشف مجموعة رائعة من الساعات الفاخرة والإكسسوارات العصرية في Watchizer. جودة استثنائية، تصاميم راقية، وعروض لا تُقاوم.',
    images: [
      {
        url: 'https://watchizereg.com/og-image.jpg',
        width: 1200,
        height: 630,
        alt: 'Watchizer',
      },
    ],
    url: 'https://watchizereg.com',
    siteName: 'Watchizer',
  },
  twitter: {
    card: 'summary_large_image',
    title: 'Watchizer - أفخم الساعات والإكسسوارات الفاخرة',
    description:
      'تسوق أحدث موديلات الساعات الفاخرة والإكسسوارات الراقية بأفضل الأسعار فقط على Watchizer.',
    images: ['https://watchizereg.com/og-image.jpg'],
    site: '@Watchizer',
    creator: '@Watchizer',
  },
}

export const viewport = {
  width: 'device-width',
  initialScale: 1,
  themeColor: '#000000',
  // <meta name="color-scheme" content="only light">: the half of Chrome's Auto-Dark opt-out that lives in
  // <head> (the other half is html{color-scheme: only light} in globals.css). Light-only, declared; not a theme.
  colorScheme: 'only light',
}

// THE PHOTOS' HOST IS CONNECTED TO BEFORE THE FIRST PHOTO IS FOUND (the performance pass, 2026-11-05). Every product
// photo and banner is on the asset host, another origin than the page: the browser opened that connection (DNS, TCP,
// TLS — 100 to 300 ms on a phone) only when it reached the first <img> in the HTML, and the page's largest picture
// waited behind it. One <link rel="preconnect"> in <head> starts it with the page. Nothing is downloaded by it.
let ASSET_ORIGIN = ''
try {
  ASSET_ORIGIN = ASSET_BASE ? new URL(ASSET_BASE).origin : ''
} catch {
  // a malformed value: no hint, the page works as before
}

// THE LANGUAGE IS IN THE ROUTE (2026-11-28, Michael's M3: page caching). Every page lives under app/[lang]/: /ar/... is
// its own path, and middleware.js rewrites a bare URL onto /en/... (the address the shopper sees does not change). The
// language used to come from a request header, which made EVERY page dynamic - nothing could be cached. Now a page that
// reads no request (the catalogue pages, cache-handler.js) is cached per address, so English and Arabic are two
// entries by construction. No language is rendered ahead at build time (no request reaches core during a build): each
// page is rendered on its first visit.
export function generateStaticParams() {
  return []
}

export default async function RootLayout({ children, params }) {
  // only the two languages: an address no middleware rewrote (one with a file extension) cannot render a page here
  const { lang: asked } = await params
  if (asked !== 'en' && asked !== 'ar') notFound()
  if (ASSET_ORIGIN) ReactDOM.preconnect(ASSET_ORIGIN)
  // The request's language (S-AR stage 1): Arabic under /ar/, else English — the address decides (2026-11-14). It sets
  // <html lang/dir> AND starts the per-request UI store in that language, so the page's server HTML is already in it —
  // Arabic pages exist for Google, and there is no English flash or hydration mismatch. <HtmlDirSync/> keeps <html> in
  // sync on later toggles.
  const { lang } = await requestLang()
  const dir = lang === 'ar' ? 'rtl' : 'ltr'
  // THE SEASON (2026-11-29, src/lib/season.js): the one that is on for the shop now, from core, or null. On <html> as
  // data-season, which every seasonal style and piece of markup hangs off; with none the attribute is absent and the
  // page is exactly what it was. Never a reason for a page to be rendered per request (serverSeason.js).
  const season = await getServerSeason()
  // THE SEASON'S LAYER (2026-11-29), only while one is on: its stylesheet (one static file, every rule under
  // [data-season], linked with a precedence so it is in <head> and applied before the first paint), the art every page
  // shares (one hidden sprite of symbols, in the HTML, in no script) and what client components draw from (its words
  // in this language, the gift picks, the cart add-on). With no season: no request, no link, no markup.
  const layer = (await getServerSeasonLayer(season, lang))?.layer || null
  const seasonCss = seasonStylesheet(season)
  return (
    <html lang={lang} dir={dir} className={elMessiriClass} data-season={season || undefined}>
      <body>
        {/* og:locale from the ADDRESS (2026-11-14): one tag on every page — a page's own openGraph replaced the
            layout's, so most templates had none and the English blog index said ar_EG. React hoists both into <head>. */}
        <meta property="og:locale" content={lang === 'ar' ? 'ar_EG' : 'en_US'} />
        <meta property="og:locale:alternate" content={lang === 'ar' ? 'en_US' : 'ar_EG'} />
        {seasonCss ? <link rel="stylesheet" href={seasonCss} precedence="season" /> : null}
        {season ? <SeasonSprite season={season} set="base" /> : null}
        <Providers language={lang} season={season} layer={layer}>
          {children}
          {/* Global chrome (all routes incl. auth) that does NOT read the catalog.
              The cart drawer moved into the (main) layout so it sits below the
              catalog HydrationBoundary. */}
          <Toast />
          <ScrollToTop />
        </Providers>
        <Analytics />
      </body>
    </html>
  )
}
