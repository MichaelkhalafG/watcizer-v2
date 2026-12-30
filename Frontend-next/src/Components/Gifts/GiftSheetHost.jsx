'use client'
import { useSyncExternalStore } from 'react'
import dynamic from 'next/dynamic'
import { useUIStore } from '../../Store/uiStore'
import { giftOffer } from '../../lib/giftOffer'
import './GiftOffer.css'

const GiftSheet = dynamic(() => import('./GiftSheet'), { ssr: false })

// Mounted once, beside the cart drawer (29 Dec 2026). A TWIN. Nothing is drawn, and the sheet's code is not even
// loaded, until a cart change earns a gift or the shopper presses the link in the cart.
export default function GiftSheetHost() {
  const { gift, open, at, busy } = useSyncExternalStore(giftOffer.subscribe, giftOffer.getSnapshot, giftOffer.getServerSnapshot)
  const isRTL = useUIStore((s) => s.language) === 'ar'
  if (!open || !(gift?.with_code || gift?.options.length)) return null
  return <GiftSheet gift={gift} at={at} busy={busy} isRTL={isRTL} />
}
