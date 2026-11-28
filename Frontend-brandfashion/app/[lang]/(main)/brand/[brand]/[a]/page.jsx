import { FacetPage, facetMetadataFor, pageOf } from '@/src/lib/facetListing'
import { landingFacet } from '@/src/lib/landing'
import { reportedNotFound } from '@/src/lib/notFoundReport'

// A LANDING PAGE (SEO Phase 2, 2026-11-14): /brand/<brand>/<family or gender> — /brand/guess/bags, /brand/tommy-hilfiger/men.
// A TWIN. Which exist, and which may be indexed, is core's (src/lib/landing.js); any other segment is a 404.
// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export async function generateMetadata({ params, searchParams }) {
  const { brand, a } = await params
  const facet = landingFacet(brand, [a])
  if (!facet) return {}
  return facetMetadataFor({ facet, pathname: `/brand/${brand}/${a}`, page: pageOf(await searchParams) })
}

export default async function LandingPage({ params, searchParams }) {
  const { brand, a } = await params
  const facet = landingFacet(brand, [a])
  if (!facet) await reportedNotFound()
  return <FacetPage facet={facet} pathname={`/brand/${brand}/${a}`} page={pageOf(await searchParams)} />
}
