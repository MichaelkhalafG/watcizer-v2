'use client'
import { useSyncExternalStore } from 'react'
import { giftLines, giftOffer, giftText } from '../../lib/giftOffer'
import './GiftOffer.css'

// THE GIFT OFFER IN THE CART AND THE CHECKOUT SUMMARY (29 Dec 2026; one gift per watch since 30 Dec). A TWIN.
//   <CartGift>      under the cart's items: a row for each perfume chosen, with its watch, Change and Remove; the link to
//                   choose the others; the policy line; and the short notes (a gift that left or ran out, a discount code,
//                   an order that has another promotion's gift)
//   <GiftLine>      the summary's lines, "Gift: name ... Free", only while a perfume is chosen; `notes` on the checkout,
//                   where a code typed there takes the gifts off and no <CartGift> says so

export function useGift() {
  return useSyncExternalStore(giftOffer.subscribe, giftOffer.getSnapshot, giftOffer.getServerSnapshot)
}

const CODE = ['The free perfume does not combine with discount codes.', 'العطر الهدية لا يُجمع مع أكواد الخصم.']
const NOTES = {
  gone: ['The perfume you chose has run out. Choose another one, or continue without a gift.', 'العطر الذي اخترته نفد. اختر عطرًا آخر أو أكمل بدون هدية.'],
  goneOne: ['The perfume you chose for one of your watches has run out. Choose another one for it; your other gifts stay.', 'العطر الذي اخترته لإحدى ساعاتك نفد. اختر لها عطرًا آخر، وباقي هداياك كما هي.'],
  removed: ['A free perfume was removed: one comes with each watch above the offer price.', 'أُزيل عطر هدية: لكل ساعة سعرها أعلى من حد العرض عطر واحد.'],
  code: [`${CODE[0]} Your code is applied and the gift was removed. Remove the code to choose it again.`, `${CODE[1]} طُبّق الكود وأُزيلت الهدية. أزل الكود لتختارها من جديد.`],
}

/** Which watch a gift is for: its name, and "2 / 3" when the cart line holds several. */
export const watchName = (unit, isRTL) => `${giftText(unit.title, isRTL)}${unit.of > 1 ? ` (\u2066${unit.unit}\u00a0/\u00a0${unit.of}\u2069)` : ''}`

export default function CartGift({ isRTL }) {
  const { gift, note, busy } = useGift()
  const t = (en, ar) => (isRTL ? ar : en)
  if (!gift && !note) return null
  const units = gift?.units ?? []
  const many = units.length > 1
  const open = units.filter((u) => !u.chosen).length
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
      {gift?.with_code && !words ? (
        <p className="wz-giftc__line">{t(`${CODE[0]} Remove the code to choose your gift.`, `${CODE[1]} أزل الكود لتختار هديتك.`)}</p>
      ) : null}
      {units.map((u, i) => {
        const perfume = u.chosen ? gift.options.find((o) => o.id === u.chosen) : null
        if (!perfume) return null
        return (
          <div className="wz-giftc__row" key={`${u.item_id}-${u.unit}`}>
            {/* eslint-disable-next-line @next/next/no-img-element -- asset-host photo in a fixed box */}
            {perfume.image ? <img src={perfume.image} alt="" width="56" height="56" loading="lazy" decoding="async" /> : null}
            <span className="wz-giftc__text">
              <span className="wz-giftc__tag">{t('Your free gift', 'هديتك المجانية')}</span>
              <span className="wz-giftc__name">{giftText(perfume.title, isRTL)}</span>
              {many ? <span className="wz-giftc__for">{t('With', 'مع')}: {watchName(u, isRTL)}</span> : null}
            </span>
            <span className="wz-giftc__acts">
              <button type="button" disabled={busy} onClick={() => giftOffer.open(i)}>
                {t('Change', 'تغيير')}
              </button>
              <button type="button" disabled={busy} onClick={() => giftOffer.remove(u)}>
                {t('Remove', 'حذف')}
              </button>
            </span>
          </div>
        )
      })}
      {open > 0 && gift.options.length ? (
        <button type="button" className="wz-giftc__link" onClick={() => giftOffer.open()}>
          {!many
            ? t('Choose your free gift', 'اختر هديتك المجانية')
            : open === units.length
              ? t(`Choose your free gifts (${open})`, `اختر هداياك المجانية (${open})`)
              : t(`Choose the rest of your free gifts (${open})`, `اختر باقي هداياك المجانية (${open})`)}
        </button>
      ) : null}
      {gift?.options.length ? <p className="wz-giftc__line">{giftText(gift.policy, isRTL)}</p> : null}
    </div>
  )
}

/** `className` is the page's own summary row class. */
export function GiftLine({ isRTL, className, valueClassName, notes = false }) {
  const { gift, note } = useGift()
  const code = notes && note === 'code' && gift?.with_code
  return (
    <>
      {giftLines(gift).map((g) => (
        <div className={`${className} wz-gift-line`} key={g.id}>
          <span>
            {isRTL ? 'هدية' : 'Gift'}: {giftText(g.title, isRTL)}
            {g.count > 1 ? ` ×${g.count}` : ''}
          </span>
          <span className={valueClassName}>{isRTL ? 'مجانًا' : 'Free'}</span>
        </div>
      ))}
      {code ? (
        <p className="wz-gift-note" role="status">
          {NOTES.code[isRTL ? 1 : 0]}
        </p>
      ) : null}
    </>
  )
}
