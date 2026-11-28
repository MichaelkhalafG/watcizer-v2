import { FacetPage, facetMetadataFor, pageOf } from '@/src/lib/facetListing'

// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export async function generateMetadata({ params, searchParams }) {
  const { subtype } = await params
  return facetMetadataFor({ facet: { subType: subtype }, pathname: `/subtypes/${subtype}`, page: pageOf(await searchParams) })
}

export default async function SubtypeListingPage({ params, searchParams }) {
  const { subtype } = await params
  return <FacetPage facet={{ subType: subtype }} pathname={`/subtypes/${subtype}`} page={pageOf(await searchParams)} />
}
