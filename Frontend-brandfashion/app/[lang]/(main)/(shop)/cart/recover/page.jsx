import { Suspense } from 'react'
import Recover from '@/src/PageViews/Cart/Recover'

// /cart/recover?t=… — the "bring my order back" link from the payment-expired e-mail (2026-10-05).
// A personal link: never indexed, never followed.
// Rendered for every request, never cached (2026-11-28, Michael's M3: only the anonymous catalogue pages are -
// cache-handler.js names them).
export const dynamic = 'force-dynamic'

export const metadata = {
  title: 'Bring your order back | Brand Fashion',
  robots: { index: false, follow: false },
}

export default function RecoverPage() {
  return (
    <Suspense fallback={null}>
      <Recover />
    </Suspense>
  )
}
