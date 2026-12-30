'use client'
import { useGiftOffer } from '../../Hooks/queries/usePromo'
import { giftBadgeOf } from '../../lib/campaign'
import './GiftOffer.css'

// "Free perfume" on a watch the gift offer covers (29 Dec 2026). A TWIN. Laid over the photo box, which is its
// positioned parent: it takes no room, so nothing on the page moves when an offer starts or ends. Null otherwise.
export default function GiftOfferBadge({ product, price, lang = 'en' }) {
  const text = giftBadgeOf(useGiftOffer(), product, price, lang)
  if (!text) return null
  return (
    <span className="wz-giftb">
      <svg viewBox="0 0 24 24" width="12" height="12" aria-hidden="true" focusable="false">
        <path d="M4 11h16v9H4zM3 7h18v4H3zM12 7v13M12 7C9 1 4 4 7 7m5 0c3-6 8-3 5 0" fill="none" stroke="currentColor" strokeWidth="2" strokeLinejoin="round" />
      </svg>
      {text}
    </span>
  )
}
