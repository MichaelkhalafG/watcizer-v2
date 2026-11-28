import TrustPage from '@/src/Components/Trust/TrustPage'
import { trustMetadata } from '@/src/content/trustMetadata'

// /terms-and-conditions and /ar/terms-and-conditions — a trust page (2026-10-02); text in src/content/trustPages.js.
// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export const generateMetadata = () => trustMetadata('terms')

export default function Page() {
  return <TrustPage page="terms" />
}
