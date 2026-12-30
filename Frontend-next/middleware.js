import { NextResponse } from 'next/server'
import { askedKey, rememberAsked } from './src/lib/askedStash'
import { oldTabAnswer, unreadableRouterState } from './src/lib/oldTabGuard'

// Arabic URLs (S-AR stage 1, 2026-10-01). English keeps the bare URLs; Arabic lives under /ar/.
//
//   /ar, /ar/…   → rewritten onto the same route without the prefix, with the request marked
//                  Arabic (x-wz-lang: ar). The page renders Arabic ON THE SERVER, and its canonical
//                  and hreflang name the /ar URL (x-wz-url-lang: ar). Visiting one also makes Arabic
//                  the shopper's preference (the wz-lang cookie), so the bare links inside the page
//                  keep showing Arabic.
//   bare URLs    → English, always (2026-11-14: the address decides the language). The wz-lang cookie only sends
//                  a visitor who chose Arabic from the bare home page to /ar (see the end of this function).
//
// Both headers are ALWAYS overwritten here, so a client cannot send its own.

// THE LANGUAGE IS IN THE ROUTE (2026-11-28, Michael's M3: page caching). Every page lives under app/[lang]/: an /ar/...
// address IS its route, and a bare address is rewritten onto /en/... (the shopper's address does not change). A page
// used to learn its language from the x-wz-lang header below, which made every page dynamic; the headers stay for the
// few readers left (the blog feed). The wz-lang cookie is no longer set here: a cached page's response must never carry
// one, so the Arabic page writes it itself (app/providers.jsx).
//
// Every page answer keeps the Cache-Control it always had (Next's for a dynamic page): a cached page is held by the
// shop's own server (cache-handler.js) for at most five minutes, and never by a browser or the CDN in front of it.
const PAGE_CACHE_CONTROL = 'private, no-cache, no-store, max-age=0, must-revalidate'

// The 404 monitor of the CACHED product page (src/lib/askedStash.js): who asked for it, for its render to report.
function handOver(request, lang, bare, pathname) {
  if (!bare.startsWith('/product/')) return
  rememberAsked(askedKey(lang, bare), {
    path: pathname,
    referer: request.headers.get('referer') || '',
    user_agent: (request.headers.get('user-agent') || '').slice(0, 512),
  })
}

function page(request, headers, lang, pathname) {
  const bare = lang === 'ar' ? pathname.slice(3) || '/' : pathname
  handOver(request, lang, bare, pathname)
  let response
  if (lang === 'ar') {
    response = NextResponse.next({ request: { headers } })
  } else {
    const url = request.nextUrl.clone()
    url.pathname = pathname === '/' ? '/en' : `/en${pathname}`
    response = NextResponse.rewrite(url, { request: { headers } })
  }
  response.headers.set('Cache-Control', PAGE_CACHE_CONTROL)
  return response
}

// NO PRODUCT IS CALLED "null" (29 Dec 2026, Michael's B1). Links printed it until 3 Dec (src/utils/productUrl.js holds the
// rule now) and search engines still ask: a plain 404 here, no page, no question to core, no line in the 404 monitor.
const NULL_PRODUCT = /^(?:\/ar)?\/product\/(?:null|undefined)\/?$/i
const notFoundPlain = () => new NextResponse('Not Found', { status: 404, headers: { 'Content-Type': 'text/plain; charset=utf-8', 'X-Robots-Tag': 'noindex' } })

export function middleware(request) {
  const { pathname } = request.nextUrl
  if (NULL_PRODUCT.test(pathname)) return notFoundPlain()
  // www → the apex, permanently (Search Console, 2026-10-22): https://www.watchizereg.com/ answered 200 with a
  // canonical to the apex, so Google held two addresses for every page it reached under www. The host header is
  // the request's own; the path and query are kept. Pages only (this matcher), so /robots.txt under www is not
  // redirected here — nothing links it.
  const host = (request.headers.get('host') || '').toLowerCase()
  if (host.startsWith('www.')) {
    const url = request.nextUrl.clone()
    url.host = host.slice(4)
    url.protocol = 'https:'
    url.port = ''
    return NextResponse.redirect(url, 301)
  }
  // THE OLD-TAB GUARD (Michael's 5, 2026-12-06): an RSC request whose router state this build cannot read (a tab opened
  // before a Next upgrade) gets a plain 200 its client turns into a full page load - never a 500 (src/lib/oldTabGuard.js)
  if (unreadableRouterState(request.headers)) return oldTabAnswer()

  const headers = new Headers(request.headers)
  // THE 404 MONITOR (SEO Phase 1, 2026-11-14): the address as it was asked for (with its /ar), for app/[lang]/not-found.jsx to
  // report to core. Always overwritten here, like the language headers, so a client cannot send its own.
  headers.set('x-wz-path', pathname)
  const arabic = pathname === '/ar' || pathname.startsWith('/ar/')

  if (arabic) {
    headers.set('x-wz-lang', 'ar')
    headers.set('x-wz-url-lang', 'ar')
    return page(request, headers, 'ar', pathname)
  }

  // THE ADDRESS DECIDES THE LANGUAGE (Michael, 2026-11-14): a bare URL is English — body, title, canonical, hreflang and
  // structured data alike — whatever cookie the visitor holds. It used to show the Arabic body under the English title to
  // anyone holding wz-lang=ar. The cookie (the language the visitor chose last) now does ONE thing: a visitor who chose
  // Arabic and opens the bare HOME page is sent to /ar — a 302, never cached, and never for a crawler (it carries no cookie).
  if (pathname === '/' && request.cookies.get('wz-lang')?.value === 'ar') {
    const url = request.nextUrl.clone()
    url.pathname = '/ar'
    const response = NextResponse.redirect(url, 302)
    response.headers.set('Cache-Control', 'private, no-store')
    response.headers.set('Vary', 'Cookie')
    return response
  }
  headers.set('x-wz-lang', 'en')
  headers.set('x-wz-url-lang', 'en')
  return page(request, headers, 'en', pathname)
}

export const config = {
  // In the server's own Node process (Next 15.5's Node middleware), so the hand-over above reaches the page's render.
  runtime: 'nodejs',
  // Pages only: not Next's own assets, the API/image redirects, or files with an extension
  // (robots.txt, sitemap.xml, images, the manifest).
  matcher: ['/((?!_next/|api/|Uploads_Images/|.*\\.[a-zA-Z0-9]+$).*)'],
}
