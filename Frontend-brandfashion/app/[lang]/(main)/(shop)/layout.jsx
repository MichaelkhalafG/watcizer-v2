// Rendered for every request, never cached (2026-11-28, Michael's M3): the cart, the checkout and the account are one
// shopper's own, and their pages are client components, which cannot carry this themselves.
export const dynamic = 'force-dynamic'

export default function ShopLayout({ children }) {
  return children
}
