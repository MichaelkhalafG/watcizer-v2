'use client'
import { useEffect, useRef, useState } from 'react'
import { giftOffer, giftText } from '../../lib/giftOffer'

// THE SHEET WHERE THE FREE PERFUME IS CHOSEN (29 Dec 2026). A TWIN. A native modal dialog: the browser puts it above
// the cart drawer, keeps the keyboard inside it, and closes it on Escape. Loaded only when it first opens.
export default function GiftSheet({ gift, busy, isRTL }) {
  const ref = useRef(null)
  const [picked, setPicked] = useState(gift.chosen ?? null)
  const [failed, setFailed] = useState(false)
  const t = (en, ar) => (isRTL ? ar : en)

  useEffect(() => {
    const node = ref.current
    if (node && !node.open) node.showModal()
    return () => node?.close()
  }, [])

  const confirm = async () => {
    setFailed(false)
    if (!(await giftOffer.choose(picked))) setFailed(true)
  }

  return (
    <dialog
      ref={ref}
      className="wz-gifts"
      dir={isRTL ? 'rtl' : 'ltr'}
      aria-labelledby="wz-gifts-title"
      onKeyDown={(e) => e.stopPropagation()}
      onCancel={(e) => {
        e.preventDefault()
        giftOffer.close()
      }}
      // a press on the dark area around the sheet is a press on the dialog element itself
      onClick={(e) => e.target === ref.current && giftOffer.close()}
    >
      <div className="wz-gifts__box">
        <div className="wz-gifts__head">
          <h2 id="wz-gifts-title">{giftText(gift.title, isRTL)}</h2>
          <button type="button" className="wz-gifts__x" onClick={() => giftOffer.close()} aria-label={t('Close', 'إغلاق')}>
            ×
          </button>
        </div>
        <div className="wz-gifts__list" role="radiogroup" aria-labelledby="wz-gifts-title">
          {gift.options.map((o) => (
            <label key={o.id} className={`wz-gifts__item${picked === o.id ? ' is-on' : ''}`}>
              <input type="radio" name="wz-gift" checked={picked === o.id} onChange={() => setPicked(o.id)} />
              {o.image ? (
                // eslint-disable-next-line @next/next/no-img-element -- asset-host photo in a fixed box
                <img src={o.image} alt="" width="72" height="72" loading="lazy" decoding="async" />
              ) : (
                <span className="wz-gifts__noimg" />
              )}
              <span className="wz-gifts__name">{giftText(o.title, isRTL)}</span>
              <span className="wz-gifts__free">{t('Free', 'مجانًا')}</span>
            </label>
          ))}
        </div>
        <p className="wz-gifts__policy">{giftText(gift.policy, isRTL)}</p>
        {failed ? (
          <p className="wz-gifts__err" role="alert">
            {t('This perfume could not be added. Choose another one.', 'تعذّرت إضافة هذا العطر. اختر عطرًا آخر.')}
          </p>
        ) : null}
        <button type="button" className="wz-gifts__ok" disabled={!picked || busy} onClick={confirm}>
          {t('Confirm', 'تأكيد')}
        </button>
      </div>
    </dialog>
  )
}
