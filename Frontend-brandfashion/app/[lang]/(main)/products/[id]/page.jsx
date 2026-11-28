import { permanentRedirect } from 'next/navigation'
import { reportedNotFound } from '@/src/lib/notFoundReport'
import { getServerProductCard, fetchProductByName } from '@/src/lib/serverCatalog'
import { productUrl } from '@/src/utils/productUrl'
import { requestLang, localePath } from '@/src/lib/requestLang'

// Legacy id URL → canonical slug URL. Mirrors the SPA's /products/:id canonical
// redirect, but as a real server 308 (permanent) so scrapers/link equity follow.
// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export default async function ProductByIdPage({ params }) {
  const { id } = await params

  let product = null
  let failure = null
  try {
    // One product from core by id (C-1 stage 4) — this used to load the whole catalogue.
    product = (await getServerProductCard(id))?.product ?? null
  } catch (err) {
    // core could not answer → try the by-name endpoint, but its "no" cannot prove a 404 any more
    failure = err
  }
  if (!product) {
    try {
      product = await fetchProductByName(id)
    } catch (err) {
      throw failure || err
    }
  }
  // 404 only when core said "no such product" to both lookups; a failure reaches the error page (5xx).
  if (!product && failure) throw failure
  if (!product) await reportedNotFound()

  // /ar/products/{id} → /ar/product/{slug} (S-AR stage 1).
  permanentRedirect(localePath(productUrl(product), (await requestLang()).urlLang))
}
