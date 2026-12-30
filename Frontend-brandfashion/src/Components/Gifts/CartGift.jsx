'use client'
import { useSyncExternalStore } from 'react'
import { giftOffer, giftText } from '../../lib/giftOffer'
import './GiftOffer.css'

// THE GIFT OFFER IN THE CART AND THE CHECKOUT SUMMARY (29 Dec 2026). A TWIN.
//   <CartGift>      under the cart's items: the link to choose, or the perfume chosen with Change and Remove, the policy
//                   line, and the short notes (a gift that left, a gift that ran out, an order that has a wheel gift)
//   <GiftLine>      one summary line, "Gift: name ... Free", only while a perfume is chosen

export function useGift() {
  return useSyncExternalStore(giftOffer.subscribe, giftOffer.getSnapshot, giftOffer.getServerSnapshot)
}

const NOTES = {
  gone: ['The perfume you chose has run out. Choose another one, or continue without a gift.', 'العطر الذي اخترته نفد. اختر عطرًا آخر أو أكمل بدون هدية.'],
  removed: ['The free perfume was removed: it comes with a watch above the offer price.', 'أُزيل العطر الهدية: العرض مع ساعة سعرها أعلى من حد العرض.'],
}

export default function CartGift({ isRTL }) {
  const { gift, note, busy } = useGift()
  const t = (en, ar) => (isRTL ? ar : en)
  if (!gift && !note) return null
  const chosen = gift?.options.find((o) => o.id === gift.chosen) ?? null
  const words = note ? NOTES[note] : null

  return (
    <div className="wz-giftc" data-testid="cart-gift">
      {words ? (
        <p className="wz-giftc__note" role="status">
          {t(words[0], words[1])}
          <button type="button" onClick={() => giftOffer.dismissNote()} aria-label={t('Dismiss', 'إغلاق')}>
            ×
          </button>
        </p>
      ) : null}
      {gift?.blocked ? (
        <p className="wz-giftc__line">
          {t('Your order already has a gift from the wheel, so the free perfume is not added.', 'طلبك فيه هدية من العجلة، لذلك لا يُضاف عطر هدية.')}
        </p>
      ) : null}
      {chosen ? (
        <div className="wz-giftc__row">
          {/* eslint-disable-next-line @next/next/no-img-element -- asset-host photo in a fixed box */}
          {chosen.image ? <img src={chosen.image} alt="" width="56" height="56" loading="lazy" decoding="async" /> : null}
          <span className="wz-giftc__text">
            <span className="wz-giftc__tag">{t('Your free gift', 'هديتك المجانية')}</span>
            <span className="wz-giftc__name">{giftText(chosen.title, isRTL)}</span>
          </span>
          <span className="wz-giftc__acts">
            <button type="button" disabled={busy} onClick={() => giftOffer.open()}>
              {t('Change', 'تغيير')}
            </button>
            <button type="button" disabled={busy} onClick={() => giftOffer.choose(null)}>
              {t('Remove', 'حذف')}
            </button>
          </span>
        </div>
      ) : gift?.options.length ? (
        <button type="button" className="wz-giftc__link" onClick={() => giftOffer.open()}>
          {t('Choose your free gift', 'اختر هديتك المجانية')}
        </button>
      ) : null}
      {gift?.options.length ? <p className="wz-giftc__line">{giftText(gift.policy, isRTL)}</p> : null}
    </div>
  )
}

/** `className` is the page's own summary row class. */
export function GiftLine({ isRTL, className, valueClassName }) {
  const { gift } = useGift()
  const chosen = gift?.options.find((o) => o.id === gift.chosen)
  if (!chosen) return null
  return (
    <div className={`${className} wz-gift-line`}>
      <span>
        {isRTL ? 'هدية' : 'Gift'}: {giftText(chosen.title, isRTL)}
      </span>
      <span className={valueClassName}>{isRTL ? 'مجانًا' : 'Free'}</span>
    </div>
  )
}
