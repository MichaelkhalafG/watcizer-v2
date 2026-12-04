// ── Build-time asset-base guard (I-2) ───────────────────────────────────────
// Every crawlable image URL (og:image, twitter:image, JSON-LD image[], next/image
// src) is built from NEXT_PUBLIC_ASSET_BASE (src/lib/env.js → getImageUrl). A
// production build MUST have it set and MUST NOT point at localhost, or crawlers
// get unresolvable image URLs. Missing = hard fail; localhost-in-prod = loud warn
// (a LOCAL prod build legitimately has it via the dev-only .env.local, which is
// absent on the deploy server where .env.production's HTTPS host wins).
const _assetBase = process.env.NEXT_PUBLIC_ASSET_BASE || ''
if (process.env.NODE_ENV === 'production') {
  if (!_assetBase) {
    throw new Error(
      'NEXT_PUBLIC_ASSET_BASE is not set for a production build. Set it in .env.production ' +
        '(e.g. https://dash.watchizereg.com) so image URLs resolve. Aborting build.',
    )
  }
  if (/localhost|127\.0\.0\.1/.test(_assetBase)) {
    console.warn(
      `\n⚠  NEXT_PUBLIC_ASSET_BASE="${_assetBase}" points at localhost during a production build.\n` +
        '   og:image / JSON-LD image[] would be unresolvable for crawlers. Expected for a LOCAL prod\n' +
        '   build (.env.local shadows .env.production); on the deploy server .env.local is absent so the\n' +
        "   HTTPS host in .env.production is used. If this shows in CI/deploy, fix NEXT_PUBLIC_ASSET_BASE.\n",
    )
  }
}

/** @type {import('next').NextConfig} */
const nextConfig = {
  // no "X-Powered-By: Next.js" on every response (the check-up, 2026-12-05)
  poweredByHeader: false,
  // The old WordPress shop's URLs all end in "/" (D-17, 2026-11-11): middleware.js treats a trailing slash as the sign
  // of an old URL and asks core's redirect map. Next's own trailing-slash 308 would have stripped it BEFORE the
  // middleware ran, so the middleware does that step itself (one 301 when the map has no row).
  skipTrailingSlashRedirect: true,
  // THE TITLE AND THE DESCRIPTION ARE ALWAYS IN <head> (the performance pass, 2026-11-05). Since Next 15.2 a page whose
  // shell is ready before its metadata STREAMS the <title>, the description and the canonical into the <body>, for
  // every reader that is not on Next's short list of "HTML-limited" bots. Measured on the production builds: on
  // /hot-deals, /flash-sale and Brand Fashion's home the description sat 40–400 KB into the body — Lighthouse (the
  // engine of PageSpeed Insights) reported "Document does not have a meta description" (SEO 92), and any crawler or
  // share-preview that reads only <head> saw a page without one. This pattern matches every user agent, so the
  // metadata is resolved first and written in <head>, as it was before 15.2. Cost: none measured — these pages'
  // metadata is a few constants, and the pages that fetch for it already had it in <head>.
  htmlLimitedBots: /.*/,
  // sharp into the STANDALONE output, whole (2026-10-11, backlog PERF-IMG). With pnpm's hoisted layout
  // (pnpm-workspace.yaml) `node_modules/sharp` is a real directory and gets traced — but on Linux its
  // libvips is a SEPARATE package (@img/sharp-libvips-linux-x64) that nothing `require`s: the native
  // addon finds it through the dynamic linker, so the tracer cannot see it. This copies sharp and every
  // installed @img package regardless (on the Linux build host: the linux-x64 addon and its libvips).
  // No effect on `next dev`/`next start`; only on what a standalone build carries.
  outputFileTracingIncludes: { '/**': ['./node_modules/sharp/**/*', './node_modules/@img/**/*'] },
  reactStrictMode: true,
  // THE PAGE CACHE (2026-11-28, Michael's M3): cache-handler.js is the only store - the anonymous catalogue pages, five
  // minutes at most, dropped when core's stamp changes - and Next's own in-memory layer is off, so nothing is kept
  // anywhere else (two cluster instances, each its own copy; nothing on disk).
  cacheHandler: require.resolve('./cache-handler.js'),
  cacheMaxMemorySize: 0,
  // THE NEXT PATCH IS PART OF THE BUILD CACHE'S KEY (2026-11-28): webpack takes a package in node_modules as unchanged
  // while its version is, so a build server that keeps .next/cache would compile the page handler from before the patch
  // (measured here: the first patched build kept the old code until .next/cache/webpack was removed). The patch file is a
  // build dependency: any change to it starts the cache afresh.
  webpack: (config) => {
    if (config.cache && typeof config.cache === 'object') {
      config.cache.buildDependencies = { ...(config.cache.buildDependencies || {}), wzNextPatch: [require('path').join(__dirname, 'patches', 'next@15.5.29.patch')] }
    }
    return config
  },
  // @react-three/fiber@8 + drei are transpiled WITH the app so they compile
  // against the same React module resolution Next uses. (Do NOT alias react/
  // react-dom via webpack — that overrides Next 15's client React and breaks its
  // `use` hook → "s.use is not a function" + hydration failure.)
  transpilePackages: ['three', '@react-three/fiber', '@react-three/drei'],
  // ESLint runs at build time (0 errors). eslint-config-next's newer rules still
  // emit ~44 warnings (react-hooks/exhaustive-deps on the ported useMemo/useCallback
  // patterns, and no-img-element on the intentionally-raw <img>s — 3D LCP poster,
  // canvas fallback logo, avatars, cart/checkout thumbs). Warnings do not fail the
  // build; clearing them is a stylistic follow-up.
  // THE SEASON'S STYLESHEET IS KEPT BY THE BROWSER (2026-11-29): public/season/season-<name>.css is linked with its
  // content's version in the address (src/season/stylesheet.js; a test holds the two together), so it never changes
  // under one address and is fetched once for the whole season.
  async headers() {
    return [
      { source: '/season/:file*', headers: [{ key: 'Cache-Control', value: 'public, max-age=31536000, immutable' }] },
      // EVERY PAGE (the check-up, 2026-12-05): no other site may draw the shop inside a frame (a checkout or an
      // account page under someone else's buttons), the browser never guesses a file's type, and a link to another
      // site carries the shop's origin only. No script policy: the pixels, the payment page and Next's own inline
      // scripts would need a measured list first.
      {
        source: '/:path*',
        headers: [
          { key: 'X-Frame-Options', value: 'SAMEORIGIN' },
          { key: 'Content-Security-Policy', value: "frame-ancestors 'self'" },
          { key: 'X-Content-Type-Options', value: 'nosniff' },
          { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
        ],
      },
    ]
  },
  async rewrites() {
    return [
      // The sitemaps, one per language (S-AR stage 3, 2026-10-01): /sitemap.xml is an INDEX naming
      // /sitemaps/en.xml (bare URLs) and /sitemaps/ar.xml (/ar URLs), each with hreflang
      // alternates — all served by core (CompatLocaleSitemap) and listing only URLs this storefront
      // answers. It used to be the legacy single sitemap (core's /en/sitemap.xml), which listed
      // 404s, a redirect and an empty /blogs, and no Arabic URL at all.
      //
      // The sitemaps are NOT proxied to core (2026-10-01): proxying passed the crawler's
      // Accept-Encoding through to the api host, and production answered 200 with an EMPTY body
      // (content-encoding: br, content-length: 0). app/sitemaps/[file]/route.js fetches core itself
      // and serves /sitemaps/{index,en,ar}.xml; /sitemap.xml is an INTERNAL rewrite onto the index.
      { source: '/sitemap.xml', destination: '/sitemaps/index.xml' },
    ]
  },
  // The fixed redirects are not here since 2026-12-04 (M4, written 2026-11-28): Next answered a config redirect with no
  // Content-Type, so they moved into middleware.js, which answers them first, exactly as Next did, with text/html
  // (src/lib/fixedRedirects.js holds the table).
  images: {
    // Self-hosted catalog/brand images live on the Laravel origin
    // (api.watchizereg.com in prod, 127.0.0.1:8000 / localhost:8000 in dev);
    // cdn-images.farfetch-contents.com is the seeder's external placeholder host.
    // next/image rejects any hostname not listed here — keep in sync with
    // NEXT_PUBLIC_ASSET_BASE.
    //
    // The dev-only hosts are left out of a PRODUCTION build (2026-09-26): an allowed
    // plain-http loopback host lets anyone ask the live optimiser to fetch from the
    // server's own port 8000, and no production image names either of them or
    // Farfetch (none in the 2026-09-17 data).
    //
    // Locked to the upload folders (2026-10-30, after GHSA-2464-fhr4-w9xw — RCE in the image optimiser through an
    // upstream library when SVG files are used). Every optimised image the live storefronts request is under
    // /Uploads_Images/ (measured on both home pages and a brand page: Brand, Product, Product_image, Sub_type,
    // Banner_home), and core re-encodes every upload to WebP (MediaStore), so nothing else on the API host is an
    // image. Without the pathname, /_next/image would fetch ANY path of the API host and hand its bytes to sharp.
    remotePatterns: [
      /*
       * Storefront Phase 2 (2026-09-22): the API and asset host moves to a sub-domain of this
       * site's own domain, which is what lets `CompatStorefront` resolve the shop from the request
       * host rather than from a configured default.
       *
       * `next/image` REFUSES any hostname not on this list, so without this entry every optimised
       * image 400s while the raw <img> tags keep working — a half-broken catalogue that reads as a
       * CDN fault. `dash.watchizereg.com` was kept here while the rollback window was open; the
       * legacy host was switched off on 2026-09-29, deleted, and no longer resolves, so the entry
       * went with it (2026-10-12, C3-delete code half).
       */
      // api.michaelkhalaf.com removed 2026-11-14: the pre-switch asset host, retired (the domain answers 410); no stored
      // image names it
      { protocol: 'https', hostname: 'api.brandfashionegy.com', pathname: '/Uploads_Images/**' }, // its real one (switch plan §3 item 3; the old one removed 2026-11-14)
      { protocol: 'https', hostname: 'api.watchizereg.com', pathname: '/Uploads_Images/**' },     // kept until measured unused on this app
      ...(process.env.NODE_ENV === 'production'
        ? []
        : [
            { protocol: 'http', hostname: '127.0.0.1', port: '8000', pathname: '/Uploads_Images/**' },
            { protocol: 'http', hostname: 'localhost', port: '8000', pathname: '/Uploads_Images/**' },
            { protocol: 'https', hostname: 'cdn-images.farfetch-contents.com' }, // dev only; the seeder's placeholders are not under /Uploads_Images/
          ]),
    ],
    // SVG is never optimised (GHSA-2464-fhr4-w9xw). This is Next's default, written down so it is not switched on by
    // accident: with it false the optimiser answers an SVG source with 400 before sharp sees it, and a next/image
    // whose src ends in .svg (the header and footer marks) is served as the file itself, unoptimised.
    dangerouslyAllowSVG: false,
    // AVIF first (30–50% smaller than WebP), WebP fallback.
    formats: ['image/avif', 'image/webp'],
    // Allowed quality values — must cover every `quality` prop used in components
    // (ProductCard 80, thumbs 70, brand logo 80, category 75, header logo 90, strip 70).
    qualities: [70, 75, 80, 90],
    // Candidate widths for srcset generation, matched to the design breakpoints.
    deviceSizes: [320, 420, 640, 768, 1024, 1200],
    imageSizes: [16, 32, 48, 64, 96, 128, 256],
    minimumCacheTTL: 3600, // 1-hour cache for optimized images
  },
}

module.exports = nextConfig
