'use client'
import NextLink from 'next/link'
import { forwardRef } from 'react'
import { useUIStore } from '../Store/uiStore'
import { localizeHref } from '../utils/localePath'
import { isCachedPage } from '../lib/cachedPages'
import { useRouter } from '../Hooks/useLocaleRouter'

// THE link for internal pages (D7, 2026-09-30): next/link, with the target moved into the language the
// page is showing — /ar/… on an Arabic page, bare on an English one. Rendered on the server too (the
// store starts in the request's language), so a crawler reading the HTML follows Arabic links from an
// Arabic page. Import this instead of 'next/link'; core's test StorefrontLinksKeepLanguageTest
// fails on a direct next/link import anywhere else.
//
// PREFETCH ON INTENT (2026-12-03): a link to a page the shop keeps (src/lib/cachedPages.js: the home, a product, the
// Grand Prix page) is NOT prefetched when it scrolls into view - Next would fetch the whole page, and the shop would
// render it on its server for every card a shopper scrolls past (core reads, MySQL connections, memory). It is
// prefetched when the shopper shows intent instead: the pointer enters it, a finger touches it, or it takes the
// keyboard's focus - so the page is usually ready by the click, as before. A caller that sets `prefetch` itself keeps
// its own choice. Every other link prefetches as Next does by default.
const LocaleLink = forwardRef(function LocaleLink({ href, prefetch, onMouseEnter, onTouchStart, onFocus, ...rest }, ref) {
  const language = useUIStore((s) => s.language)
  const router = useRouter()
  const target = localizeHref(href, language)
  if (prefetch !== undefined || !isCachedPage(target)) {
    return <NextLink ref={ref} href={target} prefetch={prefetch} onMouseEnter={onMouseEnter} onTouchStart={onTouchStart} onFocus={onFocus} {...rest} />
  }
  const path = typeof target === 'string' ? target : target.pathname
  const onIntent = (handler) => (event) => {
    handler?.(event)
    try {
      router.prefetch(path)
    } catch {
      // a prefetch is only ever a head start: the click still navigates
    }
  }
  return (
    <NextLink
      ref={ref}
      href={target}
      prefetch={false}
      onMouseEnter={onIntent(onMouseEnter)}
      onTouchStart={onIntent(onTouchStart)}
      onFocus={onIntent(onFocus)}
      {...rest}
    />
  )
})

export default LocaleLink
