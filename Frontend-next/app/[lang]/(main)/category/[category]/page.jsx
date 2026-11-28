import { FacetPage, facetMetadataFor, pageOf } from '@/src/lib/facetListing'

// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export async function generateMetadata({ params, searchParams }) {
  const { category } = await params
  return facetMetadataFor({ facet: { category }, pathname: `/category/${category}`, page: pageOf(await searchParams) })
}

export default async function CategoryListingPage({ params, searchParams }) {
  const { category } = await params
  return <FacetPage facet={{ category }} pathname={`/category/${category}`} page={pageOf(await searchParams)} />
}
