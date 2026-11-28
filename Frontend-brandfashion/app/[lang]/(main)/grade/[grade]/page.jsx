import { FacetPage, facetMetadataFor, pageOf } from '@/src/lib/facetListing'

// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export async function generateMetadata({ params, searchParams }) {
  const { grade } = await params
  return facetMetadataFor({ facet: { grade }, pathname: `/grade/${grade}`, page: pageOf(await searchParams) })
}

export default async function GradeListingPage({ params, searchParams }) {
  const { grade } = await params
  return <FacetPage facet={{ grade }} pathname={`/grade/${grade}`} page={pageOf(await searchParams)} />
}
