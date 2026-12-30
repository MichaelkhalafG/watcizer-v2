'use client'
import { useEffect, useRef, useState } from 'react'
import { giftOffer, giftText } from '../../lib/giftOffer'
import { watchName } from './CartGift'

// THE SHEET WHERE THE FREE PERFUMES ARE CHOSEN (29 Dec 2026; one per watch since 30 Dec). A TWIN. A native modal dialog:
// the browser puts it above the cart drawer, keeps the keyboard inside it, and closes it on Escape. Loaded only when it
// first opens. One watch: a list and Confirm. Several: the same list for one watch at a time, with a numbered button for
// each, and Confirm sends them together. With a discount code on the cart it only explains.
const keyOf = (u) => `${u.item_id}-${u.unit}`

/** The picks core can still give: at most `left` of a perfume, the earlier watch first. */
export function fitPicks(units, options, picks) {
  const left = new Map(options.map((o) => [o.id, o.left]))
  const out = {}
  for (const u of units) {
    const id = picks[keyOf(u)]
    if (id && left.get(id) > 0) {
      out[keyOf(u)] = id
      left.set(id, left.get(id) - 1)
    }
  }
  return out
}

export default function GiftSheet({ gift, at, busy, isRTL }) {
  const ref = useRef(null)
  const [step, setStep] = useState(at)
  const [asked, setAsked] = useState(() => Object.fromEntries(gift.units.filter((u) => u.chosen).map((u) => [keyOf(u), u.chosen])))
  const [skipped, setSkipped] = useState({})
  const [failed, setFailed] = useState(false)
  const t = (en, ar) => (isRTL ? ar : en)

  useEffect(() => {
    const node = ref.current
    if (node && !node.open) node.showModal()
    return () => node?.close()
  }, [])

  const { units, options } = gift
  const picks = fitPicks(units, options, asked)
  const index = Math.min(step, Math.max(0, units.length - 1))
  const unit = units[index]
  const many = units.length > 1
  const picked = unit ? (picks[keyOf(unit)] ?? null) : null
  const used = (id) => units.filter((u) => u !== unit && picks[keyOf(u)] === id).length
  // the next watch, in turn, that still waits for a perfume
  const after = (skip) => {
    for (let n = 1; n < units.length; n++) {
      const i = (index + n) % units.length
      if (!picks[keyOf(units[i])] && !skip[keyOf(units[i])]) return i
    }
    return -1
  }
  const next = after(skipped)

  const skip = () => {
    const all = { ...skipped, [keyOf(unit)]: true }
    setSkipped(all)
    const i = after(all)
    if (i >= 0) setStep(i)
  }
  const confirm = async () => {
    setFailed(false)
    const choices = units.filter((u) => picks[keyOf(u)]).map((u) => ({ item_id: u.item_id, unit: u.unit, product_id: picks[keyOf(u)] }))
    if (!(await giftOffer.choose(choices))) setFailed(true)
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
        {gift.with_code || !unit ? (
          <>
            <p className="wz-gifts__why">
              {t(
                'The free perfume does not combine with discount codes. Your order has a code now, so the gift is not added. Remove the code in the cart, and you can choose a free perfume for each eligible watch.',
                'العطر الهدية لا يُجمع مع أكواد الخصم. في طلبك كود الآن، لذلك لا تُضاف الهدية. أزل الكود من السلة لتختار عطرًا هدية لكل ساعة مؤهلة.',
              )}
            </p>
            <button type="button" className="wz-gifts__ok" onClick={() => giftOffer.close()}>
              {t('OK', 'حسنًا')}
            </button>
          </>
        ) : (
          <>
            {many ? (
              <>
                <div className="wz-gifts__steps">
                  {units.map((u, i) => (
                    <button
                      type="button"
                      key={keyOf(u)}
                      className={picks[keyOf(u)] ? 'is-done' : undefined}
                      aria-current={i === index ? 'step' : undefined}
                      aria-label={`${t('Watch', 'الساعة')} ${i + 1}: ${watchName(u, isRTL)}${picks[keyOf(u)] ? t(', gift chosen', '، اختيرت الهدية') : ''}`}
                      onClick={() => setStep(i)}
                    >
                      {i + 1}
                      {picks[keyOf(u)] ? ' ✓' : ''}
                    </button>
                  ))}
                </div>
                <p className="wz-gifts__for" id="wz-gifts-for" aria-live="polite">
                  {t(`Gift ${index + 1} of ${units.length}, with`, `الهدية ${index + 1} من ${units.length}، مع`)}: <b>{watchName(unit, isRTL)}</b>
                </p>
              </>
            ) : null}
            <div className="wz-gifts__list" key={index} role="radiogroup" aria-labelledby={many ? 'wz-gifts-for' : 'wz-gifts-title'}>
              {options.map((o) => {
                const out = picked !== o.id && o.left - used(o.id) < 1
                return (
                  <label key={o.id} className={`wz-gifts__item${picked === o.id ? ' is-on' : ''}${out ? ' is-out' : ''}`}>
                    <input
                      type="radio"
                      name={`wz-gift-${index}`}
                      checked={picked === o.id}
                      disabled={out}
                      onChange={() => {
                        setFailed(false)
                        setAsked({ ...picks, [keyOf(unit)]: o.id })
                      }}
                    />
                    {o.image ? (
                      // eslint-disable-next-line @next/next/no-img-element -- asset-host photo in a fixed box
                      <img src={o.image} alt="" width="72" height="72" loading="lazy" decoding="async" />
                    ) : (
                      <span className="wz-gifts__noimg" />
                    )}
                    <span className="wz-gifts__name">{giftText(o.title, isRTL)}</span>
                    <span className="wz-gifts__free">{out ? t('No more left', 'لا يوجد المزيد') : t('Free', 'مجانًا')}</span>
                  </label>
                )
              })}
            </div>
            <p className="wz-gifts__policy">{giftText(gift.policy, isRTL)}</p>
            {failed ? (
              <p className="wz-gifts__err" role="alert">
                {t('This perfume could not be added. Choose another one.', 'تعذّرت إضافة هذا العطر. اختر عطرًا آخر.')}
              </p>
            ) : null}
            <div className="wz-gifts__foot">
              {many && !picked && next >= 0 ? (
                <button type="button" className="wz-gifts__skip" onClick={skip}>
                  {t('No gift for this watch', 'بدون هدية لهذه الساعة')}
                </button>
              ) : null}
              {next >= 0 ? (
                <button type="button" className="wz-gifts__ok" disabled={!picked || busy} onClick={() => setStep(next)}>
                  {t('Next watch', 'الساعة التالية')}
                </button>
              ) : (
                <button type="button" className="wz-gifts__ok" disabled={!Object.keys(picks).length || busy} onClick={confirm}>
                  {t('Confirm', 'تأكيد')}
                </button>
              )}
            </div>
          </>
        )}
      </div>
    </dialog>
  )
}
