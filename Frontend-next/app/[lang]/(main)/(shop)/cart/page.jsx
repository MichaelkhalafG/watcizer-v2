import Cart from '@/src/PageViews/Cart/Cart'
import { getServerV2Pickup } from '@/src/lib/serverV2'

// A SERVER page since click & collect (2026-11-14): it reads whether this shop offers "pick up in store" (held 30 s,
// never the page's failure), so the cart's "or pick up in store" line is in the first paint. The cart itself is the
// client Cart; the title comes from ./layout.jsx.
// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export default async function CartPage() {
  const pickup = await getServerV2Pickup().then((body) => body || null, () => null)
  return <Cart initialPickup={pickup} />
}
