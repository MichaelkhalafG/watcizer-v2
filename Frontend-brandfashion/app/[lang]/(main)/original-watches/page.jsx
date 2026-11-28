import { OriginalWatchesPage, originalWatchesMetadata } from '@/src/lib/collectionListing'

// /original-watches (Michael, 2026-11-14): the watches the hide-from-search rule leaves alone. A TWIN.
// Rendered for every request, never cached (2026-11-28, Michael's M3): its listing reads the query (useSearchParams),
// which a cached page cannot - measured: a 500 once it was cached. Only the catalogue pages in cache-handler.js are.
export const dynamic = 'force-dynamic'

export async function generateMetadata() {
  return originalWatchesMetadata()
}

export default async function Page() {
  return <OriginalWatchesPage />
}
