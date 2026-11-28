import TrustPage from '@/src/Components/Trust/TrustPage'
import { trustMetadata } from '@/src/content/trustMetadata'
import { safeJsonLd } from '@/src/lib/safeJsonLd'
import { storesJsonLd } from '@/src/lib/storesJsonLd'
import { requestLang } from '@/src/lib/requestLang'

// /contact-us and /ar/contact-us — a trust page (2026-10-02); text in src/content/trustPages.js.
// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export const generateMetadata = () => trustMetadata('contact')

export default async function Page() {
  const { urlLang } = await requestLang()
  return (
    <>
      {/* the shop and its branches, as the contact page states them (Part 3 task 5, 2026-10-29) */}
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: safeJsonLd(storesJsonLd(urlLang)) }} />
      <TrustPage page="contact" />
    </>
  )
}
