import { unstable_rootParams } from 'next/server'
import { localePath } from '../utils/localePath'
import { SITE } from './siteAddress'

export { localePath }

// The request's language: 'ar' under /ar/, else 'en'. THE ADDRESS DECIDES (Michael, 2026-11-14): `lang` (what the page
// shows) and `urlLang` (which URL this is — metadata, canonical, hreflang, JSON-LD) are the same value. Both names stay,
// so no caller had to change.
//
// FROM THE ROUTE, NOT THE REQUEST (2026-11-28, Michael's M3: page caching): every page lives under app/[lang]/ (the
// middleware rewrites a bare URL onto /en/...), and this reads that root segment. It used to read the x-wz-url-lang header
// middleware.js set - and reading a header makes a page dynamic, so no page could ever be cached. A root param is part
// of the address, so a cached page knows its language and en and ar are two entries. Outside app/[lang] (the route
// handlers at the app's root: llms.txt, the feeds) there is no such segment: English, as those addresses always were.
export async function requestLang() {
  let urlLang = 'en'
  try {
    const params = await unstable_rootParams()
    urlLang = params?.lang === 'ar' ? 'ar' : 'en'
  } catch {
    // no root params here (a route handler outside app/[lang]): English
  }
  return { lang: urlLang, urlLang }
}

// the site address: ONE literal in ./siteAddress (switch day edits that line only)
export { SITE }

// Next `alternates` for a page available in both languages: self-canonical in `lang`, plus
// hreflang for both and x-default (English). `path` is the English path, query included if any.
export const alternatesFor = (path, lang) => ({
  canonical: `${SITE}${localePath(path, lang)}`,
  languages: {
    en: `${SITE}${path}`,
    ar: `${SITE}${localePath(path, 'ar')}`,
    'x-default': `${SITE}${path}`,
  },
})
